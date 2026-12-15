<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\View;
use App\Services\DocumentService as DS;
use App\Services\FileStore;
use App\Services\Otp;

final class DocumentController
{
    private function project(string $id): array
    {
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$p['id'])) abort(403);
        return $p;
    }

    private function doc(string $id): array
    {
        $d = DB::one('SELECT d.*, p.code AS project_code, p.name AS project_name, p.investor FROM documents d JOIN projects p ON p.id = d.project_id WHERE d.id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$d['project_id'])) abort(403);
        return $d;
    }

    public function index(string $pid): void
    {
        Auth::require();
        $p = $this->project($pid);
        $where = 'd.project_id = ?';
        $params = [$p['id']];
        if (($c = query('category')) && isset(DS::CATEGORIES[$c])) { $where .= ' AND d.category = ?'; $params[] = $c; }
        if (($s = query('status')) && isset(DS::STATUSES[$s])) { $where .= ' AND d.status = ?'; $params[] = $s; }
        if ($w = query('wbs')) { $where .= ' AND d.wbs_code = ?'; $params[] = $w; }
        $docs = DB::all("SELECT d.*, w.title AS wbs_title FROM documents d JOIN wbs_items w ON w.code = d.wbs_code WHERE $where
                         ORDER BY w.sort_order, d.mdl_code IS NULL, d.mdl_code, d.id", $params);
        $counts = DB::all('SELECT status, COUNT(*) n FROM documents WHERE project_id = ? GROUP BY status', [$p['id']]);
        $leaves = DB::all('SELECT code, title, evidence_type FROM wbs_items WHERE is_leaf = 1 ORDER BY sort_order');
        View::render('documents/index', compact('p', 'docs', 'counts', 'leaves') + ['title' => 'مدارک و مستندات: ' . $p['name']]);
    }

    public function generateMdl(string $pid): void
    {
        Auth::require('admin', 'controller');
        $p = $this->project($pid);
        $n = DS::generateMdl((int)$p['id']);
        flash('success', $n ? fa_digits($n) . ' مدرک MDL برای این نیروگاه ایجاد شد.' : 'همه مدارک MDL قبلاً ایجاد شده‌اند.');
        redirect('projects/' . $p['id'] . '/documents?category=design');
    }

    public function create(string $pid): void
    {
        Auth::require('admin', 'controller', 'applicant');
        $p = $this->project($pid);
        $leaves = DB::all('SELECT code, title, evidence_type FROM wbs_items WHERE is_leaf = 1 ORDER BY sort_order');
        View::render('documents/create', compact('p', 'leaves') + ['title' => 'ثبت مدرک جدید']);
    }

    public function store(string $pid): void
    {
        Auth::require('admin', 'controller', 'applicant');
        $p = $this->project($pid);
        $wbs = DB::one('SELECT * FROM wbs_items WHERE code = ? AND is_leaf = 1', [(string)post('wbs_code')]);
        $title = mb_substr((string)post('title'), 0, 250);
        $cat = (string)post('category');
        if (!$wbs || $title === '' || !isset(DS::CATEGORIES[$cat])) {
            flash('danger', 'بند WBS، نوع و عنوان مدرک را کامل کنید.');
            redirect('projects/' . $p['id'] . '/documents/create');
        }
        $data = ['project_id' => $p['id'], 'wbs_code' => $wbs['code'], 'category' => $cat, 'title' => $title, 'status' => 'draft',
            'created_by' => Auth::id(), 'created_at' => now_utc()];
        if ($cat === 'design') {
            $disc = (string)post('discipline');
            $type = (string)post('doc_type');
            if (!isset(DS::DISCIPLINES[$disc]) || !isset(DS::DOC_TYPES[$type])) {
                flash('danger', 'برای مدرک مهندسی، رشته و نوع مدرک را انتخاب کنید.');
                redirect('projects/' . $p['id'] . '/documents/create');
            }
            $seq = 1 + (int)DB::value('SELECT COUNT(*) FROM documents WHERE project_id = ? AND discipline = ? AND doc_type = ?', [$p['id'], $disc, $type]);
            do {
                $code = sprintf('%s-%s-%s-%03d', $p['code'], $disc, $type, $seq++);
            } while (DB::value('SELECT 1 FROM documents WHERE project_id = ? AND mdl_code = ?', [$p['id'], $code]));
            $data += ['mdl_code' => $code, 'discipline' => $disc, 'doc_type' => $type];
        }
        $id = DB::insert('documents', $data);
        AuditLog::write('document.create', 'document', $id, ['project' => $p['code'], 'wbs' => $wbs['code'], 'title' => $title]);
        redirect('documents/' . $id);
    }

    public function show(string $id): void
    {
        Auth::require();
        $d = $this->doc($id);
        $revs = DB::all('SELECT r.*, su.full_name AS submitter, ru.full_name AS reviewer FROM document_revisions r
                         LEFT JOIN users su ON su.id = r.submitted_by LEFT JOIN users ru ON ru.id = r.reviewed_by
                         WHERE r.document_id = ? ORDER BY r.rev_no DESC', [$d['id']]);
        foreach ($revs as &$r) {
            $r['files'] = DS::files((int)$r['id']);
        }
        unset($r);
        $comments = DB::all('SELECT c.*, u.full_name, u.role FROM document_comments c JOIN users u ON u.id = c.user_id WHERE c.document_id = ? ORDER BY c.id', [$d['id']]);
        $wbs = DB::one('SELECT * FROM wbs_items WHERE code = ?', [$d['wbs_code']]);
        $draft = null;
        foreach ($revs as $r) if ($r['status'] === 'draft') $draft = $r;
        $pending = null;
        foreach ($revs as $r) if ($r['status'] === 'submitted') $pending = $r;
        View::render('documents/show', compact('d', 'revs', 'comments', 'wbs', 'draft', 'pending') + [
            'title' => $d['title'], 'otpEnabled' => Otp::enabled(), 'otpSent' => $_SESSION['otp_sent_doc'][$d['id']] ?? false,
        ]);
    }

    public function upload(string $id): void
    {
        Auth::require();
        $d = $this->doc($id);
        if (!DS::canEdit($d) || in_array($d['status'], ['submitted', 'approved', 'rejected', 'void'], true)) {
            abort(403, 'در وضعیت فعلی امکان بارگذاری وجود ندارد.');
        }
        $rev = DS::draftRevision($d);
        $kind = (string)post('kind', 'attachment');
        if (!in_array($kind, ['native', 'pdf', 'attachment'], true)) $kind = 'attachment';
        $files = $_FILES['files'] ?? null;
        $count = 0;
        try {
            if ($files && is_array($files['name'])) {
                foreach ($files['name'] as $i => $name) {
                    if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                    $f = ['name' => $name, 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
                    $k = $kind;
                    if ($kind === 'pdf' && strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf') {
                        throw new \RuntimeException('فایل انتخاب‌شده برای PDF، پسوند pdf ندارد: ' . $name);
                    }
                    $s = FileStore::storeUpload($f, 'documents/p' . $d['project_id']);
                    DB::insert('document_files', ['revision_id' => $rev['id'], 'kind' => $k, 'original_name' => $s['name'], 'stored_path' => $s['path'],
                        'size' => $s['size'], 'mime' => $s['mime'], 'sha256' => $s['sha256'], 'uploaded_by' => Auth::id(), 'created_at' => now_utc()]);
                    AuditLog::write('document.file', 'document', (int)$d['id'], ['rev' => (int)$rev['rev_no'], 'kind' => $k, 'name' => $s['name'], 'sha256' => $s['sha256'], 'size' => $s['size']]);
                    $count++;
                }
            }
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        $cp = latin_digits((string)post('claimed_progress', ''));
        $upd = ['note' => mb_substr((string)post('note', $rev['note'] ?? ''), 0, 3000)];
        if ($cp !== '' && is_numeric($cp)) $upd['claimed_progress'] = max(0, min(100, (float)$cp));
        DB::update('document_revisions', $upd, 'id = ?', [$rev['id']]);
        if ($count) flash('success', fa_digits($count) . ' فایل با ثبت هش SHA-256 بارگذاری شد.');
        redirect('documents/' . $d['id']);
    }

    public function sendOtp(string $id): void
    {
        $u = Auth::require();
        $d = $this->doc($id);
        if (!DS::canEdit($d)) abort(403);
        $rev = DS::draftRevision($d);
        if ($p = DS::submitProblems($d, $rev)) {
            flash('danger', implode(' ', $p));
            redirect('documents/' . $d['id']);
        }
        $r = Otp::send((string)$u['mobile'], 'doc_submit', 'revision', (int)$rev['id'], (int)$u['id'], 'ارسال مدرک');
        if ($r['ok']) $_SESSION['otp_sent_doc'][$d['id']] = true;
        flash($r['ok'] ? 'info' : 'danger', $r['message']);
        redirect('documents/' . $d['id'] . '#submit');
    }

    public function submit(string $id): void
    {
        Auth::require();
        $d = $this->doc($id);
        if (!DS::canEdit($d)) abort(403);
        $rev = DS::draftRevision($d);
        if ($p = DS::submitProblems($d, $rev)) {
            flash('danger', implode(' ', $p));
            redirect('documents/' . $d['id']);
        }
        if (post('confirm') !== '1') {
            flash('danger', 'تایید صحت و اصالت مدارک الزامی است.');
            redirect('documents/' . $d['id'] . '#submit');
        }
        $otpId = null;
        if (Otp::enabled()) {
            $otpId = Otp::verify('doc_submit', 'revision', (int)$rev['id'], (string)post('otp'));
            if (!$otpId) {
                flash('danger', 'کد تایید نادرست یا منقضی است.');
                redirect('documents/' . $d['id'] . '#submit');
            }
        }
        DS::submit($d, $rev, $otpId);
        unset($_SESSION['otp_sent_doc'][$d['id']]);
        flash('success', 'مدرک با امضای الکترونیکی ثبت و برای بررسی ارسال شد.');
        redirect('documents/' . $d['id']);
    }

    public function review(string $id): void
    {
        Auth::require('admin', 'controller');
        $d = $this->doc($id);
        $rev = DB::one('SELECT * FROM document_revisions WHERE document_id = ? AND status = "submitted" ORDER BY rev_no DESC LIMIT 1', [$d['id']]);
        if (!$rev) abort(409, 'بازنگری در انتظار بررسی وجود ندارد.');
        if ((int)$rev['submitted_by'] === Auth::id()) abort(403, 'بررسی مدرکی که خودتان ارسال کرده‌اید مجاز نیست.');
        $code = (string)post('code');
        if (!isset(DS::CODES[$code])) {
            flash('danger', 'کد بررسی را انتخاب کنید.');
            redirect('documents/' . $d['id'] . '#review');
        }
        $items = DS::CHECKLISTS[$d['category']];
        $checks = [];
        foreach ($items as $i => $text) {
            $v = (string)($_POST['check'][$i] ?? '');
            if (!in_array($v, ['yes', 'no', 'na'], true)) {
                flash('danger', 'همه بندهای چک‌لیست بررسی باید تعیین تکلیف شوند (بررسی تک‌به‌تک).');
                redirect('documents/' . $d['id'] . '#review');
            }
            $checks[] = ['item' => $text, 'result' => $v];
        }
        $note = trim((string)post('note'));
        if (in_array($code, ['B', 'C', 'D'], true) && mb_strlen($note) < 5) {
            flash('danger', 'برای کد ' . $code . ' نوشتن توضیحات بررسی الزامی است.');
            redirect('documents/' . $d['id'] . '#review');
        }
        if (in_array($code, ['A', 'B'], true) && in_array('no', array_column($checks, 'result'), true) && post('override') !== '1') {
            flash('danger', 'بند «خیر» در چک‌لیست وجود دارد؛ برای تأیید، گزینه «تأیید با وجود موارد خیر» را بزنید و دلیل را بنویسید.');
            redirect('documents/' . $d['id'] . '#review');
        }
        $ap = latin_digits((string)post('approved_progress', ''));
        $apv = ($ap !== '' && is_numeric($ap)) ? max(0, min(100, (float)$ap)) : null;
        if ($d['mdl_code'] === null && in_array($code, ['A', 'B'], true) && $apv === null) {
            flash('danger', 'درصد پیشرفت تأییدشده این بند را وارد کنید.');
            redirect('documents/' . $d['id'] . '#review');
        }
        DS::review($d, $rev, $code, $note, $checks, $apv);
        flash('success', 'نتیجه بررسی ثبت شد.');
        $next = DB::value('SELECT id FROM documents WHERE status = "submitted" AND id <> ? ORDER BY updated_at LIMIT 1', [$d['id']]);
        redirect($next && post('next') === '1' ? 'documents/' . $next : 'documents/' . $d['id']);
    }

    public function comment(string $id): void
    {
        Auth::require();
        $d = $this->doc($id);
        $body = trim((string)post('body'));
        if ($body !== '') {
            $cid = DB::insert('document_comments', ['document_id' => $d['id'], 'revision_id' => (int)post('revision_id') ?: null,
                'user_id' => Auth::id(), 'body' => mb_substr($body, 0, 3000), 'created_at' => now_utc()]);
            AuditLog::write('document.comment', 'document', (int)$d['id'], ['comment' => $cid]);
        }
        redirect('documents/' . $d['id'] . '#comments');
    }

    public function void(string $id): void
    {
        Auth::require('admin', 'controller');
        $d = $this->doc($id);
        $reason = trim((string)post('reason'));
        if (mb_strlen($reason) < 5) {
            flash('danger', 'دلیل ابطال را بنویسید.');
            redirect('documents/' . $d['id']);
        }
        DB::update('documents', ['status' => 'void', 'updated_at' => now_utc()], 'id = ?', [$d['id']]);
        AuditLog::write('document.void', 'document', (int)$d['id'], ['reason' => $reason]);
        \App\Services\ProgressService::recalcWbs((int)$d['project_id'], $d['wbs_code']);
        flash('success', 'مدرک باطل شد (سوابق آن حذف نمی‌شود).');
        redirect('documents/' . $d['id']);
    }

    public function file(string $id): void
    {
        Auth::require();
        $f = DB::one('SELECT f.*, d.project_id, d.id AS doc_id FROM document_files f JOIN document_revisions r ON r.id = f.revision_id
                      JOIN documents d ON d.id = r.document_id WHERE f.id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$f['project_id'])) abort(403);
        AuditLog::write('document.download', 'document', (int)$f['doc_id'], ['file' => (int)$f['id']]);
        FileStore::send($f['stored_path'], $f['original_name'], $f['sha256'], query('inline') === '1');
    }

    public function queue(): void
    {
        Auth::require('admin', 'controller');
        $docs = DB::all('SELECT d.*, p.code AS project_code, p.investor, w.title AS wbs_title, r.submitted_at, u.full_name AS submitter
                         FROM documents d JOIN projects p ON p.id = d.project_id JOIN wbs_items w ON w.code = d.wbs_code
                         JOIN document_revisions r ON r.document_id = d.id AND r.status = "submitted"
                         LEFT JOIN users u ON u.id = r.submitted_by
                         WHERE d.status = "submitted" ORDER BY r.submitted_at');
        View::render('documents/queue', ['title' => 'صف بررسی مدارک', 'docs' => $docs]);
    }

    /** Evidence pack of one WBS item: every document, revision, file hash, signature and reviewer. */
    public function evidence(string $pid, string $wbs): void
    {
        Auth::require();
        $p = $this->project($pid);
        $w = DB::one('SELECT * FROM wbs_items WHERE code = ?', [$wbs]) ?? abort(404);
        $pw = DB::one('SELECT * FROM project_wbs WHERE project_id = ? AND wbs_code = ?', [$p['id'], $wbs]);
        $docs = DB::all('SELECT * FROM documents WHERE project_id = ? AND wbs_code = ? ORDER BY mdl_code, id', [$p['id'], $wbs]);
        foreach ($docs as &$d) {
            $d['revs'] = DB::all('SELECT r.*, su.full_name AS submitter, su.mobile AS submitter_mobile, ru.full_name AS reviewer FROM document_revisions r
                LEFT JOIN users su ON su.id = r.submitted_by LEFT JOIN users ru ON ru.id = r.reviewed_by
                WHERE r.document_id = ? AND r.status <> "draft" ORDER BY r.rev_no', [$d['id']]);
            foreach ($d['revs'] as &$r) $r['files'] = DS::files((int)$r['id']);
            unset($r);
        }
        unset($d);
        $visits = DB::all('SELECT v.*, u.full_name AS inspector, c.result, c.observed_progress, c.text AS check_text, c.note AS check_note
                           FROM visit_checks c JOIN visits v ON v.id = c.visit_id JOIN users u ON u.id = v.inspector_id
                           WHERE v.project_id = ? AND c.wbs_code = ? AND v.status IN ("approved","submitted") ORDER BY v.checkin_at', [$p['id'], $wbs]);
        $media = DB::all('SELECT m.* FROM visit_media m JOIN visits v ON v.id = m.visit_id WHERE v.project_id = ? AND m.wbs_code = ?
                          AND m.quarantine IN ("none","approved") AND v.status = "approved" ORDER BY m.taken_at', [$p['id'], $wbs]);
        $chain = \App\Core\AuditLog::verify();
        AuditLog::write('evidence.pack', 'project', (int)$p['id'], ['wbs' => $wbs]);
        View::render('documents/evidence', compact('p', 'w', 'pw', 'docs', 'visits', 'media', 'chain') + ['title' => 'بسته مستندات ' . $wbs], 'print');
    }
}
