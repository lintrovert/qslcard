<?php
declare(strict_types=1);
// Web-triggered backups: admin only, key created once and never returned, create runs and verifies a real encrypted
// backup outside the web root, throttle, tamper detection, strict names, delete confirmation, no download, audit.
function wb_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$name = 'qsl_webbackup_' . bin2hex(random_bytes(5));
$base = sys_get_temp_dir() . '/' . $name; $root = $base . '/site'; $backupDir = $base . '/backups';
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$server = null; $port = 0;
function wb_http(?array $data = null, string $token = 'backup-admin', string $query = ''): array {
    global $port; $c = curl_init('http://127.0.0.1:' . $port . '/public/api/backups.php' . $query);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $data === null ? 'GET' : 'POST', CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Admin-Token: ' . $token]]);
    if ($data !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($data));
    $body = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$code, json_decode((string) $body, true), (string) $body];
}
try {
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
    mkdir($root . '/public/api', 0700, true); mkdir($root . '/backend/lib', 0700, true); mkdir($root . '/database'); mkdir($root . '/frontend'); mkdir($backupDir, 0700);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    foreach (glob(__DIR__ . '/../database/*.sql') as $f) copy($f, $root . '/database/' . basename($f));
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $f) copy($f, $root . '/backend/lib/' . basename($f));
    foreach (glob(__DIR__ . '/../public/api/*.php') as $f) copy($f, $root . '/public/api/' . basename($f));
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    file_put_contents($root . '/backend/install.lock', "Installed fixture\n"); file_put_contents($root . '/public/config.js', "window.QSL_CONFIG={};\n");
    $config = ['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass],
        'app' => ['site_name' => 'Backup Fixture', 'admin_token' => 'backup-admin'], 'mail' => ['enabled' => false], 'notifications' => ['enabled' => false], 'backup' => ['directory' => $backupDir]];
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($config, true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $base . '/server.log', 'a'], ['file', $base . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 40 && wb_http()[0] === 0; $i++) usleep(100000);
    @file_get_contents('http://127.0.0.1:' . $port . '/public/api/public.php?token=' . str_repeat('0', 32));   // first use of the database makes the tables
    $pdo->exec('USE `' . $name . '`');
    $pdo->prepare("INSERT INTO qsl_cards(record_no,call_sign,sent_date,address,status,public_token) VALUES('R1','JA1BAK','2026-11-01','Backup street','sent',?)")->execute([bin2hex(random_bytes(16))]);

    wb_check(wb_http(null, '')[0] === 401 && wb_http(['action' => 'create'], '')[0] === 401, 'Backups require admin');
    $status = wb_http()[1]['data']; wb_check($status['directory_ready'] === true && $status['key_ready'] === false && $status['items'] === [], 'Initial status');
    wb_check(wb_http(['action' => 'create'])[0] === 422, 'Create refused without key');
    $init = wb_http(['action' => 'init_key']); wb_check($init[0] === 200 && $init[1]['data']['key_ready'] === true, 'Key initialised');
    $key = trim(file_get_contents($backupDir . '/key/backup.key')); wb_check(strlen($key) === 64 && !str_contains($init[2], $key), 'Key never returned');
    wb_check(wb_http(['action' => 'init_key'])[0] === 422 && trim(file_get_contents($backupDir . '/key/backup.key')) === $key, 'Key cannot be overwritten');

    $created = wb_http(['action' => 'create']); wb_check($created[0] === 200, 'Backup created: ' . $created[2]);
    $result = $created[1]['data']['result']; $file = $backupDir . '/' . $result['name'];
    wb_check($result['verify_ok'] === true && $result['rows'] >= 1 && $result['databases'] === 1 && is_file($file) && is_file($file . '.json'), 'Backup verified and stored outside web root');
    wb_check($result['sha256'] === hash_file('sha256', $file) && !str_contains($created[2], $key) && !str_contains(file_get_contents($file), 'Backup street'), 'Archive encrypted, hash recorded, key not leaked');
    wb_check(!glob($root . '/*.qslbackup') && !glob($root . '/backend/*.qslbackup'), 'Nothing written inside web root');
    wb_check(wb_http()[0] === 200, 'Site serves again after backup (maintenance lock released)');
    wb_check(wb_http(['action' => 'create'])[0] === 422, 'Second backup within 5 minutes refused');
    $verify = wb_http(['action' => 'verify', 'name' => $result['name']]); wb_check($verify[0] === 200 && $verify[1]['data']['result']['rows'] === $result['rows'], 'Re-verify ok');

    foreach (['../site/backend/config.php', 'qsl-20261117-000000-zzzzzz.qslbackup', 'key/backup.key', $result['name'] . '/..', ''] as $bad)
        wb_check(wb_http(['action' => 'verify', 'name' => $bad])[0] === 422, 'Bad name refused: ' . $bad);
    $download = wb_http(null, 'backup-admin', '?name=' . rawurlencode($result['name']) . '&download=1');
    wb_check($download[0] === 200 && str_starts_with($download[2], '{') && !str_contains($download[2], base64_encode(substr(file_get_contents($file), 0, 48))), 'No download path');

    $bytes = file_get_contents($file); $bytes[(int) (strlen($bytes) / 2)] = chr(ord($bytes[(int) (strlen($bytes) / 2)]) ^ 0xFF); file_put_contents($file, $bytes);
    $tampered = wb_http(['action' => 'verify', 'name' => $result['name']]);
    wb_check($tampered[0] === 422 && str_contains($tampered[1]['error'], '校验失败'), 'Tampering detected');
    wb_check(wb_http()[1]['data']['items'][0]['verify_ok'] === false, 'Failed verification shown in list');

    wb_check(wb_http(['action' => 'delete', 'name' => $result['name'], 'confirm' => 'yes'])[0] === 422 && is_file($file), 'Delete needs exact name');
    $deleted = wb_http(['action' => 'delete', 'name' => $result['name'], 'confirm' => $result['name']]); clearstatcache();
    wb_check($deleted[0] === 200 && !is_file($file) && !is_file($file . '.json'), 'Deleted with confirmation: ' . $deleted[0] . ' ' . $deleted[2]);
    $actions = $pdo->query("SELECT action,details FROM qsl_business_audit WHERE entity='backup' ORDER BY id")->fetchAll();
    wb_check(array_column($actions, 'action') === ['backup_key_created', 'backup_created', 'backup_verified', 'backup_verified', 'backup_deleted'], 'Backup actions audited: ' . json_encode(array_column($actions, 'action')));
    wb_check(json_decode($actions[3]['details'], true)['status'] === 'failed', 'Failed verification audited');

    // A backup directory inside the web root is never usable
    $inside = $config; $inside['backup']['directory'] = $root . '/backend'; file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($inside, true) . ';');
    if (function_exists('opcache_reset')) @opcache_reset(); usleep(300000);
    wb_check(wb_http()[1]['data']['directory_ready'] === false, 'Directory inside web root rejected');
    echo "PASS: admin-only web backups, one-time key never returned, real encrypted backup with independent verification outside the web root, maintenance lock released, 5-minute throttle, strict names, no download, tamper detection, confirmed delete, audit, in-webroot directory refused. Isolated DB and temporary files only.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`'); } catch (Throwable $e) {}
    if (is_dir($base)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($base); }
}
