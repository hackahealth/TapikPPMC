<?php
declare(strict_types=1);

namespace App\Services\Bot;

use App\Core\AuditLog;
use App\Core\DB;
use App\Core\Settings;
use App\Services\Geo;
use App\Services\ProgressService;
use App\Services\VisitService as VS;

/** Handles Bale/Telegram updates for inspectors, the employer and our team. */
final class BotHandler
{
    use Panel;

    private array $state;
    private ?array $user = null;

    public function __construct(private BotClient $bot)
    {
    }

    public function handle(array $update): void
    {
        $msg = $update['message'] ?? $update['edited_message'] ?? null;
        if (!$msg || !isset($msg['chat']['id'])) return;
        if (($msg['chat']['type'] ?? '') !== 'private' || !isset($msg['from']['id']) || (string)$msg['from']['id'] !== (string)$msg['chat']['id']) return;
        $chat = (string)$msg['chat']['id'];
        $this->state = DB::one('SELECT * FROM bot_state WHERE platform = ? AND chat_id = ?', [$this->bot->platform, $chat])
            ?? ['platform' => $this->bot->platform, 'chat_id' => $chat, 'user_id' => null, 'state' => null, 'data' => null];
        $col = $this->bot->platform . '_chat_id';
        $this->user = DB::one("SELECT * FROM users WHERE `$col` = ? AND is_active = 1", [$chat]);
        $pf=$this->bot->platform;
        $text = trim((string)($msg['text'] ?? ''));
        if ($this->user && $this->user[$pf.'_blocked']) return;
        if (!$this->user || !BotAccess::allowed($this->user,$pf)) {
            if (!isset($update['edited_message'])) BotAccess::login($this->bot,$chat,$msg,$this->state);
            return;
        }
        \App\Core\Auth::setUser($this->user);
        if ($text==='/logout' && !isset($update['edited_message'])) {
            DB::update('users',[$col=>null,$pf.'_verified'=>null],'id=? AND '.$col.'=?',[$this->user['id'],$chat]);
            DB::run('DELETE FROM bot_state WHERE platform=? AND chat_id=?',[$pf,$chat]);
            $this->bot->sendMessage($chat,'خارج شدید. ورود دوباره با /start',['remove_keyboard'=>true]);
            return;
        }
        if (isset($update['edited_message']) && !isset($msg['location'])) return;
        if ($this->state['user_id']!=$this->user['id']) $this->go($chat,null);
        $this->touch($chat);
        if ($this->panel($chat,$msg,$text,isset($update['edited_message']))) return;

        if (isset($msg['location'])) {
            $this->location($chat, (float)$msg['location']['latitude'], (float)$msg['location']['longitude'], isset($update['edited_message']), $msg['location']['horizontal_accuracy'] ?? null);
            return;
        }
        if (isset($update['edited_message'])) return;

        $file = null;
        $type = null;
        if (!empty($msg['photo'])) { $file = end($msg['photo']); $type = 'photo'; }
        elseif (!empty($msg['video'])) { $file = $msg['video']; $type = 'video'; }
        elseif (!empty($msg['video_note'])) { $file = $msg['video_note']; $type = 'video'; }
        elseif (!empty($msg['voice'])) { $file = $msg['voice']; $type = 'audio'; }
        elseif (!empty($msg['audio'])) { $file = $msg['audio']; $type = 'audio'; }
        elseif (!empty($msg['document'])) {
            $file = $msg['document'];
            $mime = (string)($file['mime_type'] ?? '');
            $type = str_starts_with($mime, 'image/') ? 'photo' : (str_starts_with($mime, 'video/') ? 'video' : (str_starts_with($mime, 'audio/') ? 'audio' : 'file'));
            $isDoc = true;
        }
        if ($file && $this->user['role'] === 'applicant') {
            $this->applicantFile($chat, $type, $file, (string)($msg['caption'] ?? ''), !empty($isDoc));
            return;
        }
        if ($file) {
            if (isset($this->data()['pid'])) {
                $active=VS::openVisit((int)$this->user['id']);
                if (!$active || $active['project_id']!=$this->data()['pid']) {
                    $this->reply($chat,'برای این نیروگاه بازدید باز ندارید. ابتدا بازدید درست را شروع کنید.');
                    return;
                }
            }
            if ($type === 'file' && !preg_match('/\.(pdf|docx?|xlsx?|mpp|xml|zip|csv|txt|dwg)$/iD',(string)($file['file_name']??''))) {
                $this->reply($chat,'این پسوند مجاز نیست. فایل را به صورت PDF، آفیس، MSP یا ZIP بفرستید.');
                return;
            }
            $this->media($chat, $type, $file, (string)($msg['caption'] ?? ''));
            return;
        }
        if ($this->user['role'] === 'applicant' && $this->applicantText($chat, $text)) return;

        match (true) {
            str_contains($text, 'چک‌لیست') || $text === '/checklist' => $this->checklist($chat),
            str_contains($text, 'برنامه') || $text === '/plan' => $this->plan($chat),
            str_contains($text, 'وضعیت') || $text === '/status' => $this->status($chat),
            str_contains($text, 'پایان بازدید') || $text === '/finish' => $this->askSummary($chat),
            $this->state['state'] === 'await_summary' => $this->finish($chat, $text),
            $text !== '' => $this->textNote($chat, $text),
            default => null,
        };
    }

    private function reply(string $chat, string $text, bool $kb = true): void
    {
        $this->bot->sendMessage($chat, $text, $kb ? BotClient::mainKeyboard($this->user['role'] ?? 'applicant') : null);
    }

    private function touch(string $chat, array $extra = []): void
    {
        $s = array_merge($this->state, $extra, ['user_id' => $this->user['id'] ?? null, 'updated_at' => now_utc()]);
        DB::run('REPLACE INTO bot_state (platform, chat_id, user_id, state, data, last_lat, last_lng, last_loc_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [$s['platform'], $s['chat_id'], $s['user_id'], $s['state'] ?? null, $s['data'] ?? null, $s['last_lat'] ?? null, $s['last_lng'] ?? null, $s['last_loc_at'] ?? null, $s['updated_at']]);
        $this->state = $s;
    }

    private function inspector(string $chat): bool
    {
        if (!in_array($this->user['role'], ['inspector', 'admin', 'controller'], true)) {
            $this->reply($chat, 'این بخش مخصوص بازرسان است.');
            return false;
        }
        return true;
    }

    private function location(string $chat, float $lat, float $lng, bool $live, $acc): void
    {
        $this->touch($chat, ['last_lat' => $lat, 'last_lng' => $lng, 'last_loc_at' => now_utc()]);
        if (!in_array($this->user['role'], ['inspector', 'admin', 'controller'], true)) return;
        $open = VS::openVisit((int)$this->user['id']);
        if ($open) {
            VS::updateLocation($open, $lat, $lng);
            if ($live) return;
            $p = DB::one('SELECT * FROM projects WHERE id = ?', [$open['project_id']]);
            $g = Geo::check($p, $lat, $lng);
            $this->reply($chat, $g['inside'] ? 'موقعیت به‌روز شد (داخل محدوده ' . $p['code'] . ').' : 'موقعیت به‌روز شد؛ خارج از محدوده (' . fa_digits((int)$g['distance']) . ' متر).');
            return;
        }
        $projects = $this->user['role'] === 'inspector' ? VS::projectsFor((int)$this->user['id']) : DB::all('SELECT * FROM projects WHERE monitoring_paused=0');
        $best = null;
        $bestD = INF;
        foreach ($projects as $p) {
            $g = Geo::check($p, $lat, $lng);
            $d = $g['inside'] ? -1 : ($g['distance'] ?? INF);
            if ($d < $bestD) { $bestD = $d; $best = $p; }
        }
        if (!$best) {
            $this->reply($chat, 'نیروگاهی به شما تخصیص داده نشده است.');
            return;
        }
        $r = VS::checkin((int)$this->user['id'], $best, $lat, $lng, is_numeric($acc) ? (float)$acc : null, $this->bot->platform);
        $this->reply($chat, $best['name'] . "\n" . $r['message'] . ($r['inside'] ? "\nاکنون عکس، فیلم، صدا یا متن بفرستید. برای پایان «✅ پایان بازدید» را بزنید." : ''));
    }

    private function media(string $chat, string $type, array $file, string $caption): void
    {
        if (!$this->inspector($chat)) return;
        $open = VS::openVisit((int)$this->user['id']);
        if (!$open) {
            $this->reply($chat, 'ابتدا با «📍 ثبت حضور» بازدید را شروع کنید؛ سپس فایل را دوباره بفرستید.');
            return;
        }
        if (($file['file_size'] ?? 0) > 50 * 1024 * 1024) {
            $this->reply($chat, 'حجم فایل بیش از ۵۰ مگابایت است.');
            return;
        }
        $tmp = $this->bot->download((string)$file['file_id']);
        if (!$tmp) {
            $this->reply($chat, 'دریافت فایل ناموفق بود؛ دوباره بفرستید.');
            return;
        }
        $ext = match ($type) { 'photo' => 'jpg', 'video' => 'mp4', default => 'ogg' };
        $name = $file['file_name'] ?? ($type . '-' . date('Ymd-His') . '.' . $ext);
        $v = DB::one('SELECT * FROM visits WHERE id = ?', [$open['id']]);
        $pre = $type === 'photo' && (!empty($this->user['photos_prestamped']) || preg_match('/#(واترمارک|wm)\b/u', $caption));
        try {
            $r = VS::addMedia($v, (int)$this->user['id'], $type, $tmp, $name, $caption !== '' ? $caption : null, null, null, $this->bot->platform, null, $pre);
        } catch (\Throwable) {
            @unlink($tmp);
            $this->reply($chat,'فایل ثبت نشد. اندازه و پسوند را بررسی کنید.');
            return;
        }
        $this->reply($chat, $r['quarantine'] === 'pending'
            ? 'ثبت شد، ولی تا تأیید مدیر در قرنطینه است: ' . implode('، ', $r['reasons']) . "\n(برای ثبت عادی، Live Location را روشن نگه دارید.)"
            : 'ثبت شد ✔ ' . ($r['utm'] ? 'UTM ' . $r['utm'] : ''), false);
        if ($type === 'audio' && \App\Services\AudioReport::autoEnabled()) {
            $this->bot->sendMessage($chat, '🎙 در حال تبدیل گزارش صوتی به گزارش نوشتاری…');
            try {
                @set_time_limit(300);
                $a = \App\Services\AudioReport::process((int)$r['id'], (int)$this->user['id']);
                $this->reply($chat, "📝 پیش‌نویس گزارش (تا بازبینی موقت است):\n\n" . mb_substr((string)$a['summary'], 0, 3000)
                    . ($a['applied'] ? "\n\nبندهای چک‌لیست به‌روزشده: " . implode('، ', array_filter($a['applied'], fn($x) => $x !== 'summary')) : ''), false);
            } catch (\Throwable $e) {
                $this->reply($chat, 'تبدیل صدا انجام نشد: ' . $e->getMessage() . "\nفایل صوتی ذخیره شده است.", false);
            }
        }
    }

    private function textNote(string $chat, string $text): void
    {
        if (!in_array($this->user['role'], ['inspector', 'admin', 'controller'], true)) {
            $this->reply($chat, 'از دکمه‌ها استفاده کنید.');
            return;
        }
        $open = VS::openVisit((int)$this->user['id']);
        if (!$open) {
            $this->reply($chat, 'بازدید بازی ندارید. برای شروع «📍 ثبت حضور» را بزنید.');
            return;
        }
        $v = DB::one('SELECT * FROM visits WHERE id = ?', [$open['id']]);
        $r = VS::addMedia($v, (int)$this->user['id'], 'text', null, null, mb_substr($text, 0, 4000), null, null, $this->bot->platform);
        $this->reply($chat, $r['quarantine'] === 'pending' ? 'یادداشت ثبت شد (قرنطینه).' : 'یادداشت ثبت شد ✔', false);
    }

    private function checklist(string $chat): void
    {
        if (!$this->inspector($chat)) return;
        $open = VS::openVisit((int)$this->user['id']);
        $pid = $open['project_id'] ?? null;
        if ($open) {
            $out=$open['name']."\nنمونه ثبت بند ۱۲ با پیشرفت ۸۰ درصد:\n/check 12 ok 80\nok مطابق، nok مغایرت، na نامرتبط. توضیح را بعد از درصد بنویسید.\n";
            foreach (DB::all('SELECT * FROM visit_checks WHERE visit_id=? ORDER BY id',[$open['id']]) as $c) {
                $out.=$c['id'].' · '.$c['wbs_code'].' '.$c['text'].' ('.$c['result'].")\n";
            }
            $this->pages($chat,$out);
            return;
        }
        $stage = null;
        if ($pid) {
            $p = DB::one('SELECT status FROM projects WHERE id = ?', [$pid]);
            $stage = ['development' => '2', 'site_prep' => '2', 'construction' => '3', 'grid' => '4', 'partial' => '4', 'operating' => '4'][$p['status']] ?? null;
        }
        $items = DB::all('SELECT c.wbs_code, c.text, w.title FROM checklist_items c JOIN wbs_items w ON w.code = c.wbs_code
                          WHERE c.is_active = 1 ' . ($stage ? 'AND c.wbs_code LIKE ?' : '') . ' ORDER BY w.sort_order, c.sort_order', $stage ? [$stage . '.%'] : []);
        $out = ($open ? 'چک‌لیست بازدید ' . $open['name'] : 'چک‌لیست بازدید') . ":\n";
        $last = null;
        foreach ($items as $i) {
            if ($i['wbs_code'] !== $last) { $out .= "\n▪ " . $i['wbs_code'] . ' ' . $i['title'] . "\n"; $last = $i['wbs_code']; }
            $out .= '  ☐ ' . $i['text'] . "\n";
        }
        $out .= "\nبرای هر مورد عکس بفرستید و در توضیح عکس شماره بند را بنویسید. ثبت نتیجه و درصد پیشرفت: " . \App\Core\Config::get('app.url') . '/inspect';
        $this->reply($chat, $out);
    }

    private function plan(string $chat): void
    {
        $rows = DB::all('SELECT vp.planned_date, p.name, p.county FROM visit_plans vp JOIN projects p ON p.id = vp.project_id
                         WHERE vp.inspector_id = ? AND vp.status = "approved" AND vp.planned_date >= ? ORDER BY vp.planned_date LIMIT 40', [$this->user['id'], date('Y-m-d')]);
        if (!$rows) {
            $this->reply($chat, 'برنامه تأییدشده‌ای برای شما ثبت نشده است.');
            return;
        }
        $out = "برنامه بازدیدهای شما:\n";
        foreach ($rows as $r) {
            $out .= '• ' . jweekday($r['planned_date']) . ' ' . fa_digits(\App\Core\Jalali::format($r['planned_date'])) . ' — ' . $r['name'] . ' (' . $r['county'] . ")\n";
        }
        $this->reply($chat, $out);
    }

    private function status(string $chat): void
    {
        $role = $this->user['role'];
        if (in_array($role, ['admin', 'controller', 'employer'], true)) {
            $t = DB::one('SELECT COUNT(*) n, SUM(capacity_mw) cap, SUM(COALESCE(operating_mw,0)) op FROM projects WHERE monitoring_paused=0');
            $red = (int)DB::value('SELECT COUNT(DISTINCT project_id) FROM warnings WHERE resolved_at IS NULL AND level = "red"');
            $yel = (int)DB::value('SELECT COUNT(DISTINCT project_id) FROM warnings WHERE resolved_at IS NULL AND level = "yellow"');
            $f6 = (float)DB::value('SELECT COALESCE(SUM(remaining_mw),0) FROM forecasts WHERE forecast_cod <= ? AND category IN ("certain","likely")', [date('Y-m-d', strtotime('+6 months'))]);
            $q = (int)DB::value('SELECT COUNT(*) FROM documents WHERE status = "submitted"');
            $out = "وضعیت پروژه‌ها (" . fa_digits(\App\Core\Jalali::format(date('Y-m-d'))) . ")\n"
                . 'تعداد نیروگاه: ' . fa_digits($t['n']) . "\n"
                . 'ظرفیت قراردادی: ' . num($t['cap'], 1) . " مگاوات\n"
                . 'در بهره‌برداری: ' . num($t['op'], 1) . " مگاوات\n"
                . 'پیش‌بینی بهره‌برداری ۶ ماه آتی (قطعی و محتمل): ' . num($f6, 1) . " مگاوات\n"
                . 'هشدار قرمز: ' . fa_digits($red) . ' پروژه · زرد: ' . fa_digits($yel) . " پروژه\n"
                . 'مدارک در انتظار بررسی: ' . fa_digits($q) . "\n" . \App\Core\Config::get('app.url');
        } else {
            $rows = $this->plants();
            $out = "وضعیت پروژه‌های شما:\n";
            foreach ($rows as $r) {
                $s = ProgressService::summary((int)$r['id']);
                $out .= '• ' . $r['name'] . ': پیشرفت تأییدشده ' . num($s['actual'], 1) . '٪' . ($s['planned'] !== null ? ' / برنامه ' . num($s['planned'], 1) . '٪' : '') . "\n";
            }
            if (!$rows) $out .= 'پروژه‌ای به شما تخصیص داده نشده است.';
        }
        $this->reply($chat, $out);
    }

    private function askSummary(string $chat): void
    {
        if (!$this->inspector($chat)) return;
        if (!VS::openVisit((int)$this->user['id'])) {
            $this->reply($chat, 'بازدید بازی ندارید.');
            return;
        }
        $this->touch($chat, ['state' => 'await_summary']);
        $this->bot->sendMessage($chat, 'خلاصه مشاهدات بازدید را در یک پیام بنویسید (چه دیدید، پیشرفت، مشکلات):', ['remove_keyboard' => true]);
    }

    private function finish(string $chat, string $text): void
    {
        $open = VS::openVisit((int)$this->user['id']);
        $this->touch($chat, ['state' => null]);
        if (!$open || mb_strlen($text) < 10) {
            $this->reply($chat, $open ? 'خلاصه کوتاه است؛ دوباره «✅ پایان بازدید» را بزنید.' : 'بازدید بازی ندارید.');
            return;
        }
        VS::submit(DB::one('SELECT * FROM visits WHERE id = ?', [$open['id']]), $text);
        $this->reply($chat, 'گزارش بازدید ' . $open['name'] . ' ارسال شد ✔');
    }

    // ---------- applicant: documents and project information (all temporary until reviewed) ----------

    private function data(): array
    {
        return json_decode((string)($this->state['data'] ?? ''), true) ?: [];
    }

    private function go(string $chat, ?string $state, array $data = []): void
    {
        $this->touch($chat, ['state' => $state, 'data' => $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null]);
    }

    private function say(string $chat, string $text): void
    {
        $pid=$this->data()['pid']??null;
        if ($pid && ($p=$this->plant((int)$pid))) $text=$p['name'].' · '.$p['code']."\n".$text;
        foreach (mb_str_split($text,3500) as $page) {
            $this->bot->sendMessage($chat, $page, BotClient::applicantKeyboard((string)($this->state['state'] ?? '')));
        }
    }

    private function myProjects(): array
    {
        return BotAccess::projects((int)$this->user['id']);
    }

    private static function pick(string $text, int $max): ?int
    {
        $n = latin_digits(trim($text));
        return ctype_digit($n) && (int)$n >= 0 && (int)$n <= $max ? (int)$n : null;
    }

    /** Applicant text: menu buttons and the steps of each flow. Returns false when not handled here. */
    private function applicantText(string $chat, string $text): bool
    {
        $st = (string)($this->state['state'] ?? '');
        $d = $this->data();
        if (str_contains($text, 'انصراف') || str_contains($text, 'پایان ارسال')) {
            $this->go($chat, null);
            $this->say($chat, 'تمام شد. همه موارد ارسالی تا بازبینی مشاور موقت هستند.');
            return true;
        }
        if (str_contains($text, 'ارسال مدرک') || $text === '/doc') return $this->startFlow($chat, 'doc');
        if (str_contains($text, 'اطلاعات پروژه') || $text === '/info') return $this->startFlow($chat, 'info');
        if (str_contains($text, 'ارسال برای بررسی')) { $this->submitDoc($chat); return true; }

        if ($st === 'ap_project') {
            $ps = $d['ids'] ?? [];
            $i = self::pick($text, count($ps));
            if (!$i) { $this->say($chat, 'شماره نیروگاه را از فهرست بفرستید.'); return true; }
            $plant = $this->plant((int)$ps[$i-1]);
            return $plant ? $this->afterProject($chat, (string)$d['next'], $plant) : $this->expiredFlow($chat);
        }
        if ($st === 'ap_doc') {
            $i = self::pick($text, count($d['docs'] ?? []));
            if ($i === null) { $this->say($chat, 'شماره مدرک را بفرستید (۰ = مدرک جدید).'); return true; }
            if ($i === 0) return $this->askWbs($chat, (int)$d['pid']);
            return $this->openDoc($chat, (int)$d['docs'][$i - 1]);
        }
        if ($st === 'ap_wbs') {
            $i = self::pick($text, count($d['wbs'] ?? []));
            if (!$i) { $this->say($chat, 'شماره بند را از فهرست بفرستید.'); return true; }
            $this->go($chat, 'ap_title', ['pid' => $d['pid'], 'wbs' => $d['wbs'][$i - 1]]);
            $this->say($chat, 'عنوان مدرک را بنویسید (مثلاً «مجوز محیط زیست»):');
            return true;
        }
        if ($st === 'ap_title') {
            $title = mb_substr(trim($text), 0, 250);
            if (mb_strlen($title) < 3) { $this->say($chat, 'عنوان کوتاه است.'); return true; }
            $w = DB::one('SELECT * FROM wbs_items WHERE code = ?', [$d['wbs']]);
            $id = DB::insert('documents', ['project_id' => $d['pid'], 'wbs_code' => $w['code'], 'category' => in_array($w['evidence_type'], ['paper', 'procurement', 'inspection'], true) ? $w['evidence_type'] : 'paper',
                'title' => $title, 'status' => 'draft', 'created_by' => $this->user['id'], 'created_at' => now_utc()]);
            AuditLog::write('document.create', 'document', $id, ['wbs' => $w['code'], 'title' => $title, 'via' => $this->bot->platform], (int)$this->user['id']);
            return $this->openDoc($chat, $id);
        }
        if ($st === 'ap_files') {
            $doc = DB::one('SELECT * FROM documents WHERE id = ?', [$d['doc']]);
            if (!$doc) { $this->go($chat, null); return false; }
            $rev = \App\Services\DocumentService::draftRevision($doc);
            $pct = latin_digits(preg_replace('/[^\d۰-۹.]/u', '', $text));
            if (preg_match('/(پیشرفت|درصد|٪|%)/u', $text) && is_numeric($pct)) {
                DB::update('document_revisions', ['claimed_progress' => max(0, min(100, (float)$pct))], 'id = ?', [$rev['id']]);
                $this->say($chat, 'درصد پیشرفت ادعایی ' . fa_digits($pct) . '٪ ثبت شد.');
            } elseif ($text !== '') {
                DB::update('document_revisions', ['note' => mb_substr(trim(($rev['note'] ? $rev['note'] . "\n" : '') . $text), 0, 3000)], 'id = ?', [$rev['id']]);
                $this->say($chat, 'توضیح به مدرک افزوده شد.');
            }
            return true;
        }
        if ($st === 'ap_info' && $text !== '') {
            $this->projectItem($chat, (int)$d['pid'], 'text', null, null, mb_substr($text, 0, 4000));
            return true;
        }
        return false;
    }

    private function startFlow(string $chat, string $next): bool
    {
        $ps = $this->myProjects();
        if (!$ps) { $this->go($chat, null); $this->say($chat, 'نیروگاهی به حساب شما متصل نیست؛ با مشاور تماس بگیرید.'); return true; }
        if (count($ps) === 1) return $this->afterProject($chat, $next, $ps[0]);
        $out = "کدام نیروگاه؟ شماره را بفرستید:\n";
        foreach ($ps as $i => $p) $out .= fa_digits($i + 1) . '. ' . $p['name'] . "\n";
        $this->go($chat, 'ap_project', ['next' => $next,'ids'=>array_column($ps,'id')]);
        $this->say($chat, $out);
        return true;
    }

    private function afterProject(string $chat, string $next, array $p): bool
    {
        if ($next === 'info') {
            $this->go($chat, 'ap_info', ['pid' => (int)$p['id']]);
            $this->say($chat, "«{$p['name']}»\nعکس، فیلم، صدا یا متن درباره وضعیت پروژه بفرستید. همه موقت هستند تا مشاور بازبینی کند.\nدر پایان «❌ پایان ارسال» را بزنید.");
            return true;
        }
        $docs = DB::all('SELECT id, title, mdl_code, wbs_code, status FROM documents WHERE project_id = ? AND status IN ("planned","draft","revise","approved_comments") ORDER BY wbs_code, mdl_code, id', [$p['id']]);
        $out = "«{$p['name']}» — شماره مدرک را بفرستید:\n۰. ➕ مدرک جدید\n";
        foreach ($docs as $i => $x) {
            $out .= fa_digits($i + 1) . '. ' . $x['wbs_code'] . ' ' . $x['title'] . ($x['mdl_code'] ? ' (' . $x['mdl_code'] . ')' : '') . ' — ' . (\App\Services\DocumentService::STATUSES[$x['status']] ?? $x['status']) . "\n";
        }
        $this->go($chat, 'ap_doc', ['pid' => (int)$p['id'], 'docs' => array_map('intval', array_column($docs, 'id'))]);
        $this->say($chat, $out);
        return true;
    }

    private function askWbs(string $chat, int $pid): bool
    {
        $ws = DB::all('SELECT code, title FROM wbs_items WHERE is_leaf = 1 AND evidence_type IN ("paper","procurement","design") ORDER BY sort_order');
        $out = "مدرک مربوط به کدام بند است؟ شماره را بفرستید:\n";
        foreach ($ws as $i => $w) $out .= fa_digits($i + 1) . '. ' . $w['code'] . ' ' . $w['title'] . "\n";
        $this->go($chat, 'ap_wbs', ['pid' => $pid, 'wbs' => array_column($ws, 'code')]);
        $this->say($chat, $out);
        return true;
    }

    private function openDoc(string $chat, int $docId): bool
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = ?', [$docId]);
        if (!$doc || !$this->plant((int)$doc['project_id'])) { $this->go($chat, null); $this->say($chat, 'مدرک پیدا نشد.'); return true; }
        $this->go($chat, 'ap_files', ['doc' => $docId,'pid'=>$doc['project_id']]);
        $this->say($chat, "مدرک: {$doc['title']}\nفایل‌های نامه، گزارش، PDF، تصویر یا MSP (MPP/XML) را بفرستید" . ($doc['category'] === 'design' ? ' (فایل اصلی مثل dwg/docx و PDF هر دو لازم است)' : '') . '.'
            . "\nبرای ثبت درصد پیشرفت بنویسید: «پیشرفت ۴۰». هر متن دیگر توضیح مدرک ثبت می‌شود.\nدر پایان «📤 ارسال برای بررسی» را بزنید.");
        return true;
    }

    private function submitDoc(string $chat, ?int $otp=null): void
    {
        $d = $this->data();
        $doc = isset($d['doc']) ? DB::one('SELECT * FROM documents WHERE id = ?', [$d['doc']]) : null;
        if (!$doc || !in_array($this->state['state']??'', ['ap_files','doc_sign'],true)) { $this->say($chat, 'ابتدا «📄 ارسال مدرک» را بزنید و مدرک را انتخاب کنید.'); return; }
        $rev = \App\Services\DocumentService::draftRevision($doc);
        if ($p = \App\Services\DocumentService::submitProblems($doc, $rev)) { $this->say($chat, "هنوز قابل ارسال نیست:\n- " . implode("\n- ", $p)); return; }
        if (!$otp && \App\Services\Otp::enabled()) {
            $this->requestSignature($chat,'doc_sign',$d);
            return;
        }
        \App\Services\DocumentService::submit($doc, $rev, $otp);
        AuditLog::write('document.submit_bot', 'document', (int)$doc['id'], ['platform' => $this->bot->platform, 'chat' => $chat], (int)$this->user['id']);
        $this->go($chat, null);
        $this->say($chat, "مدرک «{$doc['title']}» برای بررسی ارسال شد ✔\nتا بازبینی مشاور، ثبت آن موقت است. نتیجه را از «وضعیت مدارک» در منوی نیروگاه می‌بینید.");
    }

    private function applicantFile(string $chat, string $type, array $file, string $caption, bool $isDoc): void
    {
        $st = (string)($this->state['state'] ?? '');
        if (!in_array($st, ['ap_files', 'ap_info'], true)) {
            $this->say($chat, 'ابتدا «📄 ارسال مدرک» یا «🖼 عکس و اطلاعات پروژه» را بزنید و سپس فایل را بفرستید.');
            return;
        }
        if (($file['file_size'] ?? 0) > 50 * 1024 * 1024) { $this->say($chat, 'حجم فایل بیش از ۵۰ مگابایت است.'); return; }
        $tmp = $this->bot->download((string)$file['file_id']);
        if (!$tmp) { $this->say($chat, 'دریافت فایل ناموفق بود؛ دوباره بفرستید.'); return; }
        $ext = match ($type) { 'photo' => 'jpg', 'video' => 'mp4', 'audio' => 'ogg', default => 'bin' };
        $name = (string)($file['file_name'] ?? ($type . '-' . date('Ymd-His') . '.' . $ext));
        $d = $this->data();
        try {
            if ($st === 'ap_files') {
                $doc = DB::one('SELECT * FROM documents WHERE id = ?', [$d['doc']]);
                $rev = \App\Services\DocumentService::draftRevision($doc);
                $isPdf = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'pdf';
                $kind = $isPdf ? 'pdf' : ($doc['category'] === 'design' && $isDoc ? 'native' : 'attachment');
                $s = \App\Services\FileStore::storeFile($tmp, $name, 'documents/p' . $doc['project_id']);
                DB::insert('document_files', ['revision_id' => $rev['id'], 'kind' => $kind, 'original_name' => $s['name'], 'stored_path' => $s['path'],
                    'size' => $s['size'], 'mime' => $s['mime'], 'sha256' => $s['sha256'], 'uploaded_by' => $this->user['id'], 'created_at' => now_utc()]);
                AuditLog::write('document.file', 'document', (int)$doc['id'], ['rev' => (int)$rev['rev_no'], 'kind' => $kind, 'name' => $s['name'], 'sha256' => $s['sha256'], 'via' => $this->bot->platform], (int)$this->user['id']);
                if ($caption !== '') DB::update('document_revisions', ['note' => mb_substr(trim(($rev['note'] ? $rev['note'] . "\n" : '') . $caption), 0, 3000)], 'id = ?', [$rev['id']]);
                $this->say($chat, 'فایل «' . $s['name'] . '» ثبت شد ✔ (' . ['pdf' => 'PDF', 'native' => 'فایل اصلی', 'attachment' => 'پیوست'][$kind] . ")\nفایل دیگر بفرستید یا «📤 ارسال برای بررسی» را بزنید.");
            } else {
                if ($type === 'file') { @unlink($tmp); $this->say($chat, 'برای فایل‌هایی مثل PDF از «📄 ارسال مدرک» استفاده کنید.'); return; }
                $this->projectItem($chat, (int)$d['pid'], $type, $tmp, $name, $caption !== '' ? $caption : null);
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            $this->say($chat, 'ثبت نشد: ' . $e->getMessage());
        }
    }

    /** A photo/video/audio/text about the project from the applicant: kept pending until the consultant reviews it. */
    private function projectItem(string $chat, int $pid, string $type, ?string $tmp, ?string $name, ?string $text): void
    {
        $pseudo = ['id' => null, 'project_id' => $pid, 'status' => 'quarantined', 'inside' => 0, 'last_loc_at' => null, 'last_lat' => null, 'last_lng' => null];
        $pre = $type === 'photo' && !empty($this->user['photos_prestamped']);
        $r = VS::addMedia($pseudo, (int)$this->user['id'], $type, $tmp, $name, $text, null, null, $this->bot->platform, null, $pre);
        DB::update('visit_media', ['quarantine' => 'pending', 'quarantine_reason' => 'ارسال متقاضی؛ موقت تا بازبینی مشاور'], 'id = ?', [$r['id']]);
        $this->say($chat, VS::MEDIA_LABELS[$type] . ' ثبت شد ✔ (موقت تا بازبینی مشاور)');
    }
}
