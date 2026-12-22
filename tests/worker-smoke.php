<?php
declare(strict_types=1);
// The background worker (backend/lib/worker.php, cli/worker.php, cli/account-job.php) in a sandboxed site with isolated
// databases: an ordinary request starts it (also where open_basedir limits the web side), every account gets its own job in its own context (database),
// a second worker leaves without doing anything, a backup's maintenance lock postpones a job, a failed job is recorded
// and does not stop the others, and a release (changed code) replaces the running worker. About 40 seconds.
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $name = 'qsl_worker_' . $suffix;
$base = sys_get_temp_dir() . '/' . $name; $root = $base . '/site'; $server = null; $second = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
const ROOT_TOKEN = 'isolated-test-token';

function http(string $path, ?array $body = null, string $token = ROOT_TOKEN): array {
    global $port;
    $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = $token !== '' ? ['X-Admin-Token: ' . $token] : [];
    if ($body !== null) { $headers[] = 'Content-Type: application/json'; curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body)); }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers]);
    $raw = (string) curl_exec($c); $status = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$status, json_decode($raw, true), $raw];
}
/** [exit code, decoded answer] of one account-job.php run. */
function job(string ...$args): array {
    global $root;
    $process = proc_open([PHP_BINARY, $root . '/backend/cli/account-job.php', ...$args], [['pipe', 'r'], ['pipe', 'w'], ['file', dirname($root) . '/jobs.log', 'a']], $pipes, $root);
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    return [proc_close($process), json_decode(trim((string) $out), true)];
}
function beat(): array { global $root; $data = json_decode((string) @file_get_contents($root . '/backend/cache/worker.json'), true); return is_array($data) ? $data : []; }
function wait_for(callable $ready, float $seconds): bool { $until = microtime(true) + $seconds; while (microtime(true) < $until) { clearstatcache(); if ($ready()) return true; usleep(200000); } return false; }
function process_alive(int $pid): bool {
    if ($pid <= 0) return false;
    if (PHP_OS_FAMILY !== 'Windows') return is_dir('/proc/' . $pid) || (function_exists('posix_kill') && posix_kill($pid, 0));
    return str_contains((string) shell_exec('tasklist /NH /FI "PID eq ' . $pid . '"'), 'php');
}

try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    foreach (['/public/api', '/backend/lib', '/backend/cli', '/backend/cache', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (['public/api', 'backend/lib', 'backend/cli', 'database'] as $dir) foreach (glob(__DIR__ . '/../' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => ROOT_TOKEN, 'admin_username' => 'rootadmin', 'timezone' => 'UTC', 'php_cli' => PHP_BINARY], 'mail' => ['enabled' => false]], true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    // the web side may only open the site's own files and the program that starts the worker (open_basedir), as many hosts have it
    $allowed = implode(PATH_SEPARATOR, array_filter([$base, dirname(PHP_BINARY), PHP_OS_FAMILY === 'Windows' ? (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0' : null]));
    $server = proc_open([PHP_BINARY, '-d', 'open_basedir="' . $allowed . '"', '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $base . '/server.log', 'a'], ['file', $base . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 150 && http('site-features.php')[0] !== 200; $i++) usleep(100000);
    $members = [];
    foreach (['a', 'b'] as $key) {
        check(http('platform.php', ['action' => 'create', 'username' => 'member_' . $key, 'password' => 'FixturePassword!123', 'email' => $key . '@example.test', 'callsign' => 'VR2AB' . strtoupper($key)])[0] === 201, 'Member created');
        $members[$key] = $admin->query("SELECT id FROM `$name`.qsl_platform_users WHERE username='member_$key'")->fetchColumn();
    }
    check(beat() === [], 'No worker yet');

    // ---- one unit of work at a time, each account in its own context
    [$code, $plan] = job('--plan');
    $keys = array_column($plan['jobs'] ?? [], 'key'); sort($keys);
    $expected = ['root:core', $members['a'] . ':core', $members['b'] . ':core']; sort($expected);
    check($code === 0 && $keys === $expected && $plan['keep'] === true, 'Plan: every account: ' . json_encode($keys));
    // an old record of the operation log in both members' accounts: only the account the job runs for is archived
    $old = static fn(string $id): int => (int) $admin->query("SELECT COUNT(*) FROM `qsl_u_$id`.qsl_business_audit WHERE created_at<UTC_TIMESTAMP()-INTERVAL 90 DAY")->fetchColumn();
    foreach ($members as $id) {
        $admin->exec("INSERT INTO `qsl_u_$id`.qsl_audit_retention (log,retention_days,updated_at) VALUES ('business',30,UTC_TIMESTAMP())");
        $admin->exec("INSERT INTO `qsl_u_$id`.qsl_business_audit (actor,entity,action,details,created_at) VALUES ('fixture','settings','settings_widgets','{}',UTC_TIMESTAMP()-INTERVAL 100 DAY)");
    }
    check(job('--account=' . $members['a'], '--job=core')[1]['status'] === 'ok' && $old($members['a']) === 0 && $old($members['b']) === 1, 'Each account in its own database');
    check(job('--account=root', '--job=core')[1]['status'] === 'ok', 'Core work');
    // an account whose job fails: its database is gone
    $admin->exec('DROP DATABASE `qsl_u_' . $members['b'] . '`');
    check(job('--account=' . $members['b'], '--job=core')[0] === 1 && job('--account=root', '--job=../x')[0] === 2 && job()[0] === 2, 'A failure and wrong arguments are told apart');
    require_once $root . '/backend/lib/operations-lock.php';
    $lock = new QslOperationsLock($root, true);
    check(job('--account=root', '--job=core')[0] === 75, 'While a backup runs the job waits');
    unset($lock);

    // ---- a request starts the worker; it runs what is due
    check(http('site.php', null, '')[0] === 200 && wait_for(static fn(): bool => (beat()['state'] ?? '') === 'running', 10), 'Started by an ordinary request');
    $pid = (int) beat()['pid'];
    $second = proc_open([PHP_BINARY, $root . '/backend/cli/worker.php'], [['pipe', 'r'], ['file', $base . '/second.log', 'a'], ['file', $base . '/second.log', 'a']], $secondPipes, $root);
    $results = static fn(): array => json_decode((string) @file_get_contents($root . '/backend/cache/worker-jobs.json'), true) ?: [];
    check(wait_for(static fn(): bool => count($results()) === 3, 30), 'Every due job has run: ' . json_encode(array_keys($results())));
    $done = $results();
    check($done[$members['b'] . ':core']['code'] === 1 && count(array_filter($done, static fn(array $r): bool => $r['code'] === 0 && $r['status'] === 'ok')) === 2, 'The broken job is recorded, the others are done: ' . json_encode($done));
    check(wait_for(static function () use ($second): bool { return !proc_get_status($second)['running']; }, 25) && (int) beat()['pid'] === $pid && process_alive($pid), 'A second worker leaves the first alone');
    $before = (int) beat()['beat'];
    check(http('site.php', null, '')[0] === 200 && (int) beat()['pid'] === $pid, 'Further requests do not start another');

    // ---- a release: the running worker starts the new code and leaves (here the new code only leaves a note)
    file_put_contents($root . '/backend/cli/worker.php', '<?php file_put_contents(__DIR__ . "/../cache/new-worker.txt", (string) getmypid());');
    check(wait_for(static fn(): bool => is_file($root . '/backend/cache/new-worker.txt'), 25), 'The new worker was started');
    check(wait_for(static fn(): bool => !process_alive($pid), 10) && (int) beat()['beat'] >= $before, 'The old worker left');
    echo "PASS: background worker ($checks checks)\n";
} finally {
    if (is_resource($second)) { if (proc_get_status($second)['running']) proc_terminate($second); proc_close($second); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    // a worker left behind by a failed check: only the one this sandbox started (its own heartbeat file names it)
    $left = (int) (beat()['pid'] ?? 0);
    if (process_alive($left)) { if (PHP_OS_FAMILY === 'Windows') shell_exec('taskkill /F /PID ' . $left); elseif (function_exists('posix_kill')) posix_kill($left, 15); }
    try { foreach ($admin->query('SELECT id FROM `' . $name . '`.qsl_platform_users') as $row) if (preg_match('/^[a-f0-9]{32}$/D', $row['id'])) $admin->exec('DROP DATABASE IF EXISTS `qsl_u_' . $row['id'] . '`'); } catch (Throwable) {}
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    if (getenv("KEEP_LOG")) { echo @file_get_contents($base . "/server.log"); echo implode(" ", scandir($root . "/backend/cache")); }
    usleep(300000);
    if (is_dir($base)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($base); }
}
