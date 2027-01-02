<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Core\Settings;
use App\Core\Jalali;
use App\Services\ForecastService;
use App\Services\ProgressReportService as PRS;
use App\Services\ProjectService;
use App\Services\ProgressService;
use App\Services\ReportService;
use App\Services\VisitPlanService;
use App\Services\VisitManagementService as VMS;

/**
 * REST API v1 (bearer token). Used by the Cloudflare Worker MCP server and by other systems.
 * Each token acts with its owner's role and project scope; "write" scope is needed for changes.
 */
final class ApiController
{
    private array $token = [];

    /** Direct MCP reuses this controller in-process; ordinary REST retains its HTTP response. */
    public function __construct(private ?array $mcpBody = null) {}

    private function respond(mixed $data, int $code = 200): never
    {
        if ($this->mcpBody !== null) throw new \App\Mcp\ApiResponse($data, $code);
        json_out($data, $code);
    }


    private function auth(string $scope = 'read'): array
    {
        if ($this->mcpBody === null) header('Access-Control-Allow-Origin: *');
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($h === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) if (strtolower($k) === 'authorization') $h = $v;
        }
        $raw = preg_match('/^Bearer\s+(\S+)$/i', $h, $m) ? $m[1] : (string)($_GET['token'] ?? '');
        if ($raw === '') $this->respond(['error' => 'missing_token', 'message' => 'Authorization: Bearer <token> لازم است.'], 401);
        $t = DB::one('SELECT t.*, u.is_active FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.revoked_at IS NULL', [hash('sha256', $raw)]);
        if (!$t || !$t['is_active']) $this->respond(['error' => 'invalid_token'], 401);
        $scopes = explode(',', $t['scopes']);
        if (!in_array($scope, $scopes, true)) $this->respond(['error' => 'insufficient_scope', 'required' => $scope], 403);
        if (!$t['last_used_at'] || strtotime($t['last_used_at']) < time() - 300) DB::update('api_tokens', ['last_used_at' => now_utc()], 'id = ?', [$t['id']]);
        $u = DB::one('SELECT * FROM users WHERE id = ?', [$t['user_id']]);
        Auth::setUser($u);
        $this->token = $t;
        return $u;
    }

    private function project(string $id): array
    {
        $p = DB::one('SELECT * FROM projects WHERE id = ? OR code = ?', [(int)$id, $id]) ?? $this->respond(['error' => 'not_found'], 404);
        if (!Auth::canViewProject((int)$p['id'])) $this->respond(['error' => 'forbidden'], 403);
        return $p;
    }

    private function body(): array
    {
        if ($this->mcpBody !== null) return $this->mcpBody;
        $j = json_decode((string)file_get_contents('php://input'), true);
        return is_array($j) ? $j : $_POST;
    }

    private static function pub(array $p): array
    {
        return array_intersect_key($p, array_flip(['id', 'code', 'row_no', 'name', 'investor', 'permit_no', 'contract_type', 'county', 'location_desc', 'monitoring_paused', 'substation', 'voltage_kv',
            'capacity_mw', 'operating_mw', 'connection_permit_validity', 'lat', 'lng', 'area_ha', 'employer_rep_name', 'applicant_rep_name', 'epc_contractor', 'start_date', 'cod_planned', 'forecast_override_date', 'status']));
    }

    public function me(): void
    {
        $u = $this->auth();
        $this->respond(['id' => (int)$u['id'], 'name' => $u['full_name'], 'role' => $u['role'], 'role_label' => Auth::ROLES[$u['role']], 'scopes' => explode(',', $this->token['scopes']),
            'site' => Settings::siteName(), 'version' => APP_VERSION]);
    }

    /** Scoped lightweight name-resolution data for native MCP. No progress joins or sensitive contact fields. */
    public function mcpProjectChoices(): void
    {
        $this->auth();
        $scope=Auth::projectScope();
        $where=$scope===null?'1=1':($scope?'id IN ('.implode(',',array_map('intval',$scope)).')':'1=0');
        $rows=DB::all("SELECT id, code, name, investor, capacity_mw, county, status FROM projects WHERE $where ORDER BY row_no,id");
        $this->respond(['projects'=>$rows]);
    }

    public function projects(): void
    {
        $this->auth();
        $scope = Auth::projectScope();
        $where = $scope === null ? '1=1' : ($scope ? 'p.id IN (' . implode(',', $scope) . ')' : '1=0');
        $params = [];
        if ($s = query('status')) { $where .= ' AND p.status = ?'; $params[] = $s; }
        if ($c = query('county')) { $where .= ' AND p.county = ?'; $params[] = $c; }
        if ($q = query('q')) { $where .= ' AND (p.name LIKE ? OR p.investor LIKE ? OR p.code LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
        $out = [];
        foreach (DB::all("SELECT p.*, f.forecast_cod, f.category FROM projects p LEFT JOIN forecasts f ON f.project_id = p.id WHERE $where ORDER BY p.row_no, p.id", $params) as $p) {
            $s = ProgressService::summary((int)$p['id']);
            $out[] = self::pub($p) + ['progress_actual' => $s['actual'], 'progress_planned' => $s['planned'], 'progress_claimed' => $s['claimed'], 'spi' => $s['spi'],
                'forecast_cod' => $p['forecast_cod'], 'forecast_category' => $p['category'],
                'open_warnings' => (int)DB::value('SELECT COUNT(*) FROM warnings WHERE project_id = ? AND resolved_at IS NULL', [$p['id']])];
        }
        $this->respond(['count' => count($out), 'projects' => $out]);
    }

    public function project_(string $id): void
    {
        $this->auth();
        $p = $this->project($id);
        $s = ProgressService::summary((int)$p['id']);
        unset($s['leaves']);
        $this->respond(['project' => self::pub($p), 'progress' => $s,
            'forecast' => DB::one('SELECT forecast_cod, category, method_rate, method_spi, method_gate, remaining_mw, notes, computed_at FROM forecasts WHERE project_id = ?', [$p['id']]),
            'schedule' => DB::one('SELECT id, kind, status, cod_date, reviewed_at FROM schedules WHERE id = ?', [ProgressService::activeSchedule((int)$p['id'])['id'] ?? 0]),
            'warnings' => DB::all('SELECT rule, level, message, first_seen FROM warnings WHERE project_id = ? AND resolved_at IS NULL', [$p['id']]),
            'last_visit' => DB::one('SELECT checkin_at, status, inside FROM visits WHERE project_id = ? ORDER BY checkin_at DESC LIMIT 1', [$p['id']]),
            'url' => rtrim((string)Config::get('app.url'), '/') . '/projects/' . $p['id']]);
    }

    public function progress(string $id): void
    {
        $this->auth();
        $p = $this->project($id);
        $s = ProgressService::summary((int)$p['id'], ($d = query('date')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null);
        $this->respond(['project_id' => (int)$p['id'], 'actual' => $s['actual'], 'planned' => $s['planned'], 'claimed' => $s['claimed'], 'spi' => $s['spi'],
            'items' => array_map(fn($l) => ['wbs' => $l['code'], 'title' => $l['title'], 'weight' => (float)$l['weight'], 'approved' => (float)$l['approved_progress'],
                'claimed' => (float)$l['claimed_progress'], 'planned' => $l['planned_progress'], 'planned_start' => $l['planned_start'], 'planned_finish' => $l['planned_finish'],
                'deviation' => $l['deviation'] === null ? null : round($l['deviation'], 3)], $s['leaves']),
            'history' => DB::all('SELECT snap_date, planned, actual, claimed, spi FROM progress_snapshots WHERE project_id = ? ORDER BY snap_date DESC LIMIT 36', [$p['id']])]);
    }

    /** Direct explicit field approval; separate from applicant report or visit observation. */
    public function approveFieldProgress(string $id): void
    {
        $u = $this->staff();
        $p = $this->project($id);
        $b = $this->body();
        $visit = $b['visit_id'] ?? null;
        $date = $b['date'] ?? null;
        $items = $b['items'] ?? null;
        $requestId = $b['request_id'] ?? null;
        if (!is_string($requestId) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/D',$requestId) || ($b['confirm'] ?? false) !== true || !is_int($visit) || $visit < 1 ||
            !is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ||
            !checkdate((int)substr($date,5,2), (int)substr($date,8,2), (int)substr($date,0,4)) ||
            !is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 100)
            $this->respond(['error' => 'invalid_input'], 422);
        $clean = [];
        foreach ($items as $item) {
            if (!is_array($item)) $this->respond(['error'=>'invalid_item'],422);
            $w = $item['wbs'] ?? null;
            $value = $item['progress'] ?? null;
            $reason = $item['reason'] ?? null;
            if (!is_string($w) || $w === '' || strlen($w) > 20 || isset($clean[$w]) ||
                (!is_int($value) && !is_float($value)) || !is_finite((float)$value) || $value < 0 || $value > 100 ||
                !is_string($reason) || mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 1000)
                $this->respond(['error' => 'invalid_item'], 422);
            $clean[$w] = ['progress' => round((float)$value,2), 'reason' => trim($reason)];
        }
        try {
            $result = DB::tx(function () use ($p,$u,$visit,$date,$clean,$requestId) {
                $projectId = (int)$p['id'];
                DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE', [$projectId]);
                $v = DB::one('SELECT * FROM visits WHERE id=? AND project_id=? FOR UPDATE', [$visit,$projectId]);
                if (!$v || $v['status'] !== 'approved' || substr($v['checkin_at'],0,10) !== $date)
                    throw new \DomainException('approved_visit_and_date_required');
                $existing = DB::all('SELECT * FROM field_progress_approvals WHERE project_id=? AND request_id=? ORDER BY id',[$projectId,$requestId]);
                if ($existing) {
                    if (count($existing)!==count($clean)) throw new \DomainException('request_id_conflict');
                    $out = [];
                    foreach ($existing as $row) {
                        $w = $row['wbs_code'];
                        if (($row['source'] ?? 'visit') !== 'visit' || !isset($clean[$w]) || (int)$row['visit_id']!==$visit || $row['observed_date']!==$date ||
                            (int)$row['approved_by']!==(int)$u['id'] || (int)$row['token_id']!==(int)$this->token['id'] ||
                            (float)$row['approved_progress']!==$clean[$w]['progress'] || $row['reason']!==$clean[$w]['reason'])
                            throw new \DomainException('request_id_conflict');
                        $out[]=['id'=>(int)$row['id'],'wbs'=>$w,'previous'=>(float)$row['previous_progress'],'approved'=>(float)$row['approved_progress']];
                    }
                    $summary=ProgressService::summary($projectId); unset($summary['leaves']);
                    return ['ok'=>true,'replayed'=>true,'items'=>$out,'progress'=>$summary];
                }
                $leaves = [];
                foreach ($clean as $w => $item) {
                    $leaves[$w] = DB::one('SELECT pw.project_id,pw.wbs_code,pw.approved_progress,wi.is_leaf FROM project_wbs pw JOIN wbs_items wi ON wi.code=pw.wbs_code WHERE pw.project_id=? AND pw.wbs_code=? AND wi.is_leaf=1 FOR UPDATE', [$projectId,$w]);
                }
                $checks = DB::all('SELECT id,visit_id,wbs_code FROM visit_checks WHERE visit_id=? ORDER BY id FOR UPDATE',[$visit]);
                $minutes = DB::one('SELECT id,visit_id,definition_json,values_json,updated_at FROM visit_minutes WHERE visit_id=? FOR UPDATE',[$visit]);
                $validated = \App\Services\FieldProgressEvidenceService::validateBatch($v,$projectId,$date,array_keys($clean),$leaves,$checks,$minutes);
                $out = [];
                foreach ($clean as $w => $item) {
                    $approvalId = DB::insert('field_progress_approvals', ['project_id'=>$projectId,'visit_id'=>$visit,'wbs_code'=>$w,
                        'observed_date'=>$date,'request_id'=>$requestId,'token_id'=>(int)$this->token['id'],'approved_progress'=>$item['progress'],'previous_progress'=>$validated[$w]['previous'],
                        'reason'=>$item['reason'],'approved_by'=>(int)$u['id'],'created_at'=>now_utc()]);
                    ProgressService::recalcWbs($projectId, (string)$w);
                    $out[] = ['id'=>$approvalId,'wbs'=>(string)$w,'previous'=>$validated[$w]['previous'],'approved'=>$item['progress'],'evidence'=>$validated[$w]['evidence']];
                }
                ProgressService::snapshot($projectId);
                AuditLog::write('wbs.field_approval','project',$projectId,['visit_id'=>$visit,'date'=>$date,'request_id'=>$requestId,'items'=>$out,'token'=>(int)$this->token['id']],(int)$u['id'],true);
                $summary = ProgressService::summary($projectId);
                unset($summary['leaves']);
                return ['ok'=>true,'items'=>$out,'progress'=>$summary];
            });
        } catch (\DomainException $e) { $this->respond(['error'=>$e->getMessage()],422); }
        $this->respond($result);
    }

    /** Separate manager-only decision path; evidence requirements for field approvals stay intact. */
    public function approveAdminProgress(string $id): void
    {
        $u = $this->staff('admin');
        $p = $this->project($id);
        try {
            $r = \App\Services\AdminProgressService::approve((int)$p['id'],$u,(int)$this->token['id'],$this->body());
        } catch (\DomainException $e) { $this->respond(['error'=>$e->getMessage()],422); }
        $this->respond($r);
    }

    public function fieldProgressHistory(string $id): void
    {
        $this->auth();
        $p = $this->project($id);
        $limit = max(1,min(100,(int)query('limit',50)));
        $after = max(0,(int)query('after',0));
        $rows = DB::all("SELECT a.id,a.project_id,a.visit_id,a.source,a.wbs_code,a.observed_date,a.approved_progress,a.previous_progress,a.reason,a.approved_by,a.created_at,u.full_name AS approver FROM field_progress_approvals a LEFT JOIN users u ON u.id=a.approved_by WHERE a.project_id=? AND a.id>? ORDER BY a.id LIMIT " . ($limit+1), [$p['id'],$after]);
        $more = count($rows)>$limit;
        $rows = array_slice($rows,0,$limit);
        $this->respond(['items'=>$rows,'next_after'=>$more ? (int)end($rows)['id'] : null]);
    }

    public function documents(string $id): void
    {
        $this->auth();
        $p = $this->project($id);
        $this->respond(['documents' => DB::all('SELECT id, wbs_code, category, mdl_code, discipline, doc_type, title, status, review_code, current_rev, claimed_progress, approved_progress, updated_at
                                         FROM documents WHERE project_id = ? AND status <> "void" ORDER BY wbs_code, mdl_code', [$p['id']])]);
    }

    public function visits(string $id): void
    {
        $this->auth();
        $p = $this->project($id);
        $f = Auth::is('applicant') ? ' AND v.status = "approved"' : '';
        $this->respond(['visits' => DB::all("SELECT v.id, v.checkin_at, v.checkout_at, v.inside, v.distance_m, v.status, v.summary, u.full_name AS inspector,
                                       (SELECT COUNT(*) FROM visit_media m WHERE m.visit_id = v.id) AS media
                                       FROM visits v JOIN users u ON u.id = v.inspector_id WHERE v.project_id = ? $f ORDER BY v.checkin_at DESC LIMIT 100", [$p['id']]),
            'plans' => DB::all('SELECT planned_date, status FROM visit_plans WHERE project_id = ? AND planned_date >= ? ORDER BY planned_date', [$p['id'], date('Y-m-d', strtotime('-30 days'))])]);
    }

    public function warnings(): void
    {
        $this->auth();
        $scope = Auth::projectScope();
        $sc = $scope === null ? '' : ($scope ? ' AND w.project_id IN (' . implode(',', $scope) . ')' : ' AND 1=0');
        $this->respond(['warnings' => DB::all("SELECT w.project_id, p.code, p.investor, w.rule, w.level, w.message, w.first_seen, w.last_seen FROM warnings w JOIN projects p ON p.id = w.project_id
                                        WHERE w.resolved_at IS NULL $sc ORDER BY w.level = 'red' DESC, p.row_no")]);
    }

    public function forecast(): void
    {
        $this->auth();
        $scope = Auth::projectScope();
        $this->respond(['months' => ForecastService::byMonth(max(1, min(24, (int)(query('months') ?: 6))), $scope),
            'projects' => DB::all('SELECT f.*, p.code, p.investor FROM forecasts f JOIN projects p ON p.id = f.project_id' . ($scope === null ? '' : ($scope ? ' WHERE f.project_id IN (' . implode(',', $scope) . ')' : ' WHERE 1=0')) . ' ORDER BY f.forecast_cod')]);
    }

    public function queue(): void
    {
        $this->auth();
        if (!Auth::is('admin', 'controller', 'employer')) $this->respond(['error' => 'forbidden'], 403);
        $this->respond([
            'documents_to_review' => (int)DB::value('SELECT COUNT(*) FROM documents WHERE status = "submitted"'),
            'visits_to_review' => (int)DB::value('SELECT COUNT(*) FROM visits WHERE status IN ("submitted","quarantined")'),
            'quarantined_media' => (int)DB::value('SELECT COUNT(*) FROM visit_media WHERE quarantine = "pending"'),
            'schedules_to_review' => (int)DB::value('SELECT COUNT(*) FROM schedules WHERE status = "submitted"'),
            'reports_to_approve' => (int)DB::value('SELECT COUNT(*) FROM reports WHERE status = "review"'),
            'red_warnings' => (int)DB::value('SELECT COUNT(*) FROM warnings WHERE resolved_at IS NULL AND level = "red"'),
            'visit_plan_next' => ['period' => VisitPlanService::period(1), 'draft' => (int)DB::value('SELECT COUNT(*) FROM visit_plans WHERE period = ? AND status = "draft"', [VisitPlanService::period(1)])],
        ]);
    }

    public function reports(): void
    {
        $this->auth();
        $rows = [];
        foreach (DB::all('SELECT r.id, r.project_id, r.period, r.title, r.status, r.updated_at, r.created_at FROM reports r ORDER BY r.period DESC, r.id DESC LIMIT 300') as $r) {
            if (ReportService::canView($r)) $rows[] = $r;
        }
        $this->respond(['reports' => $rows]);
    }

    public function report(string $id): void
    {
        $this->auth();
        $r = DB::one('SELECT r.*, t.sections_json FROM reports r JOIN report_templates t ON t.id = r.template_id WHERE r.id = ?', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        if (!ReportService::canView($r)) $this->respond(['error' => 'forbidden'], 403);
        $this->respond(['id' => (int)$r['id'], 'title' => $r['title'], 'period' => $r['period'], 'status' => $r['status'], 'project_id' => $r['project_id'],
            'review_assignee_id'=>$r['review_assignee_id']??null,'approved_by'=>$r['approved_by']??null,'approved_name'=>$r['approved_name']??null,
            'sections' => ReportService::sections($r), 'data' => json_decode((string)$r['data_json'], true), 'content' => json_decode((string)$r['content_json'], true)]);
    }

    /** Write narrative sections of a draft report (e.g. drafted by an external AI through MCP). */
    public function reportSections(string $id): void
    {
        $u = $this->auth('write');
        if (!Auth::is('admin', 'controller')) $this->respond(['error' => 'forbidden'], 403);
        $r = DB::one('SELECT * FROM reports WHERE id = ?', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        if (!in_array($r['status'], ['draft', 'review'], true)) $this->respond(['error' => 'not_editable', 'status' => $r['status']], 409);
        $content = json_decode((string)$r['content_json'], true) ?: [];
        $in = (array)($this->body()['sections'] ?? []);
        $set = [];
        foreach ($in as $k => $v) if (array_key_exists($k, $content) && is_string($v)) { $content[$k] = trim($v); $set[] = $k; }
        DB::update('reports', ['content_json' => json_encode($content, JSON_UNESCAPED_UNICODE), 'ai_provider' => 'api', 'updated_at' => now_utc()], 'id = ?', [$r['id']]);
        AuditLog::write('report.api_sections', 'report', (int)$r['id'], ['sections' => $set, 'token' => (int)$this->token['id']], (int)$u['id']);
        $this->respond(['ok' => true, 'updated' => $set, 'editable_keys' => array_keys($content)]);
    }

    /** Refresh a draft's approved evidence snapshot without altering narrative or progress. */
    public function refreshReport(string $id): void
    {
        $u = $this->staff();
        if (!ctype_digit($id) || (int)$id < 1) $this->respond(['error'=>'bad_request'], 400);
        $b = $this->body();
        $scope = $b['scope'] ?? 'media';
        if (!in_array($scope, ['media', 'all'], true)) $this->respond(['error'=>'bad_scope'], 400);
        try {
            $out = ReportService::refreshDraft((int)$id, $scope, (int)$u['id'], (int)$this->token['id']);
        } catch (\DomainException $e) {
            $code = $e->getMessage();
            $this->respond(['error'=>$code], $code === 'not_found' ? 404 : ($code === 'forbidden' ? 403 : 409));
        }
        $this->respond($out);
    }

    public function createReport(): void
    {
        $u = $this->auth('write');
        if (!Auth::is('admin', 'controller')) $this->respond(['error' => 'forbidden'], 403);
        $b = $this->body();
        $t = DB::one('SELECT * FROM report_templates WHERE id = ?', [(int)($b['template_id'] ?? 0)])
            ?? DB::one('SELECT * FROM report_templates WHERE scope = ? ORDER BY is_approved DESC, id LIMIT 1', [empty($b['project_id']) ? 'overall' : 'project']);
        $period = (string)($b['period'] ?? VisitPlanService::period(0));
        if (!$t || !preg_match('/^1[34]\d{2}-(0[1-9]|1[0-2])$/', $period)) $this->respond(['error' => 'bad_request'], 400);
        $p = !empty($b['project_id']) ? $this->project((string)$b['project_id']) : null;
        if ($t['scope'] === 'project' && !$p) $this->respond(['error' => 'project_required'], 400);
        $id = ReportService::create($t['scope'] === 'project' ? $p : null, $period, $t, (int)$u['id']);
        $this->report((string)$id);
    }

    // ---------- write tools (token scope "write"; role checks as in the web panel) ----------

    private function staff(string ...$roles): array
    {
        $u = $this->auth('write');
        if (!Auth::is(...($roles ?: ['admin', 'controller']))) $this->respond(['error' => 'forbidden', 'message' => 'نقش کاربر توکن اجازه این کار را ندارد.'], 403);
        return $u;
    }

    /** Create or update projects. Body: {project:{...}} or {projects:[{...}]}; matched by id, code or permit/investor. */
    public function upsertProjects(): void
    {
        $this->staff();
        $b = $this->body();
        $rows = isset($b['projects']) ? (array)$b['projects'] : [(array)($b['project'] ?? $b)];
        $out = [];
        foreach (array_slice($rows, 0, 500) as $d) {
            $d = array_intersect_key((array)$d, array_flip([...ProjectService::dbFields(), 'id']));
            unset($d['created_by'], $d['created_at'], $d['logo_path']);
            foreach (['start_date', 'cod_planned'] as $k) if (!empty($d[$k]) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d[$k])) $d[$k] = Jalali::parse((string)$d[$k]);
            if (array_key_exists('forecast_override_date', $d)) {
                $raw = $d['forecast_override_date'];
                $d['forecast_override_date'] = is_string($raw) ? Jalali::parse($raw) : null;
                if ($raw !== null && $raw !== '' && $d['forecast_override_date'] === null) {
                    $out[] = ['action'=>'error','error'=>'invalid_forecast_override_date']; continue;
                }
            }
            $ex = !empty($d['id']) ? DB::one('SELECT * FROM projects WHERE id = ?', [(int)$d['id']]) : (!empty($d['code']) ? DB::one('SELECT * FROM projects WHERE code = ?', [$d['code']]) : null);
            $ex ??= empty($d['investor']) ? null : ProjectService::findExisting($d);
            unset($d['id']);
            try {
                if ($ex) {
                    $ch = ProjectService::update((int)$ex['id'], $d);
                    $out[] = ['id' => (int)$ex['id'], 'action' => 'updated', 'changed' => array_keys($ch)];
                } else {
                    if (empty($d['investor'])) { $out[] = ['action' => 'skipped', 'error' => 'investor الزامی است']; continue; }
                    $id = ProjectService::create($d);
                    $out[] = ['id' => $id, 'action' => 'created', 'code' => DB::value('SELECT code FROM projects WHERE id = ?', [$id])];
                }
            } catch (\Throwable $e) {
                $out[] = ['action' => 'error', 'error' => $e->getMessage()];
            }
        }
        $this->respond(['ok' => true, 'results' => $out]);
    }

    /** Everything waiting for a decision, with ids. */
    public function pending(): void
    {
        $this->auth();
        if (!Auth::is('admin', 'controller', 'employer')) $this->respond(['error' => 'forbidden'], 403);
        $this->respond([
            'documents' => DB::all('SELECT d.id, p.code AS project, d.wbs_code, d.title, d.current_rev, d.claimed_progress, d.updated_at FROM documents d JOIN projects p ON p.id = d.project_id WHERE d.status = "submitted" ORDER BY d.updated_at'),
            'schedules' => DB::all('SELECT s.id, p.code AS project, s.kind, s.version, s.cod_date, s.submitted_at FROM schedules s JOIN projects p ON p.id = s.project_id WHERE s.status = "submitted" ORDER BY s.submitted_at'),
            'progress_reports' => DB::all('SELECT r.id, p.code AS project, r.report_no, r.source, r.submitted_at FROM progress_reports r JOIN projects p ON p.id = r.project_id WHERE r.status = "submitted" ORDER BY r.submitted_at'),
            'visits' => DB::all('SELECT v.id, p.code AS project, v.status, v.checkin_at, v.inside FROM visits v JOIN projects p ON p.id = v.project_id WHERE v.status IN ("submitted","quarantined") ORDER BY v.checkin_at'),
            'quarantined_media' => DB::all('SELECT m.id, m.visit_id, p.code AS project, m.type, m.quarantine_reason, m.created_at FROM visit_media m JOIN projects p ON p.id = m.project_id WHERE m.quarantine = "pending" ORDER BY m.id LIMIT 200'),
        ]);
    }

    public function progressReport(string $id): void
    {
        $this->auth();
        $r = DB::one('SELECT r.*, p.code FROM progress_reports r JOIN projects p ON p.id = r.project_id WHERE r.id = ?', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        if (!Auth::canViewProject((int)$r['project_id'])) $this->respond(['error' => 'forbidden'], 403);
        $base = rtrim((string)Config::get('app.url'), '/');
        $files = [];
        foreach (PRS::files((int)$r['id']) as $w => $list) foreach ($list as $f) $files[] = ['wbs' => $w ?: null, 'name' => $f['original_name'], 'size' => (int)$f['size'], 'sha256' => $f['sha256'], 'url' => $base . '/progress-files/' . $f['id']];
        $this->respond(['report' => $r, 'items' => array_map(fn($i) => array_intersect_key($i, array_flip(['wbs_code', 'title', 'weight', 'evidence_hint', 'prev_progress', 'claimed_progress', 'actual_start', 'actual_finish', 'note', 'approved_progress', 'review_note'])), PRS::items((int)$r['id'])),
            'files' => $files, 'url' => $base . '/progress/' . $r['id']]);
    }

    /** Body: {decision:"accept"|"return", approved:{wbs:%}, notes:{wbs:text}, note:"..."}; approved defaults to the claimed value. */
    public function reviewProgressReport(string $id): void
    {
        $u = $this->staff();
        $r = DB::one('SELECT * FROM progress_reports WHERE id = ?', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        $b = $this->body();
        $accept = ($b['decision'] ?? '') === 'accept';
        $note = trim((string)($b['note'] ?? ''));
        if (!$accept && mb_strlen($note) < 5) $this->respond(['error' => 'note_required', 'message' => 'دلیل برگشت را بنویسید.'], 422);
        $approved = (array)($b['approved'] ?? []);
        if ($accept && empty($b['approved'])) foreach (DB::all('SELECT wbs_code, claimed_progress FROM progress_report_items WHERE report_id = ?', [$r['id']]) as $i) $approved[$i['wbs_code']] = $i['claimed_progress'];
        try {
            PRS::review($r, $accept, $approved, (array)($b['notes'] ?? []), $note, (int)$u['id']);
        } catch (\Throwable $e) {
            $this->respond(['error' => 'conflict', 'message' => $e->getMessage()], 409);
        }
        $this->progressReport((string)$r['id']);
    }

    /** Body: {code:"A"|"B"|"C"|"D", note, approved_progress?} */
    public function reviewDocument(string $id): void
    {
        $this->staff();
        $d = DB::one('SELECT * FROM documents WHERE id = ?', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        $rev = DB::one('SELECT * FROM document_revisions WHERE document_id = ? AND status = "submitted" ORDER BY rev_no DESC LIMIT 1', [$d['id']]);
        if ($d['status'] !== 'submitted' || !$rev) $this->respond(['error' => 'not_submitted'], 409);
        $b = $this->body();
        $code = strtoupper((string)($b['code'] ?? ''));
        if (!isset(\App\Services\DocumentService::CODES[$code])) $this->respond(['error' => 'bad_code', 'allowed' => array_keys(\App\Services\DocumentService::CODES)], 422);
        $note = trim((string)($b['note'] ?? ''));
        if (in_array($code, ['C', 'D'], true) && mb_strlen($note) < 5) $this->respond(['error' => 'note_required'], 422);
        $ap = isset($b['approved_progress']) && is_numeric($b['approved_progress']) ? max(0, min(100, (float)$b['approved_progress'])) : null;
        \App\Services\DocumentService::review($d, $rev, $code, $note, ['via' => 'api'], $ap);
        $this->respond(['ok' => true, 'document' => DB::one('SELECT id, status, review_code, approved_progress FROM documents WHERE id = ?', [$d['id']])]);
    }

    /** Body: {decision:"approve"|"reject", note} */
    public function reviewSchedule(string $id): void
    {
        $this->staff();
        $s = DB::one('SELECT s.*, p.code, p.name, p.capacity_mw FROM schedules s JOIN projects p ON p.id = s.project_id WHERE s.id = ?', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        if ($s['status'] !== 'submitted') $this->respond(['error' => 'not_submitted'], 409);
        $b = $this->body();
        $approve = ($b['decision'] ?? '') === 'approve';
        $note = trim((string)($b['note'] ?? ''));
        if (!$approve && mb_strlen($note) < 5) $this->respond(['error' => 'note_required'], 422);
        ScheduleController::applyReview($s, $approve, $note);
        $this->respond(['ok' => true, 'status' => $approve ? 'approved' : 'rejected']);
    }

    /** Body: {decision:"approve"|"reject", note} */
    public function reviewVisit(string $id): void
    {
        $u = $this->staff();
        $v = DB::one('SELECT * FROM visits WHERE id = ?', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        if (!in_array($v['status'], ['submitted', 'quarantined'], true)) $this->respond(['error' => 'not_submitted'], 409);
        $b = $this->body();
        $approve = ($b['decision'] ?? '') === 'approve';
        if ($v['status'] === 'quarantined' && $approve && !Auth::is('admin')) $this->respond(['error' => 'forbidden', 'message' => 'بازدید قرنطینه را فقط مدیر سامانه تأیید می‌کند.'], 403);
        \App\Services\VisitService::review($v, $approve, trim((string)($b['note'] ?? '')), (int)$u['id']);
        $this->respond(['ok' => true, 'status' => $approve ? 'approved' : 'rejected']);
    }

    /** Body: {decision:"approve"|"reject", note} — admin only, like the panel. */
    public function decideMedia(string $id): void
    {
        $u = $this->staff('admin');
        $m = DB::one('SELECT * FROM visit_media WHERE id = ? AND quarantine = "pending"', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        $b = $this->body();
        \App\Services\VisitService::decideMedia((int)$m['id'], ($b['decision'] ?? '') === 'approve', (int)$u['id'], (string)($b['note'] ?? ''));
        $this->respond(['ok' => true]);
    }

    // ---------- visit gallery: photos & videos ----------

    private function visitRow(string $id): array
    {
        $v = DB::one('SELECT v.*, p.code, p.name, u.full_name AS inspector FROM visits v JOIN projects p ON p.id = v.project_id JOIN users u ON u.id = v.inspector_id WHERE v.id = ?', [(int)$id])
            ?? $this->respond(['error' => 'not_found'], 404);
        if (!Auth::canViewProject((int)$v['project_id']) && (int)$v['inspector_id'] !== Auth::id()) $this->respond(['error' => 'forbidden'], 403);
        if (Auth::is('applicant') && $v['status'] !== 'approved') $this->respond(['error' => 'forbidden'], 403);
        return $v;
    }

    private static function mediaOut(array $m): array
    {
        $base = rtrim((string)Config::get('app.url'), '/');
        return ['id' => (int)$m['id'], 'project_id' => (int)$m['project_id'], 'mime' => function_exists('mime_content_type') && $m['stored_path'] && is_file(\App\Services\FileStore::path($m['stored_path'])) ? (mime_content_type(\App\Services\FileStore::path($m['stored_path'])) ?: 'application/octet-stream') : null, 'visit_id' => $m['visit_id'] !== null ? (int)$m['visit_id'] : null, 'type' => $m['type'], 'caption' => $m['body'],
            'has_file' => (bool)$m['stored_path'], 'name' => $m['original_name'], 'size' => $m['size'] !== null ? (int)$m['size'] : null, 'sha256' => $m['sha256'], 'taken_at' => $m['taken_at'],
            'utm' => $m['utm'], 'lat' => $m['lat'], 'lng' => $m['lng'], 'wbs' => $m['wbs_code'], 'source' => $m['source'], 'stamped' => (bool)$m['stamped'],
            'quarantine' => $m['quarantine'], 'quarantine_reason' => $m['quarantine_reason'], 'uploader' => $m['uploader'] ?? null,
            'transcript' => $m['transcript'] ?? null, 'ai_status' => $m['ai_status'] ?? null, 'ai_error' => $m['ai_error'] ?? null,
            'url' => $base . '/media/' . $m['id'], 'api_url' => $base . '/api/v1/media/' . $m['id']];
    }

    /** One visit with its checklist and photos/videos. */
    public function visit(string $id): void
    {
        $this->auth();
        $this->visitResponse($this->visitRow($id));
    }

    private function visitResponse(array $v): never
    {
        $qf = Auth::is('admin', 'controller') || (int)$v['inspector_id'] === Auth::id() ? '' : ' AND (m.quarantine IN ("none","approved") OR m.user_id = ' . (int)Auth::id() . ')';
        $tf = in_array(query('type'), ['photo', 'video', 'audio', 'text', 'file'], true) ? ' AND m.type = ' . DB::pdo()->quote((string)query('type')) : '';
        $limit = max(1,min(100,(int)query('limit',50)));
        $after = max(0,(int)query('after',0));
        $media = DB::all("SELECT m.*, u.full_name AS uploader FROM visit_media m JOIN users u ON u.id = m.user_id WHERE m.visit_id = ? AND m.id > ? $qf $tf ORDER BY m.id LIMIT " . ($limit+1), [$v['id'],$after]);
        $more = count($media)>$limit;
        $media = array_slice($media,0,$limit);
        $this->respond(['visit' => array_intersect_key($v, array_flip(['id', 'project_id', 'code', 'name', 'inspector', 'source', 'checkin_at', 'checkout_at', 'inside', 'distance_m', 'status', 'summary', 'review_note'])),
            'media' => array_map([self::class, 'mediaOut'], $media), 'next_after' => $more ? (int)end($media)['id'] : null,
            'checks' => $this->visitChecks($v),
            'url' => rtrim((string)Config::get('app.url'), '/') . '/visits/' . $v['id']]);
    }

    private function visitChecks(array $v): array
    {
        $checks=DB::all('SELECT id,wbs_code AS wbs,text,result,observed_progress AS progress,note FROM visit_checks WHERE visit_id=? ORDER BY wbs_code,id',[$v['id']]);
        $filter=Auth::is('admin','controller') || (int)$v['inspector_id']===Auth::id() ? '' : ' AND (m.quarantine IN ("none","approved") OR m.user_id='.(int)Auth::id().')';
        $links=DB::all('SELECT e.check_id,m.id AS media_id,m.quarantine FROM visit_check_media e JOIN visit_checks c ON c.id=e.check_id JOIN visit_media m ON m.id=e.media_id WHERE c.visit_id=? AND m.visit_id=? AND m.project_id=?'.$filter.' ORDER BY e.check_id,m.id',[$v['id'],$v['id'],$v['project_id']]);
        $by=[]; foreach ($links as $link) $by[(int)$link['check_id']][]=['id'=>(int)$link['media_id'],'quarantine'=>$link['quarantine']];
        foreach ($checks as &$c) { $c['progress']=$c['progress']===null?null:(float)$c['progress']; $c['evidence']=$by[(int)$c['id']]??[]; }
        unset($c);
        return $checks;
    }

    /** Read previously stored minutes without manufacturing a new inspection record. */
    public function visitMinutes(string $id): void
    {
        $this->auth();
        $v = $this->visitRow($id);
        $m = DB::one('SELECT * FROM visit_minutes WHERE visit_id=?', [$v['id']]);
        if (!$m) $this->respond(['error'=>'minutes_not_recorded'],404);
        $m['def'] = json_decode((string)$m['definition_json'],true) ?: [];
        $m['values'] = json_decode((string)$m['values_json'],true) ?: [];
        $doc = \App\Services\MinutesService::resolve($v,$m);
        $checks = $this->visitChecks($v);
        $this->respond(['visit_id'=>(int)$v['id'],'project_id'=>(int)$v['project_id'],'minutes_no'=>$m['minutes_no'],
            'inspector'=>$v['inspector'],'checkin_at'=>$v['checkin_at'],'status'=>$v['status'],'summary'=>$v['summary'],
            'document'=>$doc,'checks'=>$checks,'pdf_available'=>\App\Services\MinutesPdfService::available(),'pdf_api_url'=>rtrim((string)Config::get('app.url'),'/').'/api/v1/visits/'.$v['id'].'/minutes.pdf','print_url'=>rtrim((string)Config::get('app.url'),'/').'/visits/'.$v['id'].'/minutes']);
    }

    public function visitMinutesDocx(string $id): void
    {
        $this->auth();
        $v = $this->visitRow($id);
        $m = DB::one('SELECT * FROM visit_minutes WHERE visit_id=?',[$v['id']]);
        if (!$m) $this->respond(['error'=>'minutes_not_recorded'],404);
        $m['def'] = json_decode((string)$m['definition_json'],true) ?: [];
        $m['values'] = json_decode((string)$m['values_json'],true) ?: [];
        $bytes = \App\Services\MinutesService::docx(\App\Services\MinutesService::resolve($v,$m));
        if ($this->mcpBody !== null) throw new \App\Mcp\ApiResponse($bytes, 200, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="minutes.docx"');
        header('Cache-Control: private, no-store');
        header('Content-Length: '.strlen($bytes));
        echo $bytes;
    }

    /** Actual PDF, generated from the same immutable template and values as the print view. */
    public function visitMinutesPdf(string $id): void
    {
        $this->auth();
        $v = $this->visitRow($id);
        $m = DB::one('SELECT * FROM visit_minutes WHERE visit_id=?',[$v['id']]);
        if (!$m) $this->respond(['error'=>'minutes_not_recorded'],404);
        if (!\App\Services\MinutesPdfService::available()) $this->respond(['error'=>'minutes_pdf_renderer_unavailable','message'=>'PDF requires PHP 8.3+ and a package with prebuilt renderer/fonts; use private print or DOCX meanwhile.'],503);
        $m['def'] = json_decode((string)$m['definition_json'],true) ?: [];
        $m['values'] = json_decode((string)$m['values_json'],true) ?: [];
        try {
            $bytes = \App\Services\MinutesPdfService::render(\App\Services\MinutesService::resolve($v,$m),(string)$m['minutes_no']);
        } catch (\LengthException) { $this->respond(['error'=>'minutes_pdf_input_too_large'],413); }
          catch (\Throwable $e) { error_log('minutes PDF rendering failed'); $this->respond(['error'=>'minutes_pdf_render_error'],503); }
        if ($this->mcpBody !== null) throw new \App\Mcp\ApiResponse($bytes, 200, 'application/pdf');
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="minutes.pdf"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: '.strlen($bytes));
        echo $bytes;
    }

    /** Photo/video gallery of a plant, grouped by visit. Query: type=photo|video */
    public function gallery(string $id): void
    {
        $this->auth();
        $p = $this->project($id);
        $limit = max(1,min(100,(int)query('limit',50)));
        $after = max(0,(int)query('after',0));
        $type = query('type');
        $params = [(int)$p['id'],$after];
        $where = 'm.project_id=? AND m.id>?';
        if (in_array($type,['photo','video','audio','text','file'],true)) { $where .= ' AND m.type=?'; $params[]=$type; }
        if (!Auth::is('admin','controller')) { $where .= ' AND (m.quarantine IN ("none","approved") OR m.user_id=?)'; $params[]=Auth::id(); }
        if (Auth::is('applicant')) { $where .= ' AND (v.status="approved" OR (m.visit_id IS NULL AND m.user_id=?))'; $params[]=Auth::id(); }
        $rows = DB::all("SELECT m.*,v.checkin_at,v.status AS visit_status,u.full_name AS uploader,iu.full_name AS inspector
            FROM visit_media m LEFT JOIN visits v ON v.id=m.visit_id JOIN users u ON u.id=m.user_id LEFT JOIN users iu ON iu.id=v.inspector_id
            WHERE $where ORDER BY m.id LIMIT " . ($limit+1),$params);
        $more = count($rows)>$limit;
        $rows = array_slice($rows,0,$limit);
        $groups = [];
        foreach ($rows as $m) {
            $k = (int)$m['visit_id'];
            $groups[$k] ??= ['visit_id' => $k ?: null, 'date' => $m['checkin_at'], 'inspector' => $m['inspector'], 'status' => $m['visit_status'], 'media' => []];
            $groups[$k]['media'][] = self::mediaOut($m);
        }
        $this->respond(['project_id'=>(int)$p['id'],'code'=>$p['code'],'visits'=>array_values($groups),'next_after'=>$more ? (int)end($rows)['id'] : null,
            'url'=>rtrim((string)Config::get('app.url'),'/').'/projects/'.$p['id'].'/gallery']);
    }

    /** Raw file of a photo/video (same visibility rules as the panel). */
    public function mediaFile(string $id): void
    {
        $this->auth();
        $m = DB::one('SELECT m.*, v.status AS visit_status, v.inspector_id AS visit_inspector_id FROM visit_media m LEFT JOIN visits v ON v.id = m.visit_id WHERE m.id = ?', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        $own = (int)$m['user_id'] === Auth::id();
        if (!Auth::canViewProject((int)$m['project_id']) && (int)$m['visit_inspector_id'] !== Auth::id()) $this->respond(['error' => 'forbidden'], 403);
        if (!$own && (int)$m['visit_inspector_id'] !== Auth::id() && !Auth::is('admin', 'controller') && !in_array($m['quarantine'], ['none', 'approved'], true)) $this->respond(['error' => 'forbidden'], 403);
        if (Auth::is('applicant') && $m['visit_status'] !== 'approved' && !($own && $m['visit_id'] === null)) $this->respond(['error' => 'forbidden'], 403);
        if (!$m['stored_path']) $this->respond(['error' => 'no_file'], 404);
        if ($this->mcpBody !== null) {
            // Same verified file, same role/ownership/quarantine gates above; bounded read only.
            try {
                [$path, $mime] = \App\Services\FileStore::verifiedFile($m['stored_path'], $m['sha256']);
            } catch (\OutOfBoundsException) { $this->respond(['error'=>'not_found'],404); }
              catch (\DomainException) { $this->respond(['error'=>'file_tamper'],409); }
            if (filesize($path) > \App\Mcp\DirectServer::MAX_BINARY) $this->respond(['error'=>'media_too_large'],413);
            $bytes = file_get_contents($path, false, null, 0, \App\Mcp\DirectServer::MAX_BINARY + 1);
            if ($bytes === false) $this->respond(['error'=>'file_read_failed'],500);
            throw new \App\Mcp\ApiResponse($bytes, 200, $mime);
        }
        \App\Services\FileStore::send($m['stored_path'], $m['original_name'] ?: 'media', $m['sha256'], true);
    }

    /**
     * Add a photo or video to a visit (write). Body JSON: {filename, data_base64, type?:photo|video, caption?, wbs?, lat?, lng?}
     * or multipart with "file". Admin, controller, or the visit's inspector.
     */
    public function addVisitMedia(string $id): void
    {
        $u = $this->auth('write');
        $v = $this->visitRow($id);
        if (!\App\Services\VisitService::canAddMedia($v)) $this->respond(['error' => 'forbidden', 'message' => 'فقط مدیر، کنترل پروژه یا بازرس همین بازدید می‌تواند فایل اضافه کند.'], 403);
        $b = $this->body();
        $tmp = tempnam(APP_ROOT . '/storage/tmp', 'api');
        $name = '';
        if (!empty($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
            move_uploaded_file($_FILES['file']['tmp_name'], $tmp);
            $name = (string)$_FILES['file']['name'];
        } else {
            $data = (string)($b['data_base64'] ?? '');
            if (str_starts_with($data, 'data:')) $data = substr($data, (int)strpos($data, ',') + 1);
            $bytes = base64_decode(preg_replace('/\s+/', '', $data), true);
            if ($bytes === false || $bytes === '') { @unlink($tmp); $this->respond(['error' => 'bad_request', 'message' => 'data_base64 خالی یا نامعتبر است.'], 400); }
            file_put_contents($tmp, $bytes);
            $name = (string)($b['filename'] ?? '');
        }
        if ($name === '') $name = 'ai-' . gmdate('Ymd-His') . (($b['type'] ?? '') === 'video' ? '.mp4' : '.jpg');
        $num = fn($k) => isset($b[$k]) && is_numeric($b[$k]) ? (float)$b[$k] : null;
        try {
            $r = \App\Services\VisitService::attach($v, (int)$u['id'], $tmp, $name, isset($b['caption']) ? (string)$b['caption'] : null,
                $num('lat'), $num('lng'), isset($b['wbs']) ? (string)$b['wbs'] : null, 'api', isset($b['type']) ? (string)$b['type'] : null,
                array_key_exists('already_stamped', $b) ? filter_var($b['already_stamped'], FILTER_VALIDATE_BOOLEAN) : (bool)$u['photos_prestamped']);
            if ($r['type'] === 'audio' && !empty($b['audio_report']) && \App\Services\AudioReport::configured()) {
                @set_time_limit(300);
                $r['audio_report'] = \App\Services\AudioReport::process((int)$r['id'], (int)$u['id']);
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            $this->respond(['error' => 'upload_failed', 'message' => $e->getMessage()], 422);
        }
        @unlink($tmp);
        $m = DB::one('SELECT m.*, u.full_name AS uploader FROM visit_media m JOIN users u ON u.id = m.user_id WHERE m.id = ?', [$r['id']]);
        $this->respond(['ok' => true, 'media' => self::mediaOut($m), 'reasons' => $r['reasons'], 'audio_report' => $r['audio_report'] ?? null,
            'message' => $r['quarantine'] === 'pending' ? 'ثبت شد؛ در قرنطینه تا تأیید مدیر (' . implode('، ', $r['reasons']) . ')' : 'ثبت شد.']);
    }

    /** Voice report → transcript + draft visit report (Gemini). Body: {apply?: bool (default true)} */
    public function transcribe(string $id): void
    {
        $u = $this->auth('write');
        $m = DB::one('SELECT * FROM visit_media WHERE id = ? AND type = "audio"', [(int)$id]) ?? $this->respond(['error' => 'not_found'], 404);
        $v = $m['visit_id'] ? $this->visitRow((string)$m['visit_id']) : $this->respond(['error' => 'not_found'], 404);
        if (!\App\Services\VisitService::canAddMedia($v)) $this->respond(['error' => 'forbidden'], 403);
        $b = $this->body();
        try {
            @set_time_limit(300);
            $r = \App\Services\AudioReport::process((int)$m['id'], (int)$u['id'], !array_key_exists('apply', $b) || filter_var($b['apply'], FILTER_VALIDATE_BOOLEAN));
        } catch (\Throwable $e) {
            $this->respond(['error' => 'transcribe_failed', 'message' => $e->getMessage()], 422);
        }
        $this->respond(['ok' => true] + $r);
    }

    /** Atomic checklist/summary amendment; it never approves progress. */
    public function visitReport(string $id): void
    {
        $this->updateVisitReport($id,$this->body());
    }

    /** Dedicated single/batch checklist entry point, sharing all report validation. */
    public function setVisitChecks(string $id): void
    {
        $b=$this->body();
        if (array_keys($b)!==['checks']) $this->respond(['error'=>'bad_checks'],422);
        $this->updateVisitReport($id,$b);
    }

    private function updateVisitReport(string $id, array $b): never
    {
        $u=$this->auth('write');
        if (!ctype_digit($id) || (int)$id<1) $this->respond(['error'=>'bad_id'],422);
        try { VMS::updateReport((int)$id,$b,(int)$u['id'],(int)$this->token['id']); }
        catch (\DomainException $e) { $this->respond(['error'=>$e->getMessage()],422); }
        catch (\OutOfBoundsException $e) { $this->respond(['error'=>'not_found'],404); }
        catch (\UnexpectedValueException $e) { $this->respond(['error'=>$e->getMessage()],$e->getMessage()==='forbidden'?403:409); }
        $this->visitResponse($this->visitRow($id));
    }

    public function rescheduleVisit(string $id): void
    {
        $u=$this->auth('write');
        if (!ctype_digit($id) || (int)$id<1) $this->respond(['error'=>'bad_id'],422);
        $b=$this->body();
        if (array_diff(array_keys($b),['date','reason']) || !is_string($b['reason']??null) || trim($b['reason'])==='' || mb_strlen($b['reason'])>500) $this->respond(['error'=>'reason_required'],422);
        try { VMS::reschedule((int)$id,VMS::date($b['date']??null),trim($b['reason']),(int)$u['id'],(int)$this->token['id']); }
        catch (\DomainException $e) { $this->respond(['error'=>$e->getMessage()],422); }
        catch (\OutOfBoundsException $e) { $this->respond(['error'=>'not_found'],404); }
        catch (\UnexpectedValueException $e) { $this->respond(['error'=>$e->getMessage()],$e->getMessage()==='forbidden'?403:409); }
        $this->visitResponse($this->visitRow($id));
    }

    /** Set up the Bale/Telegram bot (admin): {platform: bale|telegram, token?, username?} → saves and registers the webhook. */
    public function botSetup(): void
    {
        $this->staff('admin');
        $b = $this->body();
        $pf = ($b['platform'] ?? 'bale') === 'telegram' ? 'telegram' : 'bale';
        if (!empty($b['token'])) Settings::set($pf . '_token', trim((string)$b['token']));
        if (!empty($b['username'])) Settings::set($pf . '_bot_username', ltrim(trim((string)$b['username']), '@'));
        $bot = \App\Services\Bot\BotClient::for($pf);
        if (!$bot) $this->respond(['error' => 'no_token', 'message' => 'توکن ربات ثبت نشده است.'], 400);
        $me = $bot->call('getMe');
        $wh = \App\Controllers\BotController::registerWebhook($bot);
        AuditLog::write('bot.setup', 'settings', null, ['platform' => $pf, 'ok' => $wh['ok'] ?? false, 'via' => 'api']);
        $this->respond(['ok' => (bool)($wh['ok'] ?? false), 'platform' => $pf, 'bot' => $me['result'] ?? null, 'webhook' => $wh,
            'info' => $bot->call('getWebhookInfo')['result'] ?? null]);
    }

    /** Record a claimed past visit, never live GPS or WBS approval. */
    public function createVisit(string $id, bool $preview=false, bool $guarded=false): void
    {
        $u=$this->auth('write');
        if (!Auth::is('admin','controller','inspector')) $this->respond(['error'=>'forbidden'],403);
        // Resolve exact code or canonical numeric ID, never PHP's partial integer cast.
        $byCode=DB::one('SELECT * FROM projects WHERE code=?',[$id]);
        $byId=ctype_digit($id) && (int)$id>0 ? DB::one('SELECT * FROM projects WHERE id=?',[(int)$id]) : null;
        if ($byCode && $byId && (int)$byCode['id']!==(int)$byId['id']) $this->respond(['error'=>'ambiguous_project'],422);
        $p=$byCode??$byId??$this->respond(['error'=>'not_found'],404);
        if (!Auth::canViewProject((int)$p['id'])) $this->respond(['error'=>'forbidden'],403);
        if (!empty($p['monitoring_paused'])) $this->respond(['error'=>'monitoring_paused'],422);
        $b=$this->body();
        if (array_diff(array_keys($b),array_merge(['date','summary','lat','lng','inspector_id'],$guarded?['confirm','preview_hash']:[]))) $this->respond(['error'=>'bad_visit'],422);
        try { $date=VMS::date($b['date']??null); [$lat,$lng]=VMS::coordinates($b); }
        catch (\DomainException $e) { $this->respond(['error'=>$e->getMessage()],422); }
        if (array_key_exists('summary',$b) && (!is_string($b['summary']) || mb_strlen($b['summary'])>20000)) $this->respond(['error'=>'bad_summary'],422);
        $insp=(int)$u['id'];
        if (array_key_exists('inspector_id',$b)) {
            if (!is_int($b['inspector_id']) || $b['inspector_id']<1) $this->respond(['error'=>'bad_inspector'],422);
            $insp=$b['inspector_id'];
            if (Auth::is('inspector') && $insp!==(int)$u['id']) $this->respond(['error'=>'forbidden'],403);
            $i=DB::one('SELECT id,role,full_name FROM users WHERE id=? AND is_active=1',[$insp]);
            if (!$i || (!in_array($i['role'],['admin','controller','inspector'],true))) $this->respond(['error'=>'bad_inspector'],422);
            if ($i['role']==='inspector' && !DB::value('SELECT COUNT(*) FROM project_members WHERE project_id=? AND user_id=?',[$p['id'],$insp]) && !DB::value('SELECT COUNT(*) FROM visit_plans WHERE project_id=? AND inspector_id=? AND planned_date=? AND status="approved"',[$p['id'],$insp,$date])) $this->respond(['error'=>'inspector_outside_project'],422);
        }
        if($preview||$guarded){
            // A preview is an input-binding checksum, not a permission or proof of attendance.
            if(!isset($b['inspector_id']))$this->respond(['error'=>'inspector_required'],422);
            $candidate=['project_id'=>(int)$p['id'],'project_code'=>$p['code'],'project_name'=>$p['name']??'', 'capacity_mw'=>$p['capacity_mw']??null,'inspector_id'=>$insp,'inspector_name'=>$i['full_name']??$u['full_name']??null,'date'=>$date,'lat'=>$lat,'lng'=>$lng,'summary'=>trim($b['summary']??'')];
            $hash=hash('sha256',json_encode([$candidate,(int)$u['id'],(int)$this->token['id']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $existing=DB::all('SELECT id,status FROM visits WHERE project_id=? AND inspector_id=? AND DATE(checkin_at)=? AND status<>"rejected" ORDER BY id DESC LIMIT 20',[(int)$p['id'],$insp,$date]);
            if($preview)$this->respond(['ok'=>true,'preview_only'=>true,'candidate'=>$candidate,'preview_hash'=>$hash,'existing'=>$existing,'can_create'=>!$existing,'status_after_create'=>'quarantined']);
            if(($b['confirm']??false)!==true||!is_string($b['preview_hash']??null)||!hash_equals($hash,$b['preview_hash']))$this->respond(['error'=>'preview_confirmation_required'],422);
            if($existing)$this->respond(['error'=>'possible_duplicate_visit'],409);
        }
        $vid=\App\Services\VisitService::createRecorded($p,$insp,$date,$lat,$lng,trim($b['summary']??''),'api',(int)$u['id'],(int)$this->token['id']);
        $this->visitResponse($this->visitRow((string)$vid));
    }

    public function mcpPreviewVisit(string $id): void { $this->createVisit($id,true,false); }
    public function mcpGuardedVisit(string $id): void { $this->createVisit($id,false,true); }

    /** Create or update a user. Body: {username, full_name, role, mobile?, organization?, password?, is_active?, project_ids?:[...]} — admin only. */
    public function upsertUser(): void
    {
        $this->staff('admin');
        $b = $this->body();
        $username = strtolower(trim((string)($b['username'] ?? '')));
        if (!preg_match('/^[a-z0-9._\-]{3,60}$/', $username)) $this->respond(['error' => 'bad_username'], 422);
        $ex = DB::one('SELECT * FROM users WHERE username = ?', [$username]);
        $d = [];
        foreach (['full_name', 'organization', 'email'] as $k) if (isset($b[$k])) $d[$k] = mb_substr(trim((string)$b[$k]), 0, 150);
        if (isset($b['mobile'])) $d['mobile'] = normalize_mobile((string)$b['mobile']) ?: null;
        if (isset($b['role'])) {
            if (!isset(Auth::ROLES[$b['role']])) $this->respond(['error' => 'bad_role', 'allowed' => array_keys(Auth::ROLES)], 422);
            $d['role'] = $b['role'];
        }
        if (isset($b['is_active'])) $d['is_active'] = $b['is_active'] ? 1 : 0;
        $pw = (string)($b['password'] ?? '');
        if ($pw !== '' && strlen($pw) < 4) $this->respond(['error' => 'weak_password', 'message' => 'رمز حداقل ۴ کاراکتر.'], 422);
        if (!$ex) {
            if (empty($d['full_name'])) $this->respond(['error' => 'full_name_required'], 422);
            $generated = $pw === '' ? substr(bin2hex(random_bytes(8)), 0, 12) : null;
            $id = DB::insert('users', $d + ['username' => $username, 'role' => $d['role'] ?? 'applicant', 'password_hash' => password_hash($generated ?? $pw, PASSWORD_DEFAULT), 'created_at' => now_utc()]);
            AuditLog::write('user.create', 'user', $id, ['username' => $username, 'via' => 'api']);
        } else {
            $id = (int)$ex['id'];
            $generated = null;
            if ($pw !== '') $d['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
            if ($d) DB::update('users', $d + ['updated_at' => now_utc(), 'session_version' => (int)$ex['session_version'] + ($pw !== '' || isset($d['role']) || isset($d['is_active']) ? 1 : 0)], 'id = ?', [$id]);
            AuditLog::write('user.update', 'user', $id, ['fields' => array_keys(array_diff_key($d, ['password_hash' => 1])), 'via' => 'api']);
        }
        if (isset($b['project_ids']) && is_array($b['project_ids'])) {
            DB::run('DELETE FROM project_members WHERE user_id = ?', [$id]);
            foreach (array_unique(array_map('intval', $b['project_ids'])) as $pid) {
                if (DB::value('SELECT id FROM projects WHERE id = ?', [$pid])) DB::insert('project_members', ['project_id' => $pid, 'user_id' => $id, 'created_at' => now_utc()]);
            }
        }
        $this->respond(['ok' => true, 'id' => $id, 'action' => $ex ? 'updated' : 'created'] + ($generated ? ['temporary_password' => $generated] : []));
    }

    /** Set planned dates / weights of a project's WBS items. Body: {items:[{wbs, planned_start?, planned_finish?, actual_start?, actual_finish?}]} */
    public function projectWbs(string $id): void
    {
        $this->staff();
        $p = $this->project($id);
        $n = 0;
        foreach ((array)($this->body()['items'] ?? []) as $it) {
            $set = [];
            foreach (['planned_start', 'planned_finish', 'actual_start', 'actual_finish'] as $k) {
                if (!empty($it[$k])) $set[$k] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$it[$k]) ? $it[$k] : Jalali::parse((string)$it[$k]);
            }
            if ($set && !in_array(null, $set, true)) $n += DB::update('project_wbs', $set + ['updated_at' => now_utc()], 'project_id = ? AND wbs_code = ?', [$p['id'], (string)($it['wbs'] ?? '')]);
        }
        AuditLog::write('project.wbs_api', 'project', (int)$p['id'], ['items' => $n]);
        $this->respond(['ok' => true, 'updated' => $n]);
    }

    /**
     * Empty the site of operational data (admin, write). Body: {confirm:"DELETE-ALL"}.
     * Takes a full backup first. Keeps settings, WBS, templates, the activity log and the token owner's account.
     */
    public function resetData(): void
    {
        $u = $this->staff('admin');
        if (($this->body()['confirm'] ?? '') !== 'DELETE-ALL') $this->respond(['error' => 'confirm_required', 'message' => 'برای حذف همه داده‌ها confirm را برابر DELETE-ALL بفرستید.'], 422);
        $backup = \App\Services\BackupService::run('manual');
        if (empty($backup['ok'])) $this->respond(['error' => 'backup_failed', 'message' => 'پشتیبان‌گیری پیش از حذف ناموفق بود؛ چیزی حذف نشد: ' . ($backup['error'] ?? '')], 500);
        $tables = ['field_progress_approvals', 'visit_reminders', 'project_liaisons', 'progress_report_files', 'progress_report_items', 'progress_reports', 'visit_minutes', 'visit_check_media', 'visit_checks', 'visit_media', 'visits', 'visit_plans',
            'document_comments', 'document_files', 'document_revisions', 'documents', 'schedule_items', 'schedules', 'progress_snapshots', 'warnings', 'forecasts',
            'satellite_images', 'reports', 'project_wbs', 'project_members', 'projects', 'bot_state', 'otp_codes', 'login_attempts'];
        $counts = [];
        $pdo = DB::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($tables as $t) {
                $has = (int)DB::value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t]);
                if ($has) $counts[$t] = DB::run("DELETE FROM `$t`")->rowCount();
            }
            $counts['api_tokens'] = DB::run('DELETE FROM api_tokens WHERE user_id <> ?', [$u['id']])->rowCount();
            $counts['bot_links'] = DB::run('DELETE FROM bot_links WHERE user_id <> ?', [$u['id']])->rowCount();
            $counts['users'] = DB::run('DELETE FROM users WHERE id <> ?', [$u['id']])->rowCount();
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        }
        AuditLog::write('system.reset_data', 'system', null, ['deleted' => $counts, 'backup' => $backup['name'] ?? null, 'via' => 'api'], (int)$u['id']);
        $this->respond(['ok' => true, 'deleted' => $counts, 'backup' => $backup['name'] ?? null, 'kept' => 'تنظیمات، WBS، قالب‌ها، گزارش فعالیت‌ها و حساب صاحب توکن']);
    }

    private const SECRET_HINT = '/(token|secret|pass|_key$|^ai_key$|sms_cfg_|refresh)/';
    private const READONLY_SETTINGS = ['schema_version', 'chain_anchor_date', 'nightly_date', 'cron_last_run', 'update_checked_at', 'update_latest', 'update_last'];

    /** All settings; secret values are masked. */
    public function settings(): void
    {
        $this->staff('admin');
        $out = [];
        foreach (DB::all('SELECT `key`, `value`, updated_at FROM settings ORDER BY `key`') as $r) {
            $secret = (bool)preg_match(self::SECRET_HINT, $r['key']);
            if (str_starts_with($r['key'], 'sms_cfg_')) {
                $cfg = (array)json_decode((string)$r['value'], true);
                $out[$r['key']] = !empty($cfg['api_key']) || !empty($cfg['password']) ? '•••• (set)' : '';
                continue;
            }
            $out[$r['key']] = $secret ? ($r['value'] !== null && $r['value'] !== '' ? '•••• (set)' : '') : $r['value'];
        }
        $this->respond(['settings' => $out]);
    }

    /** Body: {settings:{key:value}} — null deletes the value. */
    public function updateSettings(): void
    {
        $admin = $this->staff('admin');
        $in = (array)($this->body()['settings'] ?? []);
        // Compatibility with already deployed Workers. Commands never become settings.
        if (array_key_exists('sms_test_otp_self', $in) || array_key_exists('sms_action', $in)) {
            $args = $in === ['sms_test_otp_self'=>true] ? ['action'=>'sms_test_otp','confirm'=>true] : ($in['sms_action'] ?? null);
            if (count($in) !== 1 || !is_array($args) || !is_string($args['action'] ?? null) || !str_starts_with($args['action'], 'sms_')) {
                $this->respond(['ok'=>false,'error'=>'invalid_sms_action'], 400);
            }
            $this->runConnectorAction($admin, $args);
        }
        $done = [];
        $bad = [];
        foreach ($in as $k => $v) {
            if (!preg_match('/^[a-z0-9_]{2,60}$/', (string)$k) || in_array($k, self::READONLY_SETTINGS, true)) { $bad[] = $k; continue; }
            if ($k==='report_approver_user_id' && $v!==null && $v!=='') {
                if ((!is_string($v) && !is_int($v)) || !ctype_digit((string)$v) || !DB::value('SELECT COUNT(*) FROM users WHERE id=? AND is_active=1 AND role IN ("admin","controller")',[(int)$v])) { $bad[]=$k; continue; }
            }
            if ($k==='report_media_templates_236') { $bad[]=$k; continue; }
            Settings::set((string)$k, $v === null ? null : (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v));
            $done[] = $k;
        }
        AuditLog::write('settings.update', 'settings', null, ['keys' => $done, 'via' => 'api']);
        $this->respond(['ok' => true, 'updated' => $done, 'rejected' => $bad]);
    }

    public function connectorAdmin(): void
    {
        $this->runConnectorAction($this->staff('admin'), $this->body());
    }

    private function runConnectorAction(array $admin, array $args): never
    {
        try {
            $result = \App\Services\ConnectorAdmin::run($admin, $args);
        } catch (\Throwable $e) {
            $this->respond(['ok'=>false, 'error'=>'connector_action_failed'], 502);
        }
        $this->respond($result);
    }

    public function users(): void
    {
        $this->staff('admin', 'controller');
        $rows = DB::all('SELECT id, username, full_name, mobile, email, organization, role, is_active, last_login_at, created_at FROM users ORDER BY id');
        $mem = [];
        foreach (DB::all('SELECT user_id, project_id FROM project_members') as $m) $mem[$m['user_id']][] = (int)$m['project_id'];
        foreach ($rows as &$r) $r['project_ids'] = $mem[$r['id']] ?? [];
        $this->respond(['users' => $rows]);
    }

    public function deleteUser(string $id): void
    {
        $u = $this->staff('admin');
        $t = DB::one('SELECT * FROM users WHERE id = ? OR username = ?', [(int)$id, $id]) ?? $this->respond(['error' => 'not_found'], 404);
        if ((int)$t['id'] === (int)$u['id']) $this->respond(['error' => 'self', 'message' => 'حساب صاحب توکن حذف نمی‌شود.'], 422);
        DB::run('DELETE FROM api_tokens WHERE user_id = ?', [$t['id']]);
        DB::run('DELETE FROM bot_links WHERE user_id = ?', [$t['id']]);
        DB::run('DELETE FROM users WHERE id = ?', [$t['id']]);
        AuditLog::write('user.delete', 'user', (int)$t['id'], ['username' => $t['username'], 'via' => 'api'], (int)$u['id']);
        $this->respond(['ok' => true]);
    }

    public function deleteProject(string $id): void
    {
        $u = $this->staff('admin');
        $p = $this->project($id);
        DB::run('DELETE FROM projects WHERE id = ?', [$p['id']]);
        AuditLog::write('project.delete', 'project', (int)$p['id'], ['code' => $p['code'], 'name' => $p['name'], 'via' => 'api'], (int)$u['id']);
        $this->respond(['ok' => true]);
    }

    /** Check GitHub for a newer release (admin). */
    public function checkUpdate(): void
    {
        $this->staff('admin');
        try {
            $n = \App\Services\Updater::check();
        } catch (\Throwable $e) {
            $this->respond(['error' => 'check_failed', 'message' => $e->getMessage()], 502);
        }
        $this->respond(['current' => APP_VERSION, 'available' => $n ? ['version' => $n['version'], 'name' => $n['name'], 'notes' => $n['notes'], 'url' => $n['html_url']] : null]);
    }

    /** Install an available release (admin). Body: {version:"X.Y.Z"} — only when the user asked for it. */
    public function applyUpdate(): void
    {
        $u = $this->staff('admin');
        $ver = (string)($this->body()['version'] ?? '');
        try {
            $r = \App\Services\Updater::apply($ver, (int)$u['id']);
        } catch (\Throwable $e) {
            AuditLog::write('system.update_failed', 'system', null, ['version' => $ver, 'error' => $e->getMessage(), 'via' => 'api']);
            $this->respond(['error' => 'update_failed', 'message' => $e->getMessage()], 500);
        }
        $this->respond(['ok' => true] + $r);
    }

    public function openapi(): void
    {
        header('Access-Control-Allow-Origin: *');
        $base = rtrim((string)Config::get('app.url'), '/') . '/api/v1';
        $get = fn(string $sum, array $params = []) => ['get' => ['summary' => $sum, 'parameters' => $params, 'responses' => ['200' => ['description' => 'OK']]]];
        $post = fn(string $sum) => ['summary' => $sum, 'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]], 'responses' => ['200' => ['description' => 'OK']]];
        $idp = [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'شناسه یا کد نیروگاه']];
        $this->respond(['openapi' => '3.0.3', 'info' => ['title' => Settings::siteName() . ' API', 'version' => APP_VERSION, 'description' => 'طراحی و توسعه: یعقوب طیبی'],
            'servers' => [['url' => $base]],
            'components' => ['securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']]], 'security' => [['bearer' => []]],
            'paths' => [
                '/admin/actions' => ['post' => $post('ابزار مدیریت پیامک، پشتیبان و فعالیت‌ها {action,...} (admin/write)')],
                '/settings' => $get('تنظیمات پوشیده') + ['post'=>$post('ذخیره تنظیمات مدیر')],
                '/updates' => $get('نسخه جدید'),
                '/updates/apply' => ['post'=>$post('نصب نسخه با تأیید مدیر')],
                '/bot/setup' => ['post'=>$post('تنظیم ربات')],
                '/me' => $get('کاربر توکن'),
                '/projects/{id}' => $get('خلاصه نیروگاه', $idp),
                '/projects/{id}/progress' => $get('پیشرفت بندهای WBS', $idp),
                '/projects/{id}/admin-progress' => $post('ثبت مستقیم مدیر (admin/write): date, request_id, confirm, items[{wbs,progress,reason}], visit_id اختیاری'),
                '/projects/{id}/field-progress' => $get('تاریخچه تصمیمات مستقیم و منبع ثبت', $idp) + $post('تأیید بر مبنای بازدید (write)'),
                '/projects/{id}/documents' => $get('مدارک نیروگاه', $idp),
                '/warnings' => $get('هشدارهای باز'),
                '/forecast' => $get('پیش‌بینی مگاوات بهره‌برداری', [['name' => 'months', 'in' => 'query', 'schema' => ['type' => 'integer']]]),
                '/queue' => $get('کارهای در انتظار بررسی'),
                '/reports' => ['get' => ['summary' => 'فهرست گزارش‌ها', 'responses' => ['200' => ['description' => 'OK']]],
                    'post' => ['summary' => 'ساخت گزارش ماهانه (write)', 'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['project_id' => ['type' => 'string'], 'period' => ['type' => 'string', 'example' => '1405-08'], 'template_id' => ['type' => 'integer']]]]]], 'responses' => ['200' => ['description' => 'OK']]]],
                '/reports/{id}' => $get('گزارش با داده‌ها', [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]]),
                '/pending' => $get('همه موارد منتظر تصمیم با شناسه'),
                '/progress-reports/{id}' => $get('گزارش پیشرفت متقاضی با اسناد', [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]]),
                '/projects' => $get('فهرست نیروگاه‌ها با پیشرفت') + ['post' => $post('ورود/ویرایش گروهی نیروگاه‌ها {projects:[...]} (write)')],
                '/projects/{id}/wbs' => ['post' => $post('تاریخ‌های برنامه/واقعی بندهای WBS {items:[{wbs,planned_start,planned_finish}]} (write)')],
                '/progress-reports/{id}/review' => ['post' => $post('بررسی گزارش پیشرفت {decision:accept|return, approved:{wbs:%}, note} (write)')],
                '/documents/{id}/review' => ['post' => $post('بررسی مدرک {code:A|B|C|D, note, approved_progress} (write)')],
                '/schedules/{id}/review' => ['post' => $post('تأیید/رد برنامه {decision:approve|reject, note} (write)')],
                '/visits/{id}/review' => ['post' => $post('تأیید/رد بازدید {decision, note} (write)')],
                '/visits/{id}' => $get('بازدید با عکس‌ها و فیلم‌ها', [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]]),
                '/visits/{id}/media' => ['post' => $post('افزودن عکس/فیلم به بازدید {filename, data_base64, type, caption, wbs, lat, lng} یا multipart file (write)')],
                '/projects/{id}/visits' => $get('بازدیدها و برنامه بازدید', $idp) + ['post' => $post('ثبت بازدید {date, summary, lat, lng, inspector_id} (write)')],
                '/projects/{id}/gallery' => $get('گالری عکس و فیلم بازدیدهای نیروگاه', $idp),
                '/media/{id}/transcribe' => ['post' => $post('تبدیل گزارش صوتی به متن و پیش‌نویس گزارش بازدید {apply} (write)')],
                '/visits/{id}/report' => ['post' => $post('ویرایش اتمیک گزارش {summary, mode, checks:[{check_id,wbs,result,progress,note,evidence_ids}]} (write)')],
                '/visits/{id}/checks' => ['post' => $post('ویرایش اتمیک چک‌لیست {checks:[{check_id,wbs,result,progress,note,evidence_ids}]} (write)')],
                '/visits/{id}/reschedule' => ['post' => $post('اصلاح تاریخ بازدید ثبت‌شده و در انتظار بررسی {date,reason} (write)')],
                '/media/{id}' => $get('فایل عکس/فیلم', [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]]),
                '/media/{id}/decide' => ['post' => $post('تصمیم درباره فایل قرنطینه {decision, note} (write، مدیر)')],
                '/users' => ['post' => $post('ساخت/ویرایش کاربر {username, full_name, role, mobile, password, project_ids} (write، مدیر)')],
                '/reports/{id}/refresh' => ['post' => $post('به‌روزرسانی داده‌های تأییدشده پیش‌نویس (admin/controller, write)؛ scope=media پیش‌فرض، all برای بازسازی همه جداول')],
                '/reports/{id}/sections' => ['post' => ['summary' => 'نوشتن بخش‌های متنی گزارش پیش‌نویس (write)', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['sections' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]]]]], 'responses' => ['200' => ['description' => 'OK']]]],
            ]]);
    }
}
