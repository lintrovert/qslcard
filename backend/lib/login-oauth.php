<?php
declare(strict_types=1);
// Signing in with a Google or Microsoft account (OpenID Connect, authorization code + PKCE). It uses the same OAuth apps
// as mail sign-in (系统设置 → 发信服务器 → OAuth 应用) and the same return address (/api/mail-oauth.php, which hands
// states starting with "l." to login_oauth_finish), so nothing more has to be registered at Google or Microsoft.
//
// Binding (用户设置 → 账号与安全): a signed-in person confirms their password (api/account-security.php) and signs in at
// the provider; the provider's stable id for them (never the e-mail address) is then bound to this account. Each
// account binds at most one Google and one Microsoft account, and a provider account belongs to one account here.
//
// Signing in (/login): the login page keeps a random secret in its tab (sessionStorage) and sends only its hash with the
// start. When the provider vouches for a bound account, the browser comes back to /login with a one-time ticket in the
// address fragment; the page exchanges ticket + secret for a session (api/auth.php?action=oauth). A ticket opened in
// another browser or tab is worthless, so a link cannot sign someone in to another person's account. Accounts that
// cannot sign in with a password (pending, banned) cannot sign in this way either.
require_once __DIR__ . '/mail-oauth.php';
require_once __DIR__ . '/security-events.php';

const LOGIN_OAUTH_ROOT = 'root';   // the system administrator; members use their account id
const LOGIN_OAUTH_PROVIDERS = ['google', 'microsoft'];
const LOGIN_OAUTH_TICKET_SECONDS = 120;

/** Providers someone can sign in with right now: the system administrator has set up their app. */
function login_oauth_available(): array
{
    return array_values(array_intersect(LOGIN_OAUTH_PROVIDERS, array_keys(mail_oauth_apps())));
}

/** The account the current request acts for. */
function login_oauth_owner(): string
{
    return (string) ($GLOBALS['platform_tenant']['id'] ?? LOGIN_OAUTH_ROOT);
}

function login_oauth_provider(mixed $provider): string
{
    if (!is_string($provider) || !in_array($provider, LOGIN_OAUTH_PROVIDERS, true)) throw new InvalidArgumentException('请选择 Google 或 Microsoft。');
    if (!in_array($provider, login_oauth_available(), true)) throw new InvalidArgumentException($provider === 'google' ? '系统管理员尚未设置 Google 的 OAuth 应用。' : '系统管理员尚未设置 Microsoft 的 OAuth 应用。');
    return $provider;
}

/** The browser tab's secret: 43 URL-safe characters (32 random bytes). */
function login_oauth_browser(mixed $secret): ?string
{
    return is_string($secret) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $secret) ? hash('sha256', $secret) : null;
}

/**
 * The provider's sign-in address. purpose 'signin': $key is the hash of the browser tab's secret; 'bind': $key is the
 * account being bound (the caller has checked its password).
 */
function login_oauth_start(string $purpose, string $provider, string $key): string
{
    $provider = login_oauth_provider($provider);
    $app = mail_oauth_apps()[$provider];
    $settings = mail_oauth_providers()[$provider];
    $state = 'l.' . mail_oauth_b64url(random_bytes(32)); $verifier = mail_oauth_b64url(random_bytes(48)); $redirect = mail_oauth_redirect_uri();
    $pdo = mail_oauth_db();
    $pdo->exec('DELETE FROM qsl_login_oauth_pending WHERE expires_at < UTC_TIMESTAMP()');
    if ($purpose === 'bind') $pdo->prepare("DELETE FROM qsl_login_oauth_pending WHERE purpose='bind' AND owner=?")->execute([$key]);   // one at a time
    $pdo->prepare('INSERT INTO qsl_login_oauth_pending (state_hash,purpose,provider,owner,browser_hash,verifier,redirect_uri,expires_at) VALUES (?,?,?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))')
        ->execute([hash('sha256', $state), $purpose === 'bind' ? 'bind' : 'signin', $provider, $purpose === 'bind' ? $key : '', $purpose === 'bind' ? '' : $key, $verifier, $redirect]);
    return $settings['authorize'] . '?' . http_build_query(['client_id' => $app['client_id'], 'response_type' => 'code', 'redirect_uri' => $redirect,
        'scope' => $settings['login_scope'], 'state' => $state, 'code_challenge' => mail_oauth_b64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256', 'prompt' => 'select_account'], '', '&', PHP_QUERY_RFC3986);
}

/**
 * The browser's return from the provider (state starting with "l."): where to send it next.
 * Sign-in: /login with ?oauth=unbound|denied|expired|failed, or #oauth-ticket=… for the login page to exchange.
 * Binding: /account?login_oauth=bound|taken|denied|expired|failed&provider=…#tab-account.
 */
function login_oauth_finish(array $query): string
{
    $state = (string) $query['state'];
    $pdo = mail_oauth_db();
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT purpose,provider,owner,browser_hash,verifier,redirect_uri,(expires_at >= UTC_TIMESTAMP()) AS fresh FROM qsl_login_oauth_pending WHERE state_hash=? FOR UPDATE');
        $s->execute([hash('sha256', $state)]); $pending = $s->fetch(PDO::FETCH_ASSOC);
        if ($pending) $pdo->prepare('DELETE FROM qsl_login_oauth_pending WHERE state_hash=?')->execute([hash('sha256', $state)]);   // usable once
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $bind = ($pending['purpose'] ?? '') === 'bind';
    $provider = in_array($pending['provider'] ?? '', LOGIN_OAUTH_PROVIDERS, true) ? $pending['provider'] : '';
    $back = static fn(string $result): string => $bind
        ? '/account?' . http_build_query(['login_oauth' => $result] + ($provider !== '' ? ['provider' => $provider] : [])) . '#tab-account'
        : '/login?' . http_build_query(['oauth' => $result] + ($provider !== '' ? ['provider' => $provider] : []));
    if (!$pending || !$pending['fresh']) return $back('expired');
    if (isset($query['error'])) return $back('denied');
    $code = is_string($query['code'] ?? null) ? $query['code'] : '';
    $app = mail_oauth_apps()[$provider] ?? null;
    if ($code === '' || strlen($code) > 4096 || $app === null) return $back('failed');
    try {
        $answer = mail_oauth_post(mail_oauth_providers()[$provider]['token'], ['grant_type' => 'authorization_code', 'code' => $code,
            'redirect_uri' => $pending['redirect_uri'], 'client_id' => $app['client_id'], 'client_secret' => $app['client_secret'], 'code_verifier' => $pending['verifier']]);
        $who = login_oauth_identity($provider, $answer['id_token'] ?? null, $app['client_id']);
        if ($who === null) { error_log('OAuth sign-in incomplete: ' . (is_string($answer['error'] ?? null) ? substr($answer['error'], 0, 64) : 'no usable ID token')); return $back('failed'); }
    } catch (Throwable $error) { error_log('OAuth sign-in failed: ' . get_class($error)); return $back('failed'); }

    if ($bind) {
        $s = $pdo->prepare('SELECT owner FROM qsl_login_oauth WHERE provider=? AND subject=?'); $s->execute([$provider, $who['subject']]);
        $holder = $s->fetchColumn();
        if ($holder !== false && $holder !== $pending['owner']) return $back('taken');   // already signs in to another account here
        $account = login_oauth_account_ref($pending['owner']);
        if ($account === null) return $back('failed');
        $pdo->beginTransaction();
        try {
            // a new Google / Microsoft account for this account replaces the one bound before
            $pdo->prepare('DELETE FROM qsl_login_oauth WHERE owner=? AND provider=?')->execute([$pending['owner'], $provider]);
            $pdo->prepare('INSERT INTO qsl_login_oauth (provider,subject,owner,email,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())')
                ->execute([$provider, $who['subject'], $pending['owner'], $who['email']]);
            record_security_event($pdo, $account['install_version'], 'login_oauth_bound', 0, $account['database']);
            $pdo->commit();
        } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
        return $back('bound');
    }

    $s = $pdo->prepare('SELECT owner FROM qsl_login_oauth WHERE provider=? AND subject=?'); $s->execute([$provider, $who['subject']]);
    $owner = $s->fetchColumn();
    if ($owner === false) return $back('unbound');
    $ticket = mail_oauth_b64url(random_bytes(32));
    $pdo->exec('DELETE FROM qsl_login_oauth_tickets WHERE expires_at < UTC_TIMESTAMP()');
    $pdo->prepare('INSERT INTO qsl_login_oauth_tickets (ticket_hash,owner,provider,browser_hash,expires_at) VALUES (?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL ' . LOGIN_OAUTH_TICKET_SECONDS . ' SECOND))')
        ->execute([hash('sha256', $ticket), $owner, $provider, $pending['browser_hash']]);
    return '/login#oauth-ticket=' . $ticket;
}

/**
 * Who signed in, from the ID token the token endpoint returned over TLS to this server (OpenID Connect Core 3.1.3.7:
 * then the signature need not be checked; issuer, audience and expiry still are). ['subject', 'email'] or null.
 */
function login_oauth_identity(string $provider, mixed $idToken, string $clientId): ?array
{
    if (!is_string($idToken) || strlen($idToken) > 16384 || substr_count($idToken, '.') !== 2) return null;
    $claims = json_decode((string) base64_decode(strtr(explode('.', $idToken)[1], '-_', '+/')), true);
    if (!is_array($claims) || ($claims['aud'] ?? null) !== $clientId || !is_string($claims['iss'] ?? null)) return null;
    if (!preg_match(mail_oauth_providers()[$provider]['issuer'], $claims['iss'])) return null;
    if (!is_int($claims['exp'] ?? null) || $claims['exp'] < time() - 300) return null;
    if ($provider === 'microsoft' && is_string($claims['tid'] ?? null) && is_string($claims['oid'] ?? null)) $subject = $claims['tid'] . ':' . $claims['oid'];   // the same across apps
    else $subject = $claims['sub'] ?? null;
    if (!is_string($subject) || $subject === '' || strlen($subject) > 128 || preg_match('/[\x00-\x1F\x7F]/', $subject)) return null;
    if ($provider === 'google' && ($claims['email_verified'] ?? false) !== true) return null;
    $email = $claims['email'] ?? $claims['preferred_username'] ?? '';
    $email = is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : '';
    return ['subject' => $subject, 'email' => $email];
}

/** The account's install version and database (for its security record), or null when it cannot sign in. */
function login_oauth_account_ref(string $owner): ?array
{
    $root = $GLOBALS['platform_root_config'] ?? app_config();
    if ($owner === LOGIN_OAUTH_ROOT) return ['install_version' => (string) ($root['app']['auth_version'] ?? ''), 'database' => (string) $root['db']['database']];
    if (!preg_match('/^[a-f0-9]{32}$/D', $owner)) return null;
    $s = mail_oauth_db()->prepare("SELECT install_version,database_name FROM qsl_platform_users WHERE id=? AND status='active'"); $s->execute([$owner]);
    $user = $s->fetch(PDO::FETCH_ASSOC);
    return $user && preg_match('/^qsl_u_[a-f0-9]{32}$/D', (string) $user['database_name']) ? ['install_version' => (string) $user['install_version'], 'database' => (string) $user['database_name']] : null;
}

/** Whose account a ticket is for (not used up here): lets api/auth.php open that account before exchanging it. */
function login_oauth_ticket_owner(mixed $ticket): ?string
{
    if (!is_string($ticket) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $ticket)) return null;
    try { $s = mail_oauth_db()->prepare('SELECT owner FROM qsl_login_oauth_tickets WHERE ticket_hash=? AND expires_at >= UTC_TIMESTAMP()'); $s->execute([hash('sha256', $ticket)]); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return null; throw $error; }
    $owner = $s->fetchColumn();
    return is_string($owner) ? $owner : null;
}

/**
 * Uses up a ticket: the provider it came from when it is fresh, meant for $owner and presented with the secret of the
 * tab that started the sign-in; otherwise null. A ticket is gone after one try either way.
 */
function login_oauth_ticket_take(mixed $ticket, mixed $secret, string $owner): ?string
{
    $browser = login_oauth_browser($secret);
    if (!is_string($ticket) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $ticket)) return null;
    $pdo = mail_oauth_db();
    $s = $pdo->prepare('SELECT owner,provider,browser_hash,(expires_at >= UTC_TIMESTAMP()) AS fresh FROM qsl_login_oauth_tickets WHERE ticket_hash=?');
    $s->execute([hash('sha256', $ticket)]); $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $gone = $pdo->prepare('DELETE FROM qsl_login_oauth_tickets WHERE ticket_hash=?'); $gone->execute([hash('sha256', $ticket)]);
    if ($gone->rowCount() !== 1 || !$row['fresh'] || $browser === null || !hash_equals($row['browser_hash'], $browser) || !hash_equals($row['owner'], $owner)) return null;
    $pdo->prepare('UPDATE qsl_login_oauth SET last_used_at=UTC_TIMESTAMP() WHERE owner=? AND provider=?')->execute([$owner, $row['provider']]);
    return (string) $row['provider'];
}

/** This account's bound sign-ins: [provider, email, created_at, last_used_at]. */
function login_oauth_bindings(string $owner): array
{
    try { $s = mail_oauth_db()->prepare('SELECT provider,email,created_at,last_used_at FROM qsl_login_oauth WHERE owner=? ORDER BY provider'); $s->execute([$owner]); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return []; throw $error; }
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

function login_oauth_unbind(string $owner, string $provider): bool
{
    $s = mail_oauth_db()->prepare('DELETE FROM qsl_login_oauth WHERE owner=? AND provider=?'); $s->execute([$owner, $provider]);
    return $s->rowCount() > 0;
}

/** Forgets every sign-in bound to this account (account deleted, password reset by e-mail). */
function login_oauth_forget_all(string $owner, ?PDO $pdo = null, ?string $table = null): int
{
    try { $s = ($pdo ?? mail_oauth_db())->prepare('DELETE FROM ' . ($table ?? 'qsl_login_oauth') . ' WHERE owner=?'); $s->execute([$owner]); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return 0; throw $error; }
    return $s->rowCount();
}
