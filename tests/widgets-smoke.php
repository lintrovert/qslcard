<?php
declare(strict_types=1);
// Widgets over HTTP (real endpoints, sandboxed site, isolated databases, a stand-in Wavelog with its CAT table):
// settings defaults (request box on, radio off, log box following the Public Log page until saved), sign-in, checks,
// audit, each card saved on its own; the radio status — closed until switched on, ON AIR from the owner's radios only
// (another Wavelog user's never), only the latest or all, name / power / split / satellite, the time limit, OFF AIR with
// or without the last time seen, own call sign only, theme and text size, unreadable CAT table (settings say why, the
// box says unavailable), no Wavelog connection; the request box and the log box switched on and off on their own (the
// log box needs public logs allowed); every box framable by any site and free of scripts. Plus the pure helpers.
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $localName = 'qsl_widgets_local_' . $suffix; $remoteName = 'qsl_widgets_remote_' . $suffix;
$root = sys_get_temp_dir() . '/qsl_widgets_' . $suffix; $server = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
function app_config(): array { return ['app' => ['admin_token' => 'fixture'], 'db' => []]; }
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/widgets.php';

/** [status, decoded JSON, raw body, lower-case headers] */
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
function framable(array $headers): bool { return !isset($headers['x-frame-options']) && str_contains($headers['content-security-policy'] ?? '', 'frame-ancestors *;') && str_contains($headers['content-security-policy'] ?? '', "script-src 'self'"); }
function forget_radios(): void { global $root; foreach (glob($root . '/backend/cache/widget-radio-*.cache') ?: [] as $file) @unlink($file); }

try {
    // ---- pure helpers
    check(widget_mhz(14074000) === '14.074' && widget_mhz(7074500) === '7.0745' && widget_mhz(145800000) === '145.800' && widget_mhz(14000000) === '14.000', 'MHz text');
    check(widget_ago(30) === ['just now', '刚刚'] && widget_ago(180) === ['3 min ago', '3 分钟前'] && widget_ago(7300) === ['2 h ago', '2 小时前'] && widget_ago(86400) === ['1 day ago', '1 天前'] && widget_ago(3 * 86400)[0] === '3 days ago', 'Ago text');
    $now = 2000000000;
    $rows = [widget_radio_row(['radio' => 'A', 'frequency' => 14074000, 'mode' => 'ft8', 'seen' => $now - 1800]), widget_radio_row(['radio' => 'B', 'frequency' => '7074000', 'seen' => $now - 1801])];
    $state = widget_radio_state($rows, ['timeout_min' => 30, 'only_latest' => false] + WIDGET_RADIO_DEFAULTS, $now);
    check($state['on_air'] && count($state['radios']) === 1 && $state['radios'][0]['radio'] === 'A' && $state['radios'][0]['mode'] === 'FT8' && $state['updated'] === $now - 1800 && $state['last_seen'] === $now - 1800, 'Time limit edge: exactly 30 min is on air, a second more is not');
    $off = widget_radio_state([$rows[1]], WIDGET_RADIO_DEFAULTS, $now);
    check(!$off['on_air'] && $off['radios'] === [] && $off['updated'] === null && $off['last_seen'] === $now - 1801, 'Off air keeps the last time seen');
    check(widget_radio_state([], WIDGET_RADIO_DEFAULTS, $now) === ['on_air' => false, 'radios' => [], 'updated' => null, 'last_seen' => null], 'No radios at all');
    $merged = widget_merge_radios([['radio' => 'IC-7300', 'seen' => 5] + $rows[0]], [['radio' => 'ic-7300', 'seen' => 9] + $rows[0], ['radio' => 'X', 'seen' => 7] + $rows[0]]);
    check(array_column($merged, 'radio') === ['ic-7300', 'X'], 'One per radio name, newest first');
    $sat = widget_radio_parts(widget_radio_row(['radio' => 'IC-9700', 'frequency' => 435640000, 'frequency_rx' => 145935000, 'mode' => 'USB', 'mode_rx' => 'LSB', 'prop_mode' => 'SAT', 'sat_name' => 'RS-44', 'seen' => 1]));
    check($sat === ['frequency' => 'TX 435.640 / RX 145.935 MHz', 'mode' => 'USB / LSB', 'band' => '', 'satellite' => 'SAT RS-44'], 'Satellite parts: ' . json_encode($sat));
    check(widget_radio_parts(widget_radio_row(['radio' => 'R', 'frequency' => 7074000, 'frequency_rx' => 7074000, 'mode' => 'LSB', 'seen' => 1]))['frequency'] === '7.074 MHz' && widget_radio_parts(widget_radio_row(['radio' => 'R', 'frequency' => 7074000, 'mode' => 'LSB', 'seen' => 1]))['band'] === '40m', 'Simplex parts and band');
    foreach ([['timeout_min' => 4], ['timeout_min' => 1441], ['timeout_min' => '30'], ['show_name' => 1]] as $bad) {
        try { widget_radio_options($bad + WIDGET_RADIO_DEFAULTS, true); check(false, 'Bad radio option accepted: ' . json_encode($bad)); } catch (InvalidArgumentException $error) { $checks++; }
    }
    check(widget_radio_options(['timeout_min' => 9999], false) === WIDGET_RADIO_DEFAULTS, 'Stored junk falls back to defaults');

    // ---- stand-in Wavelog: stations 1 and 2 belong to Wavelog user 7 (ours), station 3 to user 9 (someone else)
    $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4"); $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4");
    $local = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, $opts); ensure_qsl_schema($local, dirname(__DIR__));
    $remote = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$remoteName;charset=utf8mb4", $user, $pass, $opts);
    $remote->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY BIGINT AUTO_INCREMENT PRIMARY KEY, station_id INT, COL_CALL VARCHAR(32), COL_TIME_ON DATETIME, COL_BAND VARCHAR(10), COL_MODE VARCHAR(20))');
    $remote->exec('CREATE TABLE station_profile (station_id INT PRIMARY KEY, user_id INT, station_callsign VARCHAR(32), oqrs INT)');
    $remote->exec("INSERT INTO station_profile VALUES (1,7,'BA1TEST',1),(2,7,'BA1TEST/P',0),(3,9,'ZZ9OTHER',0)");
    // Wavelog's CAT table as its installer creates it
    $remote->exec('CREATE TABLE cat (id INT AUTO_INCREMENT PRIMARY KEY, radio VARCHAR(250) NOT NULL, frequency BIGINT NULL, mode VARCHAR(10) NULL, frequency_rx BIGINT NULL, mode_rx VARCHAR(10) NULL,
        sat_name VARCHAR(255) NULL, `timestamp` TIMESTAMP NULL, user_id BIGINT NULL, power INT DEFAULT 0, prop_mode VARCHAR(10) NULL, operator INT NOT NULL DEFAULT 0)');
    $ago = static fn(int $seconds) => gmdate('Y-m-d H:i:s', time() - $seconds);
    $insert = $remote->prepare('INSERT INTO cat (radio,frequency,mode,frequency_rx,mode_rx,sat_name,`timestamp`,user_id,power,prop_mode) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $insert->execute(['IC-7300', 14074000, 'FT8', null, null, null, $ago(130), 7, 100, null]);
    $insert->execute(['IC-9700', 435640000, 'USB', 145935000, 'LSB', 'RS-44', $ago(600), 7, 0, 'SAT']);
    $insert->execute(['FT-991A', 7030000, 'CW', null, null, null, $ago(3 * 3600 + 60), 7, 0, null]);
    $insert->execute(['SECRET-RIG', 28400000, 'USB', null, null, null, $ago(10), 9, 50, null]);
    $insert->execute(['NEVER', 3573000, 'FT8', null, null, null, null, 7, 0, null]);
    $bridge = ['enabled' => true, 'station_ids' => [1, 2], 'database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $remoteName, 'username' => $user, 'password' => $pass]];

    // ---- sandboxed site over the isolated databases
    foreach (['/public/api', '/backend/lib', '/backend/tenant-config', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (glob(__DIR__ . '/../database/*.sql') as $file) copy($file, $root . '/database/' . basename($file));
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $file) copy($file, $root . '/backend/lib/' . basename($file));
    foreach (['widget.php', 'widget-log.php', 'widget-radio.php', 'widget-settings.php', 'platform.php'] as $file) copy(__DIR__ . '/../public/api/' . $file, $root . '/public/api/' . $file);
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $localName, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => 'isolated-test-token', 'timezone' => 'UTC'], 'wavelog' => ['callsign' => 'BA1TEST', 'site_url' => 'https://wavelog.example', 'token' => 'fixture-token']], true) . ';');
    file_put_contents($root . '/backend/oqrs.config.php', '<?php return ' . var_export($bridge, true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 50 && http('widget.php')[0] === 0; $i++) usleep(100000);

    // ---- settings: sign-in, defaults (the log box follows the Public Log page until saved)
    check(http('widget-settings.php')[0] === 401 && http('widget-settings.php', ['qcr' => []], false, 'PUT')[0] === 401, 'Settings need sign-in');
    $local->exec('INSERT INTO qsl_public_log_settings (id,enabled) VALUES (1,1)');
    check(http('widget-settings.php', null, true)[1]['data']['widgets']['log']['enabled'] === true, 'Unsaved log box follows an open Public Log page');
    $local->exec('UPDATE qsl_public_log_settings SET enabled=0');
    [$status, $body, $raw] = http('widget-settings.php', null, true);
    $data = $body['data'] ?? [];
    check($status === 200 && $data['widgets']['qcr']['enabled'] === true && $data['widgets']['log']['enabled'] === false && $data['widgets']['radio']['enabled'] === false
        && $data['widgets']['radio']['options'] === WIDGET_RADIO_DEFAULTS && $data['widgets']['qcr']['embed'] === widget_embed_defaults('qcr') && $data['widgets']['radio']['embed'] === widget_embed_defaults('radio')
        && $data['station'] === 'BA1TEST' && $data['configured'] === true && $data['wavelog'] === true && $data['log_allowed'] === false, 'Defaults: ' . $raw);
    check($data['radio']['ok'] === true && array_column($data['radio']['radios'], 'radio') === ['IC-7300', 'IC-9700', 'FT-991A'] && !str_contains($raw, 'SECRET-RIG') && !str_contains($raw, 'NEVER'), 'Settings list our radios, newest first: ' . json_encode($data['radio']));
    check(!str_contains($raw, $pass === '' ? 'no-password-fixture' : $pass) && !str_contains($raw, $remoteName), 'No database details in the answer');

    // ---- closed by default; never a script; framable by any site
    [$status, , $html, $headers] = http('widget-radio.php?station=BA1TEST');
    check($status === 404 && str_contains($html, 'id="radioClosed"') && !str_contains($html, 'IC-7300') && !preg_match('/<script/i', $html) && framable($headers), 'Radio box closed by default, framable, no script');

    // ---- checks on save
    $form = ['qcr' => $data['widgets']['qcr'], 'log' => $data['widgets']['log'], 'radio' => $data['widgets']['radio']];
    $bad = [
        ['radio', 'options', ['timeout_min' => 4]], ['radio', 'options', ['timeout_min' => 1441]], ['radio', 'options', ['show_power' => 'yes']],
        ['radio', 'embed', ['width' => 150]], ['radio', 'embed', ['width' => 1700]], ['radio', 'embed', ['height' => 59]], ['radio', 'embed', ['text' => 'xl']],
        ['qcr', 'embed', ['theme' => 'blue']], ['qcr', 'embed', ['size' => 'huge']], ['log', 'embed', ['qso_count' => 51]], ['log', 'embed', ['qso_count' => '10']],
    ];
    foreach ($bad as [$widget, $part, $change]) {
        $try = $form; $try[$widget][$part] = array_replace($try[$widget][$part], $change);
        check(http('widget-settings.php', $try, true, 'PUT')[0] === 422, 'Refused: ' . json_encode([$widget, $change]));
    }
    check(http('widget-settings.php', array_replace($form, ['radio' => ['enabled' => 'yes'] + $form['radio']]), true, 'PUT')[0] === 422 && http('widget-settings.php', ['qcr' => $form['qcr']], true, 'PUT')[0] === 422, 'Refused: bad switch, missing widgets');
    $refused = http('widget-settings.php', array_replace($form, ['log' => ['enabled' => true] + $form['log']]), true, 'PUT');
    check($refused[0] === 422 && str_contains($refused[1]['error'], '系统管理员'), 'Log box cannot open while public logs are not allowed');
    check((int) $local->query('SELECT COUNT(*) FROM qsl_widget_settings')->fetchColumn() === 0, 'Nothing saved by refused requests');

    // ---- radio on: only the latest, name shown, power hidden
    $form['radio']['enabled'] = true;
    [$status, $body, $raw] = http('widget-settings.php', $form, true, 'PUT');
    check($status === 200 && $body['data']['widgets']['radio']['enabled'] === true && (int) $local->query('SELECT COUNT(*) FROM qsl_widget_settings')->fetchColumn() === 3, 'Radio switched on, all rows saved: ' . $raw);
    $audit = $local->query("SELECT details FROM qsl_business_audit WHERE action='settings_widgets'")->fetchAll(PDO::FETCH_COLUMN);
    check(count($audit) === 1 && json_decode($audit[0], true)['fields'] === ['radio.enabled'], 'Audited with the changed field: ' . json_encode($audit));
    check(http('widget-settings.php', $form, true, 'PUT')[0] === 200 && (int) $local->query("SELECT COUNT(*) FROM qsl_business_audit WHERE action='settings_widgets'")->fetchColumn() === 1, 'Unchanged save not audited');
    [$status, , $html, $headers] = http('widget-radio.php?station=BA1TEST');
    check($status === 200 && framable($headers) && !preg_match('/<script/i', $html) && str_contains($html, 'data-state="on"') && str_contains($html, 'ON AIR · 在线') && str_contains($html, '<meta http-equiv="refresh" content="60">'), 'Radio box on air: ' . substr($html, -1200));
    check(str_contains($html, '14.074 MHz') && str_contains($html, '>FT8<') && str_contains($html, '>20m<') && str_contains($html, '>IC-7300<') && !str_contains($html, 'IC-9700') && !str_contains($html, 'SECRET-RIG') && !str_contains($html, ' W</span>')
        && str_contains($html, 'Updated 2 min ago') && str_contains($html, '2 分钟前更新') && str_contains($html, 'data-theme="dark"') && str_contains($html, 'class="size-m"'), 'Only the latest radio, with name, without power');
    $html = http('widget-radio.php?station=ba1test&theme=light&size=l')[2];
    check(str_contains($html, 'data-theme="light"') && str_contains($html, 'class="size-l"') && str_contains(http('widget-radio.php?size=%3Cx%3E')[2], 'class="size-m"'), 'Theme and text size (unknown sizes ignored)');
    check(http('widget-radio.php?station=XX1XX')[0] === 404, 'Radio box only for the account\'s own call sign');

    // ---- every radio within the limit, power shown, name hidden; a longer limit takes in the older one
    $form['radio']['options'] = ['only_latest' => false, 'show_power' => true, 'show_name' => false] + $form['radio']['options'];
    check(http('widget-settings.php', $form, true, 'PUT')[0] === 200, 'Options saved');
    $html = http('widget-radio.php')[2];
    check(substr_count($html, '<li>') === 2 && str_contains($html, 'TX 435.640 / RX 145.935 MHz') && str_contains($html, '>USB / LSB<') && str_contains($html, '>SAT RS-44<') && !str_contains($html, '>70cm<')
        && str_contains($html, '>100 W<') && !str_contains($html, 'IC-7300') && !str_contains($html, 'FT-991A'), 'All fresh radios, satellite split, power, no names');
    $form['radio']['options']['timeout_min'] = 240;
    check(http('widget-settings.php', $form, true, 'PUT')[0] === 200 && substr_count(http('widget-radio.php')[2], '<li>') === 3, 'Longer limit shows the 3-hour-old radio');

    // ---- off air: last seen, or not
    $remote->exec("UPDATE cat SET `timestamp` = '" . $ago(5 * 3600 + 100) . "' WHERE user_id = 7 AND `timestamp` IS NOT NULL"); forget_radios();
    $html = http('widget-radio.php')[2];
    check(str_contains($html, 'data-state="off"') && str_contains($html, 'OFF AIR · 离线') && str_contains($html, 'Last seen 5 h ago') && str_contains($html, '上次在线：5 小时前') && !str_contains($html, '<li>'), 'Off air with the last time seen');
    $form['radio']['options']['last_seen'] = false;
    check(http('widget-settings.php', $form, true, 'PUT')[0] === 200 && str_contains(http('widget-radio.php')[2], 'Not on the air right now') && !str_contains(http('widget-radio.php')[2], 'Last seen'), 'Off air without the last time seen');

    // ---- the CAT table cannot be read: the owner is told why, visitors see "unavailable"
    $remote->exec('RENAME TABLE cat TO cat_away'); forget_radios();
    $read = http('widget-settings.php', null, true)[1]['data']['radio'];
    check($read['ok'] === false && str_contains($read['error'], '电台表（cat）'), 'Settings explain the unreadable CAT table: ' . json_encode($read));
    [$status, , $html] = http('widget-radio.php');
    check($status === 503 && str_contains($html, 'data-state="unavailable"') && str_contains($html, 'unavailable'), 'Radio box says unavailable');
    $remote->exec('RENAME TABLE cat_away TO cat'); forget_radios();
    check(http('widget-settings.php', null, true)[1]['data']['radio']['ok'] === true, 'Readable again');

    // ---- no Wavelog connection: nothing to read, off air
    file_put_contents($root . '/backend/oqrs.config.php', '<?php return ' . var_export(['enabled' => false, 'station_ids' => []] + $bridge, true) . ';'); forget_radios();
    $read = http('widget-settings.php', null, true)[1]['data'];
    check($read['configured'] === false && $read['radio']['ok'] === true && $read['radio']['radios'] === [] && str_contains(http('widget-radio.php')[2], 'data-state="off"'), 'Without Wavelog: no radios, off air');
    file_put_contents($root . '/backend/oqrs.config.php', '<?php return ' . var_export($bridge, true) . ';'); forget_radios();

    // ---- the request box: on by default, switched off on its own
    [$status, , $html, $headers] = http('widget.php?station=BA1TEST');
    check($status === 200 && str_contains($html, 'id="widgetForm"') && framable($headers) && !preg_match('/<script/i', $html), 'Request box on, framable');
    $form['qcr']['enabled'] = false;
    check(http('widget-settings.php', $form, true, 'PUT')[0] === 200, 'Request box switched off');
    [$status, , $html, $headers] = http('widget.php?station=BA1TEST');
    check($status === 404 && str_contains($html, 'id="widgetClosed"') && !str_contains($html, 'id="widgetForm"') && ($headers['cache-control'] ?? '') === 'no-store', 'Request box closed');
    check(http('widget-radio.php')[0] === 200, 'Radio box unaffected by the request box switch');
    $form['qcr']['enabled'] = true;
    check(http('widget-settings.php', $form, true, 'PUT')[0] === 200 && http('widget.php')[0] === 200, 'Request box back on');

    // ---- the log box: needs public logs allowed, then its own switch (the Public Log page stays off)
    check(http('platform.php', ['action' => 'public_log', 'enabled' => true], true, 'POST')[0] === 200, 'Public logs allowed');
    check(http('widget-log.php')[0] === 404, 'Log box still closed (its own switch is off)');
    $form['log']['enabled'] = true; $form['log']['embed'] = ['size' => 'custom', 'width' => 600, 'height' => 500, 'qso_count' => 15] + $form['log']['embed'];
    [$status, $body] = http('widget-settings.php', $form, true, 'PUT');
    check($status === 200 && $body['data']['widgets']['log']['enabled'] === true && $body['data']['widgets']['log']['embed']['qso_count'] === 15 && $body['data']['public_log']['enabled'] === 0, 'Log box on while the page stays off');
    [$status, , $html, $headers] = http('widget-log.php?station=BA1TEST');
    check($status === 200 && str_contains($html, 'BA1TEST Logbook') && framable($headers), 'Log box open without the Public Log page');
    check(http('platform.php', ['action' => 'public_log', 'enabled' => false], true, 'POST')[0] === 200 && http('widget-log.php')[0] === 404, 'Log box closes with the global switch');
    check(http('widget-settings.php', $form, true, 'PUT')[0] === 200, 'A box already on may stay on while public logs are not allowed');

    echo "PASS: widgets — $checks checks: settings defaults (log box follows the page until saved), sign-in, checks and audit; radio status closed until on, own radios only, latest or all, name / power / split / satellite, time limit edge, off air with or without last seen, own call sign, theme and size, unreadable CAT table, no Wavelog; request and log boxes switched on their own (log box needs public logs allowed); all framable by any site, no scripts\n";
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    if (is_dir($root)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); } @rmdir($root); }
    foreach ([$localName, $remoteName] as $db) { try { $admin->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable $e) {} }
}
