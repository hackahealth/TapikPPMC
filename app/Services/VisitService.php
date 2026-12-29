<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\Utm;

final class VisitService
{
    public const STATUSES = ['open' => 'در حال بازدید', 'submitted' => 'ارسال‌شده، در انتظار تأیید', 'approved' => 'تأییدشده',
        'quarantined' => 'خارج از محدوده (قرنطینه)', 'rejected' => 'ردشده'];
    public const STATUS_COLORS = ['open' => 'info', 'submitted' => 'warning text-dark', 'approved' => 'success', 'quarantined' => 'danger', 'rejected' => 'dark'];
    public const MEDIA_LABELS = ['photo' => 'عکس', 'video' => 'فیلم', 'audio' => 'صدا', 'text' => 'متن', 'file' => 'پیوست'];

    public static function projectsFor(int $inspectorId): array
    {
        return DB::all("SELECT p.* FROM projects p JOIN project_members m ON m.project_id = p.id WHERE p.monitoring_paused=0 AND m.user_id = ?
                        UNION SELECT p.* FROM projects p JOIN visit_plans vp ON vp.project_id = p.id
                        WHERE p.monitoring_paused=0 AND vp.inspector_id = ? AND vp.status IN ('approved','draft') AND vp.planned_date BETWEEN ? AND ?
                        ORDER BY row_no", [$inspectorId, $inspectorId, date('Y-m-d', strtotime('-7 days')), date('Y-m-d', strtotime('+40 days'))]);
    }

    public static function canInspect(int $inspectorId, int $projectId): bool
    {
        foreach (self::projectsFor($inspectorId) as $p) if ((int)$p['id'] === $projectId) return true;
        return false;
    }

    public static function openVisit(int $inspectorId): ?array
    {
        return DB::one('SELECT v.*, p.code, p.name FROM visits v JOIN projects p ON p.id = v.project_id
                        WHERE v.inspector_id = ? AND v.status IN ("open","quarantined") AND v.checkout_at IS NULL ORDER BY v.id DESC LIMIT 1', [$inspectorId]);
    }

    /** @return array{visit_id:int,inside:bool,distance:?int,message:string} */
    public static function checkin(int $inspectorId, array $project, float $lat, float $lng, ?float $acc, string $source = 'web'): array
    {
        if ($open = self::openVisit($inspectorId)) {
            DB::update('visits', ['checkout_at' => now_utc(), 'status' => $open['status'] === 'open' ? 'submitted' : $open['status']], 'id = ?', [$open['id']]);
        }
        $g = Geo::check($project, $lat, $lng);
        $plan = DB::one('SELECT id FROM visit_plans WHERE project_id = ? AND inspector_id = ? AND status = "approved" AND planned_date=? AND NOT EXISTS (SELECT 1 FROM visits v WHERE v.plan_id=visit_plans.id AND v.status<>"rejected") ORDER BY id LIMIT 1', [$project['id'], $inspectorId, date('Y-m-d')]);
        $id = DB::insert('visits', [
            'project_id' => $project['id'], 'inspector_id' => $inspectorId, 'plan_id' => $plan['id'] ?? null, 'source' => $source,
            'checkin_at' => now_utc(), 'checkin_lat' => $lat, 'checkin_lng' => $lng, 'checkin_accuracy' => $acc,
            'inside' => $g['inside'] ? 1 : 0, 'distance_m' => $g['distance'], 'last_lat' => $lat, 'last_lng' => $lng, 'last_loc_at' => now_utc(),
            'status' => $g['inside'] ? 'open' : 'quarantined', 'created_at' => now_utc(),
        ]);
        foreach (DB::all('SELECT c.* FROM checklist_items c WHERE c.is_active = 1 ORDER BY c.wbs_code, c.sort_order') as $c) {
            DB::insert('visit_checks', ['visit_id' => $id, 'checklist_item_id' => $c['id'], 'wbs_code' => $c['wbs_code'], 'text' => $c['text']]);
        }
        AuditLog::write('visit.checkin', 'visit', $id, ['project' => $project['code'], 'lat' => $lat, 'lng' => $lng, 'acc' => $acc,
            'inside' => $g['inside'], 'distance' => $g['distance'], 'basis' => $g['basis'], 'source' => $source], $inspectorId);
        $msg = $g['inside']
            ? 'حضور شما در محدوده نیروگاه ثبت شد. بازدید شروع شد.'
            : 'موقعیت شما خارج از محدوده نیروگاه است' . ($g['distance'] !== null ? ' (فاصله ' . fa_digits($g['distance']) . ' متر)' : '') . '. مدارک ارسالی تا تأیید مدیر سامانه در قرنطینه می‌ماند.';
        if ($g['basis'] === 'none') {
            $msg = 'موقعیت این نیروگاه هنوز در سامانه ثبت نشده است؛ بازدید در قرنطینه ثبت شد.';
        }
        return ['visit_id' => $id, 'inside' => $g['inside'], 'distance' => $g['distance'], 'message' => $msg];
    }

    public static function updateLocation(array $visit, float $lat, float $lng): void
    {
        DB::update('visits', ['last_lat' => $lat, 'last_lng' => $lng, 'last_loc_at' => now_utc()], 'id = ?', [$visit['id']]);
    }

    /** Store a media item; photos are stamped with server time + UTM. */
    public static function addMedia(array $visit, int $userId, string $type, ?string $tmpPath, ?string $origName, ?string $text, ?float $lat, ?float $lng,
                                    string $source = 'web', ?string $wbs = null, bool $clientStamped = false, ?string $captureTakenAt = null): array
    {
        $project = DB::one('SELECT * FROM projects WHERE id = ?', [$visit['project_id']]);
        $reasons = [];
        // API metadata extracted/declared by a client is evidence to review, not live GPS.
        $claimedCapture = $source === 'api' && ($captureTakenAt !== null || $lat !== null || $lng !== null);
        if ($claimedCapture) $reasons[] = 'تاریخ یا موقعیت اعلامی فایل نیازمند بررسی مدیر است';
        $exif = ($type === 'photo' && $tmpPath) ? ImageStamp::exif($tmpPath) : [];
        if (($lat === null || $lng === null) && isset($exif['lat'])) {
            $lat = $exif['lat'];
            $lng = $exif['lng'];
        }
        if (($lat === null || $lng === null) && $visit['last_loc_at'] && strtotime($visit['last_loc_at'] . ' UTC') > time() - 900) {
            $lat = (float)$visit['last_lat'];
            $lng = (float)$visit['last_lng'];
        }
        $inside = false;
        if ($lat === null || $lng === null) {
            $reasons[] = 'بدون موقعیت مکانی';
        } else {
            $g = Geo::check($project, $lat, $lng);
            $inside = $g['inside'];
            if (!$inside) $reasons[] = 'خارج از محدوده نیروگاه' . ($g['distance'] !== null ? ' (' . $g['distance'] . ' m)' : '');
        }
        if (!empty($exif['taken']) && strtotime($exif['taken']) < time() - 6 * 3600) {
            $reasons[] = 'تاریخ عکس قدیمی است (' . $exif['taken'] . ')';
        }
        if ($visit['status'] === 'quarantined' || !(int)$visit['inside']) {
            $reasons[] = 'حضور بازرس در محدوده تأیید نشده است';
        }
        $uploadedAt = now_utc();
        $takenAt = $captureTakenAt ?? $uploadedAt;
        if ($captureTakenAt !== null && strtotime($captureTakenAt . ' UTC') < time() - 6 * 3600) {
            $reasons[] = 'تاریخ اعلامی فایل قدیمی است';
        }
        $utm = ($lat !== null && $lng !== null) ? Utm::label($lat, $lng) : null;
        $stamped = $clientStamped;
        // photos that already carry the date/UTM watermark of the camera app are kept as they are
        if ($type === 'photo' && $tmpPath && !$clientStamped) {
            $now = date('Y-m-d H:i:s');
            $lines = [
                $project['code'] . '  |  ' . Jalali::format($now, 'Y/m/d H:i:s') . '  (' . date('Y-m-d') . ')',
                'UTM ' . ($utm ?? 'NO LOCATION') . ($lat !== null ? sprintf('  |  %.6f, %.6f', $lat, $lng) : ''),
                ($inside ? 'INSIDE SITE' : 'OUTSIDE / UNVERIFIED') . '  |  Inspector #' . $userId . '  |  ' . strtoupper($source),
            ];
            $stamped = ImageStamp::stamp($tmpPath, $lines, (int)($exif['orientation'] ?? 1));
            if ($stamped) $origName = preg_replace('/\.\w+$/', '', (string)$origName) . '.jpg';
        }
        $stored = null;
        if ($tmpPath) {
            $stored = FileStore::storeFile($tmpPath, $origName ?: ($type . '.bin'), 'visits/p' . $project['id'], is_uploaded_file($tmpPath));
        }
        $q = $reasons ? 'pending' : 'none';
        $id = DB::insert('visit_media', [
            'visit_id' => $visit['id'], 'project_id' => $project['id'], 'user_id' => $userId, 'type' => $type,
            'stored_path' => $stored['path'] ?? null, 'original_name' => $stored['name'] ?? null, 'size' => $stored['size'] ?? null,
            'sha256' => $stored['sha256'] ?? ($text !== null ? hash('sha256', $text) : null), 'body' => $text,
            'lat' => $lat, 'lng' => $lng, 'taken_at' => $takenAt, 'utm' => $utm, 'stamped' => $stamped ? 1 : 0,
            'inside' => $inside ? 1 : 0, 'quarantine' => $q, 'quarantine_reason' => $reasons ? mb_substr(implode('؛ ', $reasons), 0, 250) : null,
            'wbs_code' => $wbs, 'source' => $source, 'created_at' => $uploadedAt,
        ]);
        AuditLog::write('visit.media', 'visit', (int)$visit['id'], ['media' => $id, 'type' => $type, 'sha256' => $stored['sha256'] ?? null,
            'lat' => $lat, 'lng' => $lng, 'inside' => $inside, 'quarantine' => $q, 'source' => $source, 'taken_at' => $takenAt, 'uploaded_at' => $uploadedAt, 'capture_claimed' => $claimedCapture], $userId);
        return ['id' => $id, 'quarantine' => $q, 'reasons' => $reasons, 'utm' => $utm, 'inside' => $inside];
    }

    public const PHOTO_EXT = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'];
    public const VIDEO_EXT = ['mp4', 'mov', 'm4v', 'webm', '3gp', 'mkv', 'avi'];
    public const AUDIO_EXT = ['ogg', 'oga', 'opus', 'mp3', 'm4a', 'aac', 'wav', 'flac', 'amr', 'weba'];

    /** photo|video|audio from file name / MIME, or null when none. */
    public static function mediaKind(string $name, string $mime = ''): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($ext, self::PHOTO_EXT, true) || str_starts_with($mime, 'image/')) return 'photo';
        if (in_array($ext, self::AUDIO_EXT, true) || str_starts_with($mime, 'audio/')) return 'audio';
        if (in_array($ext, self::VIDEO_EXT, true) || str_starts_with($mime, 'video/')) return 'video';
        return null;
    }

    /** Who may add photos/videos to a visit after the fact (panel or API): admin, controller, or the visit's own inspector. */
    public static function canAddMedia(array $visit): bool
    {
        return \App\Core\Auth::is('admin', 'controller') || (int)$visit['inspector_id'] === \App\Core\Auth::id();
    }

    /**
     * Add a photo/video to an existing visit from the panel or the API/MCP (e.g. a file made or picked by an AI model).
     * Same evidence rules as field uploads: stamped with date/UTM, hashed, quarantined unless location is verified.
     * An admin's own upload is approved at once (the admin is the one who would approve it).
     */
    public static function attach(array $visit, int $userId, string $tmp, string $name, ?string $caption, ?float $lat, ?float $lng, ?string $wbs, string $source, ?string $kind = null, bool $prestamped = false, ?string $captureTakenAt = null): array
    {
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($tmp) : '';
        $kind = in_array($kind, ['photo', 'video', 'audio'], true) ? $kind : self::mediaKind($name, $mime);
        if (!$kind) throw new \RuntimeException('فقط عکس، فیلم یا صدا پذیرفته می‌شود: ' . $name);
        $caption = $caption !== null && trim($caption) !== '' ? mb_substr(trim($caption), 0, 2000) : null;
        $r = self::addMedia($visit, $userId, $kind, $tmp, $name, $caption, $lat, $lng, $source, $wbs ?: null, $prestamped && $kind === 'photo', $captureTakenAt);
        // the admin's own upload in the panel is his own review; anything via API/AI or others waits for him
        if ($r['quarantine'] === 'pending' && $source === 'web' && \App\Core\Auth::is('admin')) {
            DB::update('visit_media', ['quarantine' => 'approved', 'decided_by' => $userId, 'decided_at' => now_utc()], 'id = ?', [$r['id']]);
            AuditLog::write('media.approve', 'media', (int)$r['id'], ['note' => 'auto: uploaded by admin', 'reasons' => $r['reasons']], $userId);
            $r['quarantine'] = 'approved';
        }
        return $r + ['type' => $kind];
    }

    /** Photos/videos of a project visible to the current user, newest visit first. */
    public static function gallery(int $projectId, ?string $type = null, ?int $visitId = null): array
    {
        $staff = \App\Core\Auth::is('admin', 'controller');
        $w = 'm.project_id = ? AND m.type IN ("photo","video") AND m.stored_path IS NOT NULL';
        $params = [$projectId];
        if (in_array($type, ['photo', 'video'], true)) { $w .= ' AND m.type = ?'; $params[] = $type; }
        if ($visitId) { $w .= ' AND m.visit_id = ?'; $params[] = $visitId; }
        if (!$staff) {
            $w .= ' AND (m.quarantine IN ("none","approved") OR m.user_id = ?)';
            $params[] = (int)\App\Core\Auth::id();
        }
        if (\App\Core\Auth::is('applicant')) $w .= ' AND (v.status = "approved" OR (m.visit_id IS NULL AND m.user_id = ' . (int)\App\Core\Auth::id() . '))';
        return DB::all("SELECT m.*, v.checkin_at, v.status AS visit_status, u.full_name AS uploader, iu.full_name AS inspector
                        FROM visit_media m LEFT JOIN visits v ON v.id = m.visit_id JOIN users u ON u.id = m.user_id LEFT JOIN users iu ON iu.id = v.inspector_id
                        WHERE $w ORDER BY m.visit_id IS NULL, v.checkin_at DESC, m.visit_id DESC, m.id DESC", $params);
    }

    /**
     * A visit recorded afterwards (panel/API) with no live check-in: location is the one given, else the plant's;
     * presence is not verified, so its files stay in quarantine until an admin approves them.
     */
    public static function createRecorded(array $project, int $inspectorId, string $date, ?float $lat, ?float $lng, string $summary, string $source, int $actor, int $token): int
    {
        return DB::tx(function () use ($project,$inspectorId,$date,$lat,$lng,$summary,$source,$actor,$token) {
            $given=$lat!==null && $lng!==null;
            $lat ??= $project['lat']!==null ? (float)$project['lat'] : 0.0;
            $lng ??= $project['lng']!==null ? (float)$project['lng'] : 0.0;
            $g=$given ? Geo::check($project,$lat,$lng) : ['distance'=>null];
            $at=$date.' 09:00:00';
            // Coordinates supplied by the API do not verify physical presence.
            $id=DB::insert('visits',[
                'project_id'=>$project['id'],'inspector_id'=>$inspectorId,'source'=>$source,
                'checkin_at'=>$at,'checkin_lat'=>$lat,'checkin_lng'=>$lng,'checkin_accuracy'=>null,
                'inside'=>0,'distance_m'=>$g['distance'],'checkout_at'=>$at,'summary'=>$summary!==''?$summary:null,
                'status'=>'quarantined','created_at'=>now_utc(),
            ]);
            foreach (DB::all('SELECT c.* FROM checklist_items c JOIN project_wbs pw ON pw.project_id=? AND pw.wbs_code=c.wbs_code JOIN wbs_items w ON w.code=c.wbs_code AND w.is_leaf=1 WHERE c.is_active=1 ORDER BY c.wbs_code,c.sort_order',[$project['id']]) as $c) {
                DB::insert('visit_checks',['visit_id'=>$id,'checklist_item_id'=>$c['id'],'wbs_code'=>$c['wbs_code'],'text'=>$c['text']]);
            }
            AuditLog::write('visit.recorded','visit',$id,['project'=>$project['code'],'date'=>$date,'coordinates_supplied'=>$given,'inspector_id'=>$inspectorId,'source'=>$source,'token'=>$token],$actor,true);
            return $id;
        });
    }

    public static function submit(array $visit, string $summary): void
    {
        $status = $visit['status'] === 'quarantined' ? 'quarantined' : 'submitted';
        DB::update('visits', ['summary' => $summary, 'checkout_at' => now_utc(), 'status' => $status], 'id = ?', [$visit['id']]);
        if ($visit['plan_id']) DB::update('visit_plans', ['status' => 'done'], 'id = ?', [$visit['plan_id']]);
        AuditLog::write('visit.submit', 'visit', (int)$visit['id'], ['status' => $status]);
        $p = DB::one('SELECT code FROM projects WHERE id = ?', [$visit['project_id']]);
        Notify::role(['controller'], "گزارش بازدید {$p['code']} ارسال شد و منتظر تأیید است.", false);
    }

    public static function review(array $visit, bool $approve, string $note, int $userId): void
    {
        DB::update('visits', ['status' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $userId, 'reviewed_at' => now_utc(), 'review_note' => $note], 'id = ?', [$visit['id']]);
        if ($approve) {
            // approving a quarantined visit approves its pending media too
            DB::run('UPDATE visit_media SET quarantine = "approved", decided_by = ?, decided_at = ? WHERE visit_id = ? AND quarantine = "pending"', [$userId, now_utc(), $visit['id']]);
        }
        AuditLog::write($approve ? 'visit.approve' : 'visit.reject', 'visit', (int)$visit['id'], ['note' => $note]);
        foreach (DB::all('SELECT wbs_code FROM visit_checks WHERE visit_id = ? AND observed_progress IS NOT NULL UNION SELECT wbs_code FROM field_progress_approvals WHERE visit_id = ?', [$visit['id'],$visit['id']]) as $r) {
            ProgressService::recalcWbs((int)$visit['project_id'], $r['wbs_code']);
        }
        ProgressService::snapshot((int)$visit['project_id']);
    }

    public static function decideMedia(int $mediaId, bool $approve, int $userId, string $note = ''): void
    {
        DB::update('visit_media', ['quarantine' => $approve ? 'approved' : 'rejected', 'decided_by' => $userId, 'decided_at' => now_utc()], 'id = ?', [$mediaId]);
        AuditLog::write($approve ? 'media.approve' : 'media.reject', 'media', $mediaId, ['note' => $note]);
    }
}
