<?php
declare(strict_types=1);
require __DIR__ . '/../backend/lib/installer.php';
function ensure(bool $value, string $message): void { if (!$value) { throw new RuntimeException($message); } }
$root = sys_get_temp_dir() . '/qsl-install-' . bin2hex(random_bytes(8));
$name = 'qsl_install_test_' . bin2hex(random_bytes(5));
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', getenv('QSL_TEST_DB_USER') ?: 'root', getenv('QSL_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server = null;
function http_call(string $path, ?array $body = null, string $token = '', ?string $method = null): array {
    global $port;
    $curl = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_USERAGENT => 'QSL-Test/1.0 <script>fixture</script>', CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Admin-Token: ' . $token]]);
    if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode((object)$body)); }
    if ($method !== null) { curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method); }
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    return [$status, json_decode((string) $body, true), $body];
}
try {
    mkdir($root . '/public/api', 0700, true); mkdir($root . '/backend/lib', 0700, true); mkdir($root . '/database');
    require __DIR__.'/vault-fixture.php';copy_vault_fixture($root);
    foreach (glob(__DIR__ . '/../database/*.sql') as $file) { copy($file, $root . '/database/' . basename($file)); }
    foreach (['auth.php', 'site.php', 'cards.php', 'mail-test.php', 'settings.php', 'public.php', 'received.php', 'card-images.php', 'map-settings.php', 'account.php', 'account-security.php'] as $file) { copy(__DIR__ . '/../public/api/' . $file, $root . '/public/api/' . $file); }
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $file) { copy($file, $root . '/backend/lib/' . basename($file)); }
    copy(__DIR__ . '/../public/install.php', $root . '/public/install.php');
    copy(__DIR__ . '/../public/api/account-sessions.php', $root . '/public/api/account-sessions.php');
    copy(__DIR__ . '/../public/api/security-events.php', $root . '/public/api/security-events.php');
    copy(__DIR__ . '/../public/api/email-verification.php', $root . '/public/api/email-verification.php');
    $pdo->exec('CREATE DATABASE `' . $name . '`');
    $input = ['site_name' => 'Installer Test', 'station_callsign' => 'ba1test', 'station_grid' => 'om89', 'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_name' => $name, 'db_username' => getenv('QSL_TEST_DB_USER') ?: 'root', 'db_password' => getenv('QSL_TEST_DB_PASSWORD') ?: '', 'admin_username' => 'testadmin', 'admin_password' => 'abcd1234', 'admin_password_confirm' => 'abcd1234'];
    foreach(['abcdefg1','ABCDEFG1','Abcdefgh','abcdefg!','ABCDEFG!','1234567!'] as $password){$candidate=array_replace($input,['admin_password'=>$password,'admin_password_confirm'=>$password]);install_config($candidate);}
    foreach(['abcdef1','abcdefgh','ABCDEFGH','12345678','!!!!!!!!'] as $password){$candidate=array_replace($input,['admin_password'=>$password,'admin_password_confirm'=>$password]);try{install_config($candidate);throw new LogicException('Weak installer password accepted');}catch(RuntimeException $error){ensure($error->getMessage()===QSL_PASSWORD_RULE,'Wrong policy error');}}
    foreach ([['station_callsign' => ''], ['station_callsign' => 'TEST'], ['station_callsign' => 'BA1 TEST'], ['station_grid' => 'ZZ99']] as $wrong) {
        try { install_config(array_replace($input, $wrong)); throw new LogicException('Installer accepted station ' . json_encode($wrong)); } catch (RuntimeException $error) { }
    }
    $bad = $input; $bad['db_name'] = 'missing_' . $name;
    try { run_install($root, $bad); throw new LogicException('Failed DB accepted'); } catch (RuntimeException $error) { ensure(!file_exists($root . '/backend/install.lock'), 'Failed install locked'); }
    run_install($root, $input);
    ensure((bool)$pdo->query("SHOW TABLES FROM `".$name."` LIKE 'qsl_platform_audit'")->fetchColumn(), 'Installer missed audit table');
    ensure(is_file($root . '/backend/install.lock'), 'Missing install lock');
    $stations = $pdo->query('SELECT callsign,gridsquare,dxcc,requests,is_default FROM `' . $name . '`.qsl_stations')->fetchAll(PDO::FETCH_ASSOC);
    ensure(count($stations) === 1 && $stations[0]['callsign'] === 'BA1TEST' && $stations[0]['gridsquare'] === 'OM89' && (int) $stations[0]['dxcc'] === 318 && (int) $stations[0]['requests'] === 1 && (int) $stations[0]['is_default'] === 1, 'First station: ' . json_encode($stations));
    $config = require $root . '/backend/config.php';
    ensure($config['app']['admin_email'] === '' && !$config['mail']['enabled'], 'Optional mail fields required');
    ensure(password_verify($input['admin_password'], $config['app']['admin_password_hash']), 'Password hash invalid');
    ensure(strpos(file_get_contents($root . '/backend/config.php'), $input['admin_password']) === false, 'Plaintext administrator password stored');
    $before = file_get_contents($root . '/backend/config.php');
    try { run_install($root, $input); throw new LogicException('Lock bypassed'); } catch (RuntimeException $error) { ensure(file_get_contents($root . '/backend/config.php') === $before, 'Locked config changed'); }
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($attempt = 0; $attempt < 30; $attempt++) { if (http_call('/public/api/site.php')[0] === 200) { break; } usleep(100000); }
    ensure(http_call('/public/install.php')[0] === 403, 'Locked install GET accessible');
    ensure(http_call('/public/install.php', [])[0] === 403, 'Locked install POST accessible');
    ensure(http_call('/public/api/cards.php')[0] === 401, 'Unauthenticated admin access');
    ensure(http_call('/public/api/received.php')[0] === 401, 'Unauthenticated gallery access');
    ensure(http_call('/public/api/map-settings.php')[0] === 401, 'Unauthenticated map settings access');
    ensure(http_call('/public/api/account.php')[0] === 401, 'Unauthenticated account read');
    ensure(http_call('/public/api/account.php', ['station_grid' => 'OM89'], '', 'PUT')[0] === 401, 'Unauthenticated account write');
    ensure(http_call('/public/api/card-images.php?id=1')[0] === 401, 'Unauthenticated image access');
    ensure(http_call('/public/api/card-images.php?card_id=1', [])[0] === 401, 'Unauthenticated image upload');
    ensure(http_call('/public/api/settings.php')[0] === 401, 'Unauthenticated owner address access');
    ensure(http_call('/public/api/settings.php', ['return_address' => 'forged'], '', 'PUT')[0] === 401, 'Unauthenticated settings write');
    ensure(http_call('/public/api/mail-test.php', [])[0] === 401, 'Unauthenticated mail access');
    [$status, $login] = http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $input['admin_password']]);
    ensure($status === 200, 'Login failed'); $token = $login['data']['token'];
    ensure(http_call('/public/api/cards.php', null, $token)[0] === 200, 'Authenticated access failed');
    // ---- session lifetime: not saved = an hour after the last request; saved = 30 days, renewed on use
    $left = function (string $value) use ($pdo, $name): int { $s = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),expires_at) FROM `' . $name . '`.admin_sessions WHERE token_hash=?'); $s->execute([hash('sha256', $value)]); return (int) $s->fetchColumn(); };
    $age = function (string $value, int $seenAgo, ?int $expiresIn = null) use ($pdo, $name): void {
        $pdo->prepare('UPDATE `' . $name . '`.admin_session_details SET last_seen_at=UTC_TIMESTAMP()-INTERVAL ? SECOND WHERE token_hash=?')->execute([$seenAgo, hash('sha256', $value)]);
        if ($expiresIn !== null) $pdo->prepare('UPDATE `' . $name . '`.admin_sessions SET expires_at=UTC_TIMESTAMP()+INTERVAL ? SECOND WHERE token_hash=?')->execute([$expiresIn, hash('sha256', $value)]);
    };
    ensure(abs($left($token) - 3600) < 120 && ($login['data']['idle_minutes'] ?? 0) === 60 && ($login['data']['remember_days'] ?? 0) === 30, 'New session: one idle hour');
    $age($token, 1800, 1800);   // half an hour quiet, then a request: an hour from now again
    ensure(http_call('/public/api/cards.php', null, $token)[0] === 200 && abs($left($token) - 3600) < 120, 'Idle session slides one hour on use: ' . $left($token));
    $age($token, 3700, -100);   // more than an hour without requests: gone
    ensure(http_call('/public/api/cards.php', null, $token)[0] === 401, 'Idle session ends after an hour without requests');
    ensure(http_call('/public/api/auth.php?action=remember', [], $token)[0] === 401, 'An ended session cannot be saved');
    $saved = http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $input['admin_password']])[1]['data']['token'];
    ensure(http_call('/public/api/auth.php?action=remember', [], '')[0] === 401, 'Saving needs the session');
    [$rs, $rb] = http_call('/public/api/auth.php?action=remember', [], $saved);
    ensure($rs === 200 && ($rb['data']['days'] ?? 0) === 30 && abs($left($saved) - 30 * 86400) < 120, 'Saved session: 30 days');
    $age($saved, 10 * 86400, 20 * 86400);   // used again after ten days: 30 days from now
    ensure(http_call('/public/api/cards.php', null, $saved)[0] === 200 && abs($left($saved) - 30 * 86400) < 120, 'Saved session renewed to 30 days on use: ' . $left($saved));
    $pdo->prepare('UPDATE `' . $name . '`.admin_sessions SET expires_at=UTC_TIMESTAMP()+INTERVAL 8 HOUR WHERE token_hash=?')->execute([hash('sha256', $token = $saved)]);
    $age($saved, 120);   // a session from before this change (8 hours): treated as not saved
    ensure(http_call('/public/api/cards.php', null, $saved)[0] === 200 && abs($left($saved) - 3600) < 120, 'Old 8-hour session becomes an idle-hour session, never 30 days');
    ensure(http_call('/public/api/auth.php?action=remember', [], $token)[0] === 200, 'Session saved again');
    ensure(http_call('/public/api/auth.php?action=logout', [], $token)[0] === 200 && http_call('/public/api/cards.php', null, $token)[0] === 401, 'Signing out ends a saved session');
    $token = http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $input['admin_password']])[1]['data']['token'];
    foreach (['qsl_platform_audit' => 'settings.php', 'qsl_owner_settings' => 'settings.php', 'qsl_map_settings' => 'account.php', 'qsl_card_images' => 'received.php', 'qsl_incoming_details' => 'cards.php', 'qsl_card_qsos' => 'cards.php', 'admin_login_attempts' => 'settings.php'] as $table => $api) {
        $pdo->exec('DROP TABLE `' . $name . '`.`' . $table . '`');
        foreach(glob($root.'/backend/cache/schema-*.cache')?:[] as $cache)unlink($cache);
        ensure(http_call('/public/api/' . $api, null, $token)[0] === 200, 'Runtime auto schema failed: ' . $table);
    }
    $pdo->exec('ALTER TABLE `' . $name . '`.qsl_cards DROP COLUMN incoming_card_received');
    foreach(glob($root.'/backend/cache/schema-*.cache')?:[] as $cache)unlink($cache);
    ensure(http_call('/public/api/cards.php', null, $token)[0] === 200, 'Runtime old-field upgrade failed');
    $pdo->exec('DROP TABLE `' . $name . '`.qsl_map_settings');
    foreach(glob($root.'/backend/cache/schema-*.cache')?:[] as $cache)unlink($cache);
    unlink($root . '/database/received.sql');
    $schemaError = http_call('/public/api/map-settings.php', null, $token);
    ensure($schemaError[0] === 503 && strpos($schemaError[1]['error'], 'SQL') !== false, 'Missing SQL did not produce actionable HTTP error');
    ensure(($schemaError[1]['code']??'') === 'QSL_SCHEMA_UNAVAILABLE', 'Schema diagnostic code missing');
    copy(__DIR__ . '/../database/received.sql', $root . '/database/received.sql');
    ensure(http_call('/public/api/map-settings.php', null, $token)[0] === 200, 'Runtime migration retry failed');
    $account = http_call('/public/api/account.php', null, $token)[1]['data'];
    ensure($account['username'] === 'testadmin' && !isset($account['tile_url']), 'Account profile or private fields incorrect');
    foreach (['', 'ZZ00', 'OL7', 'OM89XX99Z'] as $grid) {
        ensure(http_call('/public/api/account.php', ['station_grid' => $grid], $token, 'PUT')[0] === 422, 'Invalid station grid accepted');
    }
    foreach (['om89xp12', 'om89xp', 'om89'] as $grid) {
        $saved = http_call('/public/api/account.php', ['station_grid' => $grid], $token, 'PUT');
        ensure($saved[0] === 200 && $saved[1]['data']['station_grid'] === strtoupper($grid), 'Station grid normalization failed');
    }
    $mapConfig = ['map_type' => 'tianditu_c', 'tile_url' => 'http://t0.tianditu.gov.cn/img_c/wmts?tk=fixture', 'origin_grid' => 'FN31', 'attribution' => 'Test', 'show_labels' => true];
    ensure(http_call('/public/api/map-settings.php', $mapConfig, $token, 'PUT')[0] === 200, 'Map config save failed');
    $mapRead = http_call('/public/api/map-settings.php', null, $token)[1]['data'];
    ensure($mapRead['origin_grid'] === 'OM89' && strpos($mapRead['tile_url'], 'https://') === 0, 'Four-digit origin or HTTPS normalization failed');
    http_call('/public/api/account.php', ['station_grid' => 'OM89'], $token, 'PUT');
    ensure(http_call('/public/api/map-settings.php', null, $token)[1]['data']['tile_url'] === $mapRead['tile_url'], 'Account save changed map source');
    $badMap = $mapConfig; $badMap['map_type'] = 'tianditu_w';
    ensure(http_call('/public/api/map-settings.php', $badMap, $token, 'PUT')[0] === 422, 'Mismatched CRS accepted');
    // per-map tiles (QSO / DXCC / card maps): each uses the default unless it has its own; the station grid stays shared
    $plain = http_call('/public/api/map-settings.php', null, $token)[1]['data'];
    ensure($plain['overrides'] === ['qso' => null, 'dxcc' => null, 'cards' => null], 'Maps do not start on the default tiles');
    $own = ['map_type' => 'xyz', 'tile_url' => 'http://tile.example.test/{z}/{x}/{y}.png', 'attribution' => ' Own ', 'show_labels' => false];
    $saved = http_call('/public/api/map-settings.php', $mapConfig + ['overrides' => ['cards' => $own, 'qso' => null]], $token, 'PUT');
    ensure($saved[0] === 200 && $saved[1]['data']['overrides']['cards'] === ['map_type' => 'xyz', 'tile_url' => 'https://tile.example.test/{z}/{x}/{y}.png', 'attribution' => 'Own', 'show_labels' => 0]
        && $saved[1]['data']['overrides']['dxcc'] === null && $saved[1]['data']['tile_url'] === $mapRead['tile_url'], 'Per-map tiles not saved as checked');
    $received = http_call('/public/api/received.php', null, $token)[1]['data'];
    ensure($received['map']['tile_url'] === 'https://tile.example.test/{z}/{x}/{y}.png' && $received['map']['map_type'] === 'xyz' && $received['origin_grid'] === 'OM89', 'Card map ignores its own tiles or loses the station grid');
    foreach ([['cards' => ['map_type' => 'tianditu_w'] + $mapConfig], ['globe' => null], ['cards' => 'xyz'], 'all'] as $bad) {
        ensure(http_call('/public/api/map-settings.php', $mapConfig + ['overrides' => $bad], $token, 'PUT')[0] === 422, 'Invalid per-map tiles accepted');
    }
    ensure(http_call('/public/api/map-settings.php', null, $token)[1]['data']['overrides']['cards']['attribution'] === 'Own', 'A refused save changed the per-map tiles');
    ensure(http_call('/public/api/map-settings.php', $mapConfig, $token, 'PUT')[1]['data']['overrides']['cards']['map_type'] === 'xyz', 'Saving without overrides dropped them');
    $back = http_call('/public/api/map-settings.php', $mapConfig + ['overrides' => ['qso' => null, 'dxcc' => null, 'cards' => null]], $token, 'PUT')[1]['data'];
    ensure($back['overrides']['cards'] === null && http_call('/public/api/received.php', null, $token)[1]['data']['map']['tile_url'] === $mapRead['tile_url'], 'Back to the default tiles failed');
    $audit = $pdo->query('SELECT details FROM `' . $name . '`.qsl_business_audit WHERE action=\'settings_map\' ORDER BY id DESC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
    ensure(count($audit) === 2 && strpos($audit[0], 'map_cards') !== false && strpos($audit[1], 'map_cards') !== false, 'Per-map tile changes not audited');
    ensure(http_call('/public/api/mail-test.php', [], $token)[0] === 422, 'Disabled mail accepted');
    ensure(http_call('/public/api/email-verification.php', ['action'=>'send'], $token)[0] === 422, 'Disabled verification mail accepted');
    $pdo->exec('USE `' . $name . '`');
    $securityPath = '/public/api/account-security.php';
    $changeEmail = ['action' => 'email', 'email' => 'updated@example.test', 'current_password' => $input['admin_password']];
    ensure(http_call($securityPath, $changeEmail)[0] === 401, 'Unauthenticated credential update');
    ensure(http_call($securityPath, null, $token)[0] === 405, 'Credential GET accepted');
    foreach (['bad', "test@example.test\r\nBcc:bad@example.test", str_repeat('a', 255), ['bad'], null] as $email) {
        $bad = $changeEmail; $bad['email'] = $email;
        ensure(http_call($securityPath, $bad, $token)[0] === 422, 'Invalid email accepted');
    }
    $wrong = $changeEmail; $wrong['current_password'] = 'incorrect';
    for ($i = 0; $i < 5; $i++) ensure(http_call($securityPath, $wrong, $token)[0] === 422, 'Wrong current password accepted');
    ensure(http_call($securityPath, $changeEmail, $token)[0] === 429, 'Credential verification not rate limited');
    ensure(http_call($securityPath, ['action'=>'revoke_others','current_password'=>$input['admin_password']], $token)[0] === 429, 'Session revocation bypassed shared rate limit');
    $key = hash('sha256', 'account-change:' . $config['app']['auth_version']);
    $pdo->prepare('UPDATE admin_login_attempts SET blocked_until=? WHERE client_hash=?')->execute([time() - 1, $key]);
    ensure(http_call($securityPath, $changeEmail, $token)[0] === 200, 'Email change failed after cooldown');
    $profile = http_call('/public/api/account.php', null, $token)[1]['data'];
    ensure($profile['email'] === $changeEmail['email'] && $profile['credentials_editable'] === true, 'Email not persisted');
    ensure(!isset($profile['password_hash']) && !isset($profile['auth_version']), 'Profile leaked credentials');
    $mailConfig = $config; $mailConfig['mail']['enabled'] = true;
    file_put_contents($root . '/backend/config.php', "<?php return " . var_export($mailConfig, true) . ';');
    file_put_contents($root . '/backend/lib/mailer.php', '<?php function send_site_mail($to, $subject, $body) { if(is_file(__DIR__."/../mail-fail"))throw new RuntimeException("fixture"); file_put_contents(__DIR__ . "/../mail-recipient.txt", $to); file_put_contents(__DIR__."/../mail-fixture.json",json_encode([$to,$subject,$body])); }');
    ensure(http_call('/public/api/mail-test.php', [], $token)[0] === 200, 'Updated mail recipient failed');
    ensure(file_get_contents($root . '/backend/mail-recipient.txt') === $changeEmail['email'], 'Mail used stale configured email');
    require __DIR__ . '/email-verification-cases.php';
    file_put_contents($root . '/backend/config.php', $before);
    $clearEmail = $changeEmail; $clearEmail['email'] = '';
    ensure(http_call($securityPath, $clearEmail, $token)[0] === 200, 'Optional email cannot be cleared');
    ensure(http_call('/public/api/account.php', null, $token)[1]['data']['email'] === '', 'Cleared email fell back to config');
    ensure(http_call($securityPath, $changeEmail, $token)[0] === 200, 'Email restore failed');
    $secondToken = http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $input['admin_password']])[1]['data']['token'];
    $revoke = ['action' => 'revoke_others', 'current_password' => $input['admin_password']];
    ensure(http_call('/public/api/account-sessions.php')[0] === 401, 'Anonymous session listing');
    $listing = http_call('/public/api/account-sessions.php', null, $token);
    ensure($listing[0] === 200 && count($listing[1]['data']['sessions']) === 2, 'Session listing failed');
    ensure($listing[1]['data']['sessions'][0]['current'] === true && !$listing[1]['data']['has_more'], 'Current session ordering');
    $meta = $listing[1]['data']['sessions'][0];
    ensure($meta['user_agent'] === 'QSL-Test/1.0 <script>fixture</script>' && preg_match('/^\d{4}-.*Z$/', $meta['created_at']) === 1 && $meta['last_seen_at'] >= $meta['created_at'], 'Login metadata missing');
    $pdo->prepare('UPDATE admin_session_details SET last_seen_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 SECOND) WHERE token_hash=?')->execute([hash('sha256',$token)]);
    $lastSeen = $pdo->query('SELECT last_seen_at FROM admin_session_details WHERE token_hash='.$pdo->quote(hash('sha256',$token)))->fetchColumn();
    http_call('/public/api/account-sessions.php', null, $token);
    ensure($pdo->query('SELECT last_seen_at FROM admin_session_details WHERE token_hash='.$pdo->quote(hash('sha256',$token)))->fetchColumn() === $lastSeen, 'Activity writes not throttled');
    $pdo->prepare('UPDATE admin_session_details SET last_seen_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 MINUTE) WHERE token_hash=?')->execute([hash('sha256',$token)]);
    ensure(http_call('/public/api/account-sessions.php', null, $token)[1]['data']['sessions'][0]['last_seen_at'] > str_replace(' ','T',$lastSeen).'Z', 'Activity not refreshed');
    $pdo->prepare('DELETE FROM admin_session_details WHERE token_hash=?')->execute([hash('sha256',$secondToken)]);
    $legacySession = http_call('/public/api/account-sessions.php', null, $token)[1]['data']['sessions'][1];
    ensure($legacySession['created_at'] === null && $legacySession['last_seen_at'] === null && $legacySession['user_agent'] === '', 'Legacy session metadata fabricated');
    foreach ([$token,$secondToken,hash('sha256',$token),hash('sha256',$secondToken)] as $secret) ensure(strpos($listing[2], $secret) === false, 'Session listing leaked token or hash');
    $single = ['action'=>'revoke_session','current_password'=>$input['admin_password'],'session_id'=>$listing[1]['data']['sessions'][0]['id']];
    ensure(http_call($securityPath, $single, $token)[0] === 422, 'Single revoke removed current session');
    $single['session_id'] = $listing[1]['data']['sessions'][1]['id'];
    ensure(http_call($securityPath, $single, $token)[1]['data']['revoked_sessions'] === 1, 'Single session revoke failed');
    ensure(http_call('/public/api/account-sessions.php', null, $secondToken)[0] === 401, 'Single revoked session remained authorized');
    ensure(http_call($securityPath, $single, $token)[0] === 422, 'Stale reference accepted');
    $secondToken = http_call('/public/api/auth.php', ['username'=>'testadmin','password'=>$input['admin_password']])[1]['data']['token'];
    ensure(http_call($securityPath, $revoke)[0] === 401, 'Anonymous session revocation');
    $wrongRevoke = $revoke; $wrongRevoke['current_password'] = 'wrong';
    ensure(http_call($securityPath, $wrongRevoke, $token)[0] === 422, 'Revoked sessions without password');
    ensure(http_call('/public/api/cards.php', null, $secondToken)[0] === 200, 'Failed revocation affected session');
    $revoked = http_call($securityPath, $revoke, $token);
    ensure($revoked[0] === 200 && $revoked[1]['data']['revoked_sessions'] === 1 && !$revoked[1]['data']['reauthenticate'], 'Session revocation result incorrect');
    ensure(http_call('/public/api/cards.php', null, $token)[0] === 200, 'Current session revoked');
    ensure(http_call('/public/api/cards.php', null, $secondToken)[0] === 401, 'Other session survived revocation');
    ensure((int)$pdo->query('SELECT COUNT(*) FROM admin_session_details WHERE token_hash='.$pdo->quote(hash('sha256',$secondToken)))->fetchColumn() === 0, 'Revoked session metadata not removed');
    ensure(http_call($securityPath, $revoke, $secondToken)[0] === 401, 'Revoked session could revoke current session');
    ensure(http_call($securityPath, $revoke, $token)[1]['data']['revoked_sessions'] === 0, 'Repeated revocation not idempotent');
    $secondToken = http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $input['admin_password']])[1]['data']['token'];
    ensure(is_string($secondToken) && $secondToken !== '', 'Password changed during session revocation');
    $changePassword = ['action' => 'password', 'current_password' => $input['admin_password'], 'new_password' => 'Abcdefgh', 'new_password_confirm' => 'Abcdefgh'];
    foreach (['short', 'abcdef1', 'abcdefghijkl', '12345678', str_repeat('a', 73), "Contains\0Null123", ['bad']] as $password) {
        $bad = $changePassword; $bad['new_password'] = $bad['new_password_confirm'] = $password;
        ensure(http_call($securityPath, $bad, $token)[0] === 422, 'Invalid new password accepted');
    }
    $bad = $changePassword; $bad['new_password_confirm'] = 'DifferentPassword!123';
    ensure(http_call($securityPath, $bad, $token)[0] === 422, 'Password mismatch accepted');
    $bad['new_password'] = $bad['new_password_confirm'] = $input['admin_password'];
    ensure(http_call($securityPath, $bad, $token)[0] === 422, 'Same password accepted');
    $pdo->prepare('UPDATE admin_email_verifications SET verified_email_hash=?,verified_at=UTC_TIMESTAMP(),challenge_hash=?,challenge_auth_version=?,expires_at=?')->execute([hash('sha256',$changeEmail['email']),str_repeat('e',64),$config['app']['auth_version'],time()+600]);
    $changed = http_call($securityPath, $changePassword, $token);
    ensure($changed[0] === 200 && $changed[1]['data']['reauthenticate'], 'Password rotation failed');
    $verification=$pdo->query('SELECT * FROM admin_email_verifications')->fetch(PDO::FETCH_ASSOC);
    ensure($verification['challenge_hash']===null&&(int)$verification['expires_at']===0,'Password rotation preserved pending verification');
    ensure($verification['verified_email_hash']===hash('sha256',$changeEmail['email'])&&$verification['verified_at']!==null,'Password rotation erased verified address');
    ensure(http_call('/public/api/cards.php', null, $token)[0] === 401 && http_call('/public/api/cards.php', null, $secondToken)[0] === 401, 'Old device session survived rotation');
    ensure(http_call($securityPath, $changeEmail, $secondToken)[0] === 401, 'Stale session changed account');
    ensure(http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $input['admin_password']])[0] === 401, 'Original config password still accepted');
    $newLogin = http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $changePassword['new_password']]);
    ensure($newLogin[0] === 200, 'Rotated password rejected'); $token = $newLogin[1]['data']['token'];
    ensure(file_get_contents($root . '/backend/config.php') === $before, 'Online update rewrote install configuration');
    $savedHash = $pdo->query('SELECT password_hash FROM qsl_admin_accounts')->fetchColumn();
    ensure(password_verify($changePassword['new_password'], $savedHash) && $savedHash !== $changePassword['new_password'], 'Password not hashed');
    ensure(http_call('/public/api/account.php', null, $token)[1]['data']['email'] === $changeEmail['email'], 'Password update lost email');
    ensure(http_call('/public/api/security-events.php')[0] === 401, 'Anonymous security events read');
    ensure(http_call('/public/api/security-events.php?before=bad', null, $token)[0] === 422, 'Invalid audit cursor');
    $events = http_call('/public/api/security-events.php', null, $token);
    ensure($events[0] === 200, 'Security events not readable');
    $types = array_column($events[1]['data']['events'],'event');
    foreach (['login_success','login_failed','password_check_failed','password_check_limited','email_changed','password_changed','session_revoked','sessions_revoked'] as $type) ensure(in_array($type,$types,true),'Missing security event: '.$type);
    foreach ([$input['admin_password'],$changePassword['new_password'],$changeEmail['email'],$token,hash('sha256',$token)] as $secret) ensure(strpos($events[2],$secret)===false,'Sensitive data in security events');
    $pdo->exec("CREATE TRIGGER audit_failure BEFORE INSERT ON admin_security_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    $blockedChange=['action'=>'email','email'=>'not-saved@example.test','current_password'=>$changePassword['new_password']];
    ensure(http_call($securityPath,$blockedChange,$token)[0]===503,'Audit failure did not block change');
    $pdo->exec('DROP TRIGGER audit_failure');
    ensure(http_call('/public/api/account.php',null,$token)[1]['data']['email']===$changeEmail['email'],'Audit failure did not roll back email');
    $insertEvent=$pdo->prepare('INSERT INTO admin_security_events (install_version,event,created_at) VALUES (?,?,UTC_TIMESTAMP())');
    for($i=0;$i<55;$i++)$insertEvent->execute([$config['app']['auth_version'],'login_success']);
    $firstPage=http_call('/public/api/security-events.php',null,$token)[1]['data'];
    ensure(count($firstPage['events'])===50 && $firstPage['next_cursor']!==null,'Security event pagination missing');
    $insertEvent->execute([$config['app']['auth_version'],'login_success']);
    $nextPage=http_call('/public/api/security-events.php?before='.$firstPage['next_cursor'],null,$token)[1]['data'];
    ensure(count(array_intersect(array_column($firstPage['events'],'id'),array_column($nextPage['events'],'id')))===0,'Security event cursor duplicated rows');
    $pdo->exec("INSERT INTO qsl_cards(record_no,call_sign,sent_date,address,status,public_token) VALUES('INSTALL-TEST','TEST','2026-10-30','test','sent','01234567890123456789012345678901')");
    $ownerAddress = "Owner Test\nHong Kong <script>test</script>";
    $settingsPath = '/public/api/settings.php';
    $publicPath = '/public/api/public.php?token=01234567890123456789012345678901';
    ensure(http_call($settingsPath, null, $token)[1]['data']['return_address'] === '', 'New default should be empty');
    ensure(http_call($settingsPath, ['return_address' => $ownerAddress], $token, 'PUT')[0] === 200, 'Default save failed');
    ensure(http_call($settingsPath, null, $token)[1]['data']['return_address'] === $ownerAddress, 'Default not persisted');
    foreach ([null, ['bad'], str_repeat('x', 8001)] as $badAddress) {
        ensure(http_call($settingsPath, ['return_address' => $badAddress], $token, 'PUT')[0] === 422, 'Invalid default accepted');
    }
    ensure(http_call($settingsPath, [], $token, 'PUT')[0] === 422, 'Missing default silently erased settings');
    $publicCard = http_call($publicPath)[1]['data'];
    ensure(!array_key_exists('return_address', $publicCard) && !array_key_exists('address', $publicCard), 'Address leaked before confirmation');
    ensure(strpos(http_call('/public/api/site.php')[2], 'Owner Test') === false, 'Site API exposed address');
    $publicCard = http_call($publicPath, ['return_address' => 'forged'])[1]['data'];
    ensure($publicCard['return_address'] === $ownerAddress, 'Default missing after confirmation or visitor overwrote address');
    ensure(http_call($publicPath)[1]['data']['return_address'] === $ownerAddress, 'Address missing on revisit');
    $override = 'QSO owner override';
    $edit = ['call_sign' => 'TEST', 'sent_date' => '2026-10-30', 'address' => 'recipient', 'received_date' => $publicCard['received_date'], 'return_address' => $override];
    $cardId = $pdo->query('SELECT id FROM qsl_cards')->fetchColumn();
    $cardPath = '/public/api/cards.php?id=' . $cardId;
    ensure(http_call($cardPath, $edit, $token, 'PUT')[0] === 200, 'Override save failed');
    ensure(http_call($publicPath)[1]['data']['return_address'] === $override, 'Override precedence failed');
    http_call($settingsPath, ['return_address' => 'Changed default'], $token, 'PUT');
    ensure(http_call($publicPath)[1]['data']['return_address'] === $override, 'Default replaced override');
    $edit['return_address'] = '';
    http_call($cardPath, $edit, $token, 'PUT');
    ensure(http_call($publicPath)[1]['data']['return_address'] === 'Changed default', 'Blank override did not inherit');
    http_call($settingsPath, ['return_address' => ''], $token, 'PUT');
    ensure(http_call($publicPath)[1]['data']['return_address'] === '', 'Empty default failed');
    $edit['received_date'] = null;
    http_call($cardPath, $edit, $token, 'PUT');
    ensure(!array_key_exists('return_address', http_call($publicPath)[1]['data']), 'Address leaked after receipt reset');
    http_call($settingsPath, ['return_address' => $ownerAddress], $token, 'PUT');
    $edit['incoming_card_received'] = true;
    http_call($cardPath, $edit, $token, 'PUT');
    unlink($root . '/backend/install.lock');
    ensure(http_call('/public/install.php')[0] === 200, 'Unlock failed');
    $response = http_call('/public/install.php', []);
    ensure(strpos((string) $response[2], '页面已失效') !== false && !is_file($root . '/backend/install.lock'), 'CSRF accepted');
    $input['admin_password'] = $input['admin_password_confirm'] = 'NewLocalPassword!456';
    run_install($root, $input);
    ensure((int) $pdo->query('SELECT COUNT(*) FROM qsl_cards')->fetchColumn() === 1, 'Reinstall lost data');
    ensure(http_call('/public/api/cards.php', null, $token)[0] === 401, 'Old session survived reinstall');
    [$status, $login] = http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $input['admin_password']]);
    ensure($status === 200, 'New password rejected'); $token = $login['data']['token'];
    ensure(http_call('/public/api/account.php', null, $token)[1]['data']['email'] === '', 'Reinstall retained prior account email override');
    ensure(http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => 'RotatedPassword!2026'])[0] === 401, 'Prior installation password survived reinstall');
    ensure(http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => $input['admin_password']])[0] === 200, 'Reinstall login did not reset failure counter');
    ensure(http_call($settingsPath, null, $token)[1]['data']['return_address'] === $ownerAddress, 'Reinstall lost owner settings');
    ensure(http_call('/public/api/map-settings.php', null, $token)[1]['data']['origin_grid'] === 'OM89', 'Reinstall lost map settings');
    ensure((int) http_call($cardPath, null, $token)[1]['data']['incoming_card_received'] === 1, 'Reinstall lost incoming card status');
    ensure(http_call('/public/api/auth.php?action=logout', [], $token)[0] === 200, 'Logout failed');
    ensure(http_call('/public/api/cards.php', null, $token)[0] === 401, 'Logged out token valid');
    for ($i = 0; $i < 5; $i++) { ensure(http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => 'bad'])[0] === 401, 'Bad password accepted'); }
    ensure(http_call('/public/api/auth.php', ['username' => 'testadmin', 'password' => 'bad'])[0] === 429, 'No rate limit');
    unlink($root . '/backend/install.lock');
    $pdo->exec('ALTER TABLE qsl_cards DROP COLUMN incoming_card_received');
    $curl = curl_init('http://127.0.0.1:' . $port . '/public/install.php');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 10]);
    $html = curl_exec($curl);
    preg_match('/name="csrf" value="([a-f0-9]+)"/', $html, $match);
    ensure(isset($match[1]), 'CSRF field missing');
    $input['csrf'] = $match[1]; $input['confirm_install'] = 'on';
    $input['station_callsign'] = 'BA2OTHER';
    $input['admin_email'] = 'admin@example.test';
    $input['mail_enabled'] = 'on'; $input['mail_transport'] = 'smtp';
    $input['mail_from_address'] = 'sender@example.test'; $input['smtp_host'] = 'smtp.example.test';
    $input['smtp_port'] = '465'; $input['smtp_encryption'] = 'ssl'; $input['smtp_auth'] = 'on';
    $input['smtp_username'] = 'sender@example.test'; $input['smtp_password'] = 'smtp-fixture-secret';
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($input));
    $html = curl_exec($curl);
    preg_match('/<p role="alert"[^>]*>(.*?)<\/p>/s', (string) $html, $installError);
    ensure(curl_getinfo($curl, CURLINFO_HTTP_CODE) === 200 && strpos($html, '安装完成') !== false, 'HTTP installation failed: ' . ($installError[1] ?? 'No alert'));
    curl_close($curl);
    $config = require $root . '/backend/config.php';
    ensure($pdo->query('SELECT GROUP_CONCAT(callsign) FROM `' . $name . '`.qsl_stations')->fetchColumn() === 'BA1TEST', 'Reinstall changed the stations');
    ensure($config['app']['admin_email'] === 'admin@example.test' && $config['mail']['enabled'] && $config['mail']['password'] === 'smtp-fixture-secret', 'Mail configuration missing');
    ensure(strpos(file_get_contents($root . '/public/config.js'), 'smtp-fixture-secret') === false, 'SMTP secret leaked to frontend');
    $publicSettings = http_call('/public/api/site.php')[2];
    ensure(strpos($publicSettings, 'smtp-fixture-secret') === false && strpos($publicSettings, 'admin@example.test') === false, 'Private email settings exposed');
    ensure(strpos(file_get_contents($root . '/public/config.js'), $input['admin_password']) === false, 'Frontend secret leak');
    ensure(is_file($root . '/backend/install.lock'), 'HTTP install did not lock');
    ensure((int) $pdo->query('SELECT COUNT(*) FROM qsl_cards')->fetchColumn() === 1, 'HTTP reinstall lost data');
    ensure((int) $pdo->query('SELECT incoming_card_received FROM qsl_cards LIMIT 1')->fetchColumn() === 0, 'Legacy table migration failed');
    $legacy = $config; unset($legacy['app']['admin_password_hash']);
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($legacy, true) . ';');
    ensure(http_call($securityPath, $changeEmail)[0] === 503, 'Unconfigured legacy mode allowed loopback access');
    $legacy['app']['admin_token'] = 'legacy-security-fixture';
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($legacy, true) . ';');
    ensure(http_call($securityPath, $changeEmail, 'legacy-security-fixture')[0] === 409, 'Legacy token mode accepted credential modification');
    echo "PASS: installation with the first station, auth, email/password update, validation and cooldown, effective mail recipient (stub only), old sessions revoked, configuration unchanged, data-preserving reinstall, legacy guard, logout, rate limit\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $pdo->exec('DROP DATABASE `' . $name . '`');
    if (is_dir($root) && strpos(realpath($root), realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'qsl-install-') === 0) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) { if($item->isDir())rmdir($item->getPathname());else{chmod($item->getPathname(),0600);unlink($item->getPathname());} }
        rmdir($root);
    }
}
