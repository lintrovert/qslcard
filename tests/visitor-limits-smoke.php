<?php
declare(strict_types=1);
// Limits on anonymous visitors (backend/lib/rate-limit.php): the disk-kept counters (fixed windows, weighted counts,
// refusals not counted, IPv6 grouped by /64, unusable disk allows), the daily caps on visitor uploads, owner alerts
// and registration codes (each noted once a day in the business audit), and over HTTP the 429 + Retry-After answers of
// the request page (per-site totals), the QR confirmation page (per network, per site) and the public gallery, with
// nothing changed by a refused request. Isolated databases and a temporary site only.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
final class TestResponse extends RuntimeException { public function __construct(public array $payload, public int $status) { parent::__construct('response ' . $status); } }
function json_response(array $payload, int $status = 200): void { throw new TestResponse($payload, $status); }
$GLOBALS['test_config'] = ['app' => ['site_name' => 'Test QSL'], 'wavelog' => ['callsign' => 'BA1TEST'], 'mail' => ['enabled' => true]];
function app_config(): array { return $GLOBALS['test_config']; }
require __DIR__ . '/../backend/lib/rate-limit.php';
require __DIR__ . '/../backend/lib/business-audit.php';
require __DIR__ . '/../backend/lib/request-mails.php';
require __DIR__ . '/../backend/lib/registration-verification.php';

$name = 'qsl_limits_test_' . bin2hex(random_bytes(5)); $remoteName = $name . '_wl';
$root = sys_get_temp_dir() . '/' . $name; $server = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
mkdir($root . '/backend/cache', 0700, true);
$GLOBALS['qsl_limits_root'] = $root . '/unit';
$bucketFile = static fn(string $base, string $bucket): string => $base . '/backend/cache/limits/' . hash('sha256', $bucket) . '.lim';
$prefill = static function (string $base, string $bucket, int $count, ?int $start = null) use ($bucketFile): void {
    @mkdir($base . '/backend/cache/limits', 0700, true);
    file_put_contents($bucketFile($base, $bucket), ($start ?? time()) . ' ' . $count);
};
$clear = static function (string $base): void { foreach (glob($base . '/backend/cache/limits/*.lim') ?: [] as $f) unlink($f); };
$refusal = static function (callable $run): ?TestResponse { try { $run(); return null; } catch (TestResponse $r) { return $r; } };
$auditKinds = static fn(PDO $pdo): array => array_map(static fn($d) => json_decode($d, true)['kind'] ?? '', $pdo->query("SELECT details FROM qsl_business_audit WHERE action='visitor_limit' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));

function http(string $path, string $method = 'GET', ?array $json = null): array {
    global $port;
    $curl = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CUSTOMREQUEST => $method]);
    if ($json !== null) curl_setopt_array($curl, [CURLOPT_POSTFIELDS => json_encode($json), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    $raw = (string) curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_HTTP_CODE); $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE); curl_close($curl);
    $headers = substr($raw, 0, $size);
    return [$status, json_decode(substr($raw, $size), true), preg_match('/^Retry-After:\s*(\d+)/mi', $headers, $m) ? (int) $m[1] : null];
}

try {
    // ---- the counters
    $unit = $GLOBALS['qsl_limits_root'];
    check(qsl_rate_limit('t', 3, 60) === 0 && qsl_rate_limit('t', 3, 60) === 0 && qsl_rate_limit('t', 3, 60) === 0, 'Three allowed');
    $wait = qsl_rate_limit('t', 3, 60);
    check($wait > 0 && $wait <= 60, 'Fourth refused with the rest of the window: ' . $wait);
    check(explode(' ', file_get_contents($bucketFile($unit, 't')))[1] === '3', 'A refusal is not counted');
    check(qsl_rate_limit('u', 3, 60) === 0, 'Buckets are separate');
    $prefill($unit, 't', 3, time() - 61);
    check(qsl_rate_limit('t', 3, 60) === 0 && explode(' ', file_get_contents($bucketFile($unit, 't')))[1] === '1', 'A new window starts after the old one');
    check(qsl_rate_limit('bytes', 100, 60, 60) === 0 && qsl_rate_limit('bytes', 100, 60, 50) > 0 && qsl_rate_limit('bytes', 100, 60, 40) === 0, 'Weighted counts');
    $prefill($unit, 'future', 99, time() + 86400);
    check(qsl_rate_limit('future', 5, 60) === 0, 'A start in the future (clock change) starts over');
    file_put_contents($root . '/blocked', 'x');
    check(qsl_rate_limit('x', 1, 60, 1, $root . '/blocked') === 0 && qsl_rate_limit('x', 1, 60, 1, $root . '/blocked') === 0, 'Unusable disk: allowed');
    foreach ([['198.51.100.7', '198.51.100.7'], ['2001:db8:1:2:3:4:5:6', '20010db800010002::/64'], ['2001:db8:1:2:ffff::1', '20010db800010002::/64'],
        ['2001:db8:1:3::1', '20010db800010003::/64'], ['::ffff:192.0.2.1', '::ffff:192.0.2.1'], ['', '']] as [$ip, $want]) {
        $_SERVER['REMOTE_ADDR'] = $ip;
        check(qsl_client_network() === $want, "Network of $ip: " . qsl_client_network());
    }
    check(qsl_limit_site() === 'root', 'Root site');
    $GLOBALS['platform_tenant'] = ['id' => str_repeat('a', 32)]; check(qsl_limit_site() === str_repeat('a', 32), 'Member site'); unset($GLOBALS['platform_tenant']);
    touch($bucketFile($unit, 'u'), time() - 200000); qsl_rate_limit_sweep($unit . '/backend/cache/limits', time());
    check(!is_file($bucketFile($unit, 'u')) && is_file($bucketFile($unit, 't')), 'Sweep removes buckets idle for two days only');

    // ---- daily caps (database counts and the business audit)
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec(file_get_contents(__DIR__ . '/../database/business-audit.sql'));
    $pdo->exec('CREATE TABLE qsl_eqsl_proofs (id CHAR(32) PRIMARY KEY, image_data MEDIUMBLOB NOT NULL, created_at DATETIME NOT NULL)');
    $proof = $pdo->prepare('INSERT INTO qsl_eqsl_proofs VALUES (?,?,UTC_TIMESTAMP() - INTERVAL ? HOUR)');
    for ($i = 0; $i < QSL_UPLOADS_PER_DAY - 1; $i++) $proof->execute([bin2hex(random_bytes(16)), 'img', 2]);
    $proof->execute([bin2hex(random_bytes(16)), 'old', 30]);
    check($refusal(static fn() => qsl_upload_quota($pdo, 1000)) === null, 'Under the daily count: accepted (older uploads do not count)');
    check($refusal(static fn() => qsl_upload_quota($pdo, QSL_UPLOAD_BYTES_PER_DAY)) instanceof TestResponse, 'Over the daily bytes: refused');
    $proof->execute([bin2hex(random_bytes(16)), 'img', 1]);
    $r = $refusal(static fn() => qsl_upload_quota($pdo, 10));
    check($r instanceof TestResponse && $r->status === 429 && $r->payload['error'] === '本站暂时无法接收凭证图片，请稍后再试或直接联系电台。', 'Over the daily count: 429 with the neutral sentence');
    check(!preg_match('/\d/', $r->payload['error']), 'No figures for visitors');
    check($auditKinds($pdo) === ['eqsl_upload'], 'Noted once in the business audit: ' . json_encode($auditKinds($pdo)));
    check($pdo->query("SELECT actor FROM qsl_business_audit WHERE action='visitor_limit'")->fetchColumn() === 'visitor' && !isset($GLOBALS['qsl_business_audit_actor']), 'Recorded as the visitor; actor restored');

    $sent = []; $sender = static function (array $m) use (&$sent) { $sent[] = $m; };
    $message = ['to' => 'owner@example.test', 'subject' => 'New request', 'body' => 'b', 'language' => 'zh'];
    check(request_mail_owner_send($pdo, $message, $sender) === true && count($sent) === 1, 'Owner alert sent under the cap');
    $prefill($unit, 'request_alerts_site:root', QSL_LIMITS['request_alerts_site'][0]);
    check(request_mail_owner_send($pdo, $message, $sender) === false && request_mail_owner_send($pdo, $message, $sender) === false && count($sent) === 1, 'Over the daily cap: not mailed');
    check($auditKinds($pdo) === ['eqsl_upload', 'request_alert'], 'Alert cap noted once');

    $prefill($unit, 'registration_codes:platform', QSL_LIMITS['registration_codes'][0]);
    try { registration_send_code($pdo, 'new@example.test', $sender); throw new LogicException('Registration code sent over the cap'); }
    catch (RegistrationRetryException $e) { check($e->wait > 0 && $e->wait <= 3600, 'Registration cap: wait ' . $e->wait); }
    check(count($sent) === 1 && $auditKinds($pdo) === ['eqsl_upload', 'request_alert', 'registration_code'], 'Registration cap: nothing mailed, noted once');
    check(isset(business_audit_actions()['visitor_limit']), 'Audit action has a label');

    // ---- over HTTP: a temporary site (request page, QR confirmation, public gallery)
    unset($GLOBALS['qsl_limits_root']);
    $pdo->exec('DROP TABLE qsl_eqsl_proofs');   // the site makes the real one
    $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4");
    $admin->exec("USE `$remoteName`");
    $admin->exec('CREATE TABLE station_profile (station_id INT UNSIGNED PRIMARY KEY, station_callsign VARCHAR(32), oqrs TINYINT) ENGINE=InnoDB');
    $admin->exec("INSERT INTO station_profile VALUES (1,'BA1TEST',1)");
    $admin->exec('CREATE TABLE oqrs (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, requesttime TIMESTAMP DEFAULT CURRENT_TIMESTAMP, `date` DATE NOT NULL, `time` TIME NOT NULL,
        band VARCHAR(10) NOT NULL, mode VARCHAR(12) NOT NULL, requestcallsign VARCHAR(32) NOT NULL, station_id INT UNSIGNED NOT NULL, note TEXT NOT NULL, email TEXT NOT NULL,
        qslroute VARCHAR(50) NOT NULL, status INT NOT NULL, qsoid BIGINT UNSIGNED NULL UNIQUE) ENGINE=InnoDB');
    $admin->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY INT PRIMARY KEY, station_id INT, COL_CALL VARCHAR(32), COL_TIME_ON DATETIME, COL_BAND VARCHAR(10), COL_MODE VARCHAR(20), COL_SUBMODE VARCHAR(20)) ENGINE=InnoDB');
    $admin->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 VALUES (10,1,'JA1AAA','2026-05-01 08:44:30','20m','FT8',NULL)");
    $site = $root . '/site';
    foreach (['public/api', 'backend/lib', 'database'] as $dir) mkdir($site . '/' . $dir, 0700, true);
    // a single-site install: without platform.php there are no member accounts (like the other request tests)
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $file) if (basename($file) !== 'platform.php') copy($file, $site . '/backend/lib/' . basename($file));
    foreach (glob(__DIR__ . '/../database/*.sql') as $file) copy($file, $site . '/database/' . basename($file));
    foreach (['oqrs.php', 'public.php', 'gallery.php'] as $file) copy(__DIR__ . '/../public/api/' . $file, $site . '/public/api/' . $file);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($site);
    $db = ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass];
    file_put_contents($site . '/backend/config.php', '<?php return ' . var_export(['db' => $db, 'app' => ['site_name' => 'Test QSL']], true) . ';');
    file_put_contents($site . '/backend/wavelog-db.config.php', '<?php return ' . var_export(array_replace($db, ['database' => $remoteName]), true) . ';');
    file_put_contents($site . '/backend/oqrs.config.php', '<?php return ' . var_export(['enabled' => true, 'station_ids' => [1], 'database_config' => $site . '/backend/wavelog-db.config.php'], true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $site], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $site);
    for ($i = 0; $i < 150 && http('/public/api/oqrs.php')[0] !== 200; $i++) usleep(100000);
    $up = http('/public/api/oqrs.php'); check($up[0] === 200, 'Site up: ' . $up[0] . ' ' . json_encode($up[1], JSON_UNESCAPED_UNICODE) . ' ' . substr((string) @file_get_contents($root . '/server.log'), -600));

    // request page: per-site totals (the per-address limit of 5 POSTs is the older database one)
    $request = ['station_id' => 1, 'callsign' => 'JA1AAA', 'date' => '2026-01-01', 'time' => '12:34', 'band' => '20m', 'mode' => 'ssb', 'qslroute' => 'B', 'email' => '', 'address' => '', 'message' => ''];
    $prefill($site, 'requests_site:root', QSL_LIMITS['requests_site'][0]);
    [$s, $b, $retry] = http('/public/api/oqrs.php', 'POST', $request);
    check($s === 429 && $retry > 0 && $retry <= 3600 && $b['error'] === '本站暂时收到的请求过多，请稍后再试。', "Request over the site total: $s $retry " . json_encode($b, JSON_UNESCAPED_UNICODE));
    check((int) $admin->query("SELECT COUNT(*) FROM `$remoteName`.oqrs")->fetchColumn() === 0, 'Refused request not stored');
    check(http('/public/api/oqrs.php', 'POST', array_replace($request, ['date' => '2026-02-30']))[0] === 422, 'Invalid input is answered before the total (and not counted)');
    unlink($bucketFile($site, 'requests_site:root'));
    check(http('/public/api/oqrs.php', 'POST', $request)[0] === 200 && (int) $admin->query("SELECT COUNT(*) FROM `$remoteName`.oqrs")->fetchColumn() === 1, 'Under the total: stored');
    check(explode(' ', file_get_contents($bucketFile($site, 'requests_site:root')))[1] === '1', 'An accepted request counts once');
    $prefill($site, 'request_previews_site:root', QSL_LIMITS['request_previews_site'][0]);
    [$s, , $retry] = http('/public/api/oqrs.php?action=lookup&callsign=JA1AAA');
    check($s === 429 && $retry > 0, 'Look-ups over the site total: ' . $s);
    unlink($bucketFile($site, 'request_previews_site:root'));
    check(http('/public/api/oqrs.php?action=lookup&callsign=JA1AAA')[0] === 200, 'Look-up under the total');
    check(in_array('requests', $auditKinds($pdo), true) && in_array('request_previews', $auditKinds($pdo), true), 'Site totals noted in the audit: ' . json_encode($auditKinds($pdo)));

    // QR confirmation: per network (opening, signing) and per site (signing); a refused signing changes nothing
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO qsl_cards (record_no,call_sign,sent_date,address,status,public_token) VALUES ('Q-1','JA1AAA','2026-01-02','Addr','sent',?)")->execute([$token]);
    $confirm = '/public/api/public.php?token=' . $token;
    check(http($confirm)[0] === 200 && http($confirm)[0] === 200 && explode(' ', file_get_contents($bucketFile($site, 'confirm_view_ip:127.0.0.1')))[1] === '2', 'Openings counted per network');
    $prefill($site, 'confirm_view_ip:127.0.0.1', QSL_LIMITS['confirm_view_ip'][0]);
    [$s, $b, $retry] = http($confirm);
    check($s === 429 && $retry > 0 && $retry <= 900 && $b['error'] === '请求过于频繁，请稍后再试。', "Opening over the network limit: $s $retry");
    check(http('/public/api/public.php?token=' . str_repeat('0', 32))[0] === 429, 'Unknown links count too (no probing)');
    $prefill($site, 'confirm_sign_site:root', QSL_LIMITS['confirm_sign_site'][0]);
    [$s, , $retry] = http($confirm, 'POST', ['visitor_message' => 'Thanks']);
    check($s === 429 && $retry > 0 && $retry <= 3600, 'Signing over the site total: ' . $s);
    check($pdo->query("SELECT CONCAT(status,'|',COALESCE(visitor_message,'')) FROM qsl_cards WHERE public_token='$token'")->fetchColumn() === 'sent|', 'Refused signing changed nothing');
    unlink($bucketFile($site, 'confirm_sign_site:root'));
    $prefill($site, 'confirm_sign_ip:127.0.0.1', QSL_LIMITS['confirm_sign_ip'][0]);
    check(http($confirm, 'POST', ['visitor_message' => 'Thanks'])[0] === 429, 'Signing over the network limit');
    unlink($bucketFile($site, 'confirm_sign_ip:127.0.0.1'));
    check(http($confirm, 'POST', ['visitor_message' => 'Thanks'])[0] === 200 && $pdo->query("SELECT status FROM qsl_cards WHERE public_token='$token'")->fetchColumn() === 'received', 'Signing under the limits');
    check(in_array('confirm', $auditKinds($pdo), true) && count(array_keys($auditKinds($pdo), 'confirm')) === 1, 'Signing total noted once');

    // public gallery: the list and the images have separate allowances per network
    $pdo->exec('INSERT INTO qsl_gallery_settings (id,public_enabled) VALUES (1,1) ON DUPLICATE KEY UPDATE public_enabled=1');
    check(http('/public/api/gallery.php')[0] === 200, 'Gallery open');
    $prefill($site, 'gallery_ip:127.0.0.1', QSL_LIMITS['gallery_ip'][0]);
    [$s, , $retry] = http('/public/api/gallery.php');
    check($s === 429 && $retry > 0, 'Gallery list over the network limit: ' . $s);
    check(http('/public/api/gallery.php?image=c1&size=thumb')[0] === 404, 'Images have their own allowance');
    $prefill($site, 'gallery_image_ip:127.0.0.1', QSL_LIMITS['gallery_image_ip'][0]);
    check(http('/public/api/gallery.php?image=c1&size=thumb')[0] === 429, 'Images over the network limit');
    check(!array_filter(glob($site . '/backend/cache/limits/*') ?: [], static fn($f) => !str_ends_with($f, '.lim')), 'Only bucket files on disk');
    echo "PASS: visitor limits (fixed windows, weighted counts, refusals not counted, IPv6 /64, sweep, unusable disk allows), daily caps on visitor uploads, owner alerts and registration codes noted once in the business audit, 429 + Retry-After on the request page (per-site totals for requests and look-ups), QR confirmation (per network and per site, refused signing changes nothing) and public gallery (list and images).\n";
} finally {
    if (is_resource($server)) proc_terminate($server);
    try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); $admin->exec("DROP DATABASE IF EXISTS `$remoteName`"); } catch (Throwable $e) { }
    $it = is_dir($root) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) : [];
    foreach ($it as $f) { $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($root);
}
