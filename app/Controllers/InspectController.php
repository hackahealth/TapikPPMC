<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\View;
use App\Services\Otp;
use App\Services\VisitService as VS;

/** Mobile web app for field inspectors. */
final class InspectController
{
    private function inspector(): array
    {
        return Auth::require('inspector', 'admin', 'controller');
    }

    private function visit(string $id, array $u): array
    {
        $v = DB::one('SELECT v.*, p.code, p.name, p.polygon_geojson, p.lat AS plat, p.lng AS plng, p.applicant_rep_name, p.applicant_rep_mobile
                      FROM visits v JOIN projects p ON p.id = v.project_id WHERE v.id = ?', [(int)$id]) ?? abort(404);
        if ((int)$v['inspector_id'] !== (int)$u['id']) abort(403);
        return $v;
    }

    private function body(): array
    {
        $j = json_decode((string)file_get_contents('php://input'), true);
        return is_array($j) ? $j : $_POST;
    }

    public function home(): void
    {
        $u = $this->inspector();
        $open = VS::openVisit((int)$u['id']);
        $plan = DB::all('SELECT vp.*, p.code, p.name, p.county, p.investor FROM visit_plans vp JOIN projects p ON p.id = vp.project_id
                         WHERE vp.inspector_id = ? AND vp.status IN ("approved","done","missed") AND vp.planned_date >= ? ORDER BY vp.planned_date LIMIT 40',
            [$u['id'], date('Y-m-d', strtotime('-3 days'))]);
        $projects = Auth::is('inspector') ? VS::projectsFor((int)$u['id']) : DB::all('SELECT * FROM projects WHERE monitoring_paused=0 ORDER BY row_no');
        $recent = DB::all('SELECT v.*, p.code, p.name FROM visits v JOIN projects p ON p.id = v.project_id WHERE v.inspector_id = ? ORDER BY v.id DESC LIMIT 10', [$u['id']]);
        View::render('inspect/home', compact('open', 'plan', 'projects', 'recent') + ['title' => 'بازدید میدانی'], 'mobile');
    }

    public function checkin(): void
    {
        $u = $this->inspector();
        $b = $this->body();
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)($b['project_id'] ?? 0)]);
        if (!$p || $p['monitoring_paused']) json_out(['ok' => false, 'message' => 'نیروگاه پیدا نشد.'], 404);
        if (Auth::is('inspector') && !VS::canInspect((int)$u['id'], (int)$p['id'])) json_out(['ok' => false, 'message' => 'این نیروگاه به شما تخصیص داده نشده است.'], 403);
        if (!isset($b['lat'], $b['lng']) || !is_numeric($b['lat']) || !is_numeric($b['lng'])) json_out(['ok' => false, 'message' => 'موقعیت مکانی دریافت نشد. GPS را روشن کنید.'], 422);
        $acc = isset($b['acc']) && is_numeric($b['acc']) ? (float)$b['acc'] : null;
        if ($acc !== null && $acc > 300) json_out(['ok' => false, 'message' => 'دقت موقعیت کم است (' . fa_digits((int)$acc) . ' متر). چند لحظه در فضای باز صبر کنید و دوباره بزنید.'], 422);
        $r = VS::checkin((int)$u['id'], $p, (float)$b['lat'], (float)$b['lng'], $acc);
        json_out(['ok' => true] + $r + ['url' => url('inspect/visit/' . $r['visit_id'])]);
    }

    public function show(string $id): void
    {
        $u = $this->inspector();
        $v = $this->visit($id, $u);
        $checks = DB::all('SELECT c.*, w.title AS wbs_title FROM visit_checks c JOIN wbs_items w ON w.code = c.wbs_code WHERE c.visit_id = ? ORDER BY w.sort_order, c.id', [$v['id']]);
        $media = DB::all('SELECT * FROM visit_media WHERE visit_id = ? ORDER BY id DESC', [$v['id']]);
        $leaves = DB::all('SELECT code, title FROM wbs_items WHERE is_leaf = 1 AND evidence_type = "inspection" ORDER BY sort_order');
        $minutes = \App\Services\MinutesService::forVisit($v);
        $mdoc = $minutes ? \App\Services\MinutesService::resolve($v, $minutes) : null;
        View::render('inspect/visit', compact('v', 'checks', 'media', 'leaves', 'mdoc') + ['title' => 'بازدید ' . $v['code'], 'otpEnabled' => Otp::enabled()], 'mobile');
    }

    public function location(string $id): void
    {
        $u = $this->inspector();
        $v = $this->visit($id, $u);
        $b = $this->body();
        if (is_numeric($b['lat'] ?? null) && is_numeric($b['lng'] ?? null)) {
            VS::updateLocation($v, (float)$b['lat'], (float)$b['lng']);
        }
        json_out(['ok' => true]);
    }

    public function media(string $id): void
    {
        $u = $this->inspector();
        $v = $this->visit($id, $u);
        if ($v['checkout_at']) json_out(['ok' => false, 'message' => 'این بازدید بسته شده است.'], 409);
        $type = (string)post('type');
        if (!isset(VS::MEDIA_LABELS[$type])) json_out(['ok' => false, 'message' => 'نوع نامعتبر'], 422);
        $lat = is_numeric(post('lat')) ? (float)post('lat') : null;
        $lng = is_numeric(post('lng')) ? (float)post('lng') : null;
        $wbs = post('wbs_code') ?: null;
        try {
            if ($type === 'text') {
                $text = trim((string)post('text'));
                if ($text === '') json_out(['ok' => false, 'message' => 'متن خالی است.'], 422);
                $r = VS::addMedia($v, (int)$u['id'], 'text', null, null, mb_substr($text, 0, 5000), $lat, $lng, 'web', $wbs);
            } else {
                $f = $_FILES['file'] ?? null;
                if (!$f || $f['error'] !== UPLOAD_ERR_OK) json_out(['ok' => false, 'message' => 'فایل دریافت نشد (حجم را بررسی کنید).'], 422);
                $r = VS::addMedia($v, (int)$u['id'], $type, $f['tmp_name'], $f['name'], null, $lat, $lng, 'web', $wbs, post('client_stamped') === '1');
            }
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'message' => $e->getMessage()], 500);
        }
        json_out(['ok' => true] + $r + ['message' => $r['quarantine'] === 'pending' ? 'ثبت شد؛ در قرنطینه تا تأیید مدیر (' . implode('، ', $r['reasons']) . ')' : 'ثبت شد.']);
    }

    public function checks(string $id): void
    {
        $u = $this->inspector();
        $v = $this->visit($id, $u);
        foreach ((array)($_POST['c'] ?? []) as $cid => $row) {
            $res = in_array($row['result'] ?? '', ['ok', 'nok', 'na'], true) ? $row['result'] : 'na';
            $op = latin_digits((string)($row['progress'] ?? ''));
            DB::update('visit_checks', ['result' => $res, 'observed_progress' => ($op !== '' && is_numeric($op)) ? max(0, min(100, (float)$op)) : null,
                'note' => mb_substr((string)($row['note'] ?? ''), 0, 500)], 'id = ? AND visit_id = ?', [(int)$cid, $v['id']]);
        }
        AuditLog::write('visit.checks', 'visit', (int)$v['id']);
        flash('success', 'چک‌لیست ذخیره شد.');
        redirect('inspect/visit/' . $v['id'] . '#checks');
    }

    public function repOtp(string $id): void
    {
        $u = $this->inspector();
        $v = $this->visit($id, $u);
        $mobile = normalize_mobile(post('rep_mobile') ?: explode('/', (string)$v['applicant_rep_mobile'])[0]);
        $_SESSION['rep'][$v['id']] = ['name' => (string)post('rep_name') ?: (string)$v['applicant_rep_name'], 'mobile' => $mobile];
        $r = Otp::send($mobile, 'visit_confirm', 'visit', (int)$v['id'], null, 'تایید حضور بازرس در نیروگاه ' . $v['code']);
        flash($r['ok'] ? 'info' : 'danger', $r['message']);
        redirect('inspect/visit/' . $v['id'] . '#finish');
    }

    public function finish(string $id): void
    {
        $u = $this->inspector();
        $v = $this->visit($id, $u);
        $summary = trim((string)post('summary'));
        if (mb_strlen($summary) < 10) {
            flash('danger', 'خلاصه مشاهدات بازدید را بنویسید (چه دیدید).');
            redirect('inspect/visit/' . $v['id'] . '#finish');
        }
        if (($code = trim((string)post('rep_otp'))) !== '') {
            $otp = Otp::verify('visit_confirm', 'visit', (int)$v['id'], $code);
            if (!$otp) {
                flash('danger', 'کد تایید نماینده متقاضی نادرست است.');
                redirect('inspect/visit/' . $v['id'] . '#finish');
            }
            $rep = $_SESSION['rep'][$v['id']] ?? ['name' => null, 'mobile' => null];
            DB::update('visits', ['rep_confirm_name' => $rep['name'], 'rep_confirm_mobile' => $rep['mobile'], 'rep_confirm_otp_id' => $otp, 'rep_confirmed_at' => now_utc()], 'id = ?', [$v['id']]);
            AuditLog::write('visit.rep_confirm', 'visit', (int)$v['id'], ['name' => $rep['name'], 'otp' => $otp]);
        }
        VS::submit($v, $summary);
        flash('success', 'گزارش بازدید ارسال شد.');
        redirect('inspect');
    }
}
