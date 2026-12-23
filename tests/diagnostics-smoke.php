<?php
declare(strict_types=1);
// 系统设置 → 诊断 over HTTP (sandboxed site, isolated databases): the system administrator only; every section answers;
// what is wrong is reported as such (unlocked installer, no country file, a QSO without its station, late and failed
// mails, a failed job, a failed backup check, an unfinished database structure) and goes back to fine once put right;
// no password, key or path is ever shown;
// clearing the cache deletes only cached copies; every text shown is in the translation catalog.
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $name = 'qsl_diagnostics_' . $suffix;
$base = sys_get_temp_dir() . '/' . $name; $root = $base . '/site'; $server = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
const ROOT_TOKEN = 'isolated-test-token';
const MAIL_SECRET = 'mail-secret-7731';

function http(string $path, ?array $body = null, string $token = ROOT_TOKEN, ?string $method = null): array {
    global $port;
    $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = $token !== '' ? ['X-Admin-Token: ' . $token] : [];
    if ($body !== null) { $headers[] = 'Content-Type: application/json'; curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body)); }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers]);
    if ($method !== null) curl_setopt($c, CURLOPT_CUSTOMREQUEST, $method);
    $raw = (string) curl_exec($c); $status = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$status, json_decode($raw, true), $raw];
}
function report(): array { global $last; $last = http('diagnostics.php'); check($last[0] === 200, 'Report: ' . $last[2]); return $last[1]['data']; }
/** One line of a report by its label. */
function line(array $report, string $label): ?array { foreach ($report['sections'] as $section) foreach ($section['items'] as $item) if ($item['label'] === $label) return $item; return null; }
function state(array $report, string $label): string { return line($report, $label)['state'] ?? 'absent'; }

try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    foreach (['/public/api', '/backend/lib', '/backend/data', '/backend/cache', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    mkdir($base . '/backups', 0700);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (['public/api', 'backend/lib', 'backend/data', 'database'] as $dir) foreach (glob(__DIR__ . '/../' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => ROOT_TOKEN, 'admin_username' => 'rootadmin', 'timezone' => 'UTC'], 'backup' => ['directory' => $base . '/backups'],
        'mail' => ['enabled' => false, 'transport' => 'smtp', 'host' => 'smtp.site.example', 'username' => 'site@site.example', 'password' => MAIL_SECRET]], true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $base . '/server.log', 'a'], ['file', $base . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 150 && http('site-features.php')[0] !== 200; $i++) usleep(100000);
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, $opts);
    require __DIR__ . '/log-fixture.php'; require_once __DIR__ . '/../backend/lib/schema.php';

    // ---- who may look
    check(http('diagnostics.php', null, '')[0] === 401 && http('diagnostics.php', ['action' => 'clear_cache'], '', 'POST')[0] === 401, 'Signed out: refused');
    check(http('platform.php', ['action' => 'create', 'username' => 'member_a', 'password' => 'FixturePassword!123', 'email' => 'a@example.test', 'callsign' => 'VR2ABC'], ROOT_TOKEN, 'POST')[0] === 201, 'Member created');
    $member = http('auth.php', ['username' => 'member_a', 'password' => 'FixturePassword!123'], '', 'POST')[1]['data']['token'] ?? '';
    check($member !== '' && http('diagnostics.php', null, $member)[0] === 403 && http('diagnostics.php', ['action' => 'clear_cache'], $member, 'POST')[0] === 403, 'Members: refused');
    check(http('diagnostics.php', null, ROOT_TOKEN, 'PUT')[0] === 405 && http('diagnostics.php', ['action' => 'format'], ROOT_TOKEN, 'POST')[0] === 422, 'Unknown requests refused');

    // ---- an installation with problems
    fixture_station($pdo, 1, 'BA1TEST'); fixture_qso($pdo, 1, 1, 'JA1ABC', '2026-12-01 10:00', '20m', 'FT8'); fixture_qso($pdo, 2, 7, 'JA1ABD', '2026-12-01 10:05', '20m', 'FT8');
    $pdo->exec("INSERT INTO qsl_mail_jobs (kind,target,due_at,status,created_at) VALUES ('shipping','card:1',UTC_TIMESTAMP()-INTERVAL 2 HOUR,'pending',UTC_TIMESTAMP()),('shipping','card:2',UTC_TIMESTAMP()+INTERVAL 1 DAY,'pending',UTC_TIMESTAMP())");
    $pdo->exec("INSERT INTO qsl_mail_log (kind,target,email,status,error,created_at) VALUES ('shipping','card:1','visitor@example.test','failed','smtp',UTC_TIMESTAMP()),('shipping','card:1','visitor@example.test','failed','smtp',UTC_TIMESTAMP()-INTERVAL 40 DAY)");
    file_put_contents($root . '/backend/cache/worker-jobs.json', json_encode(['root:core' => ['key' => 'root:core', 'at' => time() - 60, 'code' => 0, 'status' => 'ok'],
        str_repeat('ab', 16) . ':core' => ['key' => str_repeat('ab', 16) . ':core', 'at' => time() - 90, 'code' => 1, 'status' => 'failed', 'error' => 'PDOException'], 'old:core' => ['key' => 'old:core', 'at' => time() - 30 * 86400, 'code' => 1, 'status' => 'failed']]));
    rename($root . '/backend/data/cty.csv', $base . '/cty.csv');
    $report = report();
    check(array_column($report['sections'], 'key') === ['site', 'server', 'extensions', 'settings', 'files', 'worker', 'mail', 'log'], 'Sections in order: ' . json_encode(array_column($report['sections'], 'key')));
    foreach ($report['sections'] as $section) foreach ($section['items'] as $item) check(is_string($item['label']) && is_string($item['value']) && in_array($item['state'], ['ok', 'info', 'warn', 'error'], true) && ($item['value'] !== '' || isset($item['time'])), 'Complete line: ' . json_encode($item, JSON_UNESCAPED_UNICODE));
    foreach (['安装入口' => 'error', 'DXCC 国家文件' => 'error', '数据备份' => 'warn', '未归属台站的 QSO' => 'warn', '等待发送的访客邮件' => 'warn', '近 30 天发送失败' => 'warn', '定时任务' => 'warn', '发信服务器' => 'info',
        '数据库结构' => 'ok', '缓存目录' => 'ok', '加密密钥' => 'ok', 'pdo_mysql' => 'ok', '台站' => 'ok'] as $label => $state) check(state($report, $label) === $state, $label . ' → ' . $state . ': ' . json_encode(line($report, $label), JSON_UNESCAPED_UNICODE));
    check(line($report, 'QSO')['args'] === [2] && line($report, '成员账号')['args'] === [1] && line($report, '未归属台站的 QSO')['args'] === [1] && line($report, '等待发送的访客邮件')['args'] === [2] && line($report, '等待发送的访客邮件')['hint_args'] === [1] && line($report, '近 30 天发送失败')['args'] === [1], 'Counts');
    check(line($report, '定时任务')['args'] === [2, 1] && (line($report, '…abababab:core')['hint'] ?? '') === 'PDOException', 'The failed job is named, week-old results are left out: ' . json_encode($report['sections'][5], JSON_UNESCAPED_UNICODE));
    $states = array_merge(...array_map(static fn(array $s): array => array_column($s['items'], 'state'), $report['sections']));
    check($report['counts'] === ['error' => count(array_keys($states, 'error', true)), 'warn' => count(array_keys($states, 'warn', true))] && $report['counts']['error'] >= 2, 'Counts of findings');
    foreach ([MAIL_SECRET, ROOT_TOKEN, 'smtp.site.example', 'visitor@example.test', $name, basename($base), str_replace('/', '\\/', $root)] as $private) check(!str_contains($last[2], $private), 'Nothing private in the answer: ' . $private);

    // ---- a structure change waiting (seen before the next schema pass)
    $pdo->exec('DROP INDEX idx_eqsl_proofs_created ON qsl_eqsl_proofs');
    check(state(report(), '数据库结构') === 'warn', 'A missing index is reported');
    $pdo->exec('ALTER TABLE qsl_eqsl_proofs ADD INDEX idx_eqsl_proofs_created (' . qsl_schema_indexes()['idx_eqsl_proofs_created'][1] . ')');

    // ---- put right
    rename($base . '/cty.csv', $root . '/backend/data/cty.csv'); touch($root . '/backend/data/cty.csv', time() - 400 * 86400);
    file_put_contents($root . '/backend/install.lock', "fixture\n");
    $pdo->exec('UPDATE qsl_log_qsos SET station_id=1'); $pdo->exec('DELETE FROM qsl_mail_jobs'); $pdo->exec('DELETE FROM qsl_mail_log');
    unlink($root . '/backend/cache/worker-jobs.json');
    file_put_contents($root . '/backend/cache/worker.json', json_encode(['pid' => 1, 'beat' => time(), 'state' => 'running', 'jobs' => []]));
    $file = $base . '/backups/qsl-20261201-000000-abcdef.qslbackup'; file_put_contents($file, 'x'); file_put_contents($file . '.json', json_encode(['verify_ok' => false]));
    $report = report();
    check(state($report, 'DXCC 国家文件') === 'warn' && line($report, 'DXCC 国家文件')['args'][0] > 300, 'An old country file is worth replacing');
    check(state($report, '最近一次备份') === 'error', 'A backup that failed its check');
    file_put_contents($file . '.json', json_encode(['verify_ok' => true])); touch($root . '/backend/data/cty.csv');
    $report = report();
    foreach (['安装入口', 'DXCC 国家文件', '最近一次备份', '未归属台站的 QSO', '等待发送的访客邮件', '近 30 天发送失败', '数据库结构', '后台进程'] as $label) check(state($report, $label) === 'ok', $label . ' is fine now: ' . json_encode(line($report, $label), JSON_UNESCAPED_UNICODE));
    touch($file, time() - 60 * 86400); check(state(report(), '最近一次备份') === 'warn', 'An old backup');

    // ---- actions
    file_put_contents($root . '/backend/cache/x-1.cache', 'a'); file_put_contents($root . '/backend/cache/keep.txt', 'b');
    [$status, $body] = http('diagnostics.php', ['action' => 'clear_cache'], ROOT_TOKEN, 'POST');
    check($status === 200 && $body['data']['cleared'] >= 1 && !is_file($root . '/backend/cache/x-1.cache') && is_file($root . '/backend/cache/keep.txt') && is_file($root . '/backend/cache/worker.json') && count($body['data']['sections']) === 8, 'Only cached copies are deleted');
    check(http('diagnostics.php', ['action' => 'start_worker'], ROOT_TOKEN, 'POST')[1]['data']['started'] === true, 'A running worker counts as started');
    unlink($root . '/backend/cache/worker.json');   // this sandbox has no backend/cli: the start fails and says so
    [$status, $body] = http('diagnostics.php', ['action' => 'start_worker'], ROOT_TOKEN, 'POST');
    check($status === 200 && $body['data']['started'] === false && state($body['data'], '后台进程') === 'warn', 'A worker that cannot start is reported');

    // ---- every text can be translated
    $catalog = file_get_contents(__DIR__ . '/../public/i18n-catalog.js');
    $source = preg_replace('~^\s*(//.*$|/\*\*[\s\S]*?\*/)~m', '', file_get_contents(__DIR__ . '/../backend/lib/diagnostics.php'));
    preg_match_all("/'((?:[^'\\\\]|\\\\.)*[\x{4e00}-\x{9fff}](?:[^'\\\\]|\\\\.)*)'/u", $source, $texts);
    foreach (array_unique($texts[1]) as $text) check(str_contains($catalog, "['" . $text . "',"), 'In the translation catalog: ' . $text);
    check(count(array_unique($texts[1])) > 60, 'Texts found');
    echo "PASS: diagnostics ($checks checks)\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { foreach ($admin->query('SELECT id FROM `' . $name . '`.qsl_platform_users') as $row) if (preg_match('/^[a-f0-9]{32}$/D', $row['id'])) $admin->exec('DROP DATABASE IF EXISTS `qsl_u_' . $row['id'] . '`'); } catch (Throwable) {}
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    if (is_dir($base)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($base); }
}
