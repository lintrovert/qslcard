<?php
declare(strict_types=1);
// PHP-native periodic sync (no cron/systemd). Visitor pages that hit site.php start the Wavelog sync
// (backend/lib/wavelog-sync.php) after their response has been sent, about once a minute per account; signed-in pages
// run it themselves through api/sync.php so they can reload what changed. qso_log_claim_slot is the older per-scope
// tick (kept for its callers and tests).

const QSO_LOG_INTERVAL = 600;

/** True when this request claimed the next sync slot (file lock + mtime, so concurrent requests cannot both claim it). */
function qso_log_claim_slot(string $root, string $scope, int $interval = QSO_LOG_INTERVAL): bool {
    $dir = $root . '/backend/cache';
    if (!is_dir($dir) || !is_writable($dir)) return false;
    $path = $dir . '/qso-log-tick-' . substr($scope, 0, 16) . '.txt';
    $handle = @fopen($path, 'c+');
    if (!$handle) return false;
    try {
        if (!flock($handle, LOCK_EX | LOCK_NB)) return false;
        clearstatcache(true, $path);
        $last = (int) trim((string) stream_get_contents($handle));
        if ($last > time() - $interval) return false;
        ftruncate($handle, 0); rewind($handle); fwrite($handle, (string) time()); fflush($handle);
        @chmod($path, 0600);
        return true;
    } finally { flock($handle, LOCK_UN); fclose($handle); }
}

/** Called from site.php. Never throws and never delays the response. */
function qso_log_schedule_background(bool $signedIn = false): void {
    try {
        if (PHP_SAPI === 'cli' || $signedIn) return;
        $permissions = !empty($GLOBALS['platform_tenant']) ? platform_permissions($GLOBALS['platform_tenant']) : ['wavelog' => true, 'requests' => true];
        if (!$permissions['wavelog']) return;
        require_once __DIR__ . '/site-features.php';
        if (!site_feature('wavelog_sync')) return;   // 站点功能: automatic sync paused for the whole site
        require_once __DIR__ . '/wavelog-sync.php';
        $bridge = oqrs_config();
        if (!wavelog_sync_ready($bridge) || !wavelog_sync_claim($bridge, WAVELOG_SYNC_INTERVAL)) return;
        $requests = !empty($permissions['requests']) && !empty($GLOBALS['integration_ready']);
        register_shutdown_function(static function () use ($bridge, $requests): void {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            @set_time_limit(300); ignore_user_abort(true);
            wavelog_sync_run($bridge, $requests);
        });
    } catch (Throwable $error) { error_log('Wavelog sync scheduling skipped: ' . get_class($error)); }
}
