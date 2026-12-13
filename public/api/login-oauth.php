<?php
declare(strict_types=1);
// Signing in with a Google or Microsoft account (backend/lib/login-oauth.php).
//   GET: which providers can be used ({providers}); signed in, also this account's bound accounts ({bindings}).
//   POST {"action":"signin","provider","browser"} (no sign-in needed): the provider's sign-in address. browser is the
//        login page tab's secret (43 URL-safe characters); only its hash is kept.
//   POST {"action":"unbind","provider"} (signed in): this account no longer signs in with that provider's account.
// Binding goes through api/account-security.php {"action":"oauth_bind"} (password check); exchanging the ticket the
// provider's return leaves through api/auth.php?action=oauth.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/login-oauth.php';
handle_cors(); header('Cache-Control: no-store');
$method = $_SERVER['REQUEST_METHOD'];
try {
    if ($method === 'GET') {
        $out = ['providers' => login_oauth_available()];
        if (admin_request_token() !== '') {
            require_admin();
            $out['bindings'] = array_map(static fn(array $row): array => ['provider' => $row['provider'], 'email' => $row['email'],
                'created_at' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z', 'last_used_at' => $row['last_used_at'] ? str_replace(' ', 'T', (string) $row['last_used_at']) . 'Z' : null],
                login_oauth_bindings(login_oauth_owner()));
        }
        json_response(['data' => $out]);
    }
    if ($method !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $input = read_json(); $action = $input['action'] ?? '';
    if ($action === 'signin') {
        require_once __DIR__ . '/../../backend/lib/oqrs.php';
        oqrs_rate_limit(platform_db(), 'login-oauth:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 'GET');
        $browser = login_oauth_browser($input['browser'] ?? null);
        if ($browser === null) throw new InvalidArgumentException('请刷新登录页后重试。');
        json_response(['data' => ['url' => login_oauth_start('signin', is_string($input['provider'] ?? null) ? $input['provider'] : '', $browser)]]);
    }
    if ($action === 'unbind') {
        require_admin();
        $provider = $input['provider'] ?? null;
        if (!is_string($provider) || !in_array($provider, LOGIN_OAUTH_PROVIDERS, true)) throw new InvalidArgumentException('请选择 Google 或 Microsoft。');
        $pdo = db(); $pdo->beginTransaction();
        $account = admin_account($pdo, app_config()['app']);
        $removed = login_oauth_unbind(login_oauth_owner(), $provider);
        if ($removed) record_security_event($pdo, $account['install_version'], 'login_oauth_unbound');
        $pdo->commit();
        json_response(['data' => ['unbound' => $removed]]);
    }
    throw new InvalidArgumentException('不支持的操作。');
} catch (InvalidArgumentException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('OAuth sign-in failed: ' . get_class($error));
    json_response(['error' => '第三方账号登录暂时无法使用，请稍后再试。'], 503);
}
