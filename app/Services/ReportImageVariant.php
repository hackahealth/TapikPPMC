<?php
declare(strict_types=1);

namespace App\Services;

/** Private derived images. The caller must resolve and verify the original through ReportMediaService first. */
final class ReportImageVariant
{
    private const VERSION = 'v1';
    private const PROFILES = ['preview'=>[960,80], 'print'=>[1280,84]];

    public static function resolve(array $verified, string $kind, string $profile): array
    {
        $source = $verified['path'];
        $original = ['path'=>$source, 'sha256'=>$verified['sha256'], 'mime'=>getimagesize($source)['mime']];
        if ($profile === 'original') return $original;
        if (!isset(self::PROFILES[$profile]) || !in_array($kind,['photo','satellite'],true)) throw new \InvalidArgumentException('invalid report image variant');
        if (!preg_match('/^[a-f0-9]{64}$/D', $verified['sha256'])) throw new \InvalidArgumentException('invalid source digest');
        if (!function_exists('imagecreatefromstring')) return $original;
        [$max, $quality] = self::PROFILES[$profile];
        // Keep satellite map colors, fine lines and labels lossless; photos use JPEG.
        $ext = $kind === 'satellite' ? 'png' : 'jpg';
        $mime = $ext === 'png' ? 'image/png' : 'image/jpeg';
        $dir = APP_ROOT . '/storage/cache/report-images/' . self::VERSION;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return $original;
        $key = $verified['sha256'].'-'.$kind.'-'.$profile;
        $dest = $dir.'/'.$key.'.'.$ext;
        $ready = static function () use ($dest,$mime,$max): ?array {
            if (!is_file($dest) || is_link($dest)) return null;
            $i = @getimagesize($dest);
            if (!$i || $i['mime'] !== $mime || max($i[0],$i[1]) > $max) return null;
            $sha = @hash_file('sha256',$dest);
            return $sha ? ['path'=>$dest,'sha256'=>$sha,'mime'=>$mime] : null;
        };
        if ($cache = $ready()) return $cache;
        $lock = @fopen($dest.'.lock','c');
        if (!$lock) return $original;
        try {
            if (!flock($lock, LOCK_EX)) return $original;
            if ($cache = $ready()) return $cache;
            $info = @getimagesize($source);
            if (!$info || $info[0]<1 || $info[1]<1 || $info[0]*$info[1]>20000000 || filesize($source)>25*1024*1024) return $original;
            // Avoid exhausting shared-host PHP memory with decompressed input and destination buffers.
            $limit = trim((string)ini_get('memory_limit'));
            $units = ['K'=>1024,'M'=>1048576,'G'=>1073741824];
            $bytes = (int)$limit * ($units[strtoupper(substr($limit,-1))] ?? 1);
            if ($bytes > 0 && memory_get_usage(true)+$info[0]*$info[1]*8+$max*$max*8+(int)filesize($source)*2+8*1024*1024 > $bytes) return $original;
            $raw = @file_get_contents($source);
            $im = $raw === false ? false : @imagecreatefromstring($raw);
            unset($raw);
            if (!$im) return $original;
            try {
                $w=imagesx($im); $h=imagesy($im); $ratio=min(1,$max/max($w,$h));
                $nw=max(1,(int)round($w*$ratio)); $nh=max(1,(int)round($h*$ratio));
                $dst=imagecreatetruecolor($nw,$nh);
                if (!$dst) return $original;
                try {
                    imagefill($dst,0,0,imagecolorallocate($dst,255,255,255));
                    if (!imagecopyresampled($dst,$im,0,0,0,0,$nw,$nh,$w,$h)) return $original;
                    $tmp=tempnam($dir,'variant-');
                    if ($tmp===false) return $original;
                    try {
                        $ok=$ext==='png'?imagepng($dst,$tmp,6):imagejpeg($dst,$tmp,$quality);
                        if (!$ok || !filesize($tmp)) return $original;
                        @chmod($tmp,0640);
                        if (!@rename($tmp,$dest)) return $original;
                    } finally { if (is_file($tmp)) @unlink($tmp); }
                } finally { imagedestroy($dst); }
            } finally { imagedestroy($im); }
            return $ready() ?? $original;
        } catch (\Throwable $e) {
            error_log('Report image variant generation failed: '.get_class($e));
            return $original;
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    /** Send only after authentication, current approval, report scope and original hash verification. */
    public static function send(array $file): never
    {
        $etag='"'.$file['sha256'].'"';
        header('Cache-Control: private, no-cache, max-age=0, must-revalidate');
        header('Vary: Cookie, Authorization');
        header('ETag: '.$etag);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        $tags=array_map('trim',explode(',',(string)($_SERVER['HTTP_IF_NONE_MATCH']??'')));
        if (in_array($etag,$tags,true) || in_array('W/'.$etag,$tags,true) || in_array('*',$tags,true)) {
            http_response_code(304); exit;
        }
        header('Content-Type: '.$file['mime']);
        header('Content-Disposition: inline');
        header('Content-Length: '.filesize($file['path']));
        readfile($file['path']); exit;
    }
}
