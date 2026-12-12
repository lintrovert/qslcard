<?php
declare(strict_types=1);
// Public Log over HTTP (real endpoints, sandboxed site, isolated databases): closed until both the system
// administrator's switch and the account's own are on (and closes again at once when either goes off, cached copies
// included); settings checks and audit; the visitor answer — totals, pages (clamped), the time of day only when
// allowed, nothing private (names, QTH, comments, full grids), ?station= must be the account's own call sign; the
// exact call-sign search (band × mode, confirmations, no caching, invalid input, rate limit), the map's squares
// without call signs, the activity calendar; search / map closed when switched off; the QRZ box rendered without
// scripts, framable by any site, with paging and search inside the frame, and closed with the log (its own switch,
// unsaved, follows the Public Log page's; tests/widgets-smoke.php covers it saved).
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $localName = 'qsl_publog_local_' . $suffix; $remoteName = 'qsl_publog_remote_' . $suffix;
$root = sys_get_temp_dir() . '/qsl_publog_' . $suffix; $server = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
function app_config(): array { return ['app' => ['admin_token' => 'fixture'], 'db' => []]; }
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/qso-log.php';
function http(string $path, ?array $body = null, bool $signedIn = false, ?string $method = null): array {
    global $port;
    $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = $signedIn ? ['X-Admin-Token: isolated-test-token'] : [];
    if ($body !== null) { $headers[] = 'Content-Type: application/json'; curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body)); }
    $responseHeaders = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$responseHeaders) { $p = strpos($line, ':'); if ($p) $responseHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); return strlen($line); }]);
    if ($method !== null) curl_setopt($c, CURLOPT_CUSTOMREQUEST, $method);
    $raw = (string) curl_exec($c); $status = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$status, json_decode($raw, true), $raw, $responseHeaders];
}
try {
    // ---- Wavelog fixture: 30 QSOs of station 1 (BA1TEST) with private details that must never be shown, 1 of station 3 (not ours)
    $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4"); $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4");
    $local = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, $opts); ensure_qsl_schema($local, dirname(__DIR__));
    $remote = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$remoteName;charset=utf8mb4", $user, $pass, $opts);
    $remote->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY BIGINT AUTO_INCREMENT PRIMARY KEY, station_id INT, COL_CALL VARCHAR(32), COL_TIME_ON DATETIME, COL_BAND VARCHAR(10), COL_MODE VARCHAR(20), COL_SUBMODE VARCHAR(20),
        COL_FREQ BIGINT NULL, COL_RST_SENT VARCHAR(10), COL_RST_RCVD VARCHAR(10), COL_GRIDSQUARE VARCHAR(12), COL_QSL_SENT VARCHAR(2), COL_QSL_RCVD VARCHAR(2), COL_EQSL_QSL_SENT VARCHAR(2), COL_EQSL_QSL_RCVD VARCHAR(2),
        COL_LOTW_QSL_SENT VARCHAR(2), COL_LOTW_QSL_RCVD VARCHAR(2), COL_NAME VARCHAR(64), COL_QTH VARCHAR(64), COL_COMMENT TEXT, COL_EMAIL VARCHAR(64), COL_DXCC INT NULL, COL_STATION_CALLSIGN VARCHAR(32))');
    $insert = $remote->prepare("INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_SUBMODE,COL_RST_SENT,COL_RST_RCVD,COL_GRIDSQUARE,COL_QSL_SENT,COL_QSL_RCVD,COL_EQSL_QSL_SENT,COL_EQSL_QSL_RCVD,
        COL_LOTW_QSL_SENT,COL_LOTW_QSL_RCVD,COL_NAME,COL_QTH,COL_COMMENT,COL_EMAIL,COL_DXCC,COL_STATION_CALLSIGN) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'BA1TEST')");
    for ($i = 1; $i <= 30; $i++) {
        $call = $i <= 3 ? 'JA1AAA' : sprintf('K%dXY%s', $i % 10, chr(64 + $i % 26 + 1));
        $insert->execute([1, $call, sprintf('2026-%02d-%02d %02d:%02d:00', 1 + intdiv($i, 10), 1 + $i % 28, $i % 24, $i), $i === 2 ? '40m' : '20m', $i === 3 ? 'MFSK' : 'SSB', $i === 3 ? 'FT8' : '',
            '59', '57', $i <= 3 ? 'PM95ab' : 'FN31pr', 'Y', $i === 1 ? 'Y' : 'N', 'Y', 'N', 'Y', $i === 2 ? 'Y' : 'N', 'Secretname' . $i, 'Hiddentown', 'Private note', 'mail@example.test', 339]);
    }
    $insert->execute([3, 'ZZ9OTHER', '2026-03-01 00:00:00', '20m', 'CW', '', '599', '599', 'IO91', 'N', 'N', 'N', 'N', 'N', 'N', 'Other', '', '', '', 223]);
    $bridge = ['enabled' => true, 'station_ids' => [1, 2], 'database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $remoteName, 'username' => $user, 'password' => $pass]];
    qso_log_pull($local, $remote, $bridge);
    check((int) $local->query('SELECT COUNT(*) FROM qsl_log_qsos')->fetchColumn() === 30, 'Fixture pulled');

    // ---- sandboxed site over the isolated databases
    foreach (['/public/api', '/backend/lib', '/backend/tenant-config', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (glob(__DIR__ . '/../database/*.sql') as $file) copy($file, $root . '/database/' . basename($file));
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $file) copy($file, $root . '/backend/lib/' . basename($file));
    foreach (['public-log.php', 'public-log-settings.php', 'widget-log.php', 'platform.php', 'business-audit.php'] as $file) copy(__DIR__ . '/../public/api/' . $file, $root . '/public/api/' . $file);
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $localName, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => 'isolated-test-token', 'timezone' => 'UTC'], 'wavelog' => ['callsign' => 'BA1TEST', 'site_url' => 'https://wavelog.example', 'token' => 'fixture-token']], true) . ';');
    file_put_contents($root . '/backend/oqrs.config.php', '<?php return ' . var_export($bridge, true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 50 && http('public-log.php')[0] === 0; $i++) usleep(100000);

    // ---- closed: neither switch on
    check(http('public-log.php')[0] === 404, 'Closed by default');
    $settings = http('public-log-settings.php', null, true);
    check($settings[0] === 200 && $settings[1]['data']['allowed'] === false && $settings[1]['data']['enabled'] === 0 && $settings[1]['data']['station'] === 'BA1TEST' && $settings[1]['data']['configured'] === true, 'Settings read: ' . $settings[2]);
    check(http('public-log-settings.php')[0] === 401 && http('public-log-settings.php', ['enabled' => true], false, 'PUT')[0] === 401, 'Settings need sign-in');
    $on = ['enabled' => true, 'show_time' => false, 'search_enabled' => true, 'map_enabled' => true, 'recent_count' => 10];
    $refused = http('public-log-settings.php', $on, true, 'PUT');
    check($refused[0] === 422 && str_contains($refused[1]['error'], '系统管理员'), 'Cannot open while not allowed');
    foreach ([['recent_count' => 7], ['recent_count' => '10'], ['enabled' => 1], ['map_enabled' => null], ['show_time' => 'yes']] as $bad) {
        check(http('public-log-settings.php', array_replace($on, ['enabled' => false], $bad), true, 'PUT')[0] === 422, 'Bad settings refused: ' . json_encode($bad));
    }
    $allow = http('platform.php', ['action' => 'public_log', 'enabled' => true], true, 'POST');
    check($allow[0] === 200, 'Global switch on: ' . $allow[2]);
    check((int) $local->query("SELECT COUNT(*) FROM qsl_platform_audit WHERE action='public_log'")->fetchColumn() === 1, 'Global switch audited');
    check(http('public-log.php')[0] === 404, 'Still closed until the owner opens it');
    $saved = http('public-log-settings.php', $on, true, 'PUT');
    check($saved[0] === 200 && $saved[1]['data']['enabled'] === 1 && $saved[1]['data']['recent_count'] === 10 && $saved[1]['data']['allowed'] === true, 'Owner opens it: ' . $saved[2]);
    $audit = $local->query("SELECT details FROM qsl_business_audit WHERE action='settings_public_log'")->fetchAll(PDO::FETCH_COLUMN);
    check(count($audit) === 1 && str_contains($audit[0], 'enabled') && str_contains($audit[0], 'recent_count'), 'Owner settings audited: ' . json_encode($audit));

    // ---- the visitor answer
    [$status, $body, $raw, $headers] = http('public-log.php');
    check($status === 200 && $body['data']['station'] === 'BA1TEST' && $body['data']['settings'] === ['show_time' => false, 'search' => true, 'map' => true], 'Open: ' . substr($raw, 0, 300));
    check(str_contains($headers['cache-control'] ?? '', 'max-age=60'), 'Short public cache');
    $t = $body['data']['summary']['totals'];
    check($t['qsos'] === 30 && $t['calls'] === 28 && $t['dxcc_worked'] === 1 && $t['first'] === '2026-01-02' && $t['confirmed'] === 2, 'Totals: ' . json_encode($t));
    $recent = $body['data']['recent'];
    check($recent['total'] === 30 && $recent['pages'] === 3 && $recent['page'] === 1 && count($recent['rows']) === 10 && $recent['rows'][0]['date'] >= $recent['rows'][9]['date'], 'First page, newest first');
    check(array_keys($recent['rows'][0]) === ['date', 'time', 'call', 'band', 'mode', 'rst_sent', 'rst_rcvd', 'qsl'] && $recent['rows'][0]['time'] === '', 'Row fields, no time of day');
    foreach (['Secretname', 'Hiddentown', 'Private note', 'mail@example', 'PM95AB', 'FN31PR', 'ZZ9OTHER'] as $private) check(stripos($raw, $private) === false, "Nothing private: $private");
    $oldest = http('public-log.php?page=3')[1]['data']['recent'];
    $ja = array_values(array_filter($oldest['rows'], fn($r) => $r['call'] === 'JA1AAA' && $r['band'] === '40m'))[0] ?? null;
    check($ja && $ja['qsl'] === ['paper' => [true, false], 'eqsl' => [true, false], 'lotw' => [true, true]] && $ja['rst_sent'] === '59', 'QSL state of a row: ' . json_encode($ja));
    check(http('public-log.php?page=99')[1]['data']['recent']['page'] === 3 && http('public-log.php?page=0')[0] === 422 && http('public-log.php?page=x')[0] === 422, 'Pages clamped, invalid refused');
    check(http('public-log.php?station=ba1test')[0] === 200 && http('public-log.php?station=XX1XX')[0] === 404, 'Only the account\'s own call sign');
    $calendar = http('public-log.php?year=2026')[1]['data']['calendar'];
    check($calendar['year'] === 2026 && $calendar['years'] === [2026] && array_sum(array_column($calendar['days'], 'count')) === 30, 'Calendar: ' . json_encode($calendar['years']));

    // ---- call-sign search
    [$status, $found, $raw, $headers] = http('public-log.php?call=ja1aaa');
    check($status === 200 && ($headers['cache-control'] ?? '') === 'no-store', 'Search is never cached');
    $cells = $found['data']['cells']; usort($cells, fn($a, $b) => strcmp($a['band'] . $a['mode'], $b['band'] . $b['mode']));
    check($found['data']['call'] === 'JA1AAA' && $found['data']['qsos'] === 3 && count($cells) === 3 && strlen($found['data']['first']) === 10, 'Search: ' . $raw);
    check($cells[0] === ['band' => '20m', 'mode' => 'FT8', 'qsos' => 1, 'paper' => false, 'eqsl' => false, 'lotw' => false]
        && $cells[1] === ['band' => '20m', 'mode' => 'SSB', 'qsos' => 1, 'paper' => true, 'eqsl' => false, 'lotw' => false] && $cells[2]['lotw'] === true, 'Cells: ' . json_encode($cells));
    check(http('public-log.php?call=JA1')[1]['data']['qsos'] === 0, 'Exact match only');
    foreach (['', 'X', '<b>', 'ABCDEFGHIJ', '12345'] as $bad) check(http('public-log.php?call=' . urlencode($bad))[0] === 422, "Invalid call refused: $bad");
    $local->exec('DELETE FROM qsl_oqrs_rate_limits');
    for ($i = 0; $i < 60; $i++) http('public-log.php?call=K1XYB');
    $limited = http('public-log.php?call=K1XYB');
    check($limited[0] === 429 && isset($limited[3]['retry-after']), 'Search rate limited');
    $local->exec('DELETE FROM qsl_oqrs_rate_limits');

    // ---- map squares: counts only
    [$status, $map, $raw] = http('public-log.php?map=1');
    $squares = array_column($map['data']['squares'], 'qsos', 'grid'); ksort($squares);
    check($status === 200 && $squares === ['FN31' => 27, 'PM95' => 3] && !str_contains($raw, 'JA1AAA') && isset($map['data']['map']['tile_url']) && !isset($map['data']['map']['origin_grid']), 'Map squares: ' . $raw);

    // ---- owner choices: time shown; search and map off
    check(http('public-log-settings.php', array_replace($on, ['show_time' => true, 'search_enabled' => false, 'map_enabled' => false]), true, 'PUT')[0] === 200, 'Owner changes settings');
    $open = http('public-log.php')[1]['data'];
    check(preg_match('/^\d\d:\d\d$/', $open['recent']['rows'][0]['time']) === 1 && $open['settings'] === ['show_time' => true, 'search' => false, 'map' => false], 'New settings shown at once (cache bumped)');
    check(http('public-log.php?call=JA1AAA')[0] === 404 && http('public-log.php?map=1')[0] === 404, 'Search and map closed');

    // ---- the QRZ box
    [$status, , $html, $headers] = http('widget-log.php?station=BA1TEST&qso_count=5&theme=light');
    check($status === 200 && !preg_match('/<script/i', $html) && !isset($headers['x-frame-options']) && str_contains($headers['content-security-policy'] ?? '', 'frame-ancestors *;'), 'Box: no script, framable by any site');
    check(str_contains($html, 'BA1TEST Logbook') && substr_count($html, '<td class="call">') === 5 && str_contains($html, 'data-theme="light"') && str_contains($html, 'href="?theme=light&amp;qso_count=5&amp;page=2"'), 'Box rows and paging link keep theme and size');
    check(!str_contains($html, 'id="logSearch"') && !str_contains($html, 'Secretname') && !str_contains($html, 'Hiddentown') && preg_match('/<td>\d{2}:\d{2}<\/td>/', $html) === 1, 'Box follows the owner: no search, time shown, nothing private');
    check(http('public-log-settings.php', $on, true, 'PUT')[0] === 200, 'Search back on');
    $html = http('widget-log.php?call=ja1aaa')[2];
    check(str_contains($html, 'id="logSearchResult"') && str_contains($html, '<strong>JA1AAA</strong>: 3 QSOs') && str_contains($html, 'LoTW') && str_contains($html, '/request?station=BA1TEST&amp;callsign=JA1AAA'), 'Box search inside the frame');
    check(str_contains(http('widget-log.php?call=%3Cb%3E')[2], 'Not a valid call sign') && !str_contains(http('widget-log.php?call=%3Cb%3E')[2], '<b>'), 'Box escapes and refuses bad input');
    check(http('widget-log.php?station=XX1XX')[0] === 404, 'Box only for the account\'s own call sign');

    // ---- the system administrator closes every public log at once, cached copies included
    check(http('platform.php', ['action' => 'public_log', 'enabled' => false], true, 'POST')[0] === 200, 'Global switch off');
    check(http('public-log.php')[0] === 404 && http('public-log.php?page=2')[0] === 404, 'Closed at once');
    [$status, , $html] = http('widget-log.php');
    check($status === 404 && str_contains($html, 'not available') && !str_contains($html, 'JA1AAA'), 'Box closed too');
    check(http('public-log-settings.php', null, true)[1]['data']['allowed'] === false, 'Owner sees it is not allowed');

    echo "PASS: Public Log — both switches required (closed at once when either goes off, cache included), settings checks and audit, totals, pages, time only when allowed, nothing private, own call sign only, exact search (cells, confirmations, no cache, invalid input, rate limit), map squares without calls, calendar, search / map switched off, QRZ box without scripts (frame headers, rows, paging and search in the frame, escaping, closed with the log). $checks checks, sandbox + isolated DBs.\n";
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    if (is_dir($root)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); } @rmdir($root); }
    foreach ([$localName, $remoteName] as $db) { try { $admin->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable $e) {} }
}
