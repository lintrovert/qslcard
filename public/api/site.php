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
try{$footer=appearance_settings();}catch(Throwable $e){$footer=[];error_log('Public footer unavailable: '.get_class($e));}
// PHP-native periodic QSO log sync: runs after this response is sent, at most every 10 minutes per account.
// Only needs the Wavelog database bridge (not the API token); the scheduler checks that itself.
require_once __DIR__.'/../../backend/lib/qso-log-scheduler.php';qso_log_schedule_background();
// Optional automatic tracking lookup (off until an API key is configured): at most hourly, after the response.
require_once __DIR__.'/../../backend/lib/tracking.php';tracking_schedule_background();
require_once __DIR__.'/../../backend/lib/visitor-mails.php';visitor_mail_background();
json_response(['data' => ['footer'=>$footer,'authenticated'=>$session, 'site_name' => app_config()['app']['site_name'] ?? 'QSL 卡片寄送管理', 'account_login' => !empty(app_config()['app']['admin_password_hash']), 'mail_enabled' => !empty(app_config()['mail']['enabled']), 'wavelog_available'=>$ready&&$permissions['wavelog'],'requests_available'=>$ready&&$permissions['requests'],'tenant_id'=>$GLOBALS['platform_tenant']['id']??null]]);
