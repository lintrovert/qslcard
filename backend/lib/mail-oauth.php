<?php
declare(strict_types=1);
// OAuth sign-in for outgoing mail: Gmail through Google, Outlook.com and Microsoft 365 through Microsoft. The system
// administrator registers one app per provider (client ID + secret, kept sealed in config.php 'mail' → 'oauth_apps');
// the site mailbox and every member's own mailbox then sign in with it instead of giving this site a password.
// The flow is the authorization-code flow with PKCE. Requests here carry a bearer token rather than a cookie, so the
// browser's return from Google / Microsoft cannot be tied to a session: the random state, stored hashed for ten
// minutes and usable once, says whose mailbox it is. Only the refresh token is kept (sealed); access tokens live for
// one request. Sending uses SMTP XOAUTH2 (mail-oauth-token.php).
require_once __DIR__ . '/credential-vault.php';
require_once __DIR__ . '/mail-providers.php';

const MAIL_OAUTH_SITE = 'site';   // the site mailbox; a member's mailbox uses their account id
const MAIL_OAUTH_RETURNS = ['connected', 'denied', 'expired', 'failed'];

/** A problem the person can act on (its message is shown as is). */
class MailOAuthError extends RuntimeException {}

function mail_oauth_providers(): array
{
    $list = [
        'google' => ['name' => 'Google', 'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth', 'token' => 'https://oauth2.googleapis.com/token',
            'revoke' => 'https://oauth2.googleapis.com/revoke', 'scope' => 'openid email https://mail.google.com/',
            'params' => ['access_type' => 'offline', 'prompt' => 'consent select_account', 'include_granted_scopes' => 'false'],
            // signing in to this site with the account (login-oauth.php): who the person is, nothing more
            'login_scope' => 'openid email', 'issuer' => '~^(?:https://)?accounts\.google\.com$~D'],
        'microsoft' => ['name' => 'Microsoft', 'authorize' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
            'token' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token', 'revoke' => null,
            'scope' => 'openid email offline_access https://outlook.office.com/SMTP.Send', 'params' => ['prompt' => 'select_account'],
            'login_scope' => 'openid email profile', 'issuer' => '~^https://login\.microsoftonline\.com/[0-9a-f-]{36}/v2\.0$~D'],
    ];
    // tests only: stand-in endpoints, set in the test process itself (never from a request)
    foreach ($GLOBALS['mail_oauth_test_endpoints'] ?? [] as $key => $urls) if (isset($list[$key])) $list[$key] = array_replace($list[$key], $urls);
    return $list;
}

function mail_oauth_db(): PDO
{
    return function_exists('platform_db') && isset($GLOBALS['platform_root_config']) ? platform_db() : db();
}

/** provider => client ID + secret, only the apps that are complete. */
function mail_oauth_apps(): array
{
    $apps = ($GLOBALS['platform_root_config'] ?? app_config())['mail']['oauth_apps'] ?? [];
    $out = [];
    foreach (array_keys(mail_oauth_providers()) as $key) {
        $app = is_array($apps[$key] ?? null) ? $apps[$key] : [];
        if (is_string($app['client_id'] ?? null) && $app['client_id'] !== '' && is_string($app['client_secret'] ?? null) && $app['client_secret'] !== '') $out[$key] = $app;
    }
    return $out;
}

/** What 系统设置 shows: the client IDs, never the secrets. */
function mail_oauth_apps_public(array $apps): array
{
    $out = [];
    foreach (array_keys(mail_oauth_providers()) as $key) {
        $app = is_array($apps[$key] ?? null) ? $apps[$key] : [];
        $out[$key] = ['client_id' => is_string($app['client_id'] ?? null) ? $app['client_id'] : '', 'secret_set' => is_string($app['client_secret'] ?? null) && $app['client_secret'] !== ''];
    }
    return $out;
}

/** New app settings; a blank secret keeps the saved one while the client ID stays the same, a blank ID removes the app. */
function mail_oauth_apps_validate(array $input, array $current): array
{
    $out = [];
    foreach (array_keys(mail_oauth_providers()) as $key) {
        $app = $input[$key] ?? [];
        if (!is_array($app)) throw new InvalidArgumentException('OAuth 应用设置格式不正确。');
        $id = $app['client_id'] ?? ''; $secret = $app['client_secret'] ?? '';
        if (!is_string($id) || !is_string($secret)) throw new InvalidArgumentException('OAuth 应用设置格式不正确。');
        $id = trim($id); $secret = trim($secret);
        if ($id === '') continue;
        $google = $key === 'google';   // whole sentences, so each one can be translated
        if (strlen($id) > 200 || !preg_match('/^[A-Za-z0-9._-]+$/D', $id)) throw new InvalidArgumentException($google ? 'Google 客户端 ID 格式不正确。' : 'Microsoft 客户端 ID 格式不正确。');
        if (strlen($secret) > 512 || preg_match('/[\x00-\x1F\x7F]/', $secret)) throw new InvalidArgumentException($google ? 'Google 客户端密钥格式不正确。' : 'Microsoft 客户端密钥格式不正确。');
        if ($secret === '') {
            $old = is_array($current[$key] ?? null) ? $current[$key] : [];
            if (($old['client_id'] ?? '') !== $id || !is_string($old['client_secret'] ?? null) || $old['client_secret'] === '') throw new InvalidArgumentException($google ? '请填写 Google 客户端密钥。' : '请填写 Microsoft 客户端密钥。');
            $secret = $old['client_secret'];
        }
        $out[$key] = ['client_id' => $id, 'client_secret' => $secret];
    }
    return $out;
}

/** The address Google / Microsoft send the browser back to (registered in the app): this site's /api/mail-oauth.php. */
function mail_oauth_redirect_uri(): string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[a-z0-9.-]+(?::\d{1,5})?$/D', $host)) throw new RuntimeException('MAIL_OAUTH_HOST');
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $local = (bool) preg_match('/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', $host);
    return ($https || !$local ? 'https' : 'http') . '://' . $host . '/api/mail-oauth.php';
}

function mail_oauth_b64url(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }

/** Starts a sign-in for this mailbox (a preset that offers OAuth): the provider's sign-in address. */
function mail_oauth_start(string $owner, string $mailbox): string
{
    if (!isset(MAIL_PROVIDERS[$mailbox])) throw new InvalidArgumentException('请选择邮箱服务商。');
    $preset = MAIL_PROVIDERS[$mailbox];
    $provider = $preset['oauth'] ?? null;
    if ($provider === null) throw new InvalidArgumentException('这个邮箱不支持账号授权。');
    $app = mail_oauth_apps()[$provider] ?? null;
    if ($app === null) throw new InvalidArgumentException($provider === 'google' ? '系统管理员尚未设置 Google 的 OAuth 应用。' : '系统管理员尚未设置 Microsoft 的 OAuth 应用。');
    $settings = mail_oauth_providers()[$provider];
    $state = mail_oauth_b64url(random_bytes(32)); $verifier = mail_oauth_b64url(random_bytes(48)); $redirect = mail_oauth_redirect_uri();
    $pdo = mail_oauth_db();
    $pdo->exec('DELETE FROM qsl_mail_oauth_pending WHERE expires_at < UTC_TIMESTAMP()');
    $pdo->prepare('DELETE FROM qsl_mail_oauth_pending WHERE owner=?')->execute([$owner]);   // one sign-in at a time per mailbox
    $pdo->prepare('INSERT INTO qsl_mail_oauth_pending (state_hash,owner,mailbox,verifier,redirect_uri,expires_at) VALUES (?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))')
        ->execute([hash('sha256', $state), $owner, $mailbox, $verifier, $redirect]);
    return $settings['authorize'] . '?' . http_build_query(['client_id' => $app['client_id'], 'response_type' => 'code', 'redirect_uri' => $redirect,
        'scope' => $settings['scope'], 'state' => $state, 'code_challenge' => mail_oauth_b64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256'] + $settings['params'], '', '&', PHP_QUERY_RFC3986);
}

/**
 * The browser's return from the provider: ['owner', 'mailbox', 'result' (one of MAIL_OAUTH_RETURNS), 'email'].
 * owner is null when the state is unknown or used up.
 */
function mail_oauth_finish(array $query): array
{
    $state = is_string($query['state'] ?? null) ? $query['state'] : '';
    if ($state === '' || strlen($state) > 128) return ['owner' => null, 'mailbox' => '', 'result' => 'expired', 'email' => ''];
    $pdo = mail_oauth_db();
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT owner,mailbox,verifier,redirect_uri,(expires_at >= UTC_TIMESTAMP()) AS fresh FROM qsl_mail_oauth_pending WHERE state_hash=? FOR UPDATE');
        $s->execute([hash('sha256', $state)]); $pending = $s->fetch(PDO::FETCH_ASSOC);
        if ($pending) $pdo->prepare('DELETE FROM qsl_mail_oauth_pending WHERE state_hash=?')->execute([hash('sha256', $state)]);   // usable once
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    if (!$pending || !$pending['fresh']) return ['owner' => $pending['owner'] ?? null, 'mailbox' => $pending['mailbox'] ?? '', 'result' => 'expired', 'email' => ''];
    $base = ['owner' => $pending['owner'], 'mailbox' => $pending['mailbox'], 'email' => ''];
    if (isset($query['error'])) return $base + ['result' => 'denied'];
    $code = is_string($query['code'] ?? null) ? $query['code'] : '';
    $provider = MAIL_PROVIDERS[$pending['mailbox']]['oauth'] ?? null;
    $app = $provider ? (mail_oauth_apps()[$provider] ?? null) : null;
    if ($code === '' || strlen($code) > 4096 || $app === null) return $base + ['result' => 'failed'];
    try {
        $answer = mail_oauth_post(mail_oauth_providers()[$provider]['token'], ['grant_type' => 'authorization_code', 'code' => $code,
            'redirect_uri' => $pending['redirect_uri'], 'client_id' => $app['client_id'], 'client_secret' => $app['client_secret'], 'code_verifier' => $pending['verifier']]);
        $refresh = $answer['refresh_token'] ?? null;
        $email = mail_oauth_id_email($answer['id_token'] ?? null, $app['client_id']);
        if (!is_string($refresh) || $refresh === '' || strlen($refresh) > 8192 || $email === null) {
            error_log('Mail OAuth sign-in incomplete: ' . (is_string($answer['error'] ?? null) ? substr($answer['error'], 0, 64) : 'no refresh token or e-mail'));
            return $base + ['result' => 'failed'];
        }
    } catch (Throwable $error) { error_log('Mail OAuth sign-in failed: ' . get_class($error)); return $base + ['result' => 'failed']; }
    mail_oauth_store($pending['owner'], $provider, $email, $refresh);
    return ['owner' => $pending['owner'], 'mailbox' => $pending['mailbox'], 'result' => 'connected', 'email' => $email];
}

/** The signed-in account's address from the ID token (received straight from the provider over TLS). */
function mail_oauth_id_email(mixed $idToken, string $clientId): ?string
{
    if (!is_string($idToken) || substr_count($idToken, '.') !== 2) return null;
    $claims = json_decode((string) base64_decode(strtr(explode('.', $idToken)[1], '-_', '+/')), true);
    if (!is_array($claims) || ($claims['aud'] ?? null) !== $clientId) return null;
    $email = $claims['email'] ?? $claims['preferred_username'] ?? null;
    if (($claims['email_verified'] ?? true) === false) return null;
    return is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : null;
}

function mail_oauth_store(string $owner, string $provider, string $email, string $refresh): void
{
    mail_oauth_db()->prepare("INSERT INTO qsl_mail_oauth (owner,provider,email,envelope,status,updated_at) VALUES (?,?,?,?,'ok',UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE provider=VALUES(provider),email=VALUES(email),envelope=VALUES(envelope),status='ok',updated_at=VALUES(updated_at)")
        ->execute([$owner, $provider, $email, vault_seal('mail-oauth:' . $owner, ['refresh_token' => $refresh])]);
}

/** This mailbox's authorization without the token: provider, email, status ('ok' or 'expired'). */
function mail_oauth_account(string $owner): ?array
{
    try { $s = mail_oauth_db()->prepare('SELECT provider,email,status FROM qsl_mail_oauth WHERE owner=?'); $s->execute([$owner]); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return null; throw $error; }   // table not created yet
    $row = $s->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** What a settings page needs: which providers can be used, this mailbox's authorization, and (系统设置) the apps. */
function mail_oauth_public(string $owner, bool $site): array
{
    $out = ['available' => array_keys(mail_oauth_apps()), 'account' => mail_oauth_account($owner)];
    if ($site) {
        $out['apps'] = mail_oauth_apps_public(($GLOBALS['platform_root_config'] ?? app_config())['mail']['oauth_apps'] ?? []);
        try { $out['redirect_uri'] = mail_oauth_redirect_uri(); } catch (RuntimeException $error) { $out['redirect_uri'] = ''; }
    }
    return $out;
}

/** Forgets this mailbox's authorization (and, for Google, revokes it there; best effort). */
function mail_oauth_forget(string $owner): bool
{
    $pdo = mail_oauth_db();
    try { $s = $pdo->prepare('SELECT provider,envelope FROM qsl_mail_oauth WHERE owner=?'); $s->execute([$owner]); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return false; throw $error; }
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    $pdo->prepare('DELETE FROM qsl_mail_oauth WHERE owner=?')->execute([$owner]);
    $revoke = mail_oauth_providers()[$row['provider']]['revoke'] ?? null;
    if ($revoke) {
        try { mail_oauth_post($revoke, ['token' => vault_open('mail-oauth:' . $owner, $row['envelope'])['refresh_token']]); }
        catch (Throwable $error) { error_log('Mail OAuth revoke failed: ' . get_class($error)); }
    }
    return true;
}

/** A fresh access token for this mailbox: ['email', 'token']. Kept for the rest of the request. */
function mail_oauth_access_token(string $owner): array
{
    static $memo = [];
    if (isset($memo[$owner]) && $memo[$owner]['expires'] > time() + 60) return $memo[$owner];
    $pdo = mail_oauth_db();
    $s = $pdo->prepare('SELECT provider,email,envelope,status FROM qsl_mail_oauth WHERE owner=?'); $s->execute([$owner]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new MailOAuthError('发信邮箱尚未授权，请在设置中完成授权。');
    if ($row['status'] !== 'ok') throw new MailOAuthError('发信邮箱的授权已失效，请在设置中重新授权。');
    $settings = mail_oauth_providers()[$row['provider']] ?? null;
    $app = mail_oauth_apps()[$row['provider']] ?? null;
    if ($settings === null || $app === null) throw new MailOAuthError('系统管理员已移除这个邮箱使用的 OAuth 应用，请改用其他发信方式。');
    $refresh = vault_open('mail-oauth:' . $owner, $row['envelope'])['refresh_token'];
    $fields = ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $app['client_id'], 'client_secret' => $app['client_secret']];
    if ($row['provider'] === 'microsoft') $fields['scope'] = $settings['scope'];
    try { $answer = mail_oauth_post($settings['token'], $fields); }
    catch (Throwable $error) { error_log('Mail OAuth refresh failed: ' . get_class($error)); throw new MailOAuthError($row['provider'] === 'google' ? '暂时无法连接 Google 获取发信授权，请稍后再试。' : '暂时无法连接 Microsoft 获取发信授权，请稍后再试。'); }
    if (($answer['error'] ?? null) === 'invalid_grant') {
        // revoked, expired (an app still in testing: 7 days at Google) or password changed: only a new sign-in helps
        $pdo->prepare("UPDATE qsl_mail_oauth SET status='expired',updated_at=UTC_TIMESTAMP() WHERE owner=?")->execute([$owner]);
        throw new MailOAuthError('发信邮箱的授权已失效，请在设置中重新授权。');
    }
    $token = $answer['access_token'] ?? null;
    if (!is_string($token) || $token === '') { error_log('Mail OAuth refresh refused: ' . substr((string) ($answer['error'] ?? 'no token'), 0, 64)); throw new MailOAuthError('暂时无法获取发信授权，请稍后再试或重新授权。'); }
    $next = $answer['refresh_token'] ?? null;   // Microsoft hands out a new refresh token each time: keep the newest
    if (is_string($next) && $next !== '' && $next !== $refresh && strlen($next) <= 8192) {
        $pdo->prepare('UPDATE qsl_mail_oauth SET envelope=?,updated_at=UTC_TIMESTAMP() WHERE owner=?')->execute([vault_seal('mail-oauth:' . $owner, ['refresh_token' => $next]), $owner]);
    }
    $life = filter_var($answer['expires_in'] ?? 3600, FILTER_VALIDATE_INT, ['options' => ['min_range' => 60, 'max_range' => 86400]]) ?: 3600;
    return $memo[$owner] = ['email' => $row['email'], 'token' => $token, 'expires' => time() + $life];
}

/** POST to a provider endpoint (fixed addresses above): the decoded JSON answer, errors included. */
function mail_oauth_post(string $url, array $fields): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields, '', '&'), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], CURLOPT_USERAGENT => 'QSL-Card-Manager']);
    $raw = curl_exec($curl); $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    if (!is_string($raw)) throw new RuntimeException('MAIL_OAUTH_HTTP');
    if ($raw === '' && $status >= 200 && $status < 300) return [];   // revoke answers with an empty body
    $answer = json_decode($raw, true);
    if (!is_array($answer)) throw new RuntimeException('MAIL_OAUTH_ANSWER_' . $status);
    return $answer;
}
