<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\Seeder;

/** Brings the database to the current version (idempotent). Runs automatically after an upgrade upload. */
final class Migrator
{
    /** Column additions for databases created by older versions: [table, column, definition] */
    private const COLUMNS = [
        ['satellite_images', 'report_status', "VARCHAR(16) NOT NULL DEFAULT 'pending'"],
        ['satellite_images', 'report_reviewed_by', 'INT UNSIGNED NULL'],
        ['satellite_images', 'report_reviewed_at', 'DATETIME NULL'],
        ['reports', 'review_assignee_id', 'INT UNSIGNED NULL'],
        ['reports', 'approved_name', 'VARCHAR(150) NULL'],
        ['projects', 'location_approved_at', 'DATETIME NULL'],
        ['projects', 'location_approved_by', 'INT UNSIGNED NULL'],
        ['projects', 'forecast_override_date', 'DATE NULL'],
        ['projects', 'monitoring_paused', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['users', 'telegram_verified', 'VARCHAR(80) NULL'],
        ['users', 'telegram_blocked', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['users', 'bale_verified', 'VARCHAR(80) NULL'],
        ['users', 'bale_blocked', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['wbs_items', 'evidence_hint', 'VARCHAR(500) NULL'],
        ['users', 'photos_prestamped', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['visit_media', 'transcript', 'MEDIUMTEXT NULL'],
        ['visit_media', 'ai_status', 'VARCHAR(10) NULL'],
        ['visit_media', 'ai_error', 'VARCHAR(255) NULL'],
        ['field_progress_approvals', 'source', "VARCHAR(24) NOT NULL DEFAULT 'visit'"],
    ];

    public static function runSchema(\PDO $pdo): void
    {
        $sql = (string)file_get_contents(APP_ROOT . '/install/schema.sql');
        $sql = preg_replace('/^--.*$/m', '', $sql);
        foreach (preg_split('/;\s*$/m', $sql) as $stmt) {
            if (trim($stmt) !== '') {
                $pdo->exec($stmt);
            }
        }
        $mediaType = DB::value("SELECT COLUMN_TYPE FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='visit_media' AND COLUMN_NAME='type'");
        if (!str_contains((string)$mediaType, "'file'")) {
            $pdo->exec("ALTER TABLE visit_media MODIFY type ENUM('photo','video','audio','text','file') NOT NULL");
        }
        // Administrative approvals are allowed without a visit or an API token (web session).
        foreach (['visit_id'=>'INT UNSIGNED NULL','token_id'=>'BIGINT UNSIGNED NULL'] as $name=>$definition) {
            $nullable = DB::value("SELECT IS_NULLABLE FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='field_progress_approvals' AND COLUMN_NAME=?",[$name]);
            if ($nullable === 'NO') $pdo->exec("ALTER TABLE field_progress_approvals MODIFY `$name` $definition");
        }
        foreach (self::COLUMNS as [$t, $c, $def]) {
            $has = (int)DB::value('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
            if (!$has) {
                $pdo->exec("ALTER TABLE `$t` ADD COLUMN `$c` $def");
            }
        }
    }

    public static function upToDate(): bool
    {
        try {
            return Settings::get('schema_version') === APP_VERSION;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function migrate(): void
    {
        $lock = fopen(APP_ROOT . '/storage/tmp/migrate.lock', 'c');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        self::runSchema(DB::pdo());
        Seeder::all();
        Seeder::upgradeReportMediaTemplates();
        Seeder::upgradeReportSatelliteReferences();
        $old = Settings::get('schema_version');
        Settings::set('schema_version', APP_VERSION);
        if ($old && $old !== APP_VERSION) {
            AuditLog::write('system.upgrade', 'system', null, ['from' => $old, 'to' => APP_VERSION]);
        }
        if ($lock) {
            flock($lock, LOCK_UN);
        }
    }
}
