<?php
declare(strict_types=1);
// PHP-native periodic sync (no cron/systemd): ordinary page requests that hit site.php check a timestamp file;
// at most once per interval per account scope, the sync runs after the response has been sent to the browser.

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
function qso_log_schedule_background(): void {
    try {
        if (PHP_SAPI === 'cli') return;
        if (!empty($GLOBALS['platform_tenant']) && !platform_permissions($GLOBALS['platform_tenant'])['wavelog']) return;
        require_once __DIR__ . '/qso-log.php';
        $bridge = oqrs_config();
        if (empty($bridge['enabled']) || !($bridge['station_ids'] ?? [])) return;
        if (empty($bridge['database']) && (empty($bridge['database_config']) || !is_readable($bridge['database_config']))) return;
        if (!qso_log_claim_slot(dirname(__DIR__, 2), qso_log_scope($bridge))) return;
        register_shutdown_function(static function () use ($bridge): void {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            @set_time_limit(300); ignore_user_abort(true);
            try {
                require_once __DIR__ . '/qso-log-push.php';
                // Writes back offline receipt changes, then pulls; pushing new QSOs to Wavelog is always manual.
                qso_log_sync(db(), oqrs_db($bridge), $bridge);
                qso_log_retry_reply_plans(db(), $bridge);
                require_once __DIR__ . '/wavelog-database.php'; wavelog_database_invalidate($bridge);
            } catch (Throwable $error) {
                if (!($error instanceof InvalidArgumentException && $error->getMessage() === 'QSO_LOG_BUSY')) error_log('Background QSO log sync failed: ' . get_class($error));
            }
        });
    } catch (Throwable $error) { error_log('QSO log scheduling skipped: ' . get_class($error)); }
}
