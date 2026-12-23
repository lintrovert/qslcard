<?php
declare(strict_types=1);
// Mailbox presets shared by 系统设置 → 发信服务器 and 用户设置 → 邮件 (web/src/lib/mail-providers.ts has the same list
// with the guide texts). A preset fixes the SMTP server, port and encryption, and the sender is the signed-in account.
// 'auth' lists how the provider lets a program sign in: its password / authorization code, or OAuth through the system
// administrator's Google or Microsoft app ('oauth'). Outlook.com no longer accepts passwords for SMTP; Microsoft 365
// turns them off by default from December 2026 (an organization may still allow them for a while).

const MAIL_PROVIDERS = [
    'qq' => ['host' => 'smtp.qq.com', 'port' => 465, 'encryption' => 'ssl', 'auth' => ['password']],
    '163' => ['host' => 'smtp.163.com', 'port' => 465, 'encryption' => 'ssl', 'auth' => ['password']],
    '126' => ['host' => 'smtp.126.com', 'port' => 465, 'encryption' => 'ssl', 'auth' => ['password']],
    'gmail' => ['host' => 'smtp.gmail.com', 'port' => 465, 'encryption' => 'ssl', 'auth' => ['oauth', 'password'], 'oauth' => 'google'],
    'outlook' => ['host' => 'smtp-mail.outlook.com', 'port' => 587, 'encryption' => 'tls', 'auth' => ['oauth'], 'oauth' => 'microsoft'],
    'office365' => ['host' => 'smtp.office365.com', 'port' => 587, 'encryption' => 'tls', 'auth' => ['oauth', 'password'], 'oauth' => 'microsoft'],
    'aliyun' => ['host' => 'smtp.qiye.aliyun.com', 'port' => 465, 'encryption' => 'ssl', 'auth' => ['password']],
    'exmail' => ['host' => 'smtp.exmail.qq.com', 'port' => 465, 'encryption' => 'ssl', 'auth' => ['password']],
    'custom' => ['auth' => ['password']],
];

function mail_provider(mixed $key): array
{
    if (!is_string($key) || !isset(MAIL_PROVIDERS[$key])) throw new InvalidArgumentException('请选择邮箱服务商。');
    return MAIL_PROVIDERS[$key];
}

/**
 * The preset that settings saved before presets existed match (same server, port and encryption, signing in and sending
 * as that account), else custom: a mailbox sending as another address (send-as) or relaying keeps its free fields.
 */
function mail_provider_guess(array $mail): string
{
    $from = (string) ($mail['from_address'] ?? '');
    if (empty($mail['auth']) || ($from !== '' && strcasecmp($from, (string) ($mail['username'] ?? '')) !== 0)) return 'custom';
    foreach (MAIL_PROVIDERS as $key => $preset) {
        if (isset($preset['host']) && strcasecmp($preset['host'], (string) ($mail['host'] ?? '')) === 0
            && (int) ($mail['port'] ?? 0) === $preset['port'] && ($mail['encryption'] ?? '') === $preset['encryption']) return $key;
    }
    return 'custom';
}

/** How a mailbox signs in: one of its provider's methods (the first, OAuth where offered, when none is given). */
function mail_provider_auth(string $provider, mixed $authType): string
{
    $methods = MAIL_PROVIDERS[$provider]['auth'];
    if ($authType === null) return in_array('password', $methods, true) ? 'password' : $methods[0];
    if (!is_string($authType) || !in_array($authType, $methods, true)) {
        throw new InvalidArgumentException($provider === 'outlook' ? 'Outlook 邮箱仅支持使用 Microsoft 账号授权（OAuth）发信。' : '该邮箱不支持所选的登录方式。');
    }
    return $authType;
}
