<?php
declare(strict_types=1);
// Mail OAuth over HTTP (sandboxed site, isolated database, stand-in Google / Microsoft token endpoints and SMTP server):
// - OAuth apps: system administrator only; a blank secret keeps the saved one while the client ID stays, a blank ID
//   removes the app; secrets never answered; audit;
// - sign-in: the authorize address (PKCE S256, scopes, offline access), the state stored hashed and usable once, the
//   return for connected / denied / expired / failed (no refresh token, ID token for another app, unverified e-mail),
//   a failed attempt keeps the existing authorization, the refresh token sealed;
// - presets: the server comes from the preset, Outlook.com only with OAuth, an OAuth mailbox needs a working
//   authorization of the same provider and sends as that account;
// - sending: XOAUTH2 with a fresh access token (Microsoft's rotated refresh token kept), invalid_grant marks the
//   authorization expired, a removed app is reported;
// - disconnect: Google revoked, the site mailbox switched off, a member's own mailbox back to the site's; switching to a
//   password forgets the authorization; a member can never touch the site mailbox; ten sign-ins a minute;
// - signing in to this site with a bound account (login-oauth.php): binding behind the password, login scopes only, a
//   provider account bound to one account, Microsoft by tenant + object id, the ticket usable once and only with the
//   starting tab's secret, banned accounts refused, unbinding, a deleted account's bindings gone.
function oauth_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$name = 'qsl_mail_oauth_' . bin2hex(random_bytes(5)); $root = sys_get_temp_dir() . '/' . $name; $servers = [];
$dbUser = getenv('QSL_TEST_DB_USER') ?: 'root'; $dbPass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function oauth_http(string $path, ?array $data = null, string $token = 'root-fixture', string $method = 'GET'): array {
    global $port;
    $curl = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = ['Content-Type: application/json']; if ($token !== '') $headers[] = 'X-Admin-Token: ' . $token;
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADER => true]);
    if ($data !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
    $raw = (string) curl_exec($curl); $code = curl_getinfo($curl, CURLINFO_HTTP_CODE); $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE); curl_close($curl);
    $head = substr($raw, 0, $size); $body = substr($raw, $size);
    $location = preg_match('/^Location: (.+)$/mi', $head, $m) ? trim($m[1]) : '';
    return [$code, json_decode($body, true), $body, $location, $head];
}
function oauth_free_port(): int { $socket = stream_socket_server('tcp://127.0.0.1:0'); $p = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket); return $p; }
function oauth_state(array $change): void { global $root; $file = $root . '/fake/provider-state.json'; file_put_contents($file, json_encode(array_replace(json_decode((string) file_get_contents($file), true), $change))); }
function oauth_provider_log(): array { global $root; return array_map(static fn(string $l): array => json_decode($l, true), array_values(array_filter(explode("\n", (string) @file_get_contents($root . '/fake/provider-log.jsonl'))))); }
function oauth_limits_reset(): void { global $root; foreach (glob($root . '/backend/cache/*') ?: [] as $file) if (is_file($file) && basename($file) !== '.config-write.lock') @unlink($file); }
/** Starts a sign-in and answers it at the stand-in provider: [start answer, return answer, state, authorize query]. */
function oauth_sign_in(string $token, string $target, string $mailbox, array $provider, ?callable $before = null, bool $deny = false): array {
    $start = oauth_http('mail-oauth.php', ['action' => 'start', 'mailbox' => $mailbox, 'target' => $target], $token, 'POST');
    oauth_check($start[0] === 200 && is_string($start[1]['data']['url'] ?? null), 'Start ' . $mailbox . ': ' . $start[2]);
    parse_str((string) parse_url($start[1]['data']['url'], PHP_URL_QUERY), $query);
    $code = 'code-' . bin2hex(random_bytes(4));
    oauth_state(['code' => $code, 'challenge' => $query['code_challenge']] + $provider);
    if ($before) $before($query['state']);
    $back = oauth_http('mail-oauth.php?' . http_build_query(['state' => $query['state']] + ($deny ? ['error' => 'access_denied'] : ['code' => $code])), null, '');
    return [$start, $back, $query['state'], $query];
}
try {
    // settings saved before presets: a preset only when the server matches and the mailbox sends as its own account
    require_once __DIR__ . '/../backend/lib/mail-providers.php';
    $old = ['host' => 'SMTP.Office365.com', 'port' => 587, 'encryption' => 'tls', 'auth' => true, 'username' => 'Station@x.example', 'from_address' => 'station@x.example'];
    oauth_check(mail_provider_guess($old) === 'office365', 'Matching server and account guessed as the preset');
    foreach ([['from_address' => 'alias@x.example'], ['auth' => false], ['port' => 25], ['encryption' => 'ssl'], ['host' => 'smtp.office365.com.evil']] as $change) {
        oauth_check(mail_provider_guess(array_replace($old, $change)) === 'custom', 'Stays custom: ' . json_encode($change));
    }
    oauth_check(mail_provider_guess(array_replace($old, ['from_address' => ''])) === 'office365', 'No sender yet: preset');
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
    foreach (['public/api', 'backend/lib', 'database', 'backend/vendor/phpmailer/src', 'fake'] as $dir) mkdir($root . '/' . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    foreach (['public/api', 'backend/lib', 'database', 'backend/vendor/phpmailer/src'] as $dir) foreach (glob(__DIR__ . '/../' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    $config = ['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $dbUser, 'password' => $dbPass], 'app' => ['admin_token' => 'root-fixture', 'admin_username' => 'rootadmin'],
        'mail' => ['enabled' => true, 'transport' => 'smtp', 'host' => 'smtp.site.example', 'port' => 465, 'encryption' => 'ssl', 'auth' => true, 'username' => 'site@site.example', 'password' => 'site-secret', 'from_address' => 'site@site.example', 'from_name' => 'Site', 'reply_to' => '', 'timeout' => 15]];
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($config, true) . ';');
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');

    // the stand-in Google / Microsoft token endpoints: check the app, the code and its PKCE verifier; log every request
    file_put_contents($root . '/fake/provider.php', <<<'PHP'
<?php
$dir = __DIR__; $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) file_get_contents('php://input'), $in);
file_put_contents($dir . '/provider-log.jsonl', json_encode(['path' => $path, 'in' => $in]) . "\n", FILE_APPEND | LOCK_EX);
$state = json_decode((string) file_get_contents($dir . '/provider-state.json'), true);
$b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$reply = static function (int $code, array $body) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($body); exit; };
$provider = explode('/', trim($path, '/'))[0];
if (str_ends_with($path, '/revoke')) { http_response_code(200); exit; }
$app = $state['apps'][$provider] ?? null;
if (!str_ends_with($path, '/token') || !$app) $reply(404, ['error' => 'not_found']);
if (($in['client_id'] ?? '') !== $app[0] || ($in['client_secret'] ?? '') !== $app[1]) $reply(401, ['error' => 'invalid_client']);
if (($in['grant_type'] ?? '') === 'authorization_code') {
    if (($in['code'] ?? '') !== $state['code'] || $b64(hash('sha256', (string) ($in['code_verifier'] ?? ''), true)) !== $state['challenge']) $reply(400, ['error' => 'invalid_grant']);
    $mode = $state['code_mode'] ?? 'ok';
    $claims = ['iss' => 'fake', 'aud' => $mode === 'bad_aud' ? 'another-app' : $app[0], 'exp' => time() + 3600, 'sub' => $state['sub'] ?? 'sub-' . md5((string) ($state['email'] ?? ''))]
        + (isset($state['tid']) ? ['tid' => $state['tid'], 'oid' => $state['oid']] : [])
        + ($provider === 'google' ? ['email' => $state['email'], 'email_verified' => $mode !== 'unverified'] : ['preferred_username' => $state['email']]);
    $answer = ['access_token' => 'access-code', 'token_type' => 'Bearer', 'expires_in' => 3599, 'id_token' => $b64('{"alg":"RS256"}') . '.' . $b64(json_encode($claims)) . '.signature'];
    if ($mode !== 'no_refresh') $answer['refresh_token'] = $state['refresh'];
    $reply(200, $answer);
}
if (($in['grant_type'] ?? '') === 'refresh_token') {
    if (($state['refresh_mode'] ?? '') === 'invalid_grant') $reply(400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']);
    $state['count'] = (int) ($state['count'] ?? 0) + 1; file_put_contents($dir . '/provider-state.json', json_encode($state));
    $answer = ['access_token' => 'access-' . $state['count'], 'token_type' => 'Bearer', 'expires_in' => 3599];
    if ($provider === 'microsoft') $answer['refresh_token'] = 'refresh-ms-rotated-' . $state['count'];   // Microsoft rotates
    $reply(200, $answer);
}
$reply(400, ['error' => 'unsupported_grant_type']);
PHP);
    file_put_contents($root . '/fake/provider-state.json', json_encode(['apps' => ['google' => ['google-client.apps', 'g-secret'], 'microsoft' => ['ms-client-id', 'm-secret']]]));
    // a stand-in SMTP server offering XOAUTH2: accepts "user=…^Aauth=Bearer access-N^A^A", logs what it got
    file_put_contents($root . '/fake/smtp.php', <<<'PHP'
<?php
[, $portFile, $logFile] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($portFile, substr(strrchr(stream_socket_get_name($server, false), ':'), 1));
while ($client = @stream_socket_accept($server, 120)) {
    stream_set_timeout($client, 10); fwrite($client, "220 fake ESMTP\r\n");
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n"); $verb = strtoupper((string) strtok($line, ' '));
        if ($verb === 'EHLO') fwrite($client, "250-fake\r\n250 AUTH XOAUTH2 PLAIN\r\n");
        elseif ($verb === 'AUTH') {
            $parts = explode(' ', $line); $decoded = (string) base64_decode($parts[2] ?? '');
            file_put_contents($logFile, json_encode(['method' => $parts[1] ?? '', 'decoded' => $decoded]) . "\n", FILE_APPEND);
            fwrite($client, preg_match('/^user=[^\x01]+\x01auth=Bearer access-\d+\x01\x01$/D', $decoded) ? "235 2.7.0 Accepted\r\n" : "535 5.7.8 Rejected\r\n");
        } elseif ($verb === 'QUIT') { fwrite($client, "221 Bye\r\n"); break; }
        else fwrite($client, "250 OK\r\n");
    }
    fclose($client);
}
PHP);
    // what this request would send with, and an XOAUTH2 sign-in at the stand-in SMTP server
    file_put_contents($root . '/public/api/oauth-probe.php', <<<'PHP'
<?php
require __DIR__ . '/../../backend/lib/bootstrap.php'; require_once __DIR__ . '/../../backend/lib/mailer.php'; require_once __DIR__ . '/../../backend/lib/mail-oauth-token.php';
require_admin();
$owner = (string) ($GLOBALS['platform_tenant']['id'] ?? '') ?: MAIL_OAUTH_SITE;
$out = [];
try { $m = create_mailer(['enabled' => true] + (app_config()['mail'] ?? [])); $out['mailer'] = ['auth_type' => $m->AuthType, 'username' => $m->Username, 'password' => $m->Password, 'from' => $m->From, 'host' => $m->Host, 'port' => $m->Port]; }
catch (Throwable $error) { $out['mailer_error'] = $error->getMessage(); }
if (isset($_GET['smtp'])) {
    $smtp = new PHPMailer\PHPMailer\SMTP(); $smtp->Timeout = 10; $smtp->Timelimit = 10;
    try { $out['smtp'] = $smtp->connect('127.0.0.1', (int) $_GET['smtp']) && $smtp->hello('localhost') && $smtp->authenticate('unused', '', 'XOAUTH2', new QslMailOAuth($owner)); }
    catch (Throwable $error) { $message = get_class($error); for ($cause = $error; $cause; $cause = $cause->getPrevious()) if ($cause instanceof MailOAuthError) $message = $cause->getMessage(); $out['smtp_error'] = $message; }
    finally { if ($smtp->connected()) $smtp->quit(); $smtp->close(); }
}
json_response(['data' => $out]);
PHP);

    $providerPort = oauth_free_port();
    $servers[] = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $providerPort, $root . '/fake/provider.php'], [['pipe', 'r'], ['file', $root . '/provider.log', 'a'], ['file', $root . '/provider.log', 'a']], $pipes, $root . '/fake');
    $fake = 'http://127.0.0.1:' . $providerPort;
    file_put_contents($root . '/fake/endpoints.php', '<?php $GLOBALS["mail_oauth_test_endpoints"] = ' . var_export([
        'google' => ['authorize' => 'https://accounts.example.test/google/auth', 'token' => $fake . '/google/token', 'revoke' => $fake . '/google/revoke', 'issuer' => '~^fake$~D'],
        'microsoft' => ['authorize' => 'https://login.example.test/microsoft/authorize', 'token' => $fake . '/microsoft/token', 'issuer' => '~^fake$~D']], true) . ';');
    $servers[] = proc_open([PHP_BINARY, $root . '/fake/smtp.php', $root . '/fake/smtp-port', $root . '/fake/smtp-log.jsonl'], [['pipe', 'r'], ['file', $root . '/smtp.log', 'a'], ['file', $root . '/smtp.log', 'a']], $pipes, $root . '/fake');
    $port = oauth_free_port();
    $servers[] = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $root . '/fake/endpoints.php', '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 50; $i++) { if (oauth_http('platform.php')[0] === 200 && is_file($root . '/fake/smtp-port')) break; usleep(100000); }
    $smtpPort = (int) file_get_contents($root . '/fake/smtp-port');
    $smtpLog = static fn(): array => array_map(static fn(string $l): array => json_decode($l, true), array_values(array_filter(explode("\n", (string) @file_get_contents($root . '/fake/smtp-log.jsonl')))));

    $account = ['password' => 'FixturePassword!123', 'email' => 'a@example.test', 'callsign' => 'VR2ABC'];
    $a = oauth_http('platform.php', ['action' => 'create', 'username' => 'member_a'] + $account, 'root-fixture', 'POST'); oauth_check($a[0] === 201, 'Create A: ' . $a[2]);
    $memberId = $a[1]['data']['id']; $memberDb = 'qsl_u_' . $memberId;
    $b = oauth_http('platform.php', ['action' => 'create', 'username' => 'member_b'] + $account, 'root-fixture', 'POST'); oauth_check($b[0] === 201, 'Create B: ' . $b[2]);
    $token = oauth_http('auth.php', ['username' => 'member_a', 'password' => $account['password']], '', 'POST')[1]['data']['token'] ?? '';
    $bToken = oauth_http('auth.php', ['username' => 'member_b', 'password' => $account['password']], '', 'POST')[1]['data']['token'] ?? '';
    oauth_check($token !== '' && $bToken !== '', 'Members signed in');
    $rootAudit = static fn(): array => array_map(static fn(array $r): array => json_decode((string) $r['details'], true)['fields'] ?? [], $pdo->query("SELECT details FROM `$name`.qsl_business_audit WHERE action='settings_mail' ORDER BY id")->fetchAll());
    $memberAudit = static fn(): array => array_map(static fn(array $r): array => json_decode((string) $r['details'], true)['fields'] ?? [], $pdo->query("SELECT details FROM `$memberDb`.qsl_business_audit WHERE action='settings_mail' ORDER BY id")->fetchAll());

    // ---- before any app: nothing to sign in with
    $site = oauth_http('mail-settings.php');
    oauth_check($site[0] === 200 && $site[1]['data']['provider'] === 'custom' && $site[1]['data']['auth_type'] === 'password', 'Unknown server is a custom mailbox: ' . $site[2]);
    oauth_check($site[1]['data']['oauth']['available'] === [] && $site[1]['data']['oauth']['account'] === null && $site[1]['data']['oauth']['apps']['google'] === ['client_id' => '', 'secret_set' => false], 'No apps yet: ' . $site[2]);
    oauth_check($site[1]['data']['oauth']['redirect_uri'] === 'http://127.0.0.1:' . $port . '/api/mail-oauth.php', 'Return address to register: ' . $site[2]);
    $refused = [
        [['action' => 'start', 'mailbox' => 'gmail', 'target' => 'site'], 'root-fixture', 422, '系统管理员尚未设置 Google 的 OAuth 应用。'],
        [['action' => 'start', 'mailbox' => 'qq', 'target' => 'site'], 'root-fixture', 422, '该邮箱不支持账号授权。'],
        [['action' => 'start', 'mailbox' => ['gmail'], 'target' => 'site'], 'root-fixture', 422, '请选择邮箱服务商。'],
        [['action' => 'start', 'mailbox' => 'gmail'], 'root-fixture', 422, '请选择要授权的发信邮箱。'],
        [['action' => 'start', 'mailbox' => 'gmail', 'target' => 'own'], 'root-fixture', 422, '系统管理员的邮件使用全站发信服务器。'],
        [['action' => 'start', 'mailbox' => 'gmail', 'target' => 'site'], $token, 403, '仅系统管理员可操作。'],
        [['action' => 'disconnect', 'target' => 'site'], $token, 403, '仅系统管理员可操作。'],
        [['action' => 'apps', 'google' => ['client_id' => 'x', 'client_secret' => 'y']], $token, 403, '仅系统管理员可操作。'],
    ];
    foreach ($refused as [$body, $who, $status, $message]) {
        $answer = oauth_http('mail-oauth.php', $body, $who, 'POST');
        oauth_check($answer[0] === $status && ($answer[1]['error'] ?? '') === $message, 'Refused ' . json_encode($body, JSON_UNESCAPED_UNICODE) . ': ' . $answer[2]);
    }
    oauth_check(oauth_http('mail-oauth.php', ['action' => 'start', 'mailbox' => 'gmail', 'target' => 'own'], '', 'POST')[0] === 401, 'Signing in needs an account');

    // ---- OAuth apps
    $apps = ['action' => 'apps', 'google' => ['client_id' => 'google-client.apps', 'client_secret' => 'g-secret'], 'microsoft' => ['client_id' => 'ms-client-id', 'client_secret' => 'm-secret']];
    foreach ([['google' => ['client_id' => 'bad id!', 'client_secret' => 's']], ['google' => ['client_id' => 'new-id', 'client_secret' => '']], ['microsoft' => ['client_id' => 'ok', 'client_secret' => "line\nbreak"]], ['google' => 'text']] as $bad) {
        $answer = oauth_http('mail-oauth.php', array_replace($apps, $bad), 'root-fixture', 'POST');
        oauth_check($answer[0] === 422, 'Refused app ' . json_encode($bad) . ': ' . $answer[2]);
    }
    $saved = oauth_http('mail-oauth.php', $apps, 'root-fixture', 'POST');
    oauth_check($saved[0] === 200 && $saved[1]['data']['apps'] === ['google' => ['client_id' => 'google-client.apps', 'secret_set' => true], 'microsoft' => ['client_id' => 'ms-client-id', 'secret_set' => true]], 'Apps saved: ' . $saved[2]);
    oauth_check($saved[1]['data']['available'] === ['google', 'microsoft'] && !str_contains($saved[2], 'g-secret') && !str_contains($saved[2], 'm-secret'), 'Secrets never answered');
    $shown = oauth_http('mail-settings.php')[2];
    oauth_check(!str_contains($shown, 'g-secret') && !str_contains($shown, 'm-secret') && !str_contains($shown, 'client_secret'), 'Mail settings never show a secret');
    $keep = oauth_http('mail-oauth.php', ['action' => 'apps', 'google' => ['client_id' => 'google-client.apps', 'client_secret' => ''], 'microsoft' => ['client_id' => 'ms-client-id', 'client_secret' => '']], 'root-fixture', 'POST');
    oauth_check($keep[0] === 200 && $keep[1]['data']['apps']['google']['secret_set'] === true, 'Blank secret keeps the saved one: ' . $keep[2]);
    $audit = $rootAudit();
    oauth_check($audit === [['oauth_google', 'oauth_microsoft']], 'Apps audited once (unchanged save not recorded): ' . json_encode($audit));
    $member = oauth_http('account-mail.php', null, $token);
    oauth_check($member[1]['data']['oauth']['available'] === ['google', 'microsoft'] && !isset($member[1]['data']['oauth']['apps']) && !str_contains($member[2], 'client'), 'Members see which providers work, not the apps: ' . $member[2]);

    // ---- the site mailbox signs in with Google
    [$start, $back, $state, $query] = oauth_sign_in('root-fixture', 'site', 'gmail', ['email' => 'Site.Owner@gmail.com', 'refresh' => 'refresh-google-1']);
    oauth_check(str_starts_with($start[1]['data']['url'], 'https://accounts.example.test/google/auth?'), 'Google sign-in address: ' . $start[2]);
    oauth_check($query['client_id'] === 'google-client.apps' && $query['response_type'] === 'code' && $query['scope'] === 'openid email https://mail.google.com/' && $query['code_challenge_method'] === 'S256'
        && $query['access_type'] === 'offline' && $query['prompt'] === 'consent select_account' && $query['redirect_uri'] === 'http://127.0.0.1:' . $port . '/api/mail-oauth.php' && strlen($query['state']) >= 43, 'Authorize query: ' . json_encode($query));
    oauth_check($back[0] === 303 && $back[3] === '/system?mail_oauth=connected&mailbox=gmail#tab-mail' && str_contains($back[4], 'Referrer-Policy: no-referrer'), 'Back to 系统设置: ' . $back[3]);
    $exchange = array_values(array_filter(oauth_provider_log(), static fn(array $r): bool => ($r['in']['grant_type'] ?? '') === 'authorization_code'));
    oauth_check(count($exchange) === 1 && $exchange[0]['path'] === '/google/token' && $exchange[0]['in']['client_secret'] === 'g-secret' && $exchange[0]['in']['redirect_uri'] === $query['redirect_uri'] && strlen($exchange[0]['in']['code_verifier']) >= 43, 'Code exchanged with the verifier and the kept secret');
    $row = $pdo->query("SELECT provider,email,status,envelope FROM `$name`.qsl_mail_oauth WHERE owner='site'")->fetch();
    oauth_check($row && $row['provider'] === 'google' && $row['email'] === 'site.owner@gmail.com' && $row['status'] === 'ok' && !str_contains($row['envelope'], 'refresh-google-1'), 'Authorization kept, refresh token sealed: ' . json_encode($row));
    oauth_check((int) $pdo->query("SELECT COUNT(*) FROM `$name`.qsl_mail_oauth_pending")->fetchColumn() === 0, 'Pending sign-in used up');
    $again = oauth_http('mail-oauth.php?' . http_build_query(['state' => $state, 'code' => 'code-again']), null, '');
    oauth_check($again[0] === 303 && str_contains($again[3], 'mail_oauth=expired') && !str_contains($again[3], 'mailbox='), 'A state works once: ' . $again[3]);
    oauth_check(str_contains(oauth_http('mail-oauth.php?state=' . str_repeat('x', 300), null, '')[3], 'mail_oauth=expired'), 'Unknown state');

    // ---- failed attempts keep the authorization there is
    $pending = null;
    [, $denied] = oauth_sign_in('root-fixture', 'site', 'gmail', ['email' => 'other@gmail.com', 'refresh' => 'refresh-other'], static function (string $state) use ($pdo, $name, &$pending) {
        $pending = $pdo->query("SELECT state_hash,owner,mailbox FROM `$name`.qsl_mail_oauth_pending")->fetchAll();
    }, true);
    oauth_check(count($pending) === 1 && $pending[0]['owner'] === 'site' && $pending[0]['mailbox'] === 'gmail' && strlen($pending[0]['state_hash']) === 64, 'Pending sign-in stored hashed: ' . json_encode($pending));
    oauth_check($denied[3] === '/system?mail_oauth=denied&mailbox=gmail#tab-mail', 'Denied: ' . $denied[3]);
    [, $late] = oauth_sign_in('root-fixture', 'site', 'gmail', ['email' => 'other@gmail.com', 'refresh' => 'refresh-other'], static fn() => $pdo->exec("UPDATE `$name`.qsl_mail_oauth_pending SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)"));
    oauth_check($late[3] === '/system?mail_oauth=expired&mailbox=gmail#tab-mail', 'Expired: ' . $late[3]);
    foreach (['no_refresh', 'bad_aud', 'unverified'] as $mode) {
        [, $failed] = oauth_sign_in('root-fixture', 'site', 'gmail', ['email' => 'other@gmail.com', 'refresh' => 'refresh-other', 'code_mode' => $mode]);
        oauth_check($failed[3] === '/system?mail_oauth=failed&mailbox=gmail#tab-mail', 'Failed (' . $mode . '): ' . $failed[3]);
    }
    oauth_state(['code_mode' => 'ok']);
    $row = $pdo->query("SELECT email,status FROM `$name`.qsl_mail_oauth WHERE owner='site'")->fetch();
    oauth_check($row['email'] === 'site.owner@gmail.com' && $row['status'] === 'ok', 'Failed attempts keep the authorization: ' . json_encode($row));
    oauth_limits_reset();

    // ---- the site mailbox: presets and OAuth
    $put = static fn(array $mail, string $who = 'root-fixture') => oauth_http('mail-settings.php', $mail, $who, 'PUT');
    $base = ['enabled' => true, 'transport' => 'smtp', 'from_name' => 'Site', 'reply_to' => '', 'timeout' => 15];
    $answer = $put($base + ['provider' => 'outlook', 'auth_type' => 'password', 'username' => 'me@outlook.com', 'password' => 'pw']);
    oauth_check($answer[0] === 422 && $answer[1]['error'] === 'Outlook 邮箱仅支持使用 Microsoft 账号授权（OAuth）发信。', 'Outlook.com only with OAuth: ' . $answer[2]);
    $answer = $put($base + ['provider' => 'office365', 'auth_type' => 'oauth']);
    oauth_check($answer[0] === 422 && $answer[1]['error'] === '请先使用 Microsoft 账号授权。', 'OAuth of the same provider needed: ' . $answer[2]);
    $answer = $put($base + ['provider' => 'qq', 'auth_type' => 'oauth', 'username' => '1@qq.com', 'password' => 'x']);
    oauth_check($answer[0] === 422 && $answer[1]['error'] === '该邮箱不支持所选的登录方式。', 'QQ has no OAuth: ' . $answer[2]);
    $answer = $put($base + ['provider' => 'gmail', 'auth_type' => 'oauth', 'host' => 'evil.example', 'port' => 25, 'encryption' => 'none', 'username' => 'x@y.z', 'from_address' => 'spoof@else.example']);
    $data = $answer[1]['data'] ?? [];
    oauth_check($answer[0] === 200 && $data['provider'] === 'gmail' && $data['auth_type'] === 'oauth' && $data['host'] === 'smtp.gmail.com' && $data['port'] === 465 && $data['encryption'] === 'ssl', 'Gmail preset fixes the server: ' . $answer[2]);
    oauth_check($data['username'] === 'site.owner@gmail.com' && $data['from_address'] === 'site.owner@gmail.com' && $data['oauth']['account']['email'] === 'site.owner@gmail.com', 'Sends as the authorized account: ' . $answer[2]);
    $audit = $rootAudit(); $last = end($audit);
    oauth_check(in_array('auth_type', $last, true) && in_array('host', $last, true), 'Switch to OAuth audited: ' . json_encode($last));

    // ---- sending: XOAUTH2 with a fresh access token
    $probe = oauth_http('oauth-probe.php?smtp=' . $smtpPort);
    oauth_check(($probe[1]['data']['mailer'] ?? null) === ['auth_type' => 'XOAUTH2', 'username' => 'site.owner@gmail.com', 'password' => '', 'from' => 'site.owner@gmail.com', 'host' => 'smtp.gmail.com', 'port' => 465], 'Site mailer signs in with XOAUTH2: ' . $probe[2]);
    oauth_check(($probe[1]['data']['smtp'] ?? null) === true, 'XOAUTH2 accepted: ' . $probe[2]);
    $sent = $smtpLog();
    oauth_check(count($sent) === 1 && $sent[0]['method'] === 'XOAUTH2' && $sent[0]['decoded'] === "user=site.owner@gmail.com\x01auth=Bearer access-1\x01\x01", 'XOAUTH2 string: ' . json_encode($sent));
    $refresh = array_values(array_filter(oauth_provider_log(), static fn(array $r): bool => ($r['in']['grant_type'] ?? '') === 'refresh_token'));
    oauth_check(count($refresh) === 1 && $refresh[0]['path'] === '/google/token' && $refresh[0]['in']['refresh_token'] === 'refresh-google-1' && $refresh[0]['in']['client_secret'] === 'g-secret' && !isset($refresh[0]['in']['scope']), 'Google refresh: ' . json_encode($refresh));

    // ---- a member signs in with Microsoft (Outlook.com)
    [, $back] = oauth_sign_in($token, 'own', 'outlook', ['email' => 'Member@Outlook.com', 'refresh' => 'refresh-ms-1']);
    oauth_check($back[3] === '/account?mail_oauth=connected&mailbox=outlook#tab-mail', 'Back to 用户设置: ' . $back[3]);
    $start = oauth_http('mail-oauth.php', ['action' => 'start', 'mailbox' => 'outlook', 'target' => 'own'], $token, 'POST');
    parse_str((string) parse_url($start[1]['data']['url'], PHP_URL_QUERY), $query);
    oauth_check(str_starts_with($start[1]['data']['url'], 'https://login.example.test/microsoft/authorize?') && $query['scope'] === 'openid email offline_access https://outlook.office.com/SMTP.Send' && $query['prompt'] === 'select_account' && $query['client_id'] === 'ms-client-id', 'Microsoft sign-in address: ' . json_encode($query));
    $row = $pdo->query("SELECT owner,provider,email FROM `$name`.qsl_mail_oauth WHERE owner='" . $memberId . "'")->fetch();
    oauth_check($row && $row['provider'] === 'microsoft' && $row['email'] === 'member@outlook.com', 'Member authorization (preferred_username): ' . json_encode($row));
    $mine = ['mode' => 'own', 'provider' => 'outlook', 'from_name' => 'VR2ABC'];
    $answer = oauth_http('account-mail.php', $mine + ['auth_type' => 'password', 'username' => 'member@outlook.com', 'password' => 'pw'], $token, 'PUT');
    oauth_check($answer[0] === 422, 'Member Outlook.com with a password refused: ' . $answer[2]);
    $answer = oauth_http('account-mail.php', $mine + ['auth_type' => 'oauth'], $token, 'PUT');
    oauth_check($answer[0] === 200 && $answer[1]['data']['mode'] === 'own' && $answer[1]['data']['settings']['auth_type'] === 'oauth' && $answer[1]['data']['settings']['username'] === 'member@outlook.com'
        && $answer[1]['data']['settings']['host'] === 'smtp-mail.outlook.com' && $answer[1]['data']['settings']['port'] === 587 && $answer[1]['data']['oauth']['account']['email'] === 'member@outlook.com', 'Member OAuth mailbox saved: ' . $answer[2]);
    foreach ([1, 2] as $round) {
        $probe = oauth_http('oauth-probe.php?smtp=' . $smtpPort, null, $token);
        oauth_check(($probe[1]['data']['mailer']['auth_type'] ?? '') === 'XOAUTH2' && $probe[1]['data']['mailer']['from'] === 'member@outlook.com' && ($probe[1]['data']['smtp'] ?? null) === true, 'Member sends with XOAUTH2 (' . $round . '): ' . $probe[2]);
    }
    $sent = $smtpLog();
    oauth_check(str_starts_with(end($sent)['decoded'], "user=member@outlook.com\x01auth=Bearer access-"), 'Member XOAUTH2 user');
    $refresh = array_values(array_filter(oauth_provider_log(), static fn(array $r): bool => ($r['in']['grant_type'] ?? '') === 'refresh_token' && $r['path'] === '/microsoft/token'));
    oauth_check(count($refresh) === 2 && $refresh[0]['in']['refresh_token'] === 'refresh-ms-1' && str_starts_with($refresh[1]['in']['refresh_token'], 'refresh-ms-rotated-')
        && $refresh[0]['in']['scope'] === 'openid email offline_access https://outlook.office.com/SMTP.Send', 'Microsoft refresh token rotated and kept: ' . json_encode($refresh));
    oauth_check(!str_contains((string) $pdo->query("SELECT envelope FROM `$name`.qsl_mail_oauth WHERE owner='" . $memberId . "'")->fetchColumn(), 'refresh-ms'), 'Rotated token sealed');
    $other = oauth_http('account-mail.php', null, $bToken);
    oauth_check($other[1]['data']['oauth']['account'] === null && $other[1]['data']['mode'] === 'site', 'Another member sees no authorization');

    // ---- invalid_grant: expired, a new sign-in needed
    oauth_state(['refresh_mode' => 'invalid_grant']);
    $probe = oauth_http('oauth-probe.php?smtp=' . $smtpPort);
    oauth_check(($probe[1]['data']['smtp_error'] ?? '') === '发信邮箱的授权已失效，请在设置中重新授权。', 'Revoked authorization reported: ' . $probe[2]);
    oauth_check($pdo->query("SELECT status FROM `$name`.qsl_mail_oauth WHERE owner='site'")->fetchColumn() === 'expired', 'Marked expired');
    oauth_state(['refresh_mode' => 'ok']);
    $probe = oauth_http('oauth-probe.php?smtp=' . $smtpPort);
    oauth_check(($probe[1]['data']['smtp_error'] ?? '') === '发信邮箱的授权已失效，请在设置中重新授权。', 'Expired stays expired until signing in again: ' . $probe[2]);
    oauth_check(oauth_http('mail-settings.php')[1]['data']['oauth']['account']['status'] === 'expired', 'Settings show it expired');
    $answer = $put($base + ['provider' => 'gmail', 'auth_type' => 'oauth']);
    oauth_check($answer[0] === 422 && $answer[1]['error'] === 'Google 账号授权已失效，请重新授权。', 'Expired authorization not saved: ' . $answer[2]);
    [, $back] = oauth_sign_in('root-fixture', 'site', 'gmail', ['email' => 'site.owner@gmail.com', 'refresh' => 'refresh-google-2']);
    oauth_check(str_contains($back[3], 'connected') && $pdo->query("SELECT status FROM `$name`.qsl_mail_oauth WHERE owner='site'")->fetchColumn() === 'ok', 'Signing in again repairs it');

    // ---- disconnect
    $gone = oauth_http('mail-oauth.php', ['action' => 'disconnect', 'target' => 'own'], $token, 'POST');
    oauth_check($gone[0] === 200 && $gone[1]['data']['disconnected'] === true, 'Member disconnected: ' . $gone[2]);
    $member = oauth_http('account-mail.php', null, $token);
    oauth_check($member[1]['data']['mode'] === 'site' && $member[1]['data']['oauth']['account'] === null, 'Member back to the site mailbox: ' . $member[2]);
    $audit = $memberAudit();
    oauth_check(end($audit) === ['oauth', 'own_mailbox'], 'Member disconnect audited: ' . json_encode($audit));
    oauth_check(!array_filter(oauth_provider_log(), static fn(array $r): bool => str_starts_with($r['path'], '/microsoft/revoke')), 'Microsoft has no revoke call');
    oauth_check(oauth_http('mail-oauth.php', ['action' => 'disconnect', 'target' => 'own'], $token, 'POST')[1]['data']['disconnected'] === false, 'Nothing left to disconnect');
    $gone = oauth_http('mail-oauth.php', ['action' => 'disconnect', 'target' => 'site'], 'root-fixture', 'POST');
    $site = oauth_http('mail-settings.php');
    oauth_check($gone[0] === 200 && $site[1]['data']['enabled'] === false && $site[1]['data']['auth_type'] === 'password' && $site[1]['data']['oauth']['account'] === null, 'Site mailbox switched off: ' . $site[2]);
    $revoke = array_values(array_filter(oauth_provider_log(), static fn(array $r): bool => $r['path'] === '/google/revoke'));
    oauth_check(count($revoke) === 1 && $revoke[0]['in']['token'] === 'refresh-google-2', 'Google revoked: ' . json_encode($revoke));
    $audit = $rootAudit();
    oauth_check(end($audit) === ['oauth', 'enabled', 'auth_type'], 'Site disconnect audited: ' . json_encode(end($audit)));

    // ---- switching to a password forgets the authorization
    oauth_sign_in('root-fixture', 'site', 'gmail', ['email' => 'site.owner@gmail.com', 'refresh' => 'refresh-google-3']);
    oauth_check($put($base + ['provider' => 'gmail', 'auth_type' => 'oauth'])[0] === 200, 'Back on OAuth');
    $answer = $put($base + ['provider' => 'gmail', 'auth_type' => 'password', 'username' => 'site.owner@gmail.com', 'password' => 'app-password-16ch']);
    oauth_check($answer[0] === 200 && $answer[1]['data']['auth_type'] === 'password' && $answer[1]['data']['oauth']['account'] === null && $answer[1]['data']['password_set'] === true, 'Password instead of OAuth: ' . $answer[2]);
    $audit = $rootAudit();
    oauth_check(in_array('oauth', end($audit), true) && in_array('auth_type', end($audit), true), 'Forgetting audited: ' . json_encode(end($audit)));
    $revoke = array_values(array_filter(oauth_provider_log(), static fn(array $r): bool => $r['path'] === '/google/revoke'));
    oauth_check(count($revoke) === 2 && $revoke[1]['in']['token'] === 'refresh-google-3', 'Revoked when switching to a password');
    $probe = oauth_http('oauth-probe.php');
    oauth_check(($probe[1]['data']['mailer']['auth_type'] ?? 'x') === '' && $probe[1]['data']['mailer']['password'] === 'app-password-16ch', 'Password mailbox signs in with the password: ' . $probe[2]);

    // ---- signing in to this site with a bound Google / Microsoft account
    oauth_limits_reset();
    $tabSecret = static fn(): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $publicLogin = oauth_http('login-oauth.php', null, '');
    oauth_check($publicLogin[0] === 200 && $publicLogin[1]['data'] === ['providers' => ['google', 'microsoft']], 'Login page sees the providers only: ' . $publicLogin[2]);
    oauth_check(oauth_http('login-oauth.php', null, $token)[1]['data']['bindings'] === [], 'Nothing bound yet');
    $wrong = oauth_http('account-security.php', ['action' => 'oauth_bind', 'provider' => 'google', 'current_password' => 'Wrong!Password1'], $token, 'POST');
    oauth_check($wrong[0] === 422 && $wrong[1]['error'] === '当前密码不正确。', 'Binding needs the password: ' . $wrong[2]);
    $wrong = oauth_http('account-security.php', ['action' => 'oauth_bind', 'provider' => 'github', 'current_password' => $account['password']], $token, 'POST');
    oauth_check($wrong[0] === 422 && $wrong[1]['error'] === '请选择 Google 或 Microsoft。', 'Unknown provider: ' . $wrong[2]);
    $bind = static function (string $who, string $provider, array $person, bool $deny = false) use ($account): array {
        $start = oauth_http('account-security.php', ['action' => 'oauth_bind', 'provider' => $provider, 'current_password' => $account['password']], $who, 'POST');
        oauth_check($start[0] === 200 && is_string($start[1]['data']['url'] ?? null), 'Bind start: ' . $start[2]);
        parse_str((string) parse_url($start[1]['data']['url'], PHP_URL_QUERY), $query);
        $code = 'code-' . bin2hex(random_bytes(4));
        oauth_state(['code' => $code, 'challenge' => $query['code_challenge']] + $person + ['code_mode' => 'ok', 'refresh' => 'unused']);
        $back = oauth_http('mail-oauth.php?' . http_build_query(['state' => $query['state']] + ($deny ? ['error' => 'access_denied'] : ['code' => $code])), null, '');
        return [$back[3], $query, $back];
    };
    [$where, $query] = $bind($token, 'google', ['email' => 'A.Person@gmail.com', 'sub' => 'google-sub-a']);
    oauth_check($where === '/account?login_oauth=bound&provider=google#tab-account', 'Bound: ' . $where);
    oauth_check(str_starts_with($query['state'], 'l.') && $query['scope'] === 'openid email' && !isset($query['access_type']) && $query['prompt'] === 'select_account' && $query['code_challenge_method'] === 'S256', 'Login asks for identity only: ' . json_encode($query));
    $mine = oauth_http('login-oauth.php', null, $token)[1]['data']['bindings'];
    oauth_check(count($mine) === 1 && $mine[0]['provider'] === 'google' && $mine[0]['email'] === 'a.person@gmail.com' && $mine[0]['last_used_at'] === null, 'Binding listed: ' . json_encode($mine));
    oauth_check($pdo->query("SELECT subject FROM `$name`.qsl_login_oauth WHERE owner='$memberId'")->fetchColumn() === 'google-sub-a', 'Bound by Google subject');
    oauth_check((int) $pdo->query("SELECT COUNT(*) FROM `$memberDb`.admin_security_events WHERE event='login_oauth_bound'")->fetchColumn() === 1, 'Binding in the security record');
    $replay = oauth_http('mail-oauth.php?' . http_build_query(['state' => $query['state'], 'code' => 'again']), null, '');
    oauth_check($replay[3] === '/login?oauth=expired', 'A state is usable once: ' . $replay[3]);
    $bId = $b[1]['data']['id'];
    oauth_check($bind($bToken, 'google', ['email' => 'a.person@gmail.com', 'sub' => 'google-sub-a'])[0] === '/account?login_oauth=taken&provider=google#tab-account', 'A Google account binds one account here');
    oauth_check($bind($bToken, 'microsoft', ['email' => 'b@contoso.example'], true)[0] === '/account?login_oauth=denied&provider=microsoft#tab-account', 'Binding cancelled');
    oauth_check($bind($bToken, 'google', ['email' => 'b@gmail.com', 'sub' => 'google-sub-b', 'code_mode' => 'unverified'])[0] === '/account?login_oauth=failed&provider=google#tab-account', 'An unverified Google address is refused');
    oauth_check($bind($bToken, 'google', ['email' => 'b@gmail.com', 'sub' => 'google-sub-b', 'code_mode' => 'bad_aud'])[0] === '/account?login_oauth=failed&provider=google#tab-account', 'An ID token for another app is refused');
    oauth_check(oauth_http('login-oauth.php', null, $bToken)[1]['data']['bindings'] === [], 'Nothing bound by the failed attempts');
    $ms = ['email' => 'B@Contoso.example', 'sub' => 'pairwise-1', 'tid' => '11111111-2222-3333-4444-555555555555', 'oid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'];
    oauth_check($bind($bToken, 'microsoft', $ms)[0] === '/account?login_oauth=bound&provider=microsoft#tab-account', 'Microsoft bound');
    oauth_check($pdo->query("SELECT subject FROM `$name`.qsl_login_oauth WHERE owner='$bId' AND provider='microsoft'")->fetchColumn() === $ms['tid'] . ':' . $ms['oid'], 'Microsoft by tenant + object id');
    $signin = static function (string $provider, array $person, ?string $tab = null) use ($tabSecret): array {
        $tab ??= $tabSecret();
        $start = oauth_http('login-oauth.php', ['action' => 'signin', 'provider' => $provider, 'browser' => $tab], '', 'POST');
        oauth_check($start[0] === 200 && is_string($start[1]['data']['url'] ?? null), 'Sign-in start: ' . $start[2]);
        parse_str((string) parse_url($start[1]['data']['url'], PHP_URL_QUERY), $query);
        $code = 'code-' . bin2hex(random_bytes(4));
        oauth_state(['code' => $code, 'challenge' => $query['code_challenge'], 'code_mode' => 'ok', 'refresh' => 'unused'] + $person + ['tid' => null]);
        $back = oauth_http('mail-oauth.php?' . http_build_query(['state' => $query['state'], 'code' => $code]), null, '');
        $ticket = preg_match('~^/login#oauth-ticket=([A-Za-z0-9_-]{43})$~D', $back[3], $m) ? $m[1] : '';
        return [$back[3], $ticket, $tab, $query];
    };
    $refused = oauth_http('login-oauth.php', ['action' => 'signin', 'provider' => 'google', 'browser' => 'short'], '', 'POST');
    oauth_check($refused[0] === 422, 'A tab secret is required: ' . $refused[2]);
    [$where, , , $query] = $signin('microsoft', ['email' => 'stranger@outlook.com', 'sub' => 'x']);
    oauth_check($where === '/login?oauth=unbound&provider=microsoft' && $query['scope'] === 'openid email profile', 'An unbound account cannot sign in: ' . $where);
    [$where, $ticket, $tab] = $signin('google', ['email' => 'a.person@gmail.com', 'sub' => 'google-sub-a']);
    oauth_check($ticket !== '', 'Ticket for the bound account: ' . $where);
    $exchange = static fn(string $ticket, string $tab): array => oauth_http('auth.php?action=oauth', ['ticket' => $ticket, 'browser' => $tab], '', 'POST');
    oauth_check($exchange($ticket, $tabSecret())[0] === 401, 'Another tab cannot use the ticket');
    oauth_check($exchange($ticket, $tab)[0] === 401, 'A ticket is gone after one try');
    [, $ticket, $tab] = $signin('google', ['email' => 'a.person@gmail.com', 'sub' => 'google-sub-a']);
    $signed = $exchange($ticket, $tab);
    oauth_check($signed[0] === 200 && str_starts_with((string) ($signed[1]['data']['token'] ?? ''), $memberId . '.') && $signed[1]['data']['username'] === 'member_a', 'Signed in as member A: ' . $signed[2]);
    $mine = oauth_http('login-oauth.php', null, $signed[1]['data']['token']);
    oauth_check($mine[0] === 200 && $mine[1]['data']['bindings'][0]['last_used_at'] !== null, 'The new session works and the binding was used: ' . $mine[2]);
    oauth_check((int) $pdo->query("SELECT COUNT(*) FROM `$memberDb`.admin_security_events WHERE event='login_oauth_success'")->fetchColumn() === 1, 'OAuth sign-in in the security record');
    oauth_check($exchange($ticket, $tab)[0] === 401, 'Used ticket refused');
    [, $ticket, $tab] = $signin('microsoft', ['sub' => 'pairwise-other-app'] + $ms);
    $signed = $exchange($ticket, $tab);
    oauth_check($signed[0] === 200 && str_starts_with((string) $signed[1]['data']['token'], $bId . '.'), 'Microsoft signs in by tenant + object id: ' . $signed[2]);
    [, $ticket, $tab] = $signin('microsoft', $ms);
    $pdo->exec("UPDATE `$name`.qsl_login_oauth_tickets SET expires_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)");
    oauth_check($exchange($ticket, $tab)[0] === 401, 'An old ticket is refused');
    oauth_check(oauth_http('platform.php', ['action' => 'disable', 'id' => $bId], 'root-fixture', 'POST')[0] === 200, 'Member B switched off');
    [, $ticket, $tab] = $signin('microsoft', $ms);
    $banned = $exchange($ticket, $tab);
    oauth_check($banned[0] === 403 && !isset($banned[1]['data']), 'A switched-off account cannot sign in this way: ' . $banned[2]);
    oauth_check(oauth_http('platform.php', ['action' => 'enable', 'id' => $bId], 'root-fixture', 'POST')[0] === 200, 'Member B back');
    $bToken = oauth_http('auth.php', ['username' => 'member_b', 'password' => $account['password']], '', 'POST')[1]['data']['token'] ?? '';
    $gone = oauth_http('login-oauth.php', ['action' => 'unbind', 'provider' => 'microsoft'], $bToken, 'POST');
    oauth_check($gone[0] === 200 && $gone[1]['data']['unbound'] === true && oauth_http('login-oauth.php', null, $bToken)[1]['data']['bindings'] === [], 'Unbound: ' . $gone[2]);
    oauth_check((int) $pdo->query("SELECT COUNT(*) FROM `qsl_u_$bId`.admin_security_events WHERE event='login_oauth_unbound'")->fetchColumn() === 1, 'Unbinding in the security record');
    oauth_check($signin('microsoft', $ms)[0] === '/login?oauth=unbound&provider=microsoft', 'An unbound account no longer signs in');
    oauth_check(oauth_http('login-oauth.php', ['action' => 'unbind', 'provider' => 'google'], '', 'POST')[0] === 401, 'Unbinding needs a session');

    // ---- removing an app
    oauth_limits_reset();
    oauth_sign_in('root-fixture', 'site', 'gmail', ['email' => 'site.owner@gmail.com', 'refresh' => 'refresh-google-4']);
    $answer = oauth_http('mail-oauth.php', ['action' => 'apps', 'google' => ['client_id' => '', 'client_secret' => ''], 'microsoft' => ['client_id' => 'ms-client-id', 'client_secret' => '']], 'root-fixture', 'POST');
    oauth_check($answer[0] === 200 && $answer[1]['data']['apps']['google'] === ['client_id' => '', 'secret_set' => false] && $answer[1]['data']['available'] === ['microsoft'], 'Google app removed: ' . $answer[2]);
    $probe = oauth_http('oauth-probe.php?smtp=' . $smtpPort);
    oauth_check(($probe[1]['data']['smtp_error'] ?? '') === '系统管理员已移除该邮箱使用的 OAuth 应用，请改用其他发信方式。', 'Removed app reported: ' . $probe[2]);
    oauth_check(oauth_http('login-oauth.php', null, '')[1]['data']['providers'] === ['microsoft'], 'No Google sign-in without the app');
    $refused = oauth_http('login-oauth.php', ['action' => 'signin', 'provider' => 'google', 'browser' => $tabSecret()], '', 'POST');
    oauth_check($refused[0] === 422 && $refused[1]['error'] === '系统管理员尚未设置 Google 的 OAuth 应用。', 'Google sign-in refused without the app: ' . $refused[2]);
    $answer = oauth_http('mail-oauth.php', ['action' => 'start', 'mailbox' => 'gmail', 'target' => 'own'], $token, 'POST');
    oauth_check($answer[0] === 422 && $answer[1]['error'] === '系统管理员尚未设置 Google 的 OAuth 应用。', 'No Google sign-in without the app: ' . $answer[2]);

    // ---- a deleted member's sign-in is forgotten
    oauth_sign_in($token, 'own', 'outlook', ['email' => 'member@outlook.com', 'refresh' => 'refresh-ms-9']);
    oauth_check((int) $pdo->query("SELECT COUNT(*) FROM `$name`.qsl_mail_oauth WHERE owner='" . $memberId . "'")->fetchColumn() === 1, 'Member signed in again');
    $deleted = oauth_http('platform.php', ['action' => 'delete_user', 'id' => $memberId, 'confirm_username' => 'member_a'], 'root-fixture', 'POST');
    oauth_check($deleted[0] === 200 && (int) $pdo->query("SELECT COUNT(*) FROM `$name`.qsl_mail_oauth WHERE owner='" . $memberId . "'")->fetchColumn() === 0, 'Deleting the member forgets its sign-in: ' . $deleted[2]);
    oauth_check((int) $pdo->query("SELECT COUNT(*) FROM `$name`.qsl_login_oauth WHERE owner='" . $memberId . "'")->fetchColumn() === 0, 'Deleting the member removes its bound sign-ins');

    // ---- ten sign-ins a minute per mailbox
    for ($i = 1; $i <= 11; $i++) {
        $answer = oauth_http('mail-oauth.php', ['action' => 'start', 'mailbox' => 'office365', 'target' => 'own'], $bToken, 'POST');
        oauth_check($answer[0] === ($i <= 10 ? 200 : 429), 'Sign-in ' . $i . ': ' . $answer[0]);
    }
    oauth_check((int) $pdo->query("SELECT COUNT(*) FROM `$name`.qsl_mail_oauth_pending WHERE owner='" . $b[1]['data']['id'] . "'")->fetchColumn() === 1, 'One pending sign-in per mailbox');
    oauth_check(!preg_match('/PHP (Fatal|Warning|Deprecated)/', (string) file_get_contents($root . '/server.log')), 'No PHP warnings: ' . substr((string) file_get_contents($root . '/server.log'), -800));
    echo "PASS: OAuth apps (write-only secrets, keep/remove, audit), sign-in (PKCE, scopes, hashed single-use state, connected/denied/expired/failed), presets, XOAUTH2 sending with refresh and rotation, invalid_grant, disconnect and revoke, permissions, rate limit; account sign-in (bind behind the password, one account per provider account, tab-bound single-use tickets, banned refused, unbind, deletion)\n";
} catch (Throwable $e) { foreach (['server', 'provider', 'smtp'] as $log) if (is_file($root . '/' . $log . '.log')) echo "--- $log.log\n" . substr((string) file_get_contents($root . '/' . $log . '.log'), -3000) . "\n"; throw $e; }
finally {
    foreach ($servers as $server) if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { foreach ($pdo->query('SELECT id FROM `' . $name . '`.qsl_platform_users') as $row) if (preg_match('/^[a-f0-9]{32}$/D', $row['id'])) $pdo->exec('DROP DATABASE IF EXISTS `qsl_u_' . $row['id'] . '`'); } catch (Throwable $e) {}
    $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    if (is_dir($root) && strpos((string) realpath($root), realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'qsl_mail_oauth_') === 0) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        @rmdir($root);
    }
}
