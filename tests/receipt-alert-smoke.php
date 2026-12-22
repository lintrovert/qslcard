<?php
declare(strict_types=1);
// Owner receipt alerts: first QR receipt only, verified admin e-mail only, message on/off, disabled switch,
// pending cards, send failure does not affect the visitor, audit, API auth. Isolated DB, mock mailer, local PHP server.
function alert_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$name = 'qsl_alert_test_' . bin2hex(random_bytes(5));
$root = sys_get_temp_dir() . '/' . $name;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$server = null; $port = 0;
function alert_http(string $path, ?array $data = null, string $method = 'GET'): array {
    global $port; $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    if ($data !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($data));
    $body = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$code, json_decode((string) $body, true), (string) $body];
}
function alert_messages(): array { global $root; return is_file($root . '/messages') ? array_map(fn($l) => json_decode($l, true), file($root . '/messages', FILE_IGNORE_NEW_LINES)) : []; }
try {
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
    mkdir($root . '/public/api', 0700, true); mkdir($root . '/backend/lib', 0700, true); mkdir($root . '/database');
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    foreach (glob(__DIR__ . '/../database/*.sql') as $f) copy($f, $root . '/database/' . basename($f));
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $f) copy($f, $root . '/backend/lib/' . basename($f));
    foreach (['public.php', 'receipt-alerts.php', 'business-audit.php'] as $f) copy(__DIR__ . '/../public/api/' . $f, $root . '/public/api/' . $f);
    $config = ['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass],
        'app' => ['site_name' => 'Alert Fixture', 'admin_username' => 'owner', 'admin_email' => 'owner@example.test', 'admin_password_hash' => password_hash('Fixture-Pass-1', PASSWORD_DEFAULT), 'auth_version' => str_repeat('a', 64), 'admin_token' => ''],
        'mail' => ['enabled' => true, 'from_address' => 'station@example.test'], 'notifications' => ['enabled' => false]];
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($config, true) . ';');
    file_put_contents($root . '/backend/lib/mailer.php', <<<'PHP'
<?php
class AlertFixtureMailer {
    public $Mailer = 'smtp', $Subject, $Body, $to;
    public function addAddress($e) { $this->to = $e; }
    public $AltBody = '', $html = false; public function isHTML($v) { $this->html = (bool) $v; }
    public function send() { if (@file_get_contents(__DIR__ . '/../../mode') === 'fail') throw new RuntimeException('smtp down'); file_put_contents(__DIR__ . '/../../messages', json_encode([$this->to, $this->Subject, $this->html ? $this->AltBody : $this->Body], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND); return true; }
    public function smtpClose() {}
}
function create_mailer($config) { return new AlertFixtureMailer(); }
function site_mail_config() { return app_config()['mail']; }
require_once __DIR__ . '/mail-content.php';
PHP
    );
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 40 && alert_http('receipt-alerts.php')[0] !== 401; $i++) usleep(100000);
    alert_check(alert_http('receipt-alerts.php')[0] === 401, 'Alert settings require login');
    alert_check(alert_http('public.php?token=' . str_repeat('0', 32))[0] === 404, 'Unknown link refused (first use of the database makes the tables)');
    $pdo->exec('USE `' . $name . '`');
    $card = function (string $call, string $status) use ($pdo): array {
        $token = bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO qsl_cards(record_no,call_sign,sent_date,address,status,public_token) VALUES(?,?,?,?,?,?)')->execute(['QSL-' . $call, $call, $status === 'pending' ? null : '2026-11-01', 'Somewhere', $status, $token]);
        return ['id' => (int) $pdo->lastInsertId(), 'token' => $token, 'record' => 'QSL-' . $call];
    };
    $scan = fn(array $c, string $msg = '') => alert_http('public.php?token=' . $c['token'], ['visitor_message' => $msg], 'POST');

    // Disabled by default: receipt works, no mail
    $a = $card('JA1OFF', 'sent'); alert_check($scan($a)[0] === 200 && count(alert_messages()) === 0, 'Disabled alerts send nothing');
    $pdo->exec('INSERT INTO qsl_receipt_alerts (id,enabled,include_message) VALUES (1,1,1)');
    // Enabled but e-mail not verified: skipped
    $b = $card('JA2UNV', 'sent'); alert_check($scan($b)[0] === 200 && count(alert_messages()) === 0, 'Unverified e-mail gets no alert');
    $pdo->prepare('INSERT INTO admin_email_verifications (install_version,verified_email_hash,verified_at) VALUES (?,?,UTC_TIMESTAMP())')->execute([str_repeat('a', 64), hash('sha256', 'owner@example.test')]);
    // Verified: exactly one alert on first receipt, with message; repeats and message edits do not re-alert
    $c = $card('JA3YES', 'sent');
    alert_check($scan($c, "Thanks for the card!\x07 73")[0] === 200, 'Scan ok');
    $m = alert_messages(); alert_check(count($m) === 1 && $m[0][0] === 'owner@example.test', 'One alert to verified owner e-mail');
    alert_check(str_contains($m[0][1], 'JA3YES') && str_contains($m[0][1], 'QSL-JA3YES') && str_contains($m[0][2], 'Thanks for the card! 73') && !str_contains($m[0][2], "\x07"), 'Alert content and control-character stripping');
    alert_check(!str_contains($m[0][2], 'Somewhere'), 'Alert does not include the postal address');
    $scan($c); $scan($c, 'Second message');
    alert_check(count(alert_messages()) === 1, 'Repeat scans and message edits do not re-alert');
    alert_check($pdo->query('SELECT visitor_message FROM qsl_cards WHERE id=' . $c['id'])->fetchColumn() === 'Second message', 'Later message still saved');
    // Pending card: rejected, no alert
    $p = $card('JA4PEN', 'pending'); alert_check($scan($p)[0] === 409 && count(alert_messages()) === 1, 'Pending card neither confirmed nor alerted');
    // Message excluded when switched off
    $pdo->exec('UPDATE qsl_receipt_alerts SET include_message=0');
    $d = $card('JA5NOM', 'sent'); $scan($d, 'private words');
    $m = alert_messages(); alert_check(count($m) === 2 && !str_contains($m[1][2], 'private words') && str_contains($m[1][2], '请登录系统查看'), 'Message omitted when disabled');
    // Send failure: visitor still sees success, card received, audit records failure
    file_put_contents($root . '/mode', 'fail');
    $e = $card('JA6ERR', 'sent'); $r = $scan($e);
    alert_check($r[0] === 200 && $r[1]['data']['status'] === 'received' && count(alert_messages()) === 2, 'Mail failure does not affect visitor receipt');
    @unlink($root . '/mode');
    $audit = $pdo->query("SELECT entity_id,details FROM qsl_business_audit WHERE action='receipt_alert' ORDER BY id")->fetchAll();
    $statuses = array_map(fn($row) => json_decode($row['details'], true)['status'], $audit);
    alert_check($statuses === ['sent', 'sent', 'failed'], 'Alert outcomes audited: ' . json_encode($statuses));
    alert_check((int) $pdo->query("SELECT COUNT(*) FROM qsl_business_audit WHERE action='card_receipt' AND entity_id='" . $c['id'] . "'")->fetchColumn() === 2, 'Receipt + later message audited, bare repeat not');
    echo "PASS: receipt alerts disabled by default, verified e-mail only, one alert per card on first QR receipt, repeat/message-edit no re-alert, pending refused, message include/omit, control characters stripped, no address in mail, send failure isolated from visitor, outcomes audited, settings API auth. Isolated DB and mock mailer only.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`'); } catch (Throwable $e) {}
    if (is_dir($root)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($root); }
}
