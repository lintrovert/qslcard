<?php
declare(strict_types=1);
// Wavelog sync for signed-in pages: called when the site opens and about once a minute while a page is open. Runs the
// sync when it is due (or waits for the one already running) and says whether this site's data changed, so the page
// can reload its own data. Pages never wait for Wavelog to show what this site holds.
require __DIR__ . '/../../backend/lib/bootstrap.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => '仅支持 POST。'], 405);
try {
    $permissions = !empty($GLOBALS['platform_tenant']) ? platform_permissions($GLOBALS['platform_tenant']) : ['wavelog' => true, 'requests' => true];
    require_once __DIR__ . '/../../backend/lib/wavelog-sync.php';
    $bridge = oqrs_config();
    if (!$permissions['wavelog'] || !wavelog_sync_ready($bridge)) json_response(['data' => ['enabled' => false, 'changed' => false, 'version' => 0, 'error' => '']]);
    $input = read_json();
    $force = ($input['force'] ?? false) === true;
    // 站点功能 → Wavelog 实时同步 off: no automatic sync (the page stops asking); a refresh the user asked for still runs
    require_once __DIR__ . '/../../backend/lib/site-features.php';
    if (!$force && !site_feature('wavelog_sync')) json_response(['data' => ['enabled' => false, 'paused' => true, 'changed' => false, 'version' => 0, 'error' => '']]);
    $requests = !empty($permissions['requests']) && !empty($GLOBALS['integration_ready']);
    json_response(['data' => ['enabled' => true] + wavelog_sync_now($bridge, $requests, $force)]);
} catch (Throwable $e) {
    error_log('Sync request failed: ' . get_class($e));
    json_response(['error' => '同步暂时无法进行。'], 500);
}
