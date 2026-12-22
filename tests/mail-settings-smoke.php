<?php
declare(strict_types=1);
// Web-editable SMTP settings: validation, write-only password, atomic config.php rewrite that keeps/strengthens
// credential-vault encryption, failure safety, and connection test. Temporary files and a local mock SMTP only.
require __DIR__ . '/vault-fixture.php';
function mail_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function mail_reject(callable $fn, string $needle, string $message): void {
    try { $fn(); } catch (Throwable $e) { mail_check(str_contains($e->getMessage(), $needle), $message . ' (got: ' . $e->getMessage() . ')'); return; }
    throw new RuntimeException($message . ' (accepted)');
}
$root = sys_get_temp_dir() . '/qsl_mail_settings_' . bin2hex(random_bytes(6));
mkdir($root . '/backend/lib', 0700, true); mkdir($root . '/backend/cache', 0700, true); mkdir($root . '/backend/vendor/phpmailer/src', 0700, true);
copy_vault_fixture($root);
foreach (glob(__DIR__ . '/../backend/lib/*.php') as $file) copy($file, $root . '/backend/lib/' . basename($file));
foreach (glob(__DIR__ . '/../backend/vendor/phpmailer/src/*.php') as $file) copy($file, $root . '/backend/vendor/phpmailer/src/' . basename($file));
file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
require $root . '/backend/lib/credential-vault.php';
require $root . '/backend/lib/mail-settings.php';
$path = $root . '/backend/config.php';
$readConfig = static function () use ($path) { if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true); return (static fn(string $f) => require $f)($path); };
$smtp = null;
try {
    $mail = ['enabled' => true, 'transport' => 'smtp', 'host' => 'smtp.old.test', 'port' => 587, 'encryption' => 'tls', 'auth' => true, 'username' => 'station@old.test', 'password' => 'old-mail-secret', 'from_address' => 'station@old.test', 'from_name' => 'Old', 'reply_to' => '', 'timeout' => 15];
    $config = ['service' => ['site_url' => 'https://service.test', 'token' => 'private_service_token'], 'db' => ['host' => '127.0.0.1', 'password' => 'fixed-db-password'], 'notifications' => ['enabled' => false], 'mail' => $mail, 'app' => ['site_name' => 'Fixture']];

    // Validation and write-only password
    $public = mail_settings_public($mail);
    mail_check(!array_key_exists('password', $public) && $public['password_set'] === true && !str_contains(json_encode($public), 'old-mail-secret'), 'Public view hides password');
    $same = $public; unset($same['password_set']); $same['password'] = '';
    mail_check(mail_settings_validate($same, $mail)['password'] === 'old-mail-secret', 'Blank password keeps stored one for same destination');
    mail_reject(fn() => mail_settings_validate(array_replace($same, ['host' => 'attacker.test']), $mail), '须重新填写密码', 'Changed host requires password');
    mail_reject(fn() => mail_settings_validate(array_replace($same, ['username' => 'other@old.test']), $mail), '须重新填写密码', 'Changed username requires password');
    mail_check(mail_settings_validate(array_replace($same, ['host' => 'smtp.new.test', 'password' => 'new-secret']), $mail)['password'] === 'new-secret', 'New password accepted with new host');
    mail_reject(fn() => mail_settings_validate(array_replace($same, ['encryption' => 'none']), $mail), 'STARTTLS', 'Auth over plaintext refused');
    mail_reject(fn() => mail_settings_validate(array_replace($same, ['from_address' => 'not-mail']), $mail), '发件人邮箱', 'Invalid sender refused');
    mail_reject(fn() => mail_settings_validate(array_replace($same, ['from_name' => "Evil\r\nBcc: x@y"]), $mail), '格式无效', 'Header injection refused');
    mail_reject(fn() => mail_settings_validate(array_replace($same, ['port' => 70000]), $mail), '端口', 'Bad port refused');
    mail_reject(fn() => mail_settings_validate(array_replace($same, ['host' => 'bad host']), $mail), '主机', 'Bad host refused');
    mail_reject(fn() => mail_settings_validate(array_replace($same, ['enabled' => 'yes']), $mail), '启用', 'Non-boolean switch refused');
    $noAuth = mail_settings_validate(array_replace($same, ['auth' => false]), $mail);
    mail_check($noAuth['password'] === '' && $noAuth['username'] === '', 'Disabling auth clears credentials');
    $phpMail = mail_settings_validate(array_replace($same, ['transport' => 'mail']), $mail);
    mail_check($phpMail['host'] === '' && $phpMail['password'] === '', 'PHP mail transport drops SMTP credentials');

    // Partly sealed config (one section, as early versions wrote it): it stays sealed, SMTP password now sealed too
    file_put_contents($path, sealed_config_fixture($root, $config, 'service'));
    mail_check(str_contains(file_get_contents($path), 'old-mail-secret'), 'Fixture starts with plaintext SMTP password (current production format)');
    $updated = array_replace($mail, ['host' => 'smtp.new.test', 'password' => 'new-mail-secret']);
    $saved = site_config_write($root, function (array $c) use ($updated) { $c['mail'] = $updated; return $c; });
    $text = file_get_contents($path); $loaded = $readConfig();
    mail_check(str_contains($text, 'vault_open('), 'Vault format preserved');
    foreach (['new-mail-secret', 'old-mail-secret', 'private_service_token'] as $secret) mail_check(!str_contains($text, $secret), 'No plaintext secret in config: ' . $secret);
    mail_check($loaded === $saved && $loaded['mail'] === $updated && $loaded['service'] === $config['service'] && $loaded['db'] === $config['db'] && $loaded['app'] === $config['app'], 'Config round-trips exactly');
    mail_check(array_keys($loaded) === array_keys($config), 'Top-level key order kept');
    mail_check(!glob($root . '/backend/.config-*'), 'No staging file left');
    if (PHP_OS_FAMILY !== 'Windows') mail_check((fileperms($path) & 0777) === 0600, 'config.php stays 0600');

    // the format written now (whole sections sealed): changed again, still nothing in plain text
    site_config_write($root, function (array $c) { $c['mail']['from_name'] = 'Second'; return $c; });
    $text = file_get_contents($path); $loaded = $readConfig();
    mail_check($loaded['mail']['from_name'] === 'Second' && $loaded['service'] === $config['service'] && !str_contains($text, 'private_service_token') && !str_contains($text, 'new-mail-secret'), 'Second change keeps both sections sealed');

    // A failing change leaves the file byte-identical
    $before = file_get_contents($path);
    mail_reject(fn() => site_config_write($root, function () { throw new InvalidArgumentException('boom'); }), 'boom', 'Mutator failure surfaces');
    mail_check(file_get_contents($path) === $before && !glob($root . '/backend/.config-*'), 'Failed write leaves config untouched');
    mail_reject(fn() => site_config_write($root, fn() => 'not-an-array'), 'CONFIG_INVALID', 'Non-array result refused');
    mail_check(file_get_contents($path) === $before, 'Invalid result leaves config untouched');

    // Plain config (no vault in use) stays plain
    file_put_contents($path, "<?php\nreturn " . var_export($config, true) . ";\n");
    site_config_write($root, function (array $c) { $c['mail']['from_name'] = 'Plain'; return $c; });
    mail_check(!str_contains(file_get_contents($path), 'vault_open(') && $readConfig()['mail']['from_name'] === 'Plain', 'Plain config stays plain and updates');

    // Connection test: success against a local mock (no TLS/auth), failure without leaking the password
    $portFile = $root . '/smtp.port'; $messageFile = $root . '/smtp.msg';
    $smtp = proc_open([PHP_BINARY, __DIR__ . '/smtp-fixture.php', $portFile, $messageFile], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    for ($i = 0; $i < 50 && !is_file($portFile); $i++) usleep(100000);
    $mockPort = (int) file_get_contents($portFile);
    $plain = ['enabled' => true, 'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $mockPort, 'encryption' => 'none', 'auth' => false, 'username' => '', 'password' => '', 'from_address' => 'station@test.test', 'from_name' => 'T', 'reply_to' => '', 'timeout' => 5];
    mail_settings_test($plain);
    mail_check(!is_file($messageFile), 'Connection test sends no message');
    $closed = array_replace($plain, ['port' => 1, 'encryption' => 'tls', 'auth' => true, 'username' => 'u', 'password' => 'never-echo-this', 'timeout' => 3]);
    try { mail_settings_test($closed); throw new RuntimeException('Unreachable SMTP accepted'); }
    catch (InvalidArgumentException $e) { mail_check(!str_contains($e->getMessage(), 'never-echo-this') && str_contains($e->getMessage(), '无法连接'), 'Failure message is generic'); }
    echo "PASS: SMTP validation, write-only password with destination-change rule, header-injection/plaintext-auth refusal, vault-preserving atomic config rewrite with SMTP password sealed, exact round-trip, failure leaves file untouched, plain config kept plain, no-send connection test and generic failure. Temporary files and mock SMTP only.\n";
} finally {
    if (is_resource($smtp)) { proc_terminate($smtp); proc_close($smtp); }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($root);
}
