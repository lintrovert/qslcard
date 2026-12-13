<?php
declare(strict_types=1);
// OAuth sign-in for outgoing mailboxes (Gmail, Outlook.com, Microsoft 365; backend/lib/mail-oauth.php). The GET return
// is also the return address for signing in to this site with a Google / Microsoft account (backend/lib/login-oauth.php).
//   POST {"action":"start","mailbox":"gmail|outlook|office365","target":"site|own"} → {"url"}: the settings page sends
//        the browser there; after signing in, Google / Microsoft send it back here.
//   GET ?state=…&code=… (or &error=…): that return. Keeps the authorization and goes back to the settings page with
//        ?mail_oauth=connected|denied|expired|failed&mailbox=<preset>; saving the mailbox there puts it to use.
//   POST {"action":"disconnect","target":"site|own"}: forgets the authorization. A mailbox signing in with it stops: the
//        site mailbox is switched off, a member's own mailbox falls back to the site mailbox.
//   POST {"action":"apps","google":{"client_id","client_secret"},"microsoft":{…}}: the system administrator's OAuth
//        apps (a blank secret keeps the saved one, a blank client ID removes the app).
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/mail-oauth.php';
handle_cors(); header('Cache-Control: no-store');
$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'GET') {
    // A redirect carries no sign-in header: the single-use state alone says whose mailbox this is.
    header('Referrer-Policy: no-referrer');
    // the same return address serves signing in to this site with the account (states starting with "l.")
    if (is_string($_GET['state'] ?? null) && str_starts_with($_GET['state'], 'l.') && strlen($_GET['state']) <= 128) {
        require_once __DIR__ . '/../../backend/lib/login-oauth.php';
        try { $next = login_oauth_finish($_GET); }
        catch (Throwable $error) { error_log('OAuth sign-in return failed: ' . get_class($error)); $next = '/login?oauth=failed'; }
        header('Location: ' . $next, true, 303);
        exit;
    }
    try { $done = mail_oauth_finish($_GET); }
    catch (Throwable $error) { error_log('Mail OAuth return failed: ' . get_class($error)); $done = ['owner' => null, 'mailbox' => '', 'result' => 'failed']; }
    $query = ['mail_oauth' => $done['result']] + (isset(MAIL_PROVIDERS[$done['mailbox']]) ? ['mailbox' => $done['mailbox']] : []);
    header('Location: ' . ($done['owner'] === MAIL_OAUTH_SITE ? '/system' : '/account') . '?' . http_build_query($query) . '#tab-mail', true, 303);
    exit;
}
require_admin();
$member = (string) ($GLOBALS['platform_tenant']['id'] ?? '');
$root = dirname(__DIR__, 2);
try {
    if ($method !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $input = read_json(); $action = $input['action'] ?? '';
    // whose mailbox: the site's (system administrator) or the member's own
    $mailboxOwner = static function () use ($input, $member): string {
        $target = $input['target'] ?? '';
        if ($target === 'site') { if ($member !== '') json_response(['error' => '仅系统管理员可操作。'], 403); return MAIL_OAUTH_SITE; }
        if ($target === 'own') { if ($member === '') throw new InvalidArgumentException('系统管理员的邮件使用全站发信服务器。'); return $member; }
        throw new InvalidArgumentException('请选择要授权的发信邮箱。');
    };
    if ($action === 'start') {
        $owner = $mailboxOwner();
        $limit = qsl_cache_read('mail-oauth-start', $owner, $root);
        if (is_array($limit) && ($limit['data']['count'] ?? 0) >= 10) json_response(['error' => '授权次数过多，请一分钟后再试。'], 429);
        qsl_cache_write('mail-oauth-start', $owner, ['count' => (int) ($limit['data']['count'] ?? 0) + 1], 60, $root);
        json_response(['data' => ['url' => mail_oauth_start($owner, is_string($input['mailbox'] ?? null) ? $input['mailbox'] : '')]]);
    }
    if ($action === 'disconnect') {
        $owner = $mailboxOwner();
        $fields = mail_oauth_forget($owner) ? ['oauth'] : [];
        if ($owner === MAIL_OAUTH_SITE) {
            require_once __DIR__ . '/../../backend/lib/mail-settings.php';
            if ((($GLOBALS['platform_root_config'] ?? app_config())['mail']['auth_type'] ?? '') === 'oauth') {
                site_config_write($root, static function (array $config): array {
                    $config['mail'] = array_replace($config['mail'] ?? [], ['enabled' => false, 'auth_type' => 'password', 'username' => '', 'password' => '']);
                    return $config;
                });
                array_push($fields, 'enabled', 'auth_type');
            }
        } else {
            require_once __DIR__ . '/../../backend/lib/account-mail.php';
            if ((account_mail_load($owner)['auth_type'] ?? '') === 'oauth') { platform_db()->prepare('DELETE FROM qsl_account_mail WHERE owner=?')->execute([$owner]); $fields[] = 'own_mailbox'; }
        }
        if ($fields) business_audit(db(), 'settings_mail', 'settings', 'mail', ['fields' => $fields]);
        json_response(['data' => ['disconnected' => $fields !== []]]);
    }
    if ($action === 'apps') {
        if ($member !== '') json_response(['error' => '仅系统管理员可操作。'], 403);
        require_once __DIR__ . '/../../backend/lib/mail-settings.php';
        $current = ($GLOBALS['platform_root_config'] ?? app_config())['mail']['oauth_apps'] ?? [];
        $apps = mail_oauth_apps_validate($input, is_array($current) ? $current : []);
        $fields = [];
        foreach (array_keys(mail_oauth_providers()) as $key) if (($current[$key] ?? null) !== ($apps[$key] ?? null)) $fields[] = 'oauth_' . $key;
        $saved = site_config_write($root, static function (array $config) use ($apps): array {
            $config['mail'] = ($config['mail'] ?? []); $config['mail']['oauth_apps'] = $apps;
            return $config;
        });
        $GLOBALS['platform_root_config']['mail'] = $saved['mail'];   // answer with what was just saved
        if ($fields) business_audit(db(), 'settings_mail', 'settings', 'mail', ['fields' => $fields]);
        json_response(['data' => mail_oauth_public(MAIL_OAUTH_SITE, true)]);
    }
    throw new InvalidArgumentException('不支持的操作。');
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Mail OAuth failed: ' . get_class($error)); json_response(['error' => '邮箱授权暂时无法完成，请稍后再试。'], 503); }
