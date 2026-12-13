<?php
declare(strict_types=1);
// Member settings over HTTP (sandboxed site, isolated databases):
// - maps: a member follows the site map by default and never sees its address or key (settings answer), yet their
//   pages get its tiles; their own map once chosen; back to the site map keeps their own stored; a first station-grid
//   save never copies the site map in; accounts saved before the switch existed follow the site map only when they
//   never changed the built-in map;
// - mail: the site mailbox by default; their own mailbox (sealed, password write-only, kept when unchanged) replaces
//   it for what they send; only public servers on mail ports; back to the site mailbox; audit; the system administrator
//   is pointed to 系统设置;
// - footer: one for the whole site, changed by the system administrator only.
function member_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$name = 'qsl_member_settings_' . bin2hex(random_bytes(5)); $root = sys_get_temp_dir() . '/' . $name; $server = null;
$dbUser = getenv('QSL_TEST_DB_USER') ?: 'root'; $dbPass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function member_http(string $path, ?array $data = null, string $token = 'root-fixture', string $method = 'GET'): array {
    global $port;
    $curl = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Admin-Token: ' . $token]]);
    if ($data !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
    $body = (string) curl_exec($curl); $code = curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    return [$code, json_decode($body, true), $body];
}
try {
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
    foreach (['public/api', 'backend/lib', 'database'] as $dir) mkdir($root . '/' . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    foreach (['public/api', 'backend/lib', 'database'] as $dir) foreach (glob(__DIR__ . '/../' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    // what this request would show and send with: the effective tiles of the QSO map and the mailbox (no password)
    file_put_contents($root . '/public/api/probe.php', '<?php require __DIR__."/../../backend/lib/bootstrap.php"; require __DIR__."/../../backend/lib/received.php"; require __DIR__."/../../backend/lib/map-settings.php"; require_admin();
        $m = app_config()["mail"] ?? []; json_response(["data" => ["map" => qsl_map_settings_for("qso"), "mail" => ["enabled" => !empty($m["enabled"]), "host" => $m["host"] ?? "", "username" => $m["username"] ?? "", "from_address" => $m["from_address"] ?? "", "has_password" => ($m["password"] ?? "") !== ""]]]);');
    $config = ['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $dbUser, 'password' => $dbPass], 'app' => ['admin_token' => 'root-fixture', 'admin_username' => 'rootadmin'],
        'mail' => ['enabled' => true, 'transport' => 'smtp', 'host' => 'smtp.site.example', 'port' => 465, 'encryption' => 'ssl', 'auth' => true, 'username' => 'site@site.example', 'password' => 'site-secret', 'from_address' => 'site@site.example']];
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($config, true) . ';');
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 30; $i++) { if (member_http('platform.php')[0] === 200) break; usleep(100000); }
    $account = ['username' => 'member_a', 'password' => 'FixturePassword!123', 'email' => 'a@example.test', 'callsign' => 'VR2ABC'];
    $a = member_http('platform.php', ['action' => 'create'] + $account, 'root-fixture', 'POST'); member_check($a[0] === 201, 'Create A: ' . $a[2]);
    $aDb = 'qsl_u_' . $a[1]['data']['id'];
    $b = member_http('platform.php', ['action' => 'create', 'username' => 'member_b'] + $account, 'root-fixture', 'POST'); member_check($b[0] === 201, 'Create B: ' . $b[2]);
    $bDb = 'qsl_u_' . $b[1]['data']['id'];
    $token = member_http('auth.php', ['username' => 'member_a', 'password' => $account['password']], '', 'POST')[1]['data']['token'] ?? '';
    $bToken = member_http('auth.php', ['username' => 'member_b', 'password' => $account['password']], '', 'POST')[1]['data']['token'] ?? '';
    member_check($token !== '' && $bToken !== '', 'Members signed in');

    // ---- maps
    $siteMap = ['map_type' => 'tianditu_w', 'tile_url' => 'https://t0.tianditu.gov.cn/vec_w/wmts?tk=SITEKEY123', 'attribution' => '天地图', 'show_labels' => true];
    member_check(member_http('map-settings.php', $siteMap, 'root-fixture', 'PUT')[0] === 200, 'Site map saved');
    $rootMaps = member_http('map-settings.php');
    member_check($rootMaps[1]['data']['tile_url'] === $siteMap['tile_url'] && !array_key_exists('use_site', $rootMaps[1]['data']), 'The system administrator edits the site map itself');
    $maps = member_http('map-settings.php', null, $token);
    member_check($maps[0] === 200 && $maps[1]['data']['use_site'] === true && $maps[1]['data']['site']['map_type'] === 'tianditu_w' && $maps[1]['data']['site']['keyed'] === true, 'Member follows the site map: ' . $maps[2]);
    member_check(strpos($maps[2], 'SITEKEY123') === false && strpos($maps[2], 'tianditu.gov.cn') === false, 'Site map address and key never shown to a member');
    member_check(strpos($maps[1]['data']['tile_url'], 'openstreetmap') !== false, 'A member’s own map starts from the built-in one, not the site map');
    member_check(member_http('probe.php', null, $token)[1]['data']['map']['tile_url'] === $siteMap['tile_url'], 'Member pages load the site map tiles');
    $own = ['map_type' => 'xyz', 'tile_url' => 'https://tiles.member.example/{z}/{x}/{y}.png', 'attribution' => 'Mine', 'show_labels' => false, 'use_site' => false];
    $saved = member_http('map-settings.php', $own, $token, 'PUT');
    member_check($saved[0] === 200 && $saved[1]['data']['use_site'] === false && $saved[1]['data']['tile_url'] === $own['tile_url'], 'Own map saved: ' . $saved[2]);
    member_check(member_http('probe.php', null, $token)[1]['data']['map']['tile_url'] === $own['tile_url'], 'Member pages use their own map');
    $back = member_http('map-settings.php', ['use_site' => true], $token, 'PUT');
    member_check($back[0] === 200 && $back[1]['data']['use_site'] === true && $back[1]['data']['tile_url'] === $own['tile_url'], 'Back to the site map keeps their own stored');
    member_check(member_http('probe.php', null, $token)[1]['data']['map']['tile_url'] === $siteMap['tile_url'], 'Site map again');
    member_check(member_http('map-settings.php', ['use_site' => true] + $siteMap, 'root-fixture', 'PUT')[0] === 422, 'The system administrator has no site-map choice');
    member_check(member_http('map-settings.php', ['use_site' => 'yes'], $token, 'PUT')[0] === 422, 'Choice must be true or false');
    // a first station-grid save (no map row yet) keeps member B on the site map without copying it in
    member_check(member_http('account.php', ['station_grid' => 'PM95'], $bToken, 'PUT')[0] === 200, 'Station grid saved');
    $row = $pdo->query('SELECT tile_url,use_site_map,origin_grid FROM `' . $bDb . '`.qsl_map_settings WHERE id=1')->fetch();
    member_check($row && (int) $row['use_site_map'] === 1 && strpos($row['tile_url'], 'SITEKEY123') === false && $row['origin_grid'] === 'PM95', 'Grid save stays on the site map: ' . json_encode($row));
    member_check(member_http('probe.php', null, $bToken)[1]['data']['map']['origin_grid'] === 'PM95', 'Member keeps their own station grid on the site map');
    // saved before the choice existed: built-in map → site map; a changed map → their own
    $pdo->exec('UPDATE `' . $bDb . "`.qsl_map_settings SET use_site_map=NULL, map_type='xyz', tile_url='https://tile.openstreetmap.org/{z}/{x}/{y}.png'");
    member_check(member_http('map-settings.php', null, $bToken)[1]['data']['use_site'] === true, 'Never-changed legacy map follows the site map');
    $pdo->exec('UPDATE `' . $bDb . "`.qsl_map_settings SET tile_url='https://legacy.example/{z}/{x}/{y}.png'");
    member_check(member_http('map-settings.php', null, $bToken)[1]['data']['use_site'] === false, 'Changed legacy map stays their own');

    // ---- mail
    member_check(member_http('account-mail.php')[1]['data'] === ['member' => false, 'site_ready' => true], 'The system administrator is pointed to 系统设置');
    $mail = member_http('account-mail.php', null, $token);
    member_check($mail[0] === 200 && $mail[1]['data']['mode'] === 'site' && $mail[1]['data']['site_ready'] === true && $mail[1]['data']['settings'] === null, 'Site mailbox by default: ' . $mail[2]);
    member_check(member_http('probe.php', null, $token)[1]['data']['mail']['host'] === 'smtp.site.example', 'Member sends through the site mailbox');
    $mine = ['mode' => 'own', 'provider' => 'custom', 'host' => '1.1.1.1', 'port' => 465, 'encryption' => 'ssl', 'username' => 'me@member.example', 'password' => 'member-app-code', 'from_name' => 'VR2ABC'];
    foreach ([['host' => '127.0.0.1'], ['host' => 'localhost'], ['host' => '10.0.0.5'], ['host' => '[::1]'], ['port' => 3306], ['port' => 80], ['username' => 'not-an-address'], ['provider' => 'yahoo'], ['encryption' => 'none'], ['password' => '']] as $bad) {
        $answer = member_http('account-mail.php', array_replace($mine, $bad), $token, 'PUT');
        member_check($answer[0] === 422, 'Refused ' . json_encode($bad) . ': ' . $answer[2]);
    }
    member_check(member_http('account-mail.php', ['action' => 'test', 'settings' => array_replace($mine, ['host' => '192.168.1.1'])], $token, 'POST')[0] === 422, 'Test refuses private servers');
    $saved = member_http('account-mail.php', $mine, $token, 'PUT');
    member_check($saved[0] === 200 && $saved[1]['data']['mode'] === 'own' && $saved[1]['data']['settings']['password_set'] === true && $saved[1]['data']['settings']['username'] === 'me@member.example', 'Own mailbox saved: ' . $saved[2]);
    member_check(strpos($saved[2], 'member-app-code') === false && strpos(member_http('account-mail.php', null, $token)[2], 'member-app-code') === false, 'Password never returned');
    $stored = (string) $pdo->query('SELECT envelope FROM `' . $name . '`.qsl_account_mail')->fetchColumn();
    member_check($stored !== '' && strpos($stored, 'member-app-code') === false && strpos($stored, 'me@member.example') === false, 'Mailbox stored sealed');
    $probe = member_http('probe.php', null, $token)[1]['data']['mail'];
    member_check($probe === ['enabled' => true, 'host' => '1.1.1.1', 'username' => 'me@member.example', 'from_address' => 'me@member.example', 'has_password' => true], 'Member sends from their own mailbox: ' . json_encode($probe));
    member_check(member_http('probe.php', null, $bToken)[1]['data']['mail']['host'] === 'smtp.site.example' && member_http('probe.php')[1]['data']['mail']['host'] === 'smtp.site.example', 'Others keep the site mailbox');
    member_check(member_http('account-mail.php', array_replace($mine, ['password' => '', 'from_name' => 'New name']), $token, 'PUT')[0] === 200, 'Blank password keeps the saved one');
    member_check(member_http('probe.php', null, $token)[1]['data']['mail']['has_password'] === true, 'Saved password kept');
    member_check(member_http('account-mail.php', array_replace($mine, ['password' => '', 'username' => 'other@member.example']), $token, 'PUT')[0] === 422, 'A new account needs its password');
    $site = member_http('account-mail.php', ['mode' => 'site'], $token, 'PUT');
    member_check($site[0] === 200 && $site[1]['data']['mode'] === 'site' && (int) $pdo->query('SELECT COUNT(*) FROM `' . $name . '`.qsl_account_mail')->fetchColumn() === 0, 'Back to the site mailbox');
    member_check(member_http('probe.php', null, $token)[1]['data']['mail']['host'] === 'smtp.site.example', 'Site mailbox again');
    $audit = $pdo->query('SELECT details FROM `' . $aDb . "`.qsl_business_audit WHERE action='settings_mail' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    member_check(count($audit) === 3 && strpos($audit[0], 'own_mailbox') !== false && strpos($audit[1], 'from_name') !== false && strpos($audit[2], 'own_mailbox') !== false, 'Mailbox changes audited: ' . json_encode($audit));
    member_check(member_http('account-mail.php', ['mode' => 'other'], $token, 'PUT')[0] === 422, 'Unknown mode refused');

    // ---- footer: site-wide, system administrator only
    member_check(member_http('appearance.php', null, $token)[0] === 403 && member_http('appearance.php', ['copyright_text' => 'x'], $token, 'PUT')[0] === 403, 'Members cannot change the footer');
    member_check(member_http('appearance.php', ['copyright_text' => 'Site footer', 'icp_number' => '', 'police_number' => '', 'police_url' => ''], 'root-fixture', 'PUT')[0] === 200, 'Footer saved');
    member_check(member_http('site.php', null, $token)[1]['data']['footer']['copyright_text'] === 'Site footer', 'Members show the site footer');
    echo "Member settings smoke test passed\n";
} catch (Throwable $e) { if (is_file($root . '/server.log')) echo file_get_contents($root . '/server.log'); throw $e; }
finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { foreach ($pdo->query('SELECT id FROM `' . $name . '`.qsl_platform_users') as $row) if (preg_match('/^[a-f0-9]{32}$/D', $row['id'])) $pdo->exec('DROP DATABASE IF EXISTS `qsl_u_' . $row['id'] . '`'); } catch (Throwable $e) {}
    $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    if (is_dir($root) && strpos(realpath($root), realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'qsl_member_settings_') === 0) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        rmdir($root);
    }
}
