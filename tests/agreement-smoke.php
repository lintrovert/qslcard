<?php
declare(strict_types=1);
// 最终用户协议 and the authorization of third-party services, over HTTP on an isolated copy: every account answers for itself;
// site.php tells signed-in pages (never visitors) what is missing; an older text is refused; each answer stays as a row and
// in the operation log; card reading and tracking look-ups by hand need the authorization, look-ups in the background stop
// only after a no. The page and the server name the same version.
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$name = 'qsl_agree_' . bin2hex(random_bytes(5)); $project = dirname(__DIR__); $base = sys_get_temp_dir() . '/' . $name; $root = $base . '/site'; $server = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
const ROOT_TOKEN = 'isolated-test-token';
function free_port(): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s); return $p; }
function http(string $path, ?array $body = null, string $token = ROOT_TOKEN, string $method = ''): array {
    global $port;
    $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = $token !== '' ? ['X-Admin-Token: ' . $token] : [];
    $files = $body && array_filter($body, static fn($v) => $v instanceof CURLFile);
    if ($body !== null) { if (!$files) $headers[] = 'Content-Type: application/json'; curl_setopt($c, CURLOPT_POSTFIELDS, $files ? $body : json_encode($body)); }
    if ($method !== '') curl_setopt($c, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers]);
    $raw = (string) curl_exec($c); $status = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$status, json_decode($raw, true), $raw];
}
function state(string $token = ROOT_TOKEN): array { $s = http('agreement.php', null, $token)[1]['data']; return [$s['terms'], $s['third_party']]; }
/** What site.php says, which may come from the copy kept on the server. */
function told(string $token = ROOT_TOKEN): ?array { $s = http('site.php', null, $token)[1]['data']['agreement'] ?? null; return $s ? [$s['terms'], $s['third_party']] : null; }
function accept(bool $third, string $token = ROOT_TOKEN, array $more = []): array { return http('agreement.php', $more + ['action' => 'accept', 'version' => AGREEMENT_VERSION, 'third_party' => $third, 'language' => 'en'], $token); }
function third(bool $agreed, string $token = ROOT_TOKEN): array { return http('agreement.php', ['action' => 'third_party', 'version' => AGREEMENT_VERSION, 'agreed' => $agreed], $token); }

try {
    foreach (['/public/api', '/backend/lib', '/backend/cache', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (['public/api', 'backend/lib', 'database'] as $dir) foreach (glob($project . '/' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => ROOT_TOKEN, 'admin_username' => 'rootadmin', 'timezone' => 'UTC'], 'card_scan' => ['instructions' => 'Fixture instructions'], 'mail' => ['enabled' => false]], true) . ';');
    file_put_contents($root . '/backend/cache/worker.json', json_encode(['pid' => 1, 'beat' => time() + 3600, 'state' => 'running']));
    $port = free_port(); $pipes = []; $log = [['pipe', 'r'], ['file', $base . '/server.log', 'a'], ['file', $base . '/server.log', 'a']];
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], $log, $pipes, $root);
    for ($i = 0; $i < 150 && http('agreement.php')[0] !== 200; $i++) usleep(100000);
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, $opts);
    require $root . '/backend/lib/agreement.php';
    check(preg_match("/AGREEMENT_VERSION = '([^']+)'/", file_get_contents($project . '/web/src/lib/agreement.ts'), $m) === 1 && $m[1] === AGREEMENT_VERSION, 'The page shows the version the server asks for');
    check(http('platform.php', ['action' => 'create', 'username' => 'member_a', 'password' => 'FixturePassword!123', 'email' => 'a@example.test', 'callsign' => 'VR2ABC'])[0] === 201, 'Member created');
    $member = http('auth.php', ['username' => 'member_a', 'password' => 'FixturePassword!123'], '')[1]['data']['token'] ?? '';
    $rows = static fn(): array => $pdo->query('SELECT kind,version,language,agreed,actor FROM qsl_agreements ORDER BY id')->fetchAll();

    // ---- before any answer
    check(http('agreement.php', null, '')[0] === 401 && accept(true, '')[0] === 401, 'Signed-in accounts only');
    check(state() === [false, 'none'] && told() === [false, 'none'] && told($member) === [false, 'none'], 'Nothing agreed yet');
    check(!str_contains(http('site.php', null, '')[2], 'agreement'), 'Visitors are not told');
    check(agreement_background_allowed($pdo), 'What ran before there was a question goes on');
    $refused = static fn(array $r): bool => $r[0] === 422 && str_contains($r[1]['error'] ?? '', '请先授权使用第三方服务');
    $photo = $base . '/card.jpg'; $i = imagecreatetruecolor(600, 400); imagejpeg($i, $photo); imagedestroy($i);
    $by_hand = static fn(string $token = ROOT_TOKEN): array => [http('card-scan.php', ['provider' => 'qwen', 'key' => 'sk-fixture-123456', 'enabled' => true], $token, 'PUT'), http('card-scan.php', ['action' => 'test', 'provider' => 'qwen', 'key' => 'sk-fixture-123456'], $token),
        http('tracking.php?settings=1', ['provider' => '17track', '17track_key' => 'fixture-key-123456', 'interval_hours' => 12], $token, 'PUT')];
    foreach ($by_hand() as $n => $answer) check($refused($answer), "Needs the authorization ($n): " . $answer[2]);
    check(http('card-scan.php', ['provider' => 'qwen', 'key' => 'sk-fixture-123456', 'enabled' => false], ROOT_TOKEN, 'PUT')[0] === 200 && http('tracking.php?settings=1', ['provider' => 'none', 'interval_hours' => 12], ROOT_TOKEN, 'PUT')[0] === 200, 'Switched off needs none');

    // ---- the answers
    foreach ([[['version' => '2020-01-01'], 409], [['third_party' => 'yes'], 422], [['action' => 'other'], 422], [['version' => ['x']], 409]] as [$more, $status]) check(accept(true, ROOT_TOKEN, $more)[0] === $status, 'Refused: ' . json_encode($more));
    check(http('agreement.php', ['action' => 'accept', 'version' => AGREEMENT_VERSION])[0] === 422 && $rows() === [], 'The optional question is answered too, nothing is stored otherwise');
    $first = accept(false);
    check($first[0] === 200 && state() === [true, 'declined'] && told() === [true, 'declined'] && $first[1]['data']['terms_at'] !== null, 'Agreed without the third-party services: ' . $first[2]);
    check($rows() === [['kind' => 'terms', 'version' => AGREEMENT_VERSION, 'language' => 'en', 'agreed' => 1, 'actor' => business_audit_actor_fixture()], ['kind' => 'third_party', 'version' => AGREEMENT_VERSION, 'language' => 'en', 'agreed' => 0, 'actor' => business_audit_actor_fixture()]], 'Both answers are kept: ' . json_encode($rows()));
    check(!agreement_background_allowed($pdo) && $refused($by_hand()[2]), 'A no stops the background and what is done by hand');
    check(state($member) === [false, 'none'] && told($member) === [false, 'none'], 'Every account answers for itself');
    check(third(true)[0] === 200 && state() === [true, 'agreed'] && told() === [true, 'agreed'] && agreement_background_allowed($pdo), 'Authorized later');
    [$scan, $test, $track] = $by_hand();
    check($scan[0] === 200 && $scan[1]['data']['ready'] === true && !$refused($test) && $track[0] === 200, 'Then the services can be used: ' . $scan[2] . $track[2]);
    check(third(false)[0] === 200 && told() === [true, 'declined'], 'Withdrawn');
    check($refused(http('card-scan.php', ['images[0]' => new CURLFile($photo, 'image/jpeg', 'a.jpg')])), 'No photo leaves after that');
    $card = http('cards.php', ['call_sign' => 'JA1ABC', 'recipient_name' => 'A', 'address' => 'X', 'status' => 'pending'])[1]['data']['id'] ?? 0;
    if ($card) check($refused(http('tracking.php', ['action' => 'refresh', 'card_id' => $card])), 'No look-up either');
    check(http('card-scan.php')[1]['data']['settings']['providers']['qwen']['key'] === true, 'The saved key stays');
    $actions = array_column($pdo->query("SELECT action FROM qsl_business_audit WHERE entity_id='agreement' ORDER BY id")->fetchAll(), 'action');
    check($actions === ['agreement_accept', 'third_party_withdraw', 'third_party_agree', 'third_party_withdraw'], 'In the operation log: ' . json_encode($actions));
    check(accept(true, $member)[0] === 200 && state($member) === [true, 'agreed'] && state() === [true, 'declined'], 'The member decides alone');

    // ---- a new text
    $pdo->exec("UPDATE qsl_agreements SET version='2020-01-01'"); foreach (glob($root . '/backend/cache/agreement-*') as $f) unlink($f);
    check(state() === [false, 'declined'] && told() === [false, 'declined'], 'An older agreement is asked for again');
    echo "PASS: $checks agreement checks.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if (getenv('KEEP_LOG')) echo implode("\n", preg_grep('/Accepted|Closing|\[20\d\]/', file($base . '/server.log') ?: [], PREG_GREP_INVERT));
    $pdo = null;
    try { foreach ($admin->query('SELECT id FROM `' . $name . '`.qsl_platform_users') as $row) if (preg_match('/^[a-f0-9]{32}$/D', $row['id'])) $admin->exec('DROP DATABASE IF EXISTS `qsl_u_' . $row['id'] . '`'); } catch (Throwable) {}
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    if (is_dir($base)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($base); }
}
/** A token-only install signs its records with this name. */
function business_audit_actor_fixture(): string { return 'token'; }
