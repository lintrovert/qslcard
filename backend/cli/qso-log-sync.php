<?php
declare(strict_types=1);
// Manual / maintenance pull of the main site's authorised Wavelog stations into the local full QSO log.
// Normal periodic pulling is PHP-native (lib/qso-log-scheduler.php, triggered by page requests); this script is optional.
// It only pulls; pushing local QSOs to Wavelog is done manually from the web page.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
try {
    require __DIR__ . '/../lib/bootstrap.php';
} catch (RuntimeException $error) {
    // Backups hold the exclusive maintenance lock; skip this round.
    if ($error->getMessage() === 'QSL_MAINTENANCE_BUSY') exit(0);
    throw $error;
}
require __DIR__ . '/../lib/qso-log-push.php';
$bridge = oqrs_config();
if (empty($bridge['enabled']) || !($bridge['station_ids'] ?? [])) exit(0);
try {
    $stats = qso_log_sync(db(), oqrs_db($bridge), $bridge);
    $stats['plans_retried'] = qso_log_retry_reply_plans(db(), $bridge);
    require_once __DIR__ . '/../lib/wavelog-database.php'; wavelog_database_invalidate($bridge);
    echo json_encode(['status' => 'ok'] + $stats), "\n";
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'QSO_LOG_BUSY') exit(0);
    fwrite(STDERR, json_encode(['status' => 'failed', 'error' => $error->getMessage()], JSON_UNESCAPED_UNICODE) . "\n"); exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, json_encode(['status' => 'failed', 'error' => get_class($error) . ' ' . ($error instanceof PDOException ? (string) $error->getCode() : '')]) . "\n"); exit(1);
}
