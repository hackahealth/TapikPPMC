<?php
declare(strict_types=1);

namespace App\Services;

/** Stores evidence files outside the web root, named by content hash; never overwritten or deleted. */
final class FileStore
{
    public const MAX_MB_DEFAULT = 200;

    public const BLOCKED_EXT = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'phps', 'cgi', 'pl', 'asp', 'aspx', 'jsp', 'sh', 'exe', 'bat', 'cmd', 'com', 'htaccess', 'htm', 'html', 'svg', 'js'];

    public static function root(): string
    {
        return APP_ROOT . '/storage/uploads';
    }

    public static function path(string $rel): string
    {
        if (str_contains($rel, '..')) {
            throw new \RuntimeException('Invalid path');
        }
        return self::root() . '/' . $rel;
    }

    /** Store an uploaded file. @return array{path:string,sha256:string,size:int,mime:string,name:string} */
    public static function storeUpload(array $f, string $folder): array
    {
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException(match ($f['error'] ?? 4) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم فایل بیش از حد مجاز هاست است.',
                UPLOAD_ERR_NO_FILE => 'فایلی انتخاب نشده است.',
                default => 'بارگذاری فایل ناموفق بود.',
            });
        }
        return self::storeFile($f['tmp_name'], (string)$f['name'], $folder, true);
    }

    public static function storeFile(string $tmp, string $name, string $folder, bool $uploaded = false): array
    {
        $name = self::cleanName($name);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($ext, self::BLOCKED_EXT, true)) {
            throw new \RuntimeException('نوع فایل مجاز نیست: ' . $ext);
        }
        $size = (int)filesize($tmp);
        if ($size > self::MAX_MB_DEFAULT * 1024 * 1024) {
            throw new \RuntimeException('حجم فایل بیش از ' . self::MAX_MB_DEFAULT . ' مگابایت است.');
        }
        $sha = hash_file('sha256', $tmp);
        $dir = trim($folder, '/') . '/' . gmdate('Y/m');
        @mkdir(self::root() . '/' . $dir, 0755, true);
        $rel = $dir . '/' . substr($sha, 0, 16) . '-' . bin2hex(random_bytes(4)) . ($ext !== '' ? '.' . $ext : '');
        $dest = self::root() . '/' . $rel;
        $ok = $uploaded ? move_uploaded_file($tmp, $dest) : (rename($tmp, $dest) || copy($tmp, $dest));
        if (!$ok) {
            throw new \RuntimeException('ذخیره فایل ناموفق بود. دسترسی پوشه storage را بررسی کنید.');
        }
        @chmod($dest, 0644);
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($dest) : 'application/octet-stream';
        return ['path' => $rel, 'sha256' => $sha, 'size' => $size, 'mime' => $mime, 'name' => $name];
    }

    public static function storeBytes(string $bytes, string $name, string $folder): array
    {
        $tmp = tempnam(APP_ROOT . '/storage/tmp', 'up');
        file_put_contents($tmp, $bytes);
        return self::storeFile($tmp, $name, $folder);
    }

    public static function cleanName(string $n): string
    {
        $n = preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/u', '_', basename($n));
        return mb_substr($n !== '' ? $n : 'file', -150);
    }

    /** Shared integrity check for REST and direct MCP; do not expose stored paths. */
    public static function verifiedFile(string $rel, ?string $expectedSha = null): array
    {
        $p = self::path($rel);
        if (!is_file($p)) throw new \OutOfBoundsException('file_not_found');
        if ($expectedSha !== null && !hash_equals($expectedSha, (string)hash_file('sha256', $p))) {
            \App\Core\AuditLog::write('file.tamper', 'file', null, ['path' => $rel]);
            throw new \DomainException('file_tamper');
        }
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($p) : 'application/octet-stream';
        if (in_array($mime, ['text/html', 'image/svg+xml', 'application/javascript', 'text/javascript'], true)) $mime = 'application/octet-stream';
        return [$p, $mime];
    }

    /** Send a stored file after re-checking its hash. */
    public static function send(string $rel, string $downloadName, ?string $expectedSha = null, bool $inline = false): never
    {
        try {
            [$p, $mime] = self::verifiedFile($rel, $expectedSha);
        } catch (\OutOfBoundsException) { abort(404, 'فایل پیدا نشد.'); }
          catch (\DomainException) { abort(409, 'هشدار: هش فایل با مقدار ثبت‌شده مطابقت ندارد؛ فایل پس از بارگذاری تغییر کرده است.'); }
        if ($mime === 'application/octet-stream') $inline = false;
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'");
        header('Content-Length: ' . filesize($p));
        header(($inline ? 'Content-Disposition: inline' : 'Content-Disposition: attachment') . "; filename=\"file\"; filename*=UTF-8''" . rawurlencode($downloadName));
        header('Cache-Control: private, max-age=3600');
        $fh = fopen($p, 'rb');
        fpassthru($fh);
        exit;
    }
}
