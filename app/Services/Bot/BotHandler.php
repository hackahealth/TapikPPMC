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
    private array $state;
    private ?array $user = null;

    public function __construct(private BotClient $bot)
    {
    }

    public function handle(array $update): void
    {
        $msg = $update['message'] ?? $update['edited_message'] ?? null;
        if (!$msg || !isset($msg['chat']['id'])) return;
        if (($msg['chat']['type'] ?? 'private') !== 'private') return;
        $chat = (string)$msg['chat']['id'];
        $this->state = DB::one('SELECT * FROM bot_state WHERE platform = ? AND chat_id = ?', [$this->bot->platform, $chat])
            ?? ['platform' => $this->bot->platform, 'chat_id' => $chat, 'user_id' => null, 'state' => null, 'data' => null];
        $col = $this->bot->platform . '_chat_id';
        $this->user = DB::one("SELECT * FROM users WHERE `$col` = ? AND is_active = 1", [$chat]);
        $text = trim((string)($msg['text'] ?? ''));

        if (str_starts_with($text, '/start')) {
            $this->link($chat, trim(substr($text, 6)));
            return;
        }
        if (!$this->user) {
            $this->reply($chat, "این حساب به سامانه متصل نیست.\nدر سایت به «حساب کاربری» بروید، «کد اتصال ربات» بگیرید و اینجا بفرستید:\n/start کد");
            return;
        }
        $this->touch($chat);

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
            $type = str_starts_with($mime, 'image/') ? 'photo' : (str_starts_with($mime, 'video/') ? 'video' : (str_starts_with($mime, 'audio/') ? 'audio' : null));
            if (!$type) { $this->reply($chat, 'فقط عکس، فیلم، صدا یا متن پذیرفته می‌شود.'); return; }
        }
        if ($file) {
            $this->media($chat, $type, $file, (string)($msg['caption'] ?? ''));
            return;
        }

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

    private function link(string $chat, string $code): void
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', latin_digits($code)));
        $row = $code ? DB::one('SELECT * FROM bot_links WHERE code = ? AND expires_at > ?', [$code, now_utc()]) : null;
        if (!$row) {
            $this->bot->sendMessage($chat, $this->user ? 'سلام ' . $this->user['full_name'] . '، حساب شما متصل است.' : 'کد اتصال نامعتبر یا منقضی است. از سایت کد جدید بگیرید.',
                $this->user ? BotClient::mainKeyboard($this->user['role']) : null);
            return;
        }
        $col = $this->bot->platform . '_chat_id';
        DB::run("UPDATE users SET `$col` = NULL WHERE `$col` = ?", [$chat]);
        DB::run("UPDATE users SET `$col` = ? WHERE id = ?", [$chat, $row['user_id']]);
        DB::run('DELETE FROM bot_links WHERE id = ?', [$row['id']]);
        $this->user = DB::one('SELECT * FROM users WHERE id = ?', [$row['user_id']]);
        AuditLog::write('bot.link', 'user', (int)$row['user_id'], ['platform' => $this->bot->platform], (int)$row['user_id']);
        $this->touch($chat);
        $this->reply($chat, 'سلام ' . $this->user['full_name'] . "، حساب شما به ربات متصل شد.\n"
            . (in_array($this->user['role'], ['inspector', 'admin', 'controller'], true)
                ? "برای شروع بازدید در محل نیروگاه «📍 ثبت حضور» را بزنید (یا Live Location بفرستید). سپس عکس، فیلم، صدا یا متن بفرستید."
                : 'با «📊 وضعیت پروژه‌ها» خلاصه پیشرفت را ببینید.'));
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
        $projects = $this->user['role'] === 'inspector' ? VS::projectsFor((int)$this->user['id']) : DB::all('SELECT * FROM projects');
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
        $r = VS::addMedia($v, (int)$this->user['id'], $type, $tmp, $name, $caption !== '' ? $caption : null, null, null, $this->bot->platform);
        $this->reply($chat, $r['quarantine'] === 'pending'
            ? 'ثبت شد، ولی تا تأیید مدیر در قرنطینه است: ' . implode('، ', $r['reasons']) . "\n(برای ثبت عادی، Live Location را روشن نگه دارید.)"
            : 'ثبت شد ✔ ' . ($r['utm'] ? 'UTM ' . $r['utm'] : ''), false);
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
            $t = DB::one('SELECT COUNT(*) n, SUM(capacity_mw) cap, SUM(COALESCE(operating_mw,0)) op FROM projects');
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
            $rows = DB::all('SELECT p.id, p.name FROM projects p JOIN project_members m ON m.project_id = p.id WHERE m.user_id = ?', [$this->user['id']]);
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
}
