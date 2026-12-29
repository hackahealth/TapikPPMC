<?php
/**
 * تاپیک — سامانه پایش و کنترل پیشرفت پروژه
 * طراحی و توسعه: یعقوب طیبی
 */
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

use App\Controllers\ApiController;
use App\Controllers\AuthController;
use App\Controllers\BackupController;
use App\Controllers\BotController;
use App\Controllers\BotPanelController;
use App\Controllers\DocumentController;
use App\Controllers\InspectController;
use App\Controllers\ReportController;
use App\Controllers\SatelliteController;
use App\Controllers\ScheduleController;
use App\Controllers\VisitController;
use App\Controllers\VisitPlanController;
use App\Controllers\DashboardController;
use App\Controllers\LogController;
use App\Controllers\MinutesController;
use App\Controllers\ProfileController;
use App\Controllers\ProgressReportController;
use App\Controllers\ProjectController;
use App\Controllers\SettingsController;
use App\Controllers\UpdateController;
use App\Controllers\UserController;
use App\Controllers\WbsController;
use App\Core\Auth;
use App\Core\Router;

Auth::startSession();

$r = new Router();
$r->get('/login', [AuthController::class, 'showLogin']);
$r->post('/login', [AuthController::class, 'login']);
$r->post('/logout', [AuthController::class, 'logout']);

$r->get('/', [DashboardController::class, 'index']);

$r->get('/projects', [ProjectController::class, 'index']);
$r->get('/projects/export', [ProjectController::class, 'export']);
$r->get('/projects/template', [ProjectController::class, 'template']);
$r->get('/projects/import', [ProjectController::class, 'importForm']);
$r->post('/projects/import', [ProjectController::class, 'importPreview']);
$r->post('/projects/import/confirm', [ProjectController::class, 'importConfirm']);
$r->get('/projects/create', [ProjectController::class, 'create']);
$r->post('/projects', [ProjectController::class, 'store']);
$r->get('/projects/{id}', [ProjectController::class, 'show']);
$r->get('/projects/{id}/edit', [ProjectController::class, 'edit']);
$r->post('/projects/{id}', [ProjectController::class, 'update']);
$r->get('/projects/{id}/logo', [ProjectController::class, 'logo']);
$r->post('/projects/{id}/members', [ProjectController::class, 'members']);
$r->post('/projects/{id}/admin-progress', [ProjectController::class, 'approveAdminProgress']);

// documents & MDL
$r->get('/projects/{id}/documents', [DocumentController::class, 'index']);
$r->get('/projects/{id}/documents/create', [DocumentController::class, 'create']);
$r->post('/projects/{id}/documents', [DocumentController::class, 'store']);
$r->post('/projects/{id}/mdl/generate', [DocumentController::class, 'generateMdl']);
$r->get('/projects/{id}/evidence/{wbs}', [DocumentController::class, 'evidence']);
$r->get('/review', [DocumentController::class, 'queue']);
$r->get('/documents/{id}', [DocumentController::class, 'show']);
$r->post('/documents/{id}/upload', [DocumentController::class, 'upload']);
$r->post('/documents/{id}/otp', [DocumentController::class, 'sendOtp']);
$r->post('/documents/{id}/submit', [DocumentController::class, 'submit']);
$r->post('/documents/{id}/review', [DocumentController::class, 'review']);
$r->post('/documents/{id}/comment', [DocumentController::class, 'comment']);
$r->post('/documents/{id}/void', [DocumentController::class, 'void']);
$r->get('/files/{id}', [DocumentController::class, 'file']);

// progress reports (online form / base MSP + evidence)
$r->get('/projects/{id}/progress', [ProgressReportController::class, 'index']);
$r->post('/projects/{id}/progress', [ProgressReportController::class, 'create']);
$r->get('/projects/{id}/msp-template', [ProgressReportController::class, 'mspTemplate']);
$r->get('/progress', [ProgressReportController::class, 'queue']);
$r->get('/progress/{id}', [ProgressReportController::class, 'show']);
$r->post('/progress/{id}/save', [ProgressReportController::class, 'save']);
$r->post('/progress/{id}/msp', [ProgressReportController::class, 'msp']);
$r->post('/progress/{id}/files/{fid}/delete', [ProgressReportController::class, 'deleteFile']);
$r->post('/progress/{id}/otp', [ProgressReportController::class, 'otp']);
$r->post('/progress/{id}/submit', [ProgressReportController::class, 'submit']);
$r->post('/progress/{id}/review', [ProgressReportController::class, 'review']);
$r->get('/progress-files/{id}', [ProgressReportController::class, 'file']);
$r->get('/wbs/msp-base', [ProgressReportController::class, 'baseFile']);
$r->post('/wbs/msp-base', [ProgressReportController::class, 'replaceBase']);

// schedules
$r->get('/projects/{id}/schedule', [ScheduleController::class, 'index']);
$r->get('/projects/{id}/schedule/new', [ScheduleController::class, 'create']);
$r->post('/projects/{id}/schedule/import', [ScheduleController::class, 'import']);
$r->post('/projects/{id}/schedule/import/apply', [ScheduleController::class, 'applyMap']);
$r->post('/projects/{id}/schedule', [ScheduleController::class, 'store']);
$r->get('/projects/{id}/schedule/template', [ScheduleController::class, 'template']);
$r->get('/schedules', [DashboardController::class, 'schedules']);
$r->get('/schedules/{id}', [ScheduleController::class, 'show']);
$r->get('/schedules/{id}/file', [ScheduleController::class, 'file']);
$r->post('/schedules/{id}/otp', [ScheduleController::class, 'otp']);
$r->post('/schedules/{id}/submit', [ScheduleController::class, 'submit']);
$r->post('/schedules/{id}/review', [ScheduleController::class, 'review']);
$r->get('/warnings', [DashboardController::class, 'warnings']);

// field visits
$r->get('/inspect', [InspectController::class, 'home']);
$r->post('/inspect/checkin', [InspectController::class, 'checkin']);
$r->get('/inspect/visit/{id}', [InspectController::class, 'show']);
$r->post('/inspect/visit/{id}/location', [InspectController::class, 'location']);
$r->post('/inspect/visit/{id}/media', [InspectController::class, 'media']);
$r->post('/inspect/visit/{id}/checks', [InspectController::class, 'checks']);
$r->post('/inspect/visit/{id}/rep-otp', [InspectController::class, 'repOtp']);
$r->post('/inspect/visit/{id}/finish', [InspectController::class, 'finish']);
$r->get('/visit-calendar', [BotPanelController::class, 'calendar']);
$r->get('/bot-members', [BotPanelController::class, 'members']);
$r->post('/bot-members', [BotPanelController::class, 'manage']);
$r->get('/visits', [VisitController::class, 'index']);
$r->get('/projects/{id}/visits', [VisitController::class, 'project']);
$r->get('/projects/{id}/gallery', [VisitController::class, 'gallery']);
$r->post('/visits/{id}/upload', [VisitController::class, 'upload']);
$r->post('/media/{id}/transcribe', [VisitController::class, 'transcribe']);
$r->get('/visits/{id}', [VisitController::class, 'show']);
$r->post('/visits/{id}/review', [VisitController::class, 'review']);
$r->get('/minutes/templates', [MinutesController::class, 'templates']);
$r->get('/minutes/templates/{id}', [MinutesController::class, 'edit']);
$r->post('/minutes/templates/{id}', [MinutesController::class, 'save']);
$r->post('/minutes/templates/{id}/activate', [MinutesController::class, 'activate']);
$r->get('/minutes/templates/{id}/export', [MinutesController::class, 'export']);
$r->post('/visits/{id}/minutes', [MinutesController::class, 'fill']);
$r->get('/visits/{id}/minutes', [MinutesController::class, 'printView']);
$r->get('/visits/{id}/minutes.docx', [MinutesController::class, 'docx']);
$r->get('/quarantine', [VisitController::class, 'quarantine']);
$r->get('/media/{id}', [VisitController::class, 'media']);
$r->post('/media/{id}/decide', [VisitController::class, 'decide']);
$r->get('/visit-plans', [VisitPlanController::class, 'index']);
$r->get('/visit-plans/export', [VisitPlanController::class, 'export']);
$r->post('/visit-plans/generate', [VisitPlanController::class, 'generate']);
$r->post('/visit-plans/approve', [VisitPlanController::class, 'approve']);
$r->post('/visit-plans', [VisitPlanController::class, 'store']);
$r->post('/visit-plans/{id}', [VisitPlanController::class, 'update']);

// satellite
$r->get('/projects/{id}/satellite', [SatelliteController::class, 'index']);
$r->post('/projects/{id}/satellite/fetch', [SatelliteController::class, 'fetch']);
$r->post('/projects/{id}/satellite/upload', [SatelliteController::class, 'upload']);
$r->get('/satellite/{id}', [SatelliteController::class, 'image']);
$r->post('/satellite/{id}/report-review', [SatelliteController::class, 'reportReview']);

// reports
$r->get('/reports', [ReportController::class, 'index']);
$r->post('/reports', [ReportController::class, 'store']);
$r->get('/reports/templates', [ReportController::class, 'templates']);
$r->get('/reports/templates/{id}', [ReportController::class, 'editTemplate']);
$r->post('/reports/templates/{id}', [ReportController::class, 'saveTemplate']);
$r->get('/reports/{id}', [ReportController::class, 'show']);
$r->post('/reports/{id}/save', [ReportController::class, 'save']);
$r->post('/reports/{id}/ai', [ReportController::class, 'ai']);
$r->post('/reports/{id}/refresh', [ReportController::class, 'refresh']);
$r->post('/reports/{id}/status', [ReportController::class, 'status']);
$r->get('/reports/{id}/print', [ReportController::class, 'printView']);
$r->get('/reports/{id}/docx', [ReportController::class, 'docx']);
$r->get('/reports/{id}/image/{kind}/{mid}', [ReportController::class, 'image']);

// bots
$r->post('/bot/{platform}/{secret}', [BotController::class, 'webhook']);
$r->post('/profile/bot-unlink', [BotController::class, 'unlink']);
$r->post('/settings/bot-webhook', [BotController::class, 'setWebhook']);

// backups
$r->get('/backups', [BackupController::class, 'index']);
$r->post('/backups', [BackupController::class, 'save']);
$r->post('/backups/run', [BackupController::class, 'run']);
$r->get('/backups/google', [BackupController::class, 'google']);
$r->get('/backups/google/callback', [BackupController::class, 'googleCallback']);
$r->get('/backups/{id}/download', [BackupController::class, 'download']);

// REST API (bearer token) — used by the Cloudflare Worker MCP server
$r->get('/api/openapi.json', [ApiController::class, 'openapi']);
$r->get('/api/v1/me', [ApiController::class, 'me']);
$r->get('/api/v1/projects', [ApiController::class, 'projects']);
$r->get('/api/v1/projects/{id}', [ApiController::class, 'project_']);
$r->get('/api/v1/projects/{id}/progress', [ApiController::class, 'progress']);
$r->post('/api/v1/projects/{id}/field-progress', [ApiController::class, 'approveFieldProgress']);
$r->post('/api/v1/projects/{id}/admin-progress', [ApiController::class, 'approveAdminProgress']);
$r->get('/api/v1/projects/{id}/field-progress', [ApiController::class, 'fieldProgressHistory']);
$r->get('/api/v1/visits/{id}/minutes', [ApiController::class, 'visitMinutes']);
$r->get('/api/v1/visits/{id}/minutes.docx', [ApiController::class, 'visitMinutesDocx']);
$r->get('/api/v1/visits/{id}/minutes.pdf', [ApiController::class, 'visitMinutesPdf']);
$r->get('/api/v1/projects/{id}/documents', [ApiController::class, 'documents']);
$r->get('/api/v1/projects/{id}/visits', [ApiController::class, 'visits']);
$r->post('/api/v1/projects/{id}/visits', [ApiController::class, 'createVisit']);
$r->get('/api/v1/projects/{id}/gallery', [ApiController::class, 'gallery']);
$r->get('/api/v1/visits/{id}', [ApiController::class, 'visit']);
$r->post('/api/v1/visits/{id}/media', [ApiController::class, 'addVisitMedia']);
$r->get('/api/v1/media/{id}', [ApiController::class, 'mediaFile']);
$r->post('/api/v1/media/{id}/transcribe', [ApiController::class, 'transcribe']);
$r->post('/api/v1/visits/{id}/report', [ApiController::class, 'visitReport']);
$r->post('/api/v1/visits/{id}/checks', [ApiController::class, 'setVisitChecks']);
$r->post('/api/v1/visits/{id}/reschedule', [ApiController::class, 'rescheduleVisit']);
$r->post('/api/v1/bot/setup', [ApiController::class, 'botSetup']);
$r->get('/api/v1/warnings', [ApiController::class, 'warnings']);
$r->get('/api/v1/forecast', [ApiController::class, 'forecast']);
$r->get('/api/v1/queue', [ApiController::class, 'queue']);
$r->get('/api/v1/reports', [ApiController::class, 'reports']);
$r->post('/api/v1/reports', [ApiController::class, 'createReport']);
$r->get('/api/v1/reports/{id}', [ApiController::class, 'report']);
$r->post('/api/v1/reports/{id}/sections', [ApiController::class, 'reportSections']);
$r->post('/api/v1/reports/{id}/refresh', [ApiController::class, 'refreshReport']);
$r->post('/api/v1/projects', [ApiController::class, 'upsertProjects']);
$r->post('/api/v1/projects/{id}/wbs', [ApiController::class, 'projectWbs']);
$r->get('/api/v1/pending', [ApiController::class, 'pending']);
$r->get('/api/v1/progress-reports/{id}', [ApiController::class, 'progressReport']);
$r->post('/api/v1/progress-reports/{id}/review', [ApiController::class, 'reviewProgressReport']);
$r->post('/api/v1/documents/{id}/review', [ApiController::class, 'reviewDocument']);
$r->post('/api/v1/schedules/{id}/review', [ApiController::class, 'reviewSchedule']);
$r->post('/api/v1/visits/{id}/review', [ApiController::class, 'reviewVisit']);
$r->post('/api/v1/media/{id}/decide', [ApiController::class, 'decideMedia']);
$r->post('/api/v1/users', [ApiController::class, 'upsertUser']);
$r->post('/api/v1/admin/reset', [ApiController::class, 'resetData']);
$r->post('/api/v1/admin/actions', [ApiController::class, 'connectorAdmin']);
$r->get('/api/v1/settings', [ApiController::class, 'settings']);
$r->get('/api/v1/updates', [ApiController::class, 'checkUpdate']);
$r->post('/api/v1/updates/apply', [ApiController::class, 'applyUpdate']);
$r->post('/api/v1/settings', [ApiController::class, 'updateSettings']);
$r->get('/api/v1/users', [ApiController::class, 'users']);
$r->post('/api/v1/users/{id}/delete', [ApiController::class, 'deleteUser']);
$r->post('/api/v1/projects/{id}/delete', [ApiController::class, 'deleteProject']);

$r->get('/wbs', [WbsController::class, 'index']);

$r->get('/users', [UserController::class, 'index']);
$r->get('/users/create', [UserController::class, 'create']);
$r->post('/users', [UserController::class, 'store']);
$r->get('/users/{id}/edit', [UserController::class, 'edit']);
$r->post('/users/{id}', [UserController::class, 'update']);

$r->get('/settings', [SettingsController::class, 'index']);
$r->post('/settings', [SettingsController::class, 'save']);
$r->get('/settings/sms-credit', [SettingsController::class, 'smsCredit']);
$r->post('/settings/sms-test', [SettingsController::class, 'smsTest']);
$r->post('/settings/ai-test', [SettingsController::class, 'aiTest']);

$r->get('/updates', [UpdateController::class, 'index']);
$r->post('/updates/settings', [UpdateController::class, 'settings']);
$r->post('/updates/check', [UpdateController::class, 'check']);
$r->post('/updates/apply', [UpdateController::class, 'apply']);
$r->post('/updates/rollback', [UpdateController::class, 'rollback']);

$r->get('/log', [LogController::class, 'index']);
$r->post('/log/verify', [LogController::class, 'verify']);

$r->get('/profile', [ProfileController::class, 'show']);
$r->post('/profile/password', [ProfileController::class, 'password']);
$r->post('/profile/prefs', [ProfileController::class, 'prefs']);
$r->post('/profile/tokens', [ProfileController::class, 'createToken']);
$r->post('/profile/tokens/{id}/revoke', [ProfileController::class, 'revokeToken']);

try {
    $r->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
} catch (Throwable $e) {
    error_log((string)$e);
    if (App\Core\Config::get('app.debug')) {
        throw $e;
    }
    abort(500, 'خطای داخلی سامانه. جزئیات در فایل گزارش خطا ثبت شد.');
}
