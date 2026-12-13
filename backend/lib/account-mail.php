<?php
declare(strict_types=1);
// A member's own outgoing mailbox (用户设置 → 邮件). Without one, a member's mails go out through the site mailbox
// (系统设置 → 发信服务器). The settings are sealed in the system administrator's database like the Wavelog credentials
// (credential-vault.php) and may only point to a public mail server on a mail port. The password is write-only.
// Gmail, Outlook.com and Microsoft 365 may sign in with OAuth instead (mail-oauth.php, owner = the member's id).
require_once __DIR__ . '/credential-vault.php';
require_once __DIR__ . '/mail-providers.php';

const ACCOUNT_MAIL_PORTS = [465, 587, 25, 2525];

/** This member's own mailbox settings (with the password), or null while they use the site mailbox. */
function account_mail_load(string $owner): ?array
{
    try { $s = platform_db()->prepare('SELECT envelope FROM qsl_account_mail WHERE owner=?'); $s->execute([$owner]); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return null; throw $error; }   // table not created yet
    $envelope = $s->fetchColumn();
    return is_string($envelope) ? vault_open($owner, $envelope) : null;
}

/** Called once the member is known: their own mailbox replaces the site mailbox for everything this request sends. */
function account_mail_apply(string $owner): void
{
    try { $own = account_mail_load($owner); }
    catch (Throwable $error) {
        // never fall back to the site mailbox silently: this member chose to send from their own
        error_log('Account mailbox unavailable: ' . get_class($error));
        $GLOBALS['config']['mail'] = ['enabled' => false]; return;
    }
    if ($own !== null) $GLOBALS['config']['mail'] = ['enabled' => true, 'transport' => 'smtp', 'auth' => true, 'reply_to' => '', 'timeout' => 15, 'oauth_owner' => $owner] + $own;
}

/** What the settings page shows: everything but the password. */
function account_mail_public(array $own): array
{
    return ['provider' => $own['provider'] ?? 'custom', 'host' => $own['host'], 'port' => (int) $own['port'], 'encryption' => $own['encryption'],
        'username' => $own['username'], 'from_name' => $own['from_name'] ?? '', 'password_set' => ($own['password'] ?? '') !== '',
        'auth_type' => ($own['auth_type'] ?? 'password') === 'oauth' ? 'oauth' : 'password'];
}

/**
 * Validates a member's mailbox; the stored password is kept when the server and account are unchanged.
 * $oauth: the member's authorization (mail_oauth_account), needed when the mailbox signs in with OAuth.
 */
function account_mail_validate(array $input, ?array $current, bool $checkHost = true, ?array $oauth = null): array
{
    require_once __DIR__ . '/mail-settings.php';   // only when saving or testing (not on every member request)
    $provider = $input['provider'] ?? 'custom';
    mail_provider($provider);
    $authType = mail_provider_auth($provider, $input['auth_type'] ?? null);
    $username = is_string($input['username'] ?? null) ? trim($input['username']) : '';
    if ($authType === 'password' && !filter_var($username, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('请填写完整的邮箱地址作为账号。');
    $mail = mail_settings_validate(['enabled' => true, 'transport' => 'smtp', 'provider' => $provider, 'auth_type' => $authType, 'auth' => true,
        'host' => $input['host'] ?? '', 'port' => $input['port'] ?? 465, 'encryption' => $input['encryption'] ?? 'ssl', 'username' => $username,
        'password' => $input['password'] ?? '', 'from_address' => $username, 'from_name' => $input['from_name'] ?? '', 'reply_to' => '', 'timeout' => 15],
        $current ? ['transport' => 'smtp', 'auth' => true] + $current : [], $oauth);
    if (!in_array($mail['port'], ACCOUNT_MAIL_PORTS, true)) throw new InvalidArgumentException('SMTP 端口只能是 465、587、25 或 2525。');
    if ($mail['encryption'] === 'none') throw new InvalidArgumentException('请使用 SSL/TLS 或 STARTTLS 加密连接。');
    if ($checkHost && $provider === 'custom') account_mail_check_host($mail['host']);   // the presets are the providers' own servers
    return ['provider' => $provider, 'auth_type' => $authType, 'host' => $mail['host'], 'port' => $mail['port'], 'encryption' => $mail['encryption'],
        'username' => $mail['username'], 'password' => $mail['password'], 'from_address' => $mail['from_address'], 'from_name' => $mail['from_name']];
}

/** A member's mailbox must be a public mail server: never this machine or a private network. */
function account_mail_check_host(string $host): void
{
    require_once __DIR__ . '/integration-settings.php';
    $bare = trim($host, '[]');
    if (strtolower(rtrim($bare, '.')) === 'localhost') throw new InvalidArgumentException('不能使用本机或私网地址作为发信服务器。');
    try { integration_public_ips($bare); }
    catch (RuntimeException $error) {
        throw new InvalidArgumentException($error->getMessage() === 'Integration DNS unavailable' ? '找不到这个 SMTP 服务器，请检查服务器地址。' : '不能使用本机或私网地址作为发信服务器。');
    }
}
