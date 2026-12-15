<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\Jalali;

function e(mixed $v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_path(): string
{
    return rtrim((string)Config::get('app.base_path', ''), '/');
}

function url(string $path = ''): string
{
    return base_path() . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    $file = APP_ROOT . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? filemtime($file) : APP_VERSION;
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function redirect(string $path): never
{
    header('Location: ' . (preg_match('~^https?://~', $path) ? $path : url($path)));
    exit;
}

function flash(string $type, string $msg): void
{
    $_SESSION['_flash'][] = [$type, $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

function old(string $key, mixed $default = ''): mixed
{
    return $_SESSION['_old'][$key] ?? $default;
}

function post(string $key, mixed $default = null): mixed
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function query(string $key, mixed $default = null): mixed
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

/** Convert Persian/Arabic digits to Latin. */
function latin_digits(string $s): string
{
    return strtr($s, [
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
        '٫'=>'.', '،'=>',',
    ]);
}

function fa_digits(mixed $s): string
{
    return strtr((string)$s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}

function num(mixed $v, int $dec = 0): string
{
    if ($v === null || $v === '') {
        return '—';
    }
    return fa_digits(number_format((float)$v, $dec, '.', '٬'));
}

function jdate(?string $datetime, string $format = 'Y/m/d'): string
{
    if (!$datetime) {
        return '—';
    }
    return fa_digits(Jalali::format($datetime, $format));
}

/** UTC datetime from DB → local Jalali with time */
function jdatetime(?string $utc): string
{
    if (!$utc) {
        return '—';
    }
    $dt = new DateTime($utc, new DateTimeZone('UTC'));
    $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
    return fa_digits(Jalali::format($dt->format('Y-m-d H:i:s'), 'Y/m/d H:i'));
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function normalize_mobile(?string $m): string
{
    $m = preg_replace('/\D+/', '', latin_digits((string)$m));
    if (str_starts_with($m, '0098')) $m = substr($m, 4);
    if (str_starts_with($m, '98') && strlen($m) === 12) $m = substr($m, 2);
    if (strlen($m) === 10 && $m[0] === '9') $m = '0' . $m;
    return $m;
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function json_out(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function abort(int $code, string $msg = ''): never
{
    http_response_code($code);
    App\Core\View::render('errors/error', ['code' => $code, 'message' => $msg ?: match ($code) {
        403 => 'دسترسی به این بخش برای شما مجاز نیست.',
        404 => 'صفحه موردنظر پیدا نشد.',
        default => 'خطایی رخ داد.',
    }, 'title' => 'خطا ' . $code]);
    exit;
}

function jweekday(string $date): string
{
    return ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'][(int)date('w', strtotime($date))];
}
