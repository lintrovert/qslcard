<?php
declare(strict_types=1);
// 站点功能 over HTTP (real endpoints, sandboxed site, isolated databases, a stand-in Wavelog): the system
// administrator alone reads and changes the switches (signed out 401, member 403); defaults; checks; each switch
// takes effect where the feature lives — the request page and its station list, the eQSL route (the owner's own choice
// kept), the request box and every widget, public logs (the same switch as the older platform action), the public
// gallery (the same switch as the gallery page), shipping notices, receipt alerts and delayed shipping mail, automatic
// Wavelog sync (a refresh still syncs), open sign-up and invite codes; only values away from their default are kept;
// one feature or all back to default; changes (and only changes) in the platform log; members see the same switches.
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $localName = 'qsl_features_local_' . $suffix; $remoteName = 'qsl_features_remote_' . $suffix;
$root = sys_get_temp_dir() . '/qsl_features_' . $suffix; $server = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
const ROOT_TOKEN = 'isolated-test-token';

/** [status, decoded JSON, raw body] */
function http(string $path, ?array $body = null, string $token = '', ?string $method = null): array {
    global $port;
    $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = $token !== '' ? ['X-Admin-Token: ' . $token] : [];
    if ($body !== null) { $headers[] = 'Content-Type: application/json'; curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body)); }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    if ($method !== null) curl_setopt($c, CURLOPT_CUSTOMREQUEST, $method);
    $raw = (string) curl_exec($c); $status = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$status, json_decode($raw, true), $raw];
}
/** key => on/off as the settings answer lists them */
function switches(array $answer): array { return array_column($answer['data']['features'] ?? [], 'enabled', 'key'); }
/** Settings written straight into the database: visitor answers cached before them are no longer used (as a save does). */
function bump_public_cache(): void { global $root; file_put_contents($root . '/backend/cache/public-generation', bin2hex(random_bytes(8))); }
function set_feature(string $key, bool $enabled): array { return http('site-features.php', ['action' => 'set', 'key' => $key, 'enabled' => $enabled], ROOT_TOKEN, 'POST'); }

try {
    // ---- stand-in Wavelog: station 1 takes requests
    $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4"); $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4");
    $remote = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$remoteName;charset=utf8mb4", $user, $pass, $opts);
    $remote->exec('CREATE TABLE station_profile (station_id INT PRIMARY KEY, user_id INT, station_callsign VARCHAR(32), oqrs INT)');
    $remote->exec("INSERT INTO station_profile VALUES (1,7,'BA1TEST',1)");
    $bridge = ['enabled' => true, 'station_ids' => [1], 'database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $remoteName, 'username' => $user, 'password' => $pass]];

    // ---- sandboxed site: every endpoint, plus a probe for the mail switches as the senders see them
    foreach (['/public/api', '/backend/lib', '/backend/tenant-config', '/backend/cache', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (['public/api', 'backend/lib', 'database'] as $dir) foreach (glob(__DIR__ . '/../' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    mkdir($root . '/backend/vendor/phpmailer/src', 0700, true);   // the mail template answers load the mailer
    foreach (glob(__DIR__ . '/../backend/vendor/phpmailer/src/*.php') as $file) copy($file, $root . '/backend/vendor/phpmailer/src/' . basename($file));
    file_put_contents($root . '/public/api/probe.php', '<?php require __DIR__."/../../backend/lib/bootstrap.php"; require_admin();
        require_once __DIR__."/../../backend/lib/notifications.php"; require_once __DIR__."/../../backend/lib/receipt-alerts.php"; require_once __DIR__."/../../backend/lib/visitor-mails.php";
        $card = ["call_sign" => "BA1AA", "record_no" => "R1", "sent_date" => null, "received_date" => null, "visitor_message" => ""];
        json_response(["data" => ["notice" => notification_active(db()), "shipping_mail" => visitor_mail_enabled(db(), "shipping"), "alert" => receipt_alert_dispatch(db(), $card, static function (): void {})]]);');
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $localName, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => ROOT_TOKEN, 'admin_username' => 'rootadmin', 'timezone' => 'UTC'], 'wavelog' => ['callsign' => 'BA1TEST', 'site_url' => 'https://wavelog.example', 'token' => 'fixture-token'],
        'mail' => ['enabled' => true, 'transport' => 'smtp', 'host' => 'smtp.site.example', 'port' => 465, 'encryption' => 'ssl', 'auth' => true, 'username' => 'site@site.example', 'password' => 'site-secret', 'from_address' => 'site@site.example']], true) . ';');
    file_put_contents($root . '/backend/oqrs.config.php', '<?php return ' . var_export($bridge, true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 50 && http('site-features.php', null, ROOT_TOKEN)[0] !== 200; $i++) usleep(100000);
    $local = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, $opts);

    // ---- defaults, who may read and change
    [$status, $body, $raw] = http('site-features.php', null, ROOT_TOKEN);
    $defaults = ['requests' => true, 'eqsl' => true, 'public_log' => false, 'gallery' => false, 'widgets' => true, 'notifications' => true, 'receipt_alerts' => true, 'wavelog_sync' => true, 'registration' => false, 'invites' => true];
    check($status === 200 && switches($body) === $defaults && array_column($body['data']['features'], 'default', 'key') === $defaults, 'Defaults in order: ' . $raw);
    check(http('site-features.php')[0] === 401 && http('site-features.php', ['action' => 'set', 'key' => 'requests', 'enabled' => false], '', 'POST')[0] === 401, 'Signed out: refused');
    $account = ['username' => 'member_a', 'password' => 'FixturePassword!123', 'email' => 'a@example.test', 'callsign' => 'VR2ABC'];
    $created = http('platform.php', ['action' => 'create'] + $account, ROOT_TOKEN, 'POST');
    check($created[0] === 201, 'Member created: ' . $created[2]);
    $member = http('auth.php', ['username' => 'member_a', 'password' => $account['password']], '', 'POST')[1]['data']['token'] ?? '';
    check($member !== '', 'Member signed in');
    check(http('site-features.php', null, $member)[0] === 403 && http('site-features.php', ['action' => 'set', 'key' => 'requests', 'enabled' => false], $member, 'POST')[0] === 403, 'Members: refused');
    foreach ([['action' => 'set', 'key' => 'nope', 'enabled' => false], ['action' => 'set', 'key' => 'requests', 'enabled' => 0], ['action' => 'set', 'key' => 'requests'],
        ['action' => 'flip', 'key' => 'requests'], ['action' => 'reset', 'key' => 'nope'], ['action' => 'reset'], ['action' => 'set', 'key' => ['requests'], 'enabled' => true]] as $bad) {
        check(http('site-features.php', $bad, ROOT_TOKEN, 'POST')[0] === 422, 'Refused: ' . json_encode($bad));
    }
    check(http('site-features.php', null, ROOT_TOKEN, 'PUT')[0] === 405, 'Only GET and POST');
    check(switches(http('site-features.php', null, ROOT_TOKEN)[1]) === $defaults && (int) $local->query("SELECT COUNT(*) FROM qsl_platform_audit WHERE action='site_features'")->fetchColumn() === 0, 'Refused requests change nothing');
    $unchanged = set_feature('requests', true);
    check($unchanged[0] === 200 && $unchanged[1]['data']['changed'] === [] && (int) $local->query("SELECT COUNT(*) FROM qsl_platform_audit WHERE action='site_features'")->fetchColumn() === 0, 'Setting the current value: nothing changed, nothing logged');

    // ---- 访客来卡申请: the request page, its station list and the request box
    check(http('oqrs.php')[0] === 200 && array_column(http('oqrs.php?action=directory')[1]['data']['stations'], 'callsign') !== [] && http('widget.php')[0] === 200, 'Requests open by default');
    $off = set_feature('requests', false);
    check($off[0] === 200 && $off[1]['data']['changed'] === ['requests'] && switches($off[1])['requests'] === false, 'Requests switched off: ' . $off[2]);
    $closed = http('oqrs.php');
    check($closed[0] === 503 && $closed[1]['error'] === '来卡申请暂未开放。' && http('oqrs.php?action=directory')[1]['data']['stations'] === [], 'Request page closed, no stations listed');
    check(http('oqrs.php', ['kind' => 'eyeball'], '', 'POST')[0] === 503, 'No Eyeball request either');
    $box = http('widget.php');
    check($box[0] === 404 && !str_contains($box[2], 'name="callsign"'), 'Request box closed');
    $stored = $local->query('SELECT site_features FROM qsl_platform_settings WHERE id=1')->fetchColumn();
    check(json_decode((string) $stored, true) === ['requests' => false], 'Only the changed value is kept: ' . $stored);
    $signedIn = http('site.php', null, ROOT_TOKEN);
    check($signedIn[1]['data']['site_features']['requests'] === false && $signedIn[1]['data']['requests_available'] === true, 'Site info says so (owners still review their requests)');
    check(http('site.php', null, $member)[1]['data']['site_features'] === switches(http('site-features.php', null, ROOT_TOKEN)[1]), 'Members see the same switches');
    $back = http('site-features.php', ['action' => 'reset', 'key' => 'requests'], ROOT_TOKEN, 'POST');
    check($back[1]['data']['changed'] === ['requests'] && http('oqrs.php')[0] === 200 && http('widget.php')[0] === 200, 'Back to default: open again');
    check($local->query('SELECT site_features FROM qsl_platform_settings WHERE id=1')->fetchColumn() === null, 'Nothing kept once back at the default');

    // ---- eQSL 卡申请: visitors lose the route, the owner's own choice stays
    $local->exec("INSERT INTO qsl_request_options (id,eqsl_enabled,eqsl_notice,eyeball_requires_card) VALUES (1,1,'',1)"); bump_public_cache();
    check(http('oqrs.php')[1]['data']['eqsl_enabled'] === true, 'eQSL offered when the owner allows it');
    set_feature('eqsl', false);
    check(http('oqrs.php')[1]['data']['eqsl_enabled'] === false && http('request-options.php', null, ROOT_TOKEN)[1]['data']['eqsl_enabled'] === true, 'eQSL off for visitors; owner setting kept');
    set_feature('eqsl', true);
    check(http('oqrs.php')[1]['data']['eqsl_enabled'] === true, 'eQSL back');

    // ---- 外站控件: every widget closed
    set_feature('widgets', false);
    $box = http('widget.php'); $radio = http('widget-radio.php'); $log = http('widget-log.php');
    check($box[0] === 404 && $radio[0] === 404 && $log[0] === 404 && !preg_match('/<script/i', $box[2] . $radio[2] . $log[2]), 'All widgets closed');
    set_feature('widgets', true);
    check(http('widget.php')[0] === 200, 'Widgets back');

    // ---- 公开日志: one switch with the older platform action
    set_feature('public_log', true);
    check((int) http('platform.php', null, ROOT_TOKEN)[1]['data']['public_log_allowed'] === 1, 'Public logs allowed (platform answer agrees)');
    check(http('platform.php', ['action' => 'public_log', 'enabled' => false], ROOT_TOKEN, 'POST')[0] === 200 && switches(http('site-features.php', null, ROOT_TOKEN)[1])['public_log'] === false, 'The older action changes the same switch');

    // ---- 公开收卡图库: the gallery page's own switch
    check(http('gallery.php')[0] === 404, 'Gallery closed by default');
    set_feature('gallery', true);
    check(http('gallery.php')[0] === 200 && http('gallery-settings.php', null, ROOT_TOKEN)[1]['data']['enabled'] === true, 'Gallery opened from 站点功能');
    check(http('gallery-settings.php', ['action' => 'switch', 'enabled' => false], ROOT_TOKEN, 'POST')[0] === 200 && switches(http('site-features.php', null, ROOT_TOKEN)[1])['gallery'] === false && http('gallery.php')[0] === 404, 'Gallery page switch is the same one');

    // ---- 寄卡邮件通知 / 签收提醒: as the senders see them
    $local->exec("INSERT INTO qsl_notification_settings (id,enabled,subject_zh,body_zh,subject_en,body_en) VALUES (1,1,'s','b','s','b')");
    $local->exec('INSERT INTO qsl_receipt_alerts (id,enabled,include_message) VALUES (1,1,1)');
    $probe = http('probe.php', null, ROOT_TOKEN);
    check($probe[1]['data'] === ['notice' => true, 'shipping_mail' => true, 'alert' => 'skipped'], 'Mails on (the alert waits for a verified address): ' . $probe[2]);
    set_feature('notifications', false); set_feature('receipt_alerts', false);
    $probe = http('probe.php', null, ROOT_TOKEN);
    check($probe[1]['data'] === ['notice' => false, 'shipping_mail' => false, 'alert' => 'disabled'], 'Mails off for the whole site: ' . $probe[2]);
    $send = http('notifications.php', ['action' => 'send', 'card_id' => 1], ROOT_TOKEN, 'POST');
    check($send[0] === 422 && $send[1]['error'] === '系统管理员已关闭寄卡邮件通知。', 'No notice sent by hand: ' . $send[2]);
    check(http('notifications.php?action=status&card_ids=1', null, ROOT_TOKEN)[1]['data']['enabled'] === false, 'Print status says notices are off');
    $own = http('notification-settings.php', null, ROOT_TOKEN);
    check(($own[1]['data']['settings']['enabled'] ?? null) === true, 'The owner’s own notice switch is kept: ' . substr($own[2], 0, 300));

    // ---- Wavelog 实时同步: automatic sync stops, a refresh still syncs
    set_feature('wavelog_sync', false);
    $paused = http('sync.php', ['force' => false], ROOT_TOKEN, 'POST');
    check($paused[0] === 200 && $paused[1]['data']['enabled'] === false && $paused[1]['data']['paused'] === true, 'Automatic sync paused: ' . $paused[2]);
    $forced = http('sync.php', ['force' => true], ROOT_TOKEN, 'POST');
    check(($forced[1]['data']['paused'] ?? false) !== true, 'A refresh still syncs: ' . $forced[2]);

    // ---- 开放注册 / 邀请码
    check(http('register.php')[1]['data']['registration_open'] === false, 'Sign-up closed by default');
    set_feature('registration', true);
    check(http('register.php')[1]['data']['registration_open'] === true, 'Sign-up opened');
    set_feature('invites', false);
    $invite = http('platform.php', ['action' => 'invite'], ROOT_TOKEN, 'POST');
    check($invite[0] === 422 && $invite[1]['error'] === '邀请码已全局停用。', 'No invite codes while off');
    check(http('platform.php', ['action' => 'invite_policy', 'days' => 9], ROOT_TOKEN, 'POST')[0] === 200 && switches(http('site-features.php', null, ROOT_TOKEN)[1])['invites'] === false
        && (int) http('platform.php', null, ROOT_TOKEN)[1]['data']['invite_days'] === 9, 'Invite days saved without touching the switch');
    set_feature('invites', true);
    check(http('platform.php', ['action' => 'invite'], ROOT_TOKEN, 'POST')[0] === 201, 'Invite codes back');

    // ---- everything back to default, in the platform log
    [$status, $body] = http('site-features.php', null, ROOT_TOKEN);
    check(array_keys(array_diff_assoc(switches($body), $defaults)) === ['notifications', 'receipt_alerts', 'wavelog_sync', 'registration'], 'Changed before reset: ' . json_encode(switches($body)));
    $reset = http('site-features.php', ['action' => 'reset', 'key' => 'all'], ROOT_TOKEN, 'POST');
    check($reset[0] === 200 && switches($reset[1]) === $defaults && $reset[1]['data']['changed'] === ['notifications', 'receipt_alerts', 'wavelog_sync', 'registration'], 'All back to default: ' . $reset[2]);
    check(http('site-features.php', ['action' => 'reset', 'key' => 'all'], ROOT_TOKEN, 'POST')[1]['data']['changed'] === [], 'Resetting again changes nothing');
    check($local->query('SELECT site_features FROM qsl_platform_settings WHERE id=1')->fetchColumn() === null && (int) $local->query('SELECT registration_open FROM qsl_platform_settings WHERE id=1')->fetchColumn() === 0, 'Stored values back to defaults');
    $log = $local->query("SELECT actor,target,details FROM qsl_platform_audit WHERE action='site_features' ORDER BY id")->fetchAll();
    check(count($log) === 15 && $log[0]['actor'] === 'root' && $log[0]['target'] === 'platform' && json_decode($log[0]['details'], true) === ['features' => ['requests' => false]]
        && json_decode(end($log)['details'], true) === ['features' => ['notifications' => true, 'receipt_alerts' => true, 'wavelog_sync' => true, 'registration' => false]], 'Platform log: ' . json_encode(array_column($log, 'details')));
    check(!str_contains(json_encode($log), 'site-secret'), 'No secrets in the log');
    echo "PASS: site features ($checks checks)\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { foreach ($admin->query('SELECT id FROM `' . $localName . '`.qsl_platform_users') as $row) if (preg_match('/^[a-f0-9]{32}$/D', $row['id'])) $admin->exec('DROP DATABASE IF EXISTS `qsl_u_' . $row['id'] . '`'); } catch (Throwable $e) {}
    $admin->exec("DROP DATABASE IF EXISTS `$localName`"); $admin->exec("DROP DATABASE IF EXISTS `$remoteName`");
    if (is_dir($root)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($root); }
}
