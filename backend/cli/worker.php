<?php
declare(strict_types=1);
// The background worker's dispatcher (see backend/lib/worker.php). Started by the site itself; one instance at a time.
// It loads no site code and holds no database connection or maintenance lock: each round it asks account-job.php
// what is due and runs every due job as its own account-job.php process.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
@set_time_limit(0); ignore_user_abort(true);
require __DIR__ . '/../lib/worker.php';
require __DIR__ . '/../lib/cli-process.php';
if (!function_exists('proc_open')) { error_log('Background worker needs proc_open in the PHP command line'); exit(1); }

$dir = qsl_worker_dir();
if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) exit(1);
$lockPath = $dir . '/worker.lock';
$lock = @fopen($lockPath, 'c');
if (!$lock) exit(1);
@chmod($lockPath, 0600);
// a worker replacing itself after a release starts the new one first: wait a little for the old one to let go
$until = microtime(true) + 20;
while (!flock($lock, LOCK_EX | LOCK_NB)) {
    if (microtime(true) > $until) exit(0);   // another worker is running
    usleep(250000);
}

$binary = PHP_BINARY;
$job = __DIR__ . '/account-job.php';
$stamp = qsl_worker_code_stamp();
$started = time();
$plan = null; $planAt = 0;
$statePath = $dir . '/worker-jobs.json';
$last = json_decode((string) @file_get_contents($statePath), true);
if (!is_array($last)) $last = [];
$recent = [];
$beat = static function (string $state) use (&$recent, $started): void {
    qsl_worker_write_status(['pid' => getmypid(), 'beat' => time(), 'started' => $started, 'state' => $state, 'jobs' => array_slice($recent, -20)]);
};
$save = static function () use (&$last, $statePath): void {
    $tmp = $statePath . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($last)) !== false) { @chmod($tmp, 0600); if (!@rename($tmp, $statePath)) @unlink($tmp); }
};
$run = static function (string $key, array $args, int $timeout) use ($binary, $job, $beat, &$last, &$recent, $save): void {
    $t = microtime(true);
    [$code, $out] = qsl_cli_run($binary, $job, $args, $timeout, static fn() => $beat('running'));
    $result = json_decode(trim($out), true);
    if ($code === 75) return;   // a backup holds the maintenance lock: try again next round, nothing recorded
    $entry = ['key' => $key, 'at' => time(), 'ms' => (int) round((microtime(true) - $t) * 1000), 'code' => $code,
        'status' => is_array($result) ? (string) ($result['status'] ?? '') : ($code === -1 ? 'timeout' : 'failed')];
    if (is_array($result) && ($result['error'] ?? '') !== '') $entry['error'] = mb_substr((string) $result['error'], 0, 200);
    $last[$key] = $entry; $recent[] = $entry; $save();
    if ($code !== 0) error_log('Background job ' . $key . ' ended with code ' . $code);
};

$beat('running');
while (true) {
    clearstatcache();
    if (!is_file(__FILE__)) exit(0);   // this copy of the site is gone
    $beat('running');
    if (qsl_worker_code_stamp() !== $stamp) {
        // a release changed the worker's code: start the new one, then let go of the lock and leave
        $beat('restarting');
        qsl_cli_spawn(__FILE__);
        flock($lock, LOCK_UN); fclose($lock);
        exit(0);
    }
    if ($plan === null || time() - $planAt >= QSL_WORKER_PLAN) {
        [$code, $out] = qsl_cli_run($binary, $job, ['--plan'], 120, static fn() => $beat('running'));
        $data = json_decode(trim($out), true);
        if ($code === 0 && is_array($data)) { $plan = $data; $planAt = time(); }
        elseif ($code !== 75) { error_log('Background worker could not read its plan (code ' . $code . ')'); $planAt = time(); }
    }
    if (is_array($plan) && empty($plan['keep'])) {
        // nothing to do: stop; a settings change starts it again
        $beat('off');
        flock($lock, LOCK_UN); fclose($lock);
        exit(0);
    }
    if (is_array($plan)) {
        foreach (($plan['jobs'] ?? []) as $item) {
            if (!is_array($item) || !preg_match('/^(root|[a-f0-9]{32})$/D', (string) ($item['account'] ?? '')) || !preg_match('/^(core|hidden:[a-z0-9][a-z0-9-]{0,40})$/D', (string) ($item['job'] ?? ''))) continue;
            $key = $item['account'] . ':' . $item['job'];
            if ((int) ($last[$key]['at'] ?? 0) > time() - max(60, (int) ($item['every'] ?? 0))) continue;
            $run($key, ['--account=' . $item['account'], '--job=' . $item['job']], max(60, min(3600, (int) ($item['timeout'] ?? 600))));
        }
    }
    for ($i = 0; $i < QSL_WORKER_ROUND; $i++) sleep(1);
}
