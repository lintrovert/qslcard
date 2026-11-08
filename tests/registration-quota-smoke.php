<?php
declare(strict_types=1);
// Sign-up e-mail verification (codes, cooldown, failures, single use, invite gate, carried into the new station)
// and member image storage quota (default/override/unlimited, member uploads, visitor wording, admin estimates).
function rq_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$name = 'qsl_regquota_test_' . bin2hex(random_bytes(5)); $root = sys_get_temp_dir() . '/' . $name; $server = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function rq_http(string $path, ?array $data = null, string $token = 'root-fixture', string $method = 'GET', ?string $file = null): array {
    global $port; $curl = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = ['X-Admin-Token: ' . $token];
    if ($file !== null) { $body = ['image' => new CURLFile($file, 'image/png', 'card.png')]; }
    else { $headers[] = 'Content-Type: application/json'; $body = $data !== null ? json_encode($data) : null; }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    $out = curl_exec($curl); $code = curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    return [$code, json_decode((string) $out, true), $out];
}
function rq_messages(): array { global $root; return is_file($root . '/messages') ? array_map(fn($l) => json_decode($l, true), file($root . '/messages', FILE_IGNORE_NEW_LINES)) : []; }
function rq_last_code(string $email): string {
    foreach (array_reverse(rq_messages()) as [$to, , $body]) if ($to === $email && preg_match('/(?<!\d)(\d{6})(?!\d)/', $body, $m)) return $m[1];
    throw new RuntimeException('No code mailed to ' . $email);
}
function rq_unlimit(): void { global $pdo, $name; $pdo->exec('DELETE FROM `' . $name . '`.qsl_oqrs_rate_limits'); }
try {
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
    foreach (['public/api', 'backend/lib', 'database'] as $dir) mkdir($root . '/' . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    foreach (['public/api', 'backend/lib', 'database'] as $dir) foreach (glob(__DIR__ . '/../' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    $config = ['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass], 'app' => ['admin_token' => 'root-fixture', 'admin_username' => 'rootadmin', 'site_name' => 'Fixture'], 'mail' => ['enabled' => true, 'from_address' => 'fixture@example.test']];
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($config, true) . ';');
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    // Mail goes to a file; "fail" mode simulates a broken mail server.
    file_put_contents($root . '/backend/lib/mailer.php', <<<'PHP'
<?php
function site_mail_config() { return app_config()['mail']; }
function send_site_mail(string $to, string $subject, string $body): void {
    if (@file_get_contents(__DIR__ . '/../../mode') === 'fail') throw new RuntimeException('smtp down');
    file_put_contents(__DIR__ . '/../../messages', json_encode([$to, $subject, $body]) . "\n", FILE_APPEND);
}
require_once __DIR__ . '/mail-content.php';
PHP);
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 30; $i++) { if (rq_http('platform.php')[0] === 200) break; usleep(100000); }
    $assertions = 0; $ok = function (bool $c, string $m) use (&$assertions) { rq_check($c, $m); $assertions++; };

    // ---- sign-up e-mail verification
    $settings = rq_http('register.php', null, '');
    $ok($settings[0] === 200 && $settings[1]['data']['email_verification'] === true && $settings[1]['data']['registration_open'] === false, 'Verification advertised when mail is on');
    $ok(rq_http('register.php', ['action' => 'send_code', 'email' => 'new@example.test'], '', 'POST')[0] === 422 && !rq_messages(), 'Closed sign-up: no code without an invite');
    $invite = rq_http('platform.php', ['action' => 'invite'], 'root-fixture', 'POST')[1]['data']['code'];
    $ok(rq_http('register.php', ['action' => 'send_code', 'email' => 'inv@example.test', 'invite' => 'not-a-code'], '', 'POST')[0] === 422, 'Bogus invite cannot trigger mail'); rq_unlimit();
    $sent = rq_http('register.php', ['action' => 'send_code', 'email' => 'inv@example.test', 'invite' => $invite], '', 'POST');
    $ok($sent[0] === 200 && count(rq_messages()) === 1 && rq_messages()[0][0] === 'inv@example.test', 'Code mailed with a usable invite: ' . $sent[2]);
    $ok(!str_contains(json_encode($sent[1]), rq_last_code('inv@example.test')), 'Code never returned by the API');
    $again = rq_http('register.php', ['action' => 'send_code', 'email' => 'inv@example.test', 'invite' => $invite], '', 'POST');
    $ok($again[0] === 429 && ($again[1]['retry_after'] ?? 0) > 0 && count(rq_messages()) === 1, '60 s cooldown per address');
    $account = ['username' => 'invited_member', 'password' => 'FixturePassword!123', 'email' => 'inv@example.test', 'callsign' => 'VR2INV', 'invite' => $invite];
    $ok(rq_http('register.php', $account, '', 'POST')[0] === 422, 'Invite sign-up without code refused'); rq_unlimit();
    $ok(rq_http('register.php', ['email_code' => 'AAAA-BBBB'] + $account, '', 'POST')[0] === 422 && (int) $pdo->query('SELECT failures FROM `' . $name . '`.qsl_registration_codes')->fetchColumn() === 0, 'Malformed code refused (not a try)');
$ok(rq_http('register.php', ['email_code' => sprintf('%06d', ((int) rq_last_code('inv@example.test') + 1) % 1000000)] + $account, '', 'POST')[0] === 422, 'Wrong code refused');
    $ok((int) $pdo->query('SELECT failures FROM `' . $name . '`.qsl_registration_codes')->fetchColumn() === 1, 'Wrong code counted');
    $ok((int) $pdo->query("SELECT COUNT(*) FROM `$name`.qsl_platform_invites WHERE used_by IS NOT NULL")->fetchColumn() === 0, 'Invite not consumed by failed sign-up');
    $done = rq_http('register.php', ['email_code' => strtolower(rq_last_code('inv@example.test'))] + $account, '', 'POST');
    $ok($done[0] === 201 && $done[1]['data']['status'] === 'active', 'Invite sign-up with code goes live: ' . $done[2]); $invitedId = $done[1]['data']['id'];
    $ok((int) $pdo->query('SELECT COUNT(*) FROM `' . $name . '`.qsl_registration_codes')->fetchColumn() === 0, 'Code used up');
    $row = $pdo->query("SELECT email_verified_at FROM `$name`.qsl_platform_users WHERE id='$invitedId'")->fetch(); $ok($row['email_verified_at'] !== null, 'Verified time stored');
    $verified = $pdo->query("SELECT verified_email_hash,verified_at FROM `qsl_u_$invitedId`.admin_email_verifications")->fetch();
    $ok($verified && $verified['verified_email_hash'] === hash('sha256', 'inv@example.test') && $verified['verified_at'] !== null, 'New station starts with a verified e-mail');
    $ok((int) $pdo->query("SELECT COUNT(*) FROM `$name`.qsl_recovery_directory WHERE owner='$invitedId' AND email_hash='" . hash('sha256', 'inv@example.test') . "'")->fetchColumn() === 1, 'Password recovery directory entry created');
    $login = rq_http('auth.php', ['username' => 'invited_member', 'password' => 'FixturePassword!123'], '', 'POST'); $ok($login[0] === 200, 'Invited member logs in'); $memberToken = $login[1]['data']['token'];
    $ok(rq_http('email-verification.php', null, $memberToken)[1]['data']['verified'] === true, 'Account page shows the address as verified');
    $audit = json_decode((string) $pdo->query("SELECT details FROM `$name`.qsl_platform_audit WHERE action='register' AND target='$invitedId'")->fetchColumn(), true);
    $ok(($audit['email_verified'] ?? null) === true, 'Audit records verified sign-up');

    // Public sign-up: code required, lands in review; reuse and 5-failure lockout.
    rq_http('platform.php', ['action' => 'registration', 'enabled' => true], 'root-fixture', 'POST'); rq_unlimit();
    $public = ['username' => 'public_member', 'password' => 'FixturePassword!123', 'email' => 'Pub@Example.test', 'callsign' => 'VR2PUB'];
    $ok(rq_http('register.php', array_replace($public, ['email' => '']), '', 'POST')[0] === 422, 'E-mail required while verification is on');
    $ok(rq_http('register.php', ['action' => 'send_code', 'email' => 'Pub@Example.test'], '', 'POST')[0] === 200, 'Open sign-up sends code without invite');
    $pending = rq_http('register.php', ['email_code' => rq_last_code('Pub@Example.test')] + $public, '', 'POST');
    $ok($pending[0] === 201 && $pending[1]['data']['status'] === 'pending', 'Public sign-up still needs review'); rq_unlimit();
    $ok(rq_http('register.php', ['email_code' => rq_last_code('Pub@Example.test'), 'username' => 'replay_member'] + $public, '', 'POST')[0] === 422, 'Used code cannot be replayed');
    $list = rq_http('platform.php')[1]['data']['users']; $p = array_values(array_filter($list, fn($u) => $u['username'] === 'public_member'))[0];
    $ok($p['email_verified_at'] !== null && $p['storage_estimate_bytes'] === null, 'Review list shows verified e-mail, no usage before approval');
    $ok(rq_http('platform.php', ['action' => 'approve', 'id' => $p['id']], 'root-fixture', 'POST')[0] === 200, 'Approve verified registrant');
    $ok($pdo->query("SELECT verified_email_hash FROM `qsl_u_{$p['id']}`.admin_email_verifications")->fetchColumn() === hash('sha256', 'Pub@Example.test'), 'Approved station keeps verification');
    rq_unlimit(); rq_http('register.php', ['action' => 'send_code', 'email' => 'lock@example.test'], '', 'POST'); $good = rq_last_code('lock@example.test');
    $lock = ['username' => 'locked_member', 'password' => 'FixturePassword!123', 'email' => 'lock@example.test', 'callsign' => 'VR2LCK'];
    for ($i = 0; $i < 5; $i++) { rq_unlimit(); rq_http('register.php', ['email_code' => sprintf('%06d', ((int) $good + 1 + $i) % 1000000)] + $lock, '', 'POST'); }
    rq_unlimit(); $ok(rq_http('register.php', ['email_code' => $good] + $lock, '', 'POST')[0] === 422, 'Five wrong tries void the code');
    file_put_contents($root . '/mode', 'fail'); rq_unlimit(); $pdo->exec("UPDATE `$name`.qsl_registration_codes SET sent_at=0");
    $failed = rq_http('register.php', ['action' => 'send_code', 'email' => 'lock@example.test'], '', 'POST');
    $ok($failed[0] === 502 && $pdo->query("SELECT code_hash FROM `$name`.qsl_registration_codes WHERE email_hash='" . hash('sha256', 'lock@example.test') . "'")->fetchColumn() === null, 'Mail failure leaves no usable code');
    @unlink($root . '/mode');
    $ok(rq_http('platform.php', ['action' => 'create', 'username' => 'admin_made', 'password' => 'FixturePassword!123', 'email' => '', 'callsign' => 'VR2ADM'], 'root-fixture', 'POST')[0] === 201, 'Administrator-created account needs no code');

    // ---- storage quota (member "invited_member")
    $schema = 'qsl_u_' . $invitedId;
    $pdo->exec("INSERT INTO `$schema`.qsl_cards(record_no,call_sign,address,incoming_card_received,status,public_token) VALUES('Q-1','VR2ABC','',1,'received',REPEAT('c',32))");
    $png = $root . '/card.png'; $im = imagecreatetruecolor(64, 40); imagepng($im, $png); imagedestroy($im);
    $account = rq_http('account.php', null, $memberToken)[1]['data']['storage'];
    $ok($account['limited'] === true && $account['limit_bytes'] === 200 * 1048576 && $account['used_bytes'] === 0, 'Default 200 MB quota shown to member');
    $ok(rq_http('account.php', null, 'root-fixture')[1]['data']['storage']['limited'] === false, 'Root station unlimited');
    $ok(rq_http('platform.php', ['action' => 'quota', 'id' => $invitedId, 'mb' => -1], 'root-fixture', 'POST')[0] === 422 && rq_http('platform.php', ['action' => 'quota', 'id' => $invitedId, 'mb' => 1], $memberToken, 'POST')[0] === 403, 'Quota validation and root-only');
    rq_http('platform.php', ['action' => 'quota', 'id' => $invitedId, 'mb' => 1], 'root-fixture', 'POST');
    $pdo->exec("INSERT INTO `$schema`.qsl_card_images(card_id,image_data,thumbnail,width,height) VALUES(1,REPEAT('x',1048000),'t',1,1)");
    $full = rq_http('card-images.php?card_id=1', null, $memberToken, 'POST', $png);
    $ok($full[0] === 422 && str_contains($full[1]['error'], '存储空间已满') && str_contains($full[1]['error'], '1.0 MB'), 'Upload over quota refused with usage: ' . $full[2]);
    $ok((int) $pdo->query("SELECT COUNT(*) FROM `$schema`.qsl_card_images")->fetchColumn() === 1, 'Nothing stored over quota');
    rq_http('platform.php', ['action' => 'quota', 'id' => $invitedId, 'mb' => 0], 'root-fixture', 'POST');
    $ok(rq_http('card-images.php?card_id=1', null, $memberToken, 'POST', $png)[0] === 201 && rq_http('account.php', null, $memberToken)[1]['data']['storage']['limited'] === false, 'Quota 0 = unlimited');
    rq_http('platform.php', ['action' => 'quota', 'id' => $invitedId, 'mb' => null], 'root-fixture', 'POST');
    rq_http('platform.php', ['action' => 'quota_default', 'mb' => 1], 'root-fixture', 'POST');
    $ok(rq_http('card-images.php?card_id=1', null, $memberToken, 'POST', $png)[0] === 422, 'Member without override follows the platform default');
    rq_http('platform.php', ['action' => 'quota_default', 'mb' => 5], 'root-fixture', 'POST');
    $ok(rq_http('card-images.php?card_id=1', null, $memberToken, 'POST', $png)[0] === 201, 'Raised default allows upload');
    $data = rq_http('platform.php')[1]['data']; $me = array_values(array_filter($data['users'], fn($u) => $u['id'] === $invitedId))[0];
    $ok((int) $data['default_quota_mb'] === 5 && $me['storage_quota_mb'] === null && !array_key_exists('database_name', $me), 'Admin list: default, override and no schema names');
    $ok((int) $pdo->query("SELECT COUNT(*) FROM `$name`.qsl_platform_audit WHERE action IN ('quota','quota_default')")->fetchColumn() === 5, 'Quota changes audited');
    // Visitor wording (eQSL proofs): no figures disclosed.
    $GLOBALS['platform_tenant'] = ['storage_quota_mb' => 1]; require __DIR__ . '/../backend/lib/storage-quota.php';
    $member = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $schema . ';charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    try { storage_quota_assert($member, 100, true); $ok(false, 'Visitor upload over quota accepted'); }
    catch (StorageQuotaException $e) { $ok(!str_contains($e->getMessage(), 'MB') && str_contains($e->getMessage(), '暂时无法接收'), 'Visitor sees neutral message'); }
    echo "PASS: $assertions assertions; sign-up e-mail codes (invite gate, cooldown, wrong/used/5-failure, mail failure, single use), verified address carried into the new station and recovery directory, public review kept, admin-created exempt; image quota default/override/unlimited, refused upload stores nothing, member usage, neutral visitor wording, audited. Local fixtures only.\n";
} catch (Throwable $e) { if (is_file($root . '/server.log')) echo file_get_contents($root . '/server.log'); throw $e; } finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { foreach ($pdo->query('SELECT id FROM `' . $name . '`.qsl_platform_users') as $row) if (preg_match('/^[a-f0-9]{32}$/D', $row['id'])) $pdo->exec('DROP DATABASE IF EXISTS `qsl_u_' . $row['id'] . '`'); } catch (Throwable $e) {}
    $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    if (is_dir($root) && strpos(realpath($root), realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'qsl_regquota_test_') === 0) { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); rmdir($root); }
}
