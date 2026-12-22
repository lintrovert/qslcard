<?php
declare(strict_types=1);
// Widgets over HTTP (real endpoints, sandboxed site, isolated databases): settings defaults (request box on, log box
// following the Public Log page until saved), sign-in, checks, audit; the request box and the log box switched on and off
// on their own (the log box needs public logs allowed); both boxes framable by any site and free of scripts.
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $localName = 'qsl_widgets_' . $suffix;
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

try {
    $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4");
    $local = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, $opts); ensure_qsl_schema($local, dirname(__DIR__));
    require __DIR__ . '/log-fixture.php'; fixture_station($local, 1, 'BA1TEST');

    // ---- sandboxed site over the isolated databases
    foreach (['/public/api', '/backend/lib', '/backend/tenant-config', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (glob(__DIR__ . '/../database/*.sql') as $file) copy($file, $root . '/database/' . basename($file));
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $file) copy($file, $root . '/backend/lib/' . basename($file));
    foreach (['widget.php', 'widget-log.php', 'widget-settings.php', 'platform.php'] as $file) copy(__DIR__ . '/../public/api/' . $file, $root . '/public/api/' . $file);
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $localName, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => 'isolated-test-token', 'timezone' => 'UTC']], true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 150 && http('widget.php')[0] === 0; $i++) usleep(100000);

    // ---- settings: sign-in, defaults (the log box follows the Public Log page until saved)
    check(http('widget-settings.php')[0] === 401 && http('widget-settings.php', ['qcr' => []], false, 'PUT')[0] === 401, 'Settings need sign-in');
    $local->exec('INSERT INTO qsl_public_log_settings (id,enabled) VALUES (1,1)');
    check(http('widget-settings.php', null, true)[1]['data']['widgets']['log']['enabled'] === true, 'Unsaved log box follows an open Public Log page');
    $local->exec('UPDATE qsl_public_log_settings SET enabled=0');
    [$status, $body, $raw] = http('widget-settings.php', null, true);
    $data = $body['data'] ?? [];
    check($status === 200 && $data['widgets']['qcr']['enabled'] === true && $data['widgets']['log']['enabled'] === false
        && array_keys($data['widgets']) === ['qcr', 'log'] && $data['widgets']['qcr']['embed'] === widget_embed_defaults('qcr') && $data['widgets']['log']['embed'] === widget_embed_defaults('log')
        && $data['station'] === 'BA1TEST' && $data['configured'] === true && $data['log'] === true && $data['log_allowed'] === false, 'Defaults: ' . $raw);
    check(!str_contains($raw, $pass === '' ? 'no-password-fixture' : $pass) && !str_contains($raw, $localName), 'No database details in the answer');

    // ---- the log box is closed by default; never a script; framable by any site
    [$status, , $html, $headers] = http('widget-log.php?station=BA1TEST');
    check($status === 404 && !preg_match('/<script/i', $html) && framable($headers), 'Log box closed by default, framable, no script');

    // ---- checks on save
    $form = ['qcr' => $data['widgets']['qcr'], 'log' => $data['widgets']['log']];
    $bad = [
        ['qcr', 'embed', ['width' => 150]], ['log', 'embed', ['width' => 1700]], ['qcr', 'embed', ['height' => 59]],
        ['qcr', 'embed', ['theme' => 'blue']], ['qcr', 'embed', ['size' => 'huge']], ['log', 'embed', ['qso_count' => 51]], ['log', 'embed', ['qso_count' => '10']],
    ];
    foreach ($bad as [$widget, $part, $change]) {
        $try = $form; $try[$widget][$part] = array_replace($try[$widget][$part], $change);
        check(http('widget-settings.php', $try, true, 'PUT')[0] === 422, 'Refused: ' . json_encode([$widget, $change]));
    }
    check(http('widget-settings.php', array_replace($form, ['qcr' => ['enabled' => 'yes'] + $form['qcr']]), true, 'PUT')[0] === 422 && http('widget-settings.php', ['qcr' => $form['qcr']], true, 'PUT')[0] === 422, 'Refused: bad switch, missing widgets');
    $refused = http('widget-settings.php', array_replace($form, ['log' => ['enabled' => true] + $form['log']]), true, 'PUT');
    check($refused[0] === 422 && str_contains($refused[1]['error'], '系统管理员'), 'Log box cannot open while public logs are not allowed');
    check((int) $local->query('SELECT COUNT(*) FROM qsl_widget_settings')->fetchColumn() === 0, 'Nothing saved by refused requests');

    // ---- the request box: on by default, switched off on its own
    [$status, , $html, $headers] = http('widget.php?station=BA1TEST');
    check($status === 200 && str_contains($html, 'id="widgetForm"') && framable($headers) && !preg_match('/<script/i', $html), 'Request box on, framable');
    $form['qcr']['enabled'] = false;
    check(http('widget-settings.php', $form, true, 'PUT')[0] === 200 && (int) $local->query('SELECT COUNT(*) FROM qsl_widget_settings')->fetchColumn() === 2, 'Request box switched off');
    $audit = $local->query("SELECT details FROM qsl_business_audit WHERE action='settings_widgets'")->fetchAll(PDO::FETCH_COLUMN);
    check(count($audit) === 1 && json_decode($audit[0], true)['fields'] === ['qcr.enabled'], 'Audited with the changed field: ' . json_encode($audit));
    [$status, , $html, $headers] = http('widget.php?station=BA1TEST');
    check($status === 404 && str_contains($html, 'id="widgetClosed"') && !str_contains($html, 'id="widgetForm"') && ($headers['cache-control'] ?? '') === 'no-store', 'Request box closed');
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

    echo "PASS: widgets — $checks checks: defaults, sign-in, checks and audit; request box and log box on their own switches\n";
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    if (is_dir($root)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); } @rmdir($root); }
    try { $admin->exec("DROP DATABASE IF EXISTS `$localName`"); } catch (Throwable $e) {}
}
