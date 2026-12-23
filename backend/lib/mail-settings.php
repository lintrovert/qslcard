<?php
declare(strict_types=1);
// Site-wide outgoing mail (SMTP) settings editable from the web by the root administrator.
// Stored in backend/config.php ('mail'); the password is write-only and, when the file already
// uses the credential vault, sealed together with the file's other secret sections. A preset (mail-providers.php) fixes the
// server and makes the account the sender; OAuth mailboxes sign in with an authorization from mail-oauth.php.
require_once __DIR__ . '/mail-providers.php';

function mail_settings_public(array $mail): array {
    $out = [];
    foreach (['enabled' => false, 'transport' => 'smtp', 'host' => '', 'port' => 587, 'encryption' => 'tls', 'auth' => true, 'username' => '', 'from_address' => '', 'from_name' => '', 'reply_to' => '', 'timeout' => 15] as $key => $default) {
        $out[$key] = $mail[$key] ?? $default;
    }
    $out['enabled'] = (bool) $out['enabled']; $out['auth'] = (bool) $out['auth'];
    $out['port'] = (int) $out['port']; $out['timeout'] = (int) $out['timeout'];
    $out['password_set'] = is_string($mail['password'] ?? null) && $mail['password'] !== '';
    $out['provider'] = is_string($mail['provider'] ?? null) && isset(MAIL_PROVIDERS[$mail['provider']]) ? $mail['provider'] : mail_provider_guess($mail);
    $out['auth_type'] = ($mail['auth_type'] ?? 'password') === 'oauth' ? 'oauth' : 'password';
    return $out;
}

/**
 * Validates a full candidate configuration; reuses the stored password only when the destination is unchanged.
 * $oauth: this mailbox's authorization (mail_oauth_account), needed when it signs in with OAuth.
 */
function mail_settings_validate(array $input, array $current, ?array $oauth = null): array {
    $text = static function (string $key, int $max, bool $required = false) use (&$input): string {   // by reference: sees the preset's server below
        $value = $input[$key] ?? '';
        if (!is_string($value) || strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value)) throw new InvalidArgumentException('邮件设置字段格式无效：' . $key);
        $value = trim($value);
        if ($required && $value === '') throw new InvalidArgumentException('请填写：' . $key);
        return $value;
    };
    if (!is_bool($input['enabled'] ?? null)) throw new InvalidArgumentException('请选择是否启用邮件。');
    $mail = ['enabled' => $input['enabled'], 'transport' => $input['transport'] ?? 'smtp'];
    if (!in_array($mail['transport'], ['smtp', 'mail'], true)) throw new InvalidArgumentException('不支持的发信方式。');
    $mail['from_address'] = $text('from_address', 254);
    $mail['from_name'] = $text('from_name', 128);
    $mail['reply_to'] = $text('reply_to', 254);
    if ($mail['reply_to'] !== '' && !filter_var($mail['reply_to'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('回复邮箱格式不正确。');
    $timeout = filter_var($input['timeout'] ?? 15, FILTER_VALIDATE_INT, ['options' => ['min_range' => 3, 'max_range' => 60]]);
    if ($timeout === false) throw new InvalidArgumentException('发信超时须为 3–60 秒。');
    $mail['timeout'] = $timeout;
    $mail += ['provider' => 'custom', 'auth_type' => 'password', 'host' => '', 'port' => 587, 'encryption' => 'tls', 'auth' => false, 'username' => '', 'password' => ''];
    if ($mail['transport'] === 'smtp') {
        $mail['provider'] = $input['provider'] ?? 'custom';
        $preset = mail_provider($mail['provider']);
        if (isset($preset['host'])) $input = array_replace($input, ['host' => $preset['host'], 'port' => $preset['port'], 'encryption' => $preset['encryption'], 'auth' => true]);
        $mail['auth_type'] = mail_provider_auth($mail['provider'], $input['auth_type'] ?? null);
        $mail['host'] = $text('host', 253, $mail['enabled']);
        if ($mail['host'] !== '' && !preg_match('/^(?:[a-zA-Z0-9][a-zA-Z0-9.-]*|\[[a-fA-F0-9:]+\])$/D', $mail['host'])) throw new InvalidArgumentException('SMTP 主机格式不正确。');
        $port = filter_var($input['port'] ?? 587, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) throw new InvalidArgumentException('SMTP 端口须为 1–65535。');
        $mail['port'] = $port;
        $mail['encryption'] = $input['encryption'] ?? 'tls';
        if (!in_array($mail['encryption'], ['tls', 'ssl', 'none'], true)) throw new InvalidArgumentException('加密方式只能是 STARTTLS、SSL/TLS 或不加密。');
        if (!is_bool($input['auth'] ?? null)) throw new InvalidArgumentException('请选择是否需要 SMTP 身份验证。');
        $mail['auth'] = $input['auth'];
        if ($mail['auth_type'] === 'oauth') {
            $google = $preset['oauth'] === 'google';   // whole sentences, so each one can be translated
            if ($oauth === null || $oauth['provider'] !== $preset['oauth']) throw new InvalidArgumentException($google ? '请先使用 Google 账号授权。' : '请先使用 Microsoft 账号授权。');
            if ($oauth['status'] !== 'ok') throw new InvalidArgumentException($google ? 'Google 账号授权已失效，请重新授权。' : 'Microsoft 账号授权已失效，请重新授权。');
            // the authorized account signs in and is the sender; no password is kept
            $mail['auth'] = true; $mail['username'] = $oauth['email']; $mail['from_address'] = $oauth['email'];
        } elseif ($mail['auth']) {
            if ($mail['encryption'] === 'none') throw new InvalidArgumentException('SMTP 身份验证请使用 STARTTLS 或 SSL/TLS。');
            $mail['username'] = $text('username', 254, true);
            $password = $input['password'] ?? '';
            if (!is_string($password) || strlen($password) > 1024 || str_contains($password, "\0")) throw new InvalidArgumentException('密码或授权码格式无效。');
            if ($password === '') {
                $sameDestination = ($current['transport'] ?? 'smtp') === 'smtp' && ($current['host'] ?? '') === $mail['host'] && ($current['username'] ?? '') === $mail['username'] && !empty($current['auth'])
                    && ($current['auth_type'] ?? 'password') === 'password';
                if (!$sameDestination || !is_string($current['password'] ?? null) || $current['password'] === '') throw new InvalidArgumentException('修改了主机、用户名或首次启用身份验证时，须重新填写密码或授权码。');
                $password = $current['password'];
            }
            $mail['password'] = $password;
            if ($mail['provider'] !== 'custom') $mail['from_address'] = $mail['username'];   // a mail service sends only as the signed-in account
        }
    }
    if (($mail['enabled'] || $mail['from_address'] !== '') && !filter_var($mail['from_address'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('请填写有效的发件人邮箱。');
    return $mail;
}

/** Connects (and authenticates) without sending anything. Errors never echo server replies or credentials. */
function mail_settings_test(array $mail): void {
    if ($mail['transport'] !== 'smtp') return;
    require_once __DIR__ . '/mailer.php';   // PHPMailer is only needed for the live connection test
    $probe = $mail; $probe['enabled'] = true;
    if (!filter_var($probe['from_address'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('测试连接前请填写有效的发件人邮箱。');
    try { $mailer = create_mailer($probe); } catch (Throwable $e) { throw new InvalidArgumentException('邮件设置不完整：' . $e->getMessage()); }
    try { if (!$mailer->smtpConnect()) throw new RuntimeException('connect'); }
    catch (Throwable $e) {
        for ($cause = $e; $cause; $cause = $cause->getPrevious()) if ($cause instanceof MailOAuthError) throw new InvalidArgumentException($cause->getMessage());
        throw new InvalidArgumentException(($mail['auth_type'] ?? '') === 'oauth' ? '授权的账号无法登录 SMTP 服务器。请确认该邮箱允许 SMTP 发信（Microsoft 365 需由组织管理员开启“经过身份验证的 SMTP”），或重新授权。'
            : '无法连接或登录 SMTP 服务器，请检查主机、端口、加密方式、用户名和授权码。');
    }
    finally { $mailer->smtpClose(); }
}

/**
 * Names of the sections of $config that backend/config.php keeps sealed now (read from its vault_open calls; they stay
 * sealed). A sealed value holds either whole sections by name or, written by an early version, one section's contents.
 */
function site_config_sealed(string $text, string $owner, string $root, array $config): array {
    $tokens = array_values(array_filter(token_get_all($text), static fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $sections = [];
    foreach ($tokens as $i => $t) {
        if (!is_array($t) || $t[0] !== T_STRING || $t[1] !== 'vault_open' || ($tokens[$i + 1] ?? null) !== '(') continue;
        $literal = $tokens[$i + 4] ?? null;
        if (!is_array($literal) || $literal[0] !== T_CONSTANT_ENCAPSED_STRING || $literal[1][0] !== "'") throw new RuntimeException('CONFIG_SEALED_UNREADABLE');
        $sealed = vault_open($owner, strtr(substr($literal[1], 1, -1), ['\\\\' => '\\', "\\'" => "'"]), null, $root);
        $whole = !array_filter(array_keys($sealed), static fn($name) => !array_key_exists($name, $config) || $config[$name] !== $sealed[$name]);
        $names = $whole ? array_keys($sealed) : array_keys(array_filter($config, static fn($section) => $section === $sealed));
        if (!$names && $sealed) throw new RuntimeException('CONFIG_SEALED_UNREADABLE');   // better no change than a secret written in plain text
        $sections = array_merge($sections, $names);
    }
    return array_values(array_unique($sections));
}

/** Rewrites backend/config.php atomically, keeping (or strengthening) its credential-vault format. */
function site_config_write(string $root, callable $mutate): array {
    require_once __DIR__ . '/credential-vault.php';
    $path = $root . '/backend/config.php';
    $lockDir = $root . '/backend/cache';
    if (!is_dir($lockDir) && !@mkdir($lockDir, 0700, true)) throw new RuntimeException('CONFIG_LOCK_DIR');
    $lock = fopen($lockDir . '/.config-write.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('CONFIG_LOCK');
    $temp = null;
    try {
        if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
        $text = file_get_contents($path);
        if ($text === false) throw new RuntimeException('CONFIG_READ');
        $current = (static fn(string $file) => require $file)($path);
        if (!is_array($current)) throw new RuntimeException('CONFIG_INVALID');
        $next = $mutate($current);
        if (!is_array($next)) throw new RuntimeException('CONFIG_INVALID');
        $owner = 'config:backend/config.php';
        $lib = "__DIR__.'/lib/credential-vault.php'";
        if (str_contains($text, 'vault_open(')) {
            // Seal the secret sections (mail, and whatever the file seals already); keep the rest readable for operators.
            $secret = array_intersect_key($next, array_flip(array_merge(['mail'], site_config_sealed($text, $owner, $root, $current))));
            $plain = $next; foreach (array_keys($secret) as $key) $plain[$key] = [];
            $envelope = vault_seal($owner, $secret, $root);
            if (vault_open($owner, $envelope, $root) !== $secret) throw new RuntimeException('CONFIG_ROUNDTRIP_FAILED');
            $open = 'vault_open(' . var_export($owner, true) . ',' . var_export($envelope, true) . ',dirname(__DIR__))';
            $code = "<?php\ndeclare(strict_types=1);\nif(!function_exists('vault_open'))require_once " . $lib . ";\nreturn array_replace(" . var_export($plain, true) . ', ' . $open . ");\n";
        } else {
            $code = "<?php\nreturn " . var_export($next, true) . ";\n";
        }
        $temp = $root . '/backend/.config-' . bin2hex(random_bytes(8)) . '.php';
        if (file_put_contents($temp, $code, LOCK_EX) !== strlen($code)) throw new RuntimeException('CONFIG_WRITE');
        @chmod($temp, 0600);
        $check = (static fn(string $file) => require $file)($temp);
        if ($check !== $next) throw new RuntimeException('CONFIG_VERIFY_FAILED');
        if (!rename($temp, $path)) throw new RuntimeException('CONFIG_RENAME');
        $temp = null;
        @chmod($path, 0600);
        if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
        return $next;
    } finally {
        if ($temp !== null && is_file($temp)) @unlink($temp);
        flock($lock, LOCK_UN); fclose($lock);
    }
}
