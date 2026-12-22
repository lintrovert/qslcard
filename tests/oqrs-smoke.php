<?php
declare(strict_types=1);
// The visitor request page's endpoint (oqrs.php): stations open for requests, look-up by call sign without dates, times
// checked against the log, requests stored as reply plans to review (linked to the logged QSO), duplicates, the visitor
// asking for a card already planned, station scope, rate limit, Eyeball requests. Isolated database, local PHP server.
require __DIR__ . '/../backend/lib/oqrs.php';
require __DIR__ . '/log-fixture.php';
function check_oqrs_test(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$name = 'qsl_oqrs_test_' . bin2hex(random_bytes(6));
$root = sys_get_temp_dir() . '/' . $name;
$user = getenv('QSL_TEST_DB_USER') ?: 'root';
$pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$server = null;
function oqrs_http(?array $body = null, string $query = ''): array {
    global $port;
    $curl = curl_init('http://127.0.0.1:' . $port . '/public/api/oqrs.php' . ($query !== '' ? '?' . $query : ''));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    return [$status, json_decode((string) $raw, true)];
}
try {
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
    $pdo->exec('USE `' . $name . '`');
    foreach (['stations.sql', 'qso-log.sql'] as $file) $pdo->exec(file_get_contents(__DIR__ . '/../database/' . $file));
    // 1: open for requests, 2: closed for requests, 3: switched off
    fixture_station($pdo, 1, 'BA1TEST'); fixture_station($pdo, 2, 'BA1CLOSED', '', false); fixture_station($pdo, 3, 'BA1OFF', '', true, false);
    foreach ([[10, 1, 'JA1AAA', '2026-05-01 08:44:30', '20m', 'FT8'], [11, 1, 'JA1AAA', '2026-05-03 12:00', '20m', 'FT8'], [12, 1, 'JA1AAA', '2026-06-01 23:30', '15m', 'SSB'],
        [13, 2, 'JA1AAA', '2026-05-01 09:00', '20m', 'FT8'], [14, 3, 'JA1AAA', '2026-05-01 10:00', '40m', 'CW'], [15, 1, 'JH1OTH', '2026-05-01 08:44:30', '20m', 'FT8'], [16, 1, 'JA1AAA', '2026-06-10 10:00', '10m', 'MFSK', ['SUBMODE' => 'FT4', 'QSL_RCVD' => 'Y']]] as $q) fixture_qso($pdo, ...$q);
    mkdir($root . '/public/api', 0700, true); mkdir($root . '/backend/lib', 0700, true);
    require __DIR__.'/vault-fixture.php';copy_vault_fixture($root);
    mkdir($root . '/database');
    foreach (glob(__DIR__ . '/../database/*.sql') as $file) { copy($file, $root . '/database/' . basename($file)); }
    // a single-site install: without platform.php there are no member accounts
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $file) if (basename($file) !== 'platform.php') copy($file, $root . '/backend/lib/' . basename($file));
    copy(__DIR__ . '/../public/api/oqrs.php', $root . '/public/api/oqrs.php');
    $db = ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass];
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => $db, 'app' => []], true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe','r'],['file',$root . '/server.log','a'],['file',$root . '/server.log','a']], $pipes, $root);
    for ($i = 0; $i < 150; $i++) { if (oqrs_http()[0] === 200) { break; } usleep(100000); }
    [$status, $body] = oqrs_http();
    check_oqrs_test($status === 200 && count($body['data']['stations']) === 1 && $body['data']['stations'][0]['station_callsign'] === 'BA1TEST', 'Only stations open for requests: ' . json_encode($body));
    $pdo->exec('DELETE FROM qsl_oqrs_rate_limits');
    check_oqrs_test(oqrs_http()[0] === 200 && (bool) $pdo->query('SELECT client_hash FROM qsl_oqrs_rate_limits LIMIT 1')->fetchColumn(), 'Local rate-limit table not initialized');
    $input = ['station_id' => 1, 'callsign' => 'test1/p', 'date' => '2026-01-01', 'time' => '12:34', 'band' => '20m', 'mode' => 'ssb', 'qslroute' => 'D',
        'email' => 'test@example.test', 'address' => 'Test postal address', 'message' => '<script>alert(1)</script>'];
    foreach (['date' => '2026-02-30', 'time' => '25:00', 'email' => 'bad', 'qslroute' => 'X', 'callsign' => "a' OR 1=1", 'band' => 'invalid', 'mode' => [], 'address' => ''] as $key => $bad) {
        try { oqrs_input(array_replace($input, [$key => $bad])); throw new LogicException('Invalid input accepted: ' . $key); }
        catch (InvalidArgumentException $error) { }
    }
    check_oqrs_test(oqrs_http(array_replace($input, ['station_id' => 2]))[0] === 422, 'Closed station accepted');
    check_oqrs_test(oqrs_http(array_replace($input, ['station_id' => 3]))[0] === 422, 'Disabled station accepted');
    check_oqrs_test(oqrs_http($input)[0] === 200, 'Submission failed');
    $row = $pdo->query('SELECT * FROM qsl_reply_plans')->fetch();
    check_oqrs_test($row['call_sign'] === 'TEST1/P' && $row['origin'] === 'request' && $row['approval'] === 'pending' && $row['qso_id'] === null && $row['qso_time'] === '2026-01-01 12:34:00' && $row['band'] === '20m' && $row['mode'] === 'SSB'
        && $row['source'] === qso_log_key($pdo) && (int) $row['received'] === 0 && (int) $row['replied'] === 0, 'Request to review, no QSO in the log: ' . json_encode($row));
    check_oqrs_test($row['address'] === 'Test postal address' && $row['email'] === 'test@example.test' && $row['notes'] === '<script>alert(1)</script>' && $row['qsl_route'] === 'D', 'Address, e-mail and message kept as entered (escaped where shown)');
    check_oqrs_test(oqrs_http(array_replace($input, ['message' => 'overwrite attempt']))[0] === 200, 'Duplicate not accepted idempotently');
    check_oqrs_test($pdo->query('SELECT * FROM qsl_reply_plans')->fetchAll() === [$row], 'Duplicate inserted or overwrote original');
    check_oqrs_test(oqrs_http(array_replace($input, ['date' => '2026-02-30']))[0] === 422, 'HTTP date validation failed');
    check_oqrs_test(oqrs_http($input)[0] === 429, 'Rate limit failed');
    check_oqrs_test(!isset(oqrs_http()[1]['data']['requests']), 'Private requests leaked');

    // ---- look-up flow: call sign -> QSOs (no dates), dates checked, several QSOs at once with the logged times
    $pdo->exec('DELETE FROM qsl_oqrs_rate_limits');
    [$s, $b] = oqrs_http(null, 'action=lookup&callsign=ja1aaa');
    $ids = array_column($b['data']['qsos'] ?? [], 'id');
    check_oqrs_test($s === 200 && $b['data']['callsign'] === 'JA1AAA' && $ids === [16, 12, 11, 10], 'Look-up: open station only, newest first: ' . json_encode($b));
    check_oqrs_test(!preg_match('/2026|08:44|time|date/', json_encode($b['data']['qsos'])), 'Look-up never shows dates or times');
    check_oqrs_test($b['data']['qsos'][1] === ['id' => 12, 'station_id' => 1, 'station_callsign' => 'BA1TEST', 'band' => '15m', 'mode' => 'SSB'] && $b['data']['qsos'][0]['mode'] === 'FT4', 'Look-up row: ' . json_encode($b['data']['qsos']));
    check_oqrs_test(oqrs_http(null, 'action=lookup&callsign=' . urlencode("x' OR 1=1"))[0] === 422, 'Bad call sign refused');
    $verify = fn(array $qsos, string $call = 'JA1AAA') => oqrs_http(['callsign' => $call, 'qsos' => $qsos], 'action=verify');
    // times to the minute; within 50 minutes of a QSO of that call on the same station, band and mode (UTC or Beijing time)
    [$s, $b] = $verify([['qso_id' => 10, 'date' => '2026-05-03', 'time' => '12:20'], ['qso_id' => 12, 'date' => '2026-06-02', 'time' => '07:50'], ['qso_id' => 12, 'date' => '2026-06-02', 'time' => '09:00'], ['qso_id' => 11, 'date' => '2026-05-01', 'time' => '09:30'], ['qso_id' => 10, 'date' => '2026-05-01', 'time' => '09:40']]);
    check_oqrs_test($s === 200 && array_column($b['data']['results'], 'ok') === [true, true, false, true, false], 'Times: another QSO on the same band counts, Beijing time accepted, beyond 50 minutes refused: ' . json_encode($b));
    check_oqrs_test(!preg_match('/2026|time|qso/', json_encode($b['data'])), 'Pre-check says only yes / no');
    check_oqrs_test($verify([['qso_id' => 10, 'date' => '2026-05-01']])[0] === 422, 'A time is required');
    check_oqrs_test($verify([['qso_id' => 13, 'date' => '2026-05-01', 'time' => '09:00']])[0] === 422 && $verify([['qso_id' => 15, 'date' => '2026-05-01', 'time' => '08:44']])[0] === 422, 'Closed station or another call sign\'s QSO refused');
    $count = static fn(): int => (int) $pdo->query('SELECT COUNT(*) FROM qsl_reply_plans')->fetchColumn(); $before = $count();
    $shared = ['callsign' => 'ja1aaa', 'qslroute' => 'B', 'email' => '', 'address' => '', 'message' => 'Thanks', 'language' => 'ja'];
    [$s, $b] = oqrs_http($shared + ['qsos' => [['qso_id' => 10, 'date' => '2026-05-01', 'time' => '08:44'], ['qso_id' => 12, 'date' => '2026-06-04', 'time' => '07:30']]]);
    check_oqrs_test($s === 422 && ($b['failed'] ?? []) === ['#2'] && $count() === $before, 'One wrong time: nothing submitted, the wrong one named: ' . json_encode($b));
    check_oqrs_test(!str_contains((string) ($b['error'] ?? ''), '50'), 'The tolerance is never told to the visitor');
    [$s, $b] = oqrs_http($shared + ['qsos' => [['qso_id' => 10, 'date' => '2026-05-01', 'time' => '08:40'], ['qso_id' => 12, 'date' => '2026-06-02', 'time' => '07:31']]]);
    check_oqrs_test($s === 200 && ($b['data']['count'] ?? 0) === 2, 'Two QSOs submitted: ' . json_encode($b));
    $rows = $pdo->query("SELECT * FROM qsl_reply_plans WHERE call_sign='JA1AAA' ORDER BY qso_time")->fetchAll();
    check_oqrs_test(count($rows) === 2 && $rows[0]['qso_time'] === '2026-05-01 08:44:30' && $rows[0]['band'] === '20m' && $rows[0]['mode'] === 'FT8' && (int) $rows[0]['qso_id'] === 10
        && $rows[1]['qso_time'] === '2026-06-01 23:30:00' && $rows[1]['band'] === '15m' && (int) $rows[1]['station_id'] === 1 && (int) $rows[1]['qso_id'] === 12 && $rows[1]['qsl_route'] === 'B'
        && $rows[0]['notice_language'] === 'ja' && $rows[0]['notes'] === 'Thanks' && $rows[0]['approval'] === 'pending', 'Requests linked to the logged QSOs with their time, band, mode and station: ' . json_encode($rows));
    check_oqrs_test(oqrs_http($shared + ['qsos' => [['qso_id' => 10, 'date' => '2026-05-01', 'time' => '08:40']]])[0] === 200 && $count() === $before + 2, 'The same QSO asked again: no second request');
    // a reply already planned because the visitor's card arrived: the request joins it and waits for review
    $pdo->prepare("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,received,replied,scheduled,address,email,notes,notice_language,notice_body) VALUES(?,?,16,'JA1AAA','2026-06-10 10:00:00',1,'receipt','approved','10m','FT4','B',1,0,1,'','','','zh','')")->execute([qso_log_key($pdo), qso_log_key($pdo)]);
    $pdo->exec('DELETE FROM qsl_oqrs_rate_limits');
    check_oqrs_test(oqrs_http(array_replace($shared, ['qslroute' => 'D', 'address' => 'New street 1', 'email' => 'ja@example.test']) + ['qsos' => [['qso_id' => 16, 'date' => '2026-06-10', 'time' => '18:10']]])[0] === 200, 'Request for a planned reply');
    $joined = $pdo->query('SELECT * FROM qsl_reply_plans WHERE qso_id=16')->fetchAll();
    check_oqrs_test(count($joined) === 1 && $joined[0]['origin'] === 'both' && $joined[0]['approval'] === 'pending' && $joined[0]['address'] === 'New street 1' && $joined[0]['email'] === 'ja@example.test' && $joined[0]['qsl_route'] === 'D' && (int) $joined[0]['received'] === 1, 'One plan: received and requested: ' . json_encode($joined));
    check_oqrs_test(oqrs_http($shared + ['qsos' => []])[0] === 422, 'Empty selection refused');

    // ---- Eyeball card (physical card exchanged without a QSO): direct mail only; the visitor must already have mailed
    // theirs (ordinary letter, registered letter + number, courier + number + company); kept on this site as a request
    // to review (no QSO), one open request per call sign and station
    $courierCodes = array_column(oqrs_eyeball_couriers(), 'code');
    $chinaPost = array_column(oqrs_eyeball_couriers(), 'names', 'code')['chinapost'] ?? [];
    check_oqrs_test(in_array('sf', $courierCodes, true) && in_array('other', $courierCodes, true) && !in_array('cn_letter', $courierCodes, true)
        && ($chinaPost['zh'] ?? '') === '中国邮政' && ($chinaPost['en'] ?? '') === 'China Post', 'Courier list (China Post by its plain name)');
    $eye = ['kind' => 'eyeball', 'callsign' => 'bv2xyz', 'station_id' => '1', 'mail_method' => 'express', 'tracking_no' => 'sf 1234 5678', 'courier' => 'sf', 'address' => 'Eyeball address', 'email' => '', 'message' => 'Nice card', 'language' => 'en'];
    foreach ([['mail_method' => ''], ['mail_method' => 'pigeon'], ['mail_method' => 'registered', 'tracking_no' => ''], ['courier' => ''], ['courier' => 'cn_letter'], ['courier' => 'other'], ['tracking_no' => 'x!'], ['address' => ' ']] as $bad) {
        try { oqrs_eyeball_input(array_replace($eye, $bad)); throw new LogicException('Eyeball input accepted: ' . json_encode($bad)); } catch (InvalidArgumentException $error) { }
    }
    check_oqrs_test(oqrs_eyeball_input(array_replace($eye, ['mail_method' => 'letter', 'tracking_no' => '']))['mailed'] === 'Eyeball：对方已寄出卡片（平信，无单号）', 'Ordinary letter needs no number');
    check_oqrs_test(oqrs_eyeball_input(array_replace($eye, ['mail_method' => 'registered', 'tracking_no' => 'rr123456789cn']))['mailed'] === 'Eyeball：对方已寄出卡片（挂号信，单号 RR123456789CN）', 'Registered letter with number');
    check_oqrs_test(oqrs_eyeball_input(array_replace($eye, ['courier' => 'other', 'courier_name' => 'Local Post']))['mailed'] === 'Eyeball：对方已寄出卡片（快递：Local Post，单号 SF12345678）', 'Other courier by name');
    // the station may mail first (setting off): the method becomes optional, but when given it is still checked
    check_oqrs_test(oqrs_eyeball_input(array_replace($eye, ['mail_method' => '']), false)['mailed'] === 'Eyeball：对方尚未寄卡', 'Mail first: no method needed');
    try { oqrs_eyeball_input(array_replace($eye, ['mail_method' => '']), true); throw new LogicException('Method skipped while required'); } catch (InvalidArgumentException $error) { }
    try { oqrs_eyeball_input(array_replace($eye, ['mail_method' => 'registered', 'tracking_no' => '']), false); throw new LogicException('Registered letter without number'); } catch (InvalidArgumentException $error) { }
    check_oqrs_test(oqrs_http()[1]['data']['eyeball_requires_card'] === true, 'Eyeball cards wait for the visitor\'s card by default');
    $pdo->exec('DELETE FROM qsl_oqrs_rate_limits');
    check_oqrs_test(oqrs_http(array_replace($eye, ['tracking_no' => '']))[0] === 422, 'Eyeball over HTTP: a courier needs a number');
    check_oqrs_test(oqrs_http(array_replace($eye, ['station_id' => 3]))[0] === 422, 'Eyeball: closed station refused');
    check_oqrs_test(oqrs_http($eye)[0] === 200 && oqrs_http(array_replace($eye, ['message' => 'again']))[0] === 200, 'Eyeball submitted (repeat accepted quietly)');
    $plans = $pdo->query("SELECT * FROM qsl_reply_plans WHERE origin='eyeball'")->fetchAll();
    check_oqrs_test(count($plans) === 1 && $plans[0]['call_sign'] === 'BV2XYZ' && $plans[0]['qso_id'] === null && $plans[0]['approval'] === 'pending' && $plans[0]['qsl_route'] === 'D'
        && $plans[0]['address'] === 'Eyeball address' && $plans[0]['notes'] === "Eyeball：对方已寄出卡片（快递：顺丰速运，单号 SF12345678）\nNice card" && $plans[0]['notice_language'] === 'en'
        && $plans[0]['sync_status'] === 'none' && (int) $plans[0]['received'] === 0, 'Eyeball request stored for review: ' . json_encode($plans));
    check_oqrs_test(array_column(oqrs_http()[1]['data']['couriers'] ?? [], 'code') === $courierCodes, 'Request page gets the courier list');

    // no station open for requests: the page is closed
    $pdo->exec('UPDATE qsl_stations SET requests=0'); array_map('unlink', glob($root . '/backend/cache/*.*') ?: []);
    check_oqrs_test(oqrs_http()[0] === 503 && oqrs_http(null, 'action=directory')[1]['data']['stations'] === [], 'No open station: requests closed');
    echo "PASS: visitor requests over HTTP — stored for review with the logged QSO, duplicates, joining a planned reply, closed and switched-off stations, input validation, privacy, rate limit, no open station, Eyeball requests (mailing method, number, courier). Isolated database only.\n";
} catch (Throwable $error) {
    if (is_file($root . '/server.log')) { fwrite(STDERR, substr(file_get_contents($root . '/server.log'), -4000)); }
    throw $error;
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $pdo->exec('DROP DATABASE `' . $name . '`');
    if (is_dir($root) && strpos(realpath($root), realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'qsl_oqrs_test_') === 0) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) { $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); }
        rmdir($root);
    }
}
