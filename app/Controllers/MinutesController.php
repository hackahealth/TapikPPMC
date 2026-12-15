<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\View;
use App\Services\MinutesService as MS;

/** Inspection minutes: template editor (admin) and per-visit filling, print and Word export. */
final class MinutesController
{
    // ---- templates (admin) ----
    public function templates(): void
    {
        Auth::require('admin', 'controller');
        $list = DB::all('SELECT t.*, u.full_name AS editor FROM minutes_templates t LEFT JOIN users u ON u.id = t.updated_by ORDER BY t.is_active DESC, t.id DESC');
        View::render('minutes/templates', ['title' => 'قالب صورتجلسه بازدید', 'list' => $list]);
    }

    public function edit(string $id): void
    {
        Auth::require('admin');
        if ($id === 'new') {
            $t = ['id' => 'new', 'name' => 'قالب جدید', 'is_active' => 0, 'def' => MS::defaultDefinition()];
        } else {
            $t = DB::one('SELECT * FROM minutes_templates WHERE id = ?', [(int)$id]) ?? abort(404);
            $t['def'] = json_decode((string)$t['definition_json'], true) ?: MS::defaultDefinition();
        }
        $wbs = DB::all('SELECT code, title FROM wbs_items ORDER BY sort_order');
        View::render('minutes/edit', ['title' => 'ویرایش قالب صورتجلسه', 't' => $t, 'wbs' => $wbs]);
    }

    public function save(string $id): void
    {
        $u = Auth::require('admin');
        $in = $_POST;
        $collect = function (string $sec, array $keys) use ($in): array {
            $out = [];
            $order = (array)($in[$sec . '_order'] ?? []);
            foreach ((array)($in[$sec . '_label'] ?? []) as $i => $label) {
                $row = ['label' => $label, '_o' => (float)latin_digits((string)($order[$i] ?? $i))];
                foreach ($keys as $k) $row[$k] = $in[$sec . '_' . $k][$i] ?? '';
                $out[] = $row;
            }
            usort($out, fn($a, $b) => $a['_o'] <=> $b['_o']);
            return $out;
        };
        if (!empty($_FILES['import']['tmp_name']) && $_FILES['import']['error'] === UPLOAD_ERR_OK) {
            $raw = json_decode((string)file_get_contents($_FILES['import']['tmp_name']), true);
            if (!is_array($raw)) {
                flash('danger', 'فایل JSON قالب معتبر نیست.');
                redirect('minutes/templates/' . $id);
            }
            $def = MS::normalize($raw['definition'] ?? $raw);
            $name = (string)($raw['name'] ?? post('name'));
        } else {
            $def = MS::normalize([
                'title' => post('title'), 'logo_label' => post('logo_label'), 'rows_title' => post('rows_title'), 'footer_title' => post('footer_title'),
                'header' => $collect('header', ['source']), 'rows' => $collect('rows', ['wbs']), 'footer' => $collect('footer', ['source']),
                'signatures' => preg_split('/\r?\n/', (string)post('signatures')),
            ]);
            $name = (string)post('name');
        }
        if (!$def['rows']) {
            flash('danger', 'قالب باید حداقل یک ردیف مشاهدات داشته باشد.');
            redirect('minutes/templates/' . $id);
        }
        $data = ['name' => mb_substr(trim($name) ?: 'قالب صورتجلسه', 0, 150), 'definition_json' => json_encode($def, JSON_UNESCAPED_UNICODE),
            'updated_by' => $u['id'], 'updated_at' => now_utc()];
        if ($id === 'new') {
            $id = (string)DB::insert('minutes_templates', $data + ['is_active' => 0]);
        } else {
            DB::one('SELECT id FROM minutes_templates WHERE id = ?', [(int)$id]) ?? abort(404);
            DB::update('minutes_templates', $data, 'id = ?', [(int)$id]);
        }
        if (post('activate')) $this->doActivate((int)$id);
        AuditLog::write('minutes_template.save', 'minutes_template', (int)$id, ['rows' => count($def['rows'])]);
        flash('success', 'قالب ذخیره شد. بازدیدهای قبلی با قالب زمان خودشان باقی می‌مانند.');
        redirect('minutes/templates/' . $id);
    }

    private function doActivate(int $id): void
    {
        DB::tx(function () use ($id) {
            DB::run('UPDATE minutes_templates SET is_active = 0');
            DB::run('UPDATE minutes_templates SET is_active = 1 WHERE id = ?', [$id]);
        });
    }

    public function activate(string $id): void
    {
        Auth::require('admin');
        DB::one('SELECT id FROM minutes_templates WHERE id = ?', [(int)$id]) ?? abort(404);
        $this->doActivate((int)$id);
        AuditLog::write('minutes_template.activate', 'minutes_template', (int)$id);
        flash('success', 'قالب فعال شد؛ از بازدید بعدی استفاده می‌شود.');
        redirect('minutes/templates');
    }

    public function export(string $id): void
    {
        Auth::require('admin', 'controller');
        $t = DB::one('SELECT * FROM minutes_templates WHERE id = ?', [(int)$id]) ?? abort(404);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="minutes-template-' . (int)$t['id'] . '.json"');
        echo json_encode(['name' => $t['name'], 'definition' => json_decode((string)$t['definition_json'], true)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    // ---- per visit ----
    private function visit(string $id): array
    {
        $v = DB::one('SELECT v.*, p.code, p.name FROM visits v JOIN projects p ON p.id = v.project_id WHERE v.id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$v['project_id']) && (int)$v['inspector_id'] !== Auth::id()) abort(403);
        if (Auth::is('applicant') && $v['status'] !== 'approved') abort(403);
        return $v;
    }

    /** Inspector fills while the visit is open; afterwards the minutes are read-only. */
    public function fill(string $id): void
    {
        $u = Auth::require('inspector', 'admin', 'controller');
        $v = $this->visit($id);
        if ((int)$v['inspector_id'] !== (int)$u['id']) abort(403);
        if ($v['checkout_at']) {
            flash('warning', 'بازدید بسته شده و صورتجلسه قفل است.');
            redirect('inspect/visit/' . $v['id']);
        }
        $m = MS::forVisit($v) ?? abort(404, 'قالب صورتجلسه فعالی تعریف نشده است.');
        MS::save($m, $_POST);
        AuditLog::write('visit.minutes', 'visit', (int)$v['id']);
        flash('success', 'صورتجلسه ذخیره شد.');
        redirect('inspect/visit/' . $v['id'] . '#minutes');
    }

    public function printView(string $id): void
    {
        Auth::require();
        $v = $this->visit($id);
        $m = MS::forVisit($v) ?? abort(404, 'قالب صورتجلسه فعالی تعریف نشده است.');
        View::render('minutes/print', ['title' => 'صورتجلسه بازدید ' . $v['code'], 'doc' => MS::resolve($v, $m), 'v' => $v], 'print');
    }

    public function docx(string $id): void
    {
        Auth::require();
        $v = $this->visit($id);
        $m = MS::forVisit($v) ?? abort(404);
        $bytes = MS::docx(MS::resolve($v, $m));
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header("Content-Disposition: attachment; filename=\"minutes-{$v['code']}-{$v['id']}.docx\"; filename*=UTF-8''" . rawurlencode('صورتجلسه-' . $v['code'] . '-' . $v['id'] . '.docx'));
        echo $bytes;
    }
}
