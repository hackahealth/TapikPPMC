<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Docx;
use App\Core\Settings;
use App\Core\View;
use App\Services\AiClient;
use App\Services\Notify;
use App\Services\ReportService as RS;
use App\Services\ReportMediaService;
use App\Services\ReportImageVariant;
use App\Services\VisitPlanService as VPS;

final class ReportController
{
    public function index(): void
    {
        Auth::require();
        $where = [];
        $params = [];
        if (!Auth::is('admin', 'controller')) {
            $where[] = 'r.status = "published"';
            $scope = Auth::projectScope();
            if ($scope !== null) $where[] = $scope ? 'r.project_id IN (' . implode(',', $scope) . ')' : '1=0';
        }
        if ($pid = (int)query('project')) { $where[] = 'r.project_id = ?'; $params[] = $pid; }
        $reports = DB::all('SELECT r.*, p.code, p.name, u.full_name AS preparer FROM reports r LEFT JOIN projects p ON p.id = r.project_id LEFT JOIN users u ON u.id = r.prepared_by'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY r.period DESC, r.id DESC LIMIT 500', $params);
        $p = $pid ? DB::one('SELECT * FROM projects WHERE id = ?', [$pid]) : null;
        if ($p && !Auth::canViewProject((int)$p['id'])) abort(403);
        $templates = DB::all('SELECT * FROM report_templates ORDER BY scope, id');
        $projects = Auth::is('admin', 'controller') ? DB::all('SELECT id, code, name, investor FROM projects ORDER BY row_no, id') : [];
        View::render('reports/index', compact('reports', 'templates', 'projects', 'p') + ['title' => 'گزارش‌ها', 'periods' => [VPS::period(0), VPS::period(-1), VPS::period(-2)]]);
    }

    public function store(): void
    {
        $u = Auth::require('admin', 'controller');
        $t = DB::one('SELECT * FROM report_templates WHERE id = ?', [(int)post('template_id')]) ?? abort(404);
        $period = latin_digits((string)post('period'));
        if (!preg_match('/^1[34]\d{2}-(0[1-9]|1[0-2])$/', $period)) { flash('danger', 'دوره نامعتبر است.'); redirect('reports'); }
        $ids = [];
        if ($t['scope'] === 'overall') {
            $ids[] = RS::create(null, $period, $t, (int)$u['id']);
        } else {
            $pids = post('project_id') === 'all' ? array_column(DB::all('SELECT id FROM projects WHERE monitoring_paused=0 AND status <> "operating" ORDER BY row_no'), 'id') : [(int)post('project_id')];
            foreach ($pids as $pid) {
                $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)$pid]);
                if (!$p) continue;
                if (DB::value('SELECT id FROM reports WHERE project_id = ? AND period = ? AND template_id = ?', [$p['id'], $period, $t['id']])) continue;
                $ids[] = RS::create($p, $period, $t, (int)$u['id']);
            }
        }
        if (count($ids) === 1) redirect('reports/' . $ids[0]);
        flash('success', fa_digits(count($ids)) . ' گزارش ساخته شد.');
        redirect('reports');
    }

    private function find(string $id): array
    {
        $r = DB::one('SELECT r.*, p.code, p.name, p.investor, t.sections_json, t.name AS template_name, t.is_approved AS template_approved, u.full_name AS preparer, a.full_name AS approver, q.full_name AS assignee_name
                      FROM reports r JOIN report_templates t ON t.id = r.template_id LEFT JOIN projects p ON p.id = r.project_id
                      LEFT JOIN users u ON u.id = r.prepared_by LEFT JOIN users a ON a.id = r.approved_by LEFT JOIN users q ON q.id=r.review_assignee_id WHERE r.id = ?', [(int)$id]) ?? abort(404);
        if (!RS::canView($r)) abort(403);
        return $r;
    }

    public function show(string $id): void
    {
        Auth::require();
        $r = $this->find($id);
        View::render('reports/show', ['r' => $r, 'sections' => RS::sections($r), 'rdata' => json_decode((string)$r['data_json'], true) ?: [],
            'texts' => json_decode((string)$r['content_json'], true) ?: [], 'title' => $r['title'], 'withChart' => true, 'aiReady' => AiClient::configured()]);
    }

    private function editable(array $r): void
    {
        if (!in_array($r['status'], ['draft', 'review'], true)) {
            flash('warning', 'گزارش تأییدشده قابل ویرایش نیست؛ ابتدا آن را به پیش‌نویس برگردانید.');
            redirect('reports/' . $r['id']);
        }
    }

    public function save(string $id): void
    {
        $u = Auth::require('admin', 'controller');
        $r = $this->find($id);
        $this->editable($r);
        $content = json_decode((string)$r['content_json'], true) ?: [];
        foreach ((array)($_POST['content'] ?? []) as $k => $v) {
            if (array_key_exists($k, $content)) $content[$k] = trim((string)$v);
        }
        DB::update('reports', ['content_json' => json_encode($content, JSON_UNESCAPED_UNICODE), 'updated_at' => now_utc()], 'id = ?', [$r['id']]);
        AuditLog::write('report.save', 'report', (int)$r['id'], [], (int)$u['id']);
        if (post('then') === 'ai') { $this->ai($id); return; }
        flash('success', 'ذخیره شد.');
        redirect('reports/' . $r['id']);
    }

    public function ai(string $id): void
    {
        Auth::require('admin', 'controller');
        @set_time_limit(300);
        $r = $this->find($id);
        $this->editable($r);
        try {
            $out = RS::draft($r, post('section') ?: null);
            flash('success', 'پیش‌نویس ' . fa_digits(count($out)) . ' بخش آماده شد؛ پیش از تأیید بازبینی کنید.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('reports/' . $r['id']);
    }

    public function refresh(string $id): void
    {
        $u = Auth::require('admin', 'controller');
        $r = $this->find($id);
        $this->editable($r);
        RS::refresh($r);
        AuditLog::write('report.refresh', 'report', (int)$r['id'], [], (int)$u['id']);
        flash('success', 'داده‌های گزارش از آخرین سوابق تأییدشده به‌روز شد.');
        redirect('reports/' . $r['id']);
    }

    public function status(string $id): void
    {
        $u = Auth::require('admin', 'controller');
        $r = $this->find($id);
        $a = (string)post('action');
        $upd = [];
        switch ($a) {
            case 'review':
                if ($r['status'] !== 'draft') abort(400);
                $content = json_decode((string)$r['content_json'], true) ?: [];
                if ($empty = array_keys(array_filter($content, fn($v) => trim((string)$v) === ''))) {
                    flash('danger', 'بخش‌های متنی خالی است: ' . implode('، ', $empty));
                    redirect('reports/' . $r['id']);
                }
                $assignee = RS::configuredApprover();
                if ((int)Settings::get('report_approver_user_id','0') && !$assignee) {
                    flash('danger','تأییدکننده انتخاب‌شده فعال یا مجاز نیست؛ تنظیمات را اصلاح کنید.'); redirect('reports/'.$r['id']);
                }
                // Add only monthly image snapshots at submission, without changing narrative or progress tables.
                $data = json_decode((string)$r['data_json'],true) ?: [];
                [$from,$to] = RS::range($r['period']);
                $p = $r['project_id'] ? DB::one('SELECT * FROM projects WHERE id=?',[$r['project_id']]) : null;
                foreach (RS::sections($r) as $s) if (in_array($s['source']??'',['monthly_photos','monthly_satellite'],true)) {
                    $data[$s['key']] = ReportMediaService::collect($s['source']==='monthly_photos'?'photo':'satellite',$p,$from,$to);
                }
                $upd = ['status' => 'review','review_assignee_id'=>$assignee['id']??null,'data_json'=>json_encode($data,JSON_UNESCAPED_UNICODE)];
                break;
            case 'approve':
                if (!RS::canApprove($r,$u)) abort(403);
                $upd = ['status' => 'approved', 'approved_by' => $u['id'], 'approved_name'=>$u['full_name'], 'approved_at' => now_utc(), 'content_sha256' => RS::hash($r)];
                break;
            case 'publish':
                if (!Auth::is('admin') || $r['status'] !== 'approved') abort(403);
                $upd = ['status' => 'published', 'published_at' => now_utc()];
                break;
            case 'reopen':
                if (!Auth::is('admin')) abort(403);
                $upd = ['status' => 'draft', 'review_assignee_id'=>null, 'approved_name'=>null, 'approved_by' => null, 'approved_at' => null, 'published_at' => null, 'content_sha256' => null];
                break;
            default:
                abort(400);
        }
        DB::update('reports', $upd + ['updated_at' => now_utc()], 'id = ?', [$r['id']]);
        AuditLog::write('report.' . $a, 'report', (int)$r['id'], array_intersect_key($upd, ['content_sha256' => 1,'review_assignee_id'=>1,'approved_by'=>1]), (int)$u['id']);
        if ($a === 'review') {
            $msg='گزارش «'.$r['title'].'» برای تأیید ارسال شد.';
            if (!empty($upd['review_assignee_id'])) Notify::user((int)$upd['review_assignee_id'],$msg,false);
            else Notify::role(['admin'],$msg,false);
        }
        if ($a === 'publish') {
            $msg = 'گزارش «' . $r['title'] . '» منتشر شد و در سامانه قابل مشاهده است.';
            Notify::role(['employer'], $msg, false);
            if ($r['project_id']) Notify::projectApplicants((int)$r['project_id'], $msg);
        }
        flash('success', 'وضعیت گزارش: ' . RS::STATUSES[$upd['status']]);
        redirect('reports/' . $r['id']);
    }

    public function printView(string $id): void
    {
        Auth::require();
        $r = $this->find($id);
        View::render('reports/print', ['r' => $r, 'sections' => RS::sections($r), 'rdata' => json_decode((string)$r['data_json'], true) ?: [],
            'texts' => json_decode((string)$r['content_json'], true) ?: [], 'title' => $r['title']], 'print');
    }

    public function image(string $id,string $kind,string $mid): void
    {
        Auth::require();
        $r=$this->find($id);
        $m=ReportMediaService::find($r,$kind,(int)$mid) ?? abort(404);
        $variant=(string)query('variant','original');
        if (!in_array($variant,['original','preview','print'],true)) abort(400);
        ReportImageVariant::send(ReportImageVariant::resolve($m,$kind,$variant));
    }

    public function docx(string $id): void
    {
        Auth::require();
        $r = $this->find($id);
        $data = json_decode((string)$r['data_json'], true) ?: [];
        $content = json_decode((string)$r['content_json'], true) ?: [];
        $d = new Docx((string)(Settings::get('report_font') ?: 'B Nazanin'));
        $d->paragraph((Settings::get('org_name') ?: 'مشاور کنترل پروژه') . "\nکارفرما: " . (Settings::get('employer_name') ?: 'شرکت برق منطقه‌ای یزد'), true, 'center', 22);
        $d->title($r['title']);
        $d->paragraph('دوره: ' . VPS::label($r['period']) . ' · وضعیت: ' . RS::STATUSES[$r['status']] . ($r['content_sha256'] ? ' · شناسه صحت: ' . substr($r['content_sha256'], 0, 16) : ''), false, 'center', 20);
        foreach (RS::sections($r) as $s) {
            $d->heading($s['title']);
            if (($s['type'] ?? '') === 'text') {
                $d->paragraph(($content[$s['key']] ?? '') ?: '—');
            } else {
                $x = $data[$s['key']] ?? [];
                if (!empty($x['rows'])) $d->table($x['head'] ?? [], $x['rows']);
                if (!empty($x['note'])) $d->paragraph($x['note'], false, 'start', 20);
                foreach ($x['images']??[] as $im) {
                    $file=ReportMediaService::find($r,(string)$im['kind'],(int)$im['id']);
                    if (!$file || !$d->image(ReportImageVariant::resolve($file,(string)$im['kind'],'print')['path'])) {
                        $d->paragraph('تصویر قابل درج نیست یا مجوز آن لغو شده است.',false,'center',20);
                    }
                    $d->paragraph($im['project'].' — '.jdate($im['date']).($im['caption']?' — '.$im['caption']:''),false,'center',20);
                }
            }
        }
        $d->heading('امضا');
        $d->table(['', 'نام', 'تاریخ و امضا'], array_map(fn($s) => [$s[0], $s[1] ?: ($s[0] === 'تهیه‌کننده' ? (string)$r['preparer'] : (string)$r['approver']), $s[0] === 'تأییدکننده' && $r['approved_at'] ? jdate($r['approved_at']) : ''], RS::signers($r)));
        $bytes = $d->build(Settings::siteName() . ' · ' . $r['title']);
        AuditLog::write('report.docx', 'report', (int)$r['id']);
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header("Content-Disposition: attachment; filename=\"report-{$r['id']}.docx\"; filename*=UTF-8''" . rawurlencode($r['title'] . '.docx'));
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    // ---- templates
    public function templates(): void
    {
        Auth::require('admin', 'controller');
        View::render('reports/templates', ['title' => 'قالب‌های گزارش', 'templates' => DB::all('SELECT * FROM report_templates ORDER BY scope, id'), 'edit' => null]);
    }

    public function editTemplate(string $id): void
    {
        Auth::require('admin', 'controller');
        $t = $id === 'new' ? ['id' => 'new', 'name' => '', 'scope' => 'project', 'sections_json' => '[]', 'is_approved' => 0] : (DB::one('SELECT * FROM report_templates WHERE id = ?', [(int)$id]) ?? abort(404));
        View::render('reports/templates', ['title' => 'ویرایش قالب گزارش', 'templates' => DB::all('SELECT * FROM report_templates ORDER BY scope, id'), 'edit' => $t]);
    }

    public function saveTemplate(string $id): void
    {
        $u = Auth::require('admin', 'controller');
        $secs = [];
        $titles = (array)($_POST['s_title'] ?? []);
        foreach ($titles as $i => $title) {
            $title = trim((string)$title);
            if ($title === '') continue;
            $type = ($_POST['s_type'][$i] ?? 'text') === 'auto' ? 'auto' : 'text';
            $src = (string)($_POST['s_source'][$i] ?? '');
            if ($type === 'auto' && !isset(RS::SOURCES[$src])) continue;
            $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($_POST['s_key'][$i] ?? ''))) ?: 's' . ($i + 1);
            while (in_array($key, array_column($secs, 'key'), true)) $key .= '_';
            $secs[] = ['key' => $key, 'title' => $title, 'type' => $type] + ($type === 'auto' ? ['source' => $src] : ['hint' => trim((string)($_POST['s_hint'][$i] ?? ''))]);
        }
        $data = ['name' => trim((string)post('name')) ?: 'قالب گزارش', 'scope' => post('scope') === 'overall' ? 'overall' : 'project',
            'sections_json' => json_encode($secs, JSON_UNESCAPED_UNICODE), 'updated_by' => $u['id'], 'updated_at' => now_utc()];
        if (Auth::is('admin')) $data['is_approved'] = post('is_approved') ? 1 : 0;
        if ($id === 'new') $id = (string)DB::insert('report_templates', $data);
        else DB::update('report_templates', $data, 'id = ?', [(int)$id]);
        AuditLog::write('report_template.save', 'report_template', (int)$id, ['sections' => count($secs)], (int)$u['id']);
        flash('success', 'قالب ذخیره شد.');
        redirect('reports/templates/' . $id);
    }
}
