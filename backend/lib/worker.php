<?php
declare(strict_types=1);
// The background worker: a PHP command-line process the site starts by itself (no cron, systemd or other system
// controller) so that periodic work is done even while nobody has a page open: per account, due visitor mails, tracking
// look-ups and the operation log's archiving (the 'core' job).
//
//   - Any request (site.php, the widgets) calls qsl_worker_ensure(): when the worker's heartbeat file is older
//     than QSL_WORKER_STALE seconds it starts backend/cli/worker.php through lib/cli-process.php. One instance at a time
//     (an exclusive lock); after a server or PHP restart the next request starts it again.
//   - The worker (cli/worker.php) is only a dispatcher: every QSL_WORKER_ROUND seconds it writes its heartbeat, asks
//     cli/account-job.php --plan what is due (site settings, accounts) and runs each due job as a separate
//     `cli/account-job.php` process, so every account works in a fresh, clean context and holds the maintenance lock
//     only while it works (a backup is never blocked for long; while one runs the job just waits for the next round).
//   - It replaces itself when its own code changes (a release), so it keeps running without any visitor. Pages still
//     do the same work after their response (site.php) where the worker cannot be started.

const QSL_WORKER_ROUND = 15;     // seconds between rounds
const QSL_WORKER_STALE = 90;     // a heartbeat older than this: the worker is gone
const QSL_WORKER_PLAN = 60;      // seconds between reading the plan (settings and accounts)
const QSL_WORKER_CORE = 300;     // seconds between an account's core job

function qsl_worker_dir(): string { return dirname(__DIR__) . '/cache'; }
function qsl_worker_beat_path(): string { return qsl_worker_dir() . '/worker.json'; }

/** The heartbeat file: {pid, beat, started, state: running | off | restarting | stopped, jobs: recent results}. */
function qsl_worker_status(): array
{
    $raw = @file_get_contents(qsl_worker_beat_path());
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data + ['state' => 'stopped', 'beat' => 0] : ['state' => 'stopped', 'beat' => 0];
}

function qsl_worker_write_status(array $status): void
{
    $dir = qsl_worker_dir();
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $tmp = qsl_worker_beat_path() . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($status, JSON_UNESCAPED_UNICODE)) !== false) {
        @chmod($tmp, 0600);
        if (!@rename($tmp, qsl_worker_beat_path())) @unlink($tmp);
    }
}

/** True while a worker is running (fresh heartbeat). */
function qsl_worker_alive(): bool
{
    $status = qsl_worker_status();
    return in_array($status['state'], ['running', 'restarting'], true) && (int) $status['beat'] > time() - QSL_WORKER_STALE;
}

/**
 * Starts the worker when it is not running. Cheap (one small file read) and never throws: called by ordinary requests.
 * $force: settings just changed (a worker that stopped because nothing was to be done may be needed again).
 */
function qsl_worker_ensure(bool $force = false): void
{
    try {
        if (PHP_SAPI === 'cli' || qsl_worker_alive()) return;
        $status = qsl_worker_status();
        // stopped on purpose (nothing to do): look again only every 10 minutes, or at once after a settings change
        if (!$force && $status['state'] === 'off' && (int) $status['beat'] > time() - 600) return;
        $marker = qsl_worker_dir() . '/worker-start.json';
        $last = (int) @filemtime($marker);
        if (!$force && $last > time() - 30) return;   // one start attempt per 30 s across all requests
        if (!is_dir(qsl_worker_dir())) @mkdir(qsl_worker_dir(), 0700, true);
        @file_put_contents($marker, (string) time()); @chmod($marker, 0600);
        require_once __DIR__ . '/cli-process.php';
        if (!qsl_cli_spawn(dirname(__DIR__) . '/cli/worker.php')) error_log('Background worker could not be started (PHP CLI or proc_open unavailable); pages keep doing the periodic work instead');
    } catch (Throwable $error) { error_log('Background worker start skipped: ' . get_class($error)); }
}

/** For site.php: qsl_worker_ensure() after the response, so starting the worker never delays a page. */
function qsl_worker_background(): void
{
    if (PHP_SAPI === 'cli' || qsl_worker_alive()) return;
    register_shutdown_function(static function (): void {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        qsl_worker_ensure();
    });
}

/** The worker's own code (a change means a release: the worker replaces itself). */
function qsl_worker_code_stamp(): string
{
    $files = [dirname(__DIR__) . '/cli/worker.php', __FILE__, __DIR__ . '/cli-process.php'];
    clearstatcache();
    return implode(':', array_map(static fn(string $f): string => (string) @filemtime($f) . '/' . (string) @filesize($f), $files));
}

/** This site ('root') and every active member. */
function qsl_worker_accounts(): array
{
    $accounts = ['root'];
    if (function_exists('platform_db') && isset($GLOBALS['platform_root_config'])) {
        try {
            foreach (platform_db()->query("SELECT id FROM qsl_platform_users WHERE status='active' AND database_name IS NOT NULL ORDER BY created_at,id") as $user) {
                if (!preg_match('/^[a-f0-9]{32}$/D', (string) $user['id'])) continue;
                $accounts[] = $user['id'];
            }
        } catch (PDOException $error) { if (!in_array($error->getCode(), ['42S02', '42S22'], true)) throw $error; }
    }
    return $accounts;
}

/**
 * What is due, read in the system administrator's context (cli/account-job.php --plan): the jobs with the account each
 * runs for, seconds between runs and its time limit. Every account has the core job.
 */
function qsl_worker_plan(): array
{
    $jobs = [];
    foreach (qsl_worker_accounts() as $account) $jobs[] = ['key' => $account . ':core', 'account' => $account, 'job' => 'core', 'every' => QSL_WORKER_CORE, 'timeout' => 600];
    return ['jobs' => $jobs, 'keep' => true];
}

/** True at most once per $seconds for this account and task (shared with the page's own after-response run). */
function qsl_worker_tick(string $task, int $seconds): bool
{
    $dir = qsl_worker_dir();
    if (!is_dir($dir) || !is_writable($dir)) return false;
    $path = $dir . '/' . $task . '-tick-' . substr(hash('sha256', (string) (app_config()['db']['database'] ?? '')), 0, 16) . '.txt';
    $handle = @fopen($path, 'c+'); if (!$handle) return false;
    try {
        if (!flock($handle, LOCK_EX | LOCK_NB)) return false;
        clearstatcache(true, $path);
        if ((int) trim((string) stream_get_contents($handle)) > time() - $seconds) return false;
        ftruncate($handle, 0); rewind($handle); fwrite($handle, (string) time()); fflush($handle); @chmod($path, 0600);
        return true;
    } finally { flock($handle, LOCK_UN); fclose($handle); }
}

/** The core job of the current account: due visitor mails, scheduled tracking look-ups, the operation log's archiving. */
function qsl_worker_core(): array
{
    $pdo = db(); $done = [];
    $permissions = !empty($GLOBALS['platform_tenant']) ? platform_permissions($GLOBALS['platform_tenant']) : ['cards' => true];
    if (!empty(app_config()['mail']['enabled'])) {
        require_once __DIR__ . '/visitor-mails.php';
        try { $done['mails'] = visitor_mail_run_due($pdo); } catch (Throwable $error) { error_log('Background visitor mails failed: ' . get_class($error)); }
    }
    if (!empty($permissions['cards']) && qsl_worker_tick('tracking', 3600)) {
        require_once __DIR__ . '/tracking.php';
        try {
            $settings = tracking_settings($pdo);
            if ($settings['provider'] !== 'none' && $settings['auto_query'] && agreement_background_allowed($pdo)) { $ids = tracking_due($pdo, $settings['interval_hours']); foreach ($ids as $id) tracking_refresh($pdo, $id); $done['tracking'] = count($ids); }
        } catch (Throwable $error) { error_log('Background tracking lookup failed: ' . get_class($error)); }
    }
    if (qsl_worker_tick('audit', 86400)) {
        require_once __DIR__ . '/audit-archive.php';
        try { audit_archive_run($pdo, 'business'); $done['archive'] = true; } catch (Throwable $error) { error_log('Business log archive failed: ' . get_class($error)); }
        if (empty($GLOBALS['platform_tenant'])) {
            try { audit_archive_run(platform_db(), 'platform'); } catch (Throwable $error) { error_log('Platform log archive failed: ' . get_class($error)); }
        }
    }
    return ['status' => 'ok'] + $done;
}

/** One job in the current account's context (cli/account-job.php). */
function qsl_worker_run_job(string $job): array
{
    if ($job === 'core') return qsl_worker_core();
    throw new InvalidArgumentException('Unknown job');
}

/** For 系统设置 (and tests): whether the worker runs, its last heartbeat and the recent job results. */
function qsl_worker_public_status(): array
{
    $status = qsl_worker_status();
    return ['running' => qsl_worker_alive(), 'state' => (string) $status['state'], 'beat' => (int) $status['beat'] ? gmdate('Y-m-d\TH:i:s\Z', (int) $status['beat']) : null,
        'jobs' => is_array($status['jobs'] ?? null) ? $status['jobs'] : []];
}
