<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/security-events.php';
handle_cors();
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { json_response(['error' => '仅支持 POST。'], 405); }
try {
    $app = app_config()['app'];
    // an unknown or used-up OAuth ticket opens no account: say so, whatever this install's own sign-in is
    if (($_GET['action'] ?? '') === 'oauth' && empty($app['admin_password_hash'])) json_response(['error' => '第三方账号登录已失效，请重新登录。'], 401);
    if (empty($app['admin_password_hash'])) { json_response(['error' => '请先通过 install.php 安装管理员账号。'], 503); }
    $pdo = db();
    if (($_GET['action'] ?? '') === 'logout') {
        require_admin();
        $token = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
        if (strpos($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'Bearer ') === 0) { $token = substr($_SERVER['HTTP_AUTHORIZATION'], 7); }
        $stmt = $pdo->prepare('DELETE FROM admin_sessions WHERE token_hash=?');
        $stmt->execute([hash('sha256', $token)]);
        json_response(['data' => ['logged_out' => true]]);
    }
    // "Save sign-in" answered yes right after signing in: this session now lasts 30 days, renewed whenever it is used
    // (see admin_session_touch); without it a session ends after an hour without requests.
    if (($_GET['action'] ?? '') === 'remember') {
        require_admin();
        admin_session_remember($pdo, admin_request_token());
        json_response(['data' => ['remembered' => true, 'days' => ADMIN_SESSION_REMEMBER_DAYS]]);
    }
    $input = read_json();
    // Signing in with a bound Google / Microsoft account (backend/lib/login-oauth.php): the login page exchanges the
    // one-time ticket from the provider's return, together with its tab's secret, for a session of the ticket's account
    // (platform_context has already opened that account; pending or banned accounts were refused there).
    if (($_GET['action'] ?? '') === 'oauth') {
        require_once __DIR__ . '/../../backend/lib/login-oauth.php';
        $pdo->beginTransaction();
        $account = admin_account($pdo, $app, true);
        if (login_oauth_ticket_take($input['ticket'] ?? null, $input['browser'] ?? null, login_oauth_owner()) === null) {
            $pdo->commit(); json_response(['error' => '第三方账号登录已失效，请重新登录。'], 401);
        }
        $token = admin_session_issue($pdo, $account);
        record_security_event($pdo, $account['install_version'], 'login_oauth_success');
        $pdo->commit();
        json_response(['data' => ['token' => $token, 'username' => $app['admin_username'], 'idle_minutes' => ADMIN_SESSION_IDLE_MINUTES, 'remember_days' => ADMIN_SESSION_REMEMBER_DAYS]]);
    }
    $client = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . ($app['auth_version'] ?? ''));
    $pdo->beginTransaction();
    // Serialize login with password rotation so an old-password login cannot outlive it.
    $account = admin_account($pdo, $app, true);
    $stmt = $pdo->prepare('INSERT IGNORE INTO admin_login_attempts (client_hash) VALUES (?)');
    $stmt->execute([$client]);
    $stmt = $pdo->prepare('SELECT failures,blocked_until FROM admin_login_attempts WHERE client_hash=? FOR UPDATE');
    $stmt->execute([$client]);
    $attempt = $stmt->fetch();
    if ((int) $attempt['blocked_until'] > time()) {
        $pdo->commit();
        header('Retry-After: ' . ((int) $attempt['blocked_until'] - time()));
        json_response(['error' => '登录尝试过多，请稍后再试。'], 429);
    }
    $username = $input['username'] ?? '';
    $password = $input['password'] ?? '';
    $validPassword = is_string($password) && strlen($password) <= 72 && password_verify($password, $account['password_hash']);
    // account names are not case-sensitive; passwords are
    if (!is_string($username) || strcasecmp($app['admin_username'], trim($username)) !== 0 || !$validPassword) {
        $failures = (int) $attempt['blocked_until'] > 0 ? 1 : (int) $attempt['failures'] + 1;
        $stmt = $pdo->prepare('UPDATE admin_login_attempts SET failures=?,blocked_until=? WHERE client_hash=?');
        $stmt->execute([$failures, $failures >= 5 ? time() + 900 : 0, $client]);
        record_security_event($pdo,$account['install_version'],'login_failed');
        if ($failures >= 5) record_security_event($pdo,$account['install_version'],'login_limited');
        $pdo->commit();
        json_response(['error' => '账号或密码错误。'], 401);
    }
    $pdo->prepare('DELETE FROM admin_login_attempts WHERE client_hash=?')->execute([$client]);
    $token = admin_session_issue($pdo, $account);
    record_security_event($pdo,$account['install_version'],'login_success');
    $pdo->commit();
    json_response(['data' => ['token' => $token, 'username' => $app['admin_username'], 'idle_minutes' => ADMIN_SESSION_IDLE_MINUTES, 'remember_days' => ADMIN_SESSION_REMEMBER_DAYS]]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
    json_response(['error' => '登录服务暂时不可用，请检查安装状态。'], 503);
}
