<?php
declare(strict_types=1);
// One unit of the background worker's work (backend/lib/worker.php), each in a fresh process so that every account
// runs in a clean context:
//   php backend/cli/account-job.php --plan                        what is due (system administrator's context)
//   php backend/cli/account-job.php --account=root|<id> --job=core    the account's core periodic work
// Prints one JSON line. Exit 75: a backup holds the maintenance lock (the worker tries again next round).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
@set_time_limit(1800); ignore_user_abort(true);
$plan = false; $account = 'root'; $job = '';
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--plan') $plan = true;
    elseif (preg_match('/^--account=(root|[a-f0-9]{32})$/D', $arg, $m)) $account = $m[1];
    elseif (preg_match('/^--job=(core)$/D', $arg, $m)) $job = $m[1];
    else { fwrite(STDERR, "Invalid argument\n"); exit(2); }
}
if (!$plan && $job === '') { fwrite(STDERR, "Nothing to do\n"); exit(2); }
// a member's context is entered the way a visitor page names its station (platform.php reads ?tenant=)
if ($account !== 'root') $_GET['tenant'] = $account;
try {
    require __DIR__ . '/../lib/bootstrap.php';
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'QSL_MAINTENANCE_BUSY') exit(75);
    error_log('Background job could not start: ' . get_class($error));
    echo json_encode(['status' => 'failed']), "\n"; exit(1);
}
require_once __DIR__ . '/../lib/worker.php';
try {
    echo json_encode($plan ? qsl_worker_plan() : qsl_worker_run_job($job), JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
} catch (Throwable $error) {
    error_log('Background job failed: ' . $job . ' ' . get_class($error));
    echo json_encode(['status' => 'failed', 'error' => get_class($error)]), "\n";
    exit(1);
}
