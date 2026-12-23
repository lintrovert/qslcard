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
$permissions=isset($GLOBALS['platform_tenant'])?platform_permissions($GLOBALS['platform_tenant']):['log'=>true,'requests'=>true];
require_once __DIR__.'/../../backend/lib/appearance.php';
require_once __DIR__.'/../../backend/lib/site-features.php';
try{$siteFeatures=site_features();}catch(Throwable $e){$siteFeatures=array_map(static fn($spec)=>$spec['default'],site_feature_list());error_log('Site features unavailable: '.get_class($e));}
try{$footer=appearance_settings();}catch(Throwable $e){$footer=[];error_log('Public footer unavailable: '.get_class($e));}
// The background worker (periodic work while no page is open) is started by ordinary requests: every page asks for the
// site first. Cheap while it runs (one small file read); starting it happens after the response.
require_once __DIR__.'/../../backend/lib/worker.php';qsl_worker_background();
// Optional automatic tracking lookup (off until an API key is configured): at most hourly, after the response.
require_once __DIR__.'/../../backend/lib/tracking.php';tracking_schedule_background();
require_once __DIR__.'/../../backend/lib/visitor-mails.php';visitor_mail_background();
// Operation log retention: once a day, after the response, records past the period move into the archives.
require_once __DIR__.'/../../backend/lib/audit-archive.php';audit_retention_background();
// what a signed-in account has agreed to (the page asks for what is missing)
$agreement=null;$signedIn=$session||admin_signed_in();
if($signedIn)try{require_once __DIR__.'/../../backend/lib/agreement.php';$agreement=agreement_site_state();}catch(Throwable $e){error_log('Agreement state unavailable: '.get_class($e));}
json_response(['data' => ['footer'=>$footer,'authenticated'=>$session, 'site_name' => app_config()['app']['site_name'] ?? 'QSL 卡片寄送管理', 'account_login' => !empty(app_config()['app']['admin_password_hash']), 'mail_enabled' => !empty(app_config()['mail']['enabled']), 'log_available'=>(bool)$permissions['log'],'requests_available'=>$permissions['log']&&$permissions['requests'],'site_features'=>$siteFeatures,'tenant_id'=>$GLOBALS['platform_tenant']['id']??null]+($signedIn?['agreement'=>$agreement]:[])]);
