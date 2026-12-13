<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
handle_cors();
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { json_response(['error' => '仅支持 GET。'], 405); }
$session=($_GET['session']??'')==='1';
if ($session) {
    if (admin_request_token()==='') json_response(['error'=>'请先登录管理员账号。'],401);
    require_admin();
}
$permissions=isset($GLOBALS['platform_tenant'])?platform_permissions($GLOBALS['platform_tenant']):['wavelog'=>true,'requests'=>true];
$ready=$GLOBALS['integration_ready']??false;
require_once __DIR__.'/../../backend/lib/appearance.php';
require_once __DIR__.'/../../backend/lib/site-features.php';
try{$siteFeatures=site_features();}catch(Throwable $e){$siteFeatures=array_map(static fn($spec)=>$spec['default'],site_feature_list());error_log('Site features unavailable: '.get_class($e));}
try{$footer=appearance_settings();}catch(Throwable $e){$footer=[];error_log('Public footer unavailable: '.get_class($e));}
// Wavelog sync for visitor pages: runs after this response is sent, about once a minute per account. Signed-in pages
// (they send the admin token) run it through api/sync.php instead, so they can reload what changed.
require_once __DIR__.'/../../backend/lib/qso-log-scheduler.php';qso_log_schedule_background(admin_request_token()!=='');
// Optional automatic tracking lookup (off until an API key is configured): at most hourly, after the response.
require_once __DIR__.'/../../backend/lib/tracking.php';tracking_schedule_background();
require_once __DIR__.'/../../backend/lib/visitor-mails.php';visitor_mail_background();
// Operation log retention: once a day, after the response, records past the period move into the archives.
require_once __DIR__.'/../../backend/lib/audit-archive.php';audit_retention_background();
json_response(['data' => ['footer'=>$footer,'authenticated'=>$session, 'site_name' => app_config()['app']['site_name'] ?? 'QSL 卡片寄送管理', 'account_login' => !empty(app_config()['app']['admin_password_hash']), 'mail_enabled' => !empty(app_config()['mail']['enabled']), 'wavelog_available'=>$ready&&$permissions['wavelog'],'requests_available'=>$ready&&$permissions['requests'],'site_features'=>$siteFeatures,'tenant_id'=>$GLOBALS['platform_tenant']['id']??null]]);
