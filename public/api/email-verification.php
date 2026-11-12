<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/email-verification.php';
require_once __DIR__ . '/../../backend/lib/security-events.php';
require_once __DIR__ . '/../../backend/lib/password-recovery.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
if (empty(app_config()['app']['admin_password_hash'])) json_response(['error' => '请先通过安装器设置管理员账号。'], 409);
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) json_response(['error' => '仅支持 GET 或 POST。'], 405);
try {
    $pdo = db();
    $pdo->beginTransaction();
    $account = admin_account($pdo, app_config()['app'], true);
    if (!admin_session_valid($pdo, admin_request_token(), $account['auth_version'])) {
        $pdo->rollBack(); json_response(['error' => '登录已过期，请重新登录。'], 401);
    }
    $enabled = !empty(app_config()['mail']['enabled']);
    $state = email_verification_state($pdo, $account, $enabled);
    if ($_SERVER['REQUEST_METHOD'] === 'GET') { $pdo->commit(); json_response(['data' => $state]); }
    $input = read_json();
    $action = $input['action'] ?? '';
    if (!in_array($action, ['send', 'confirm'], true)) throw new InvalidArgumentException('不支持的邮箱验证操作。');
    if ($action === 'send') {
        if ($state['verified']) { $pdo->commit(); json_response(['data' => $state]); }
        if (!$state['can_send']) throw new InvalidArgumentException($state['reason']);
        if ($state['retry_after'] > 0) {
            $pdo->commit(); header('Retry-After: ' . $state['retry_after']);
            json_response(['error' => '验证邮件发送过于频繁，请稍后重试。'], 429);
        }
        $row = email_verification_row($pdo, $account['install_version']);
        $now = time(); $window = (int) ($row['window_start'] ?? 0);
        $sends = (int) ($row['sends'] ?? 0);
        if ($window + 3600 <= $now) { $window = $now; $sends = 0; }
        // six digits (10 minutes, at most 5 wrong tries, a few sends an hour)
        $code = sprintf('%06d', random_int(0, 999999)); $hash = hash('sha256', $code);
        $pdo->prepare('INSERT INTO admin_email_verifications (install_version,challenge_email_hash,challenge_auth_version,challenge_hash,expires_at,failures,sent_at,window_start,sends)
            VALUES (?,?,?,?,?,0,?,?,?) ON DUPLICATE KEY UPDATE challenge_email_hash=VALUES(challenge_email_hash),challenge_auth_version=VALUES(challenge_auth_version),challenge_hash=VALUES(challenge_hash),expires_at=VALUES(expires_at),failures=0,sent_at=VALUES(sent_at),window_start=VALUES(window_start),sends=VALUES(sends)')
            ->execute([$account['install_version'], hash('sha256', $account['email']), $account['auth_version'], $hash, $now + 600, $now, $window, $sends + 1]);
        record_security_event($pdo, $account['install_version'], 'email_verification_requested');
        $pdo->commit();
        try {
            require_once __DIR__ . '/../../backend/lib/mailer.php'; require_once __DIR__ . '/../../backend/lib/mail-templates.php';
            $displayCode = $code;
            // mail template "email_verification" (always sent), in the station call sign's language
            $station = site_mail_station();
            $mail = mail_template_message($pdo, 'email_verification', site_mail_station_language(), ['code' => $displayCode, 'station' => $station, 'site_name' => app_config()['app']['site_name'] ?? 'QSL']);
            send_site_mail($account['email'], $mail['subject'], $mail['body'], $mail['language']);
        } catch (Throwable $error) {
            $pdo->prepare('UPDATE admin_email_verifications SET challenge_hash=NULL,expires_at=0 WHERE install_version=? AND challenge_hash=?')->execute([$account['install_version'], $hash]);
            json_response(['error' => '验证邮件发送失败，请稍后重试或联系管理员检查发信配置。'], 502);
        }
        $account = admin_account($pdo, app_config()['app']);
        json_response(['data' => email_verification_state($pdo, $account, $enabled)]);
    }
    $code = $input['code'] ?? null;
    if (!is_string($code) || strlen($code) > 64) throw new InvalidArgumentException('请输入邮件中的验证码。');
    $code = preg_replace('/[\s-]+/', '', $code);
    if (!preg_match('/^[0-9]{6}$/D', $code)) throw new InvalidArgumentException('验证码应为邮件中的 6 位数字。');
    $row = email_verification_row($pdo, $account['install_version']);
    if (!$state['pending'] || !hash_equals($row['challenge_hash'], hash('sha256', $code))) {
        if ($state['pending']) {
            $failures = (int) $row['failures'] + 1;
            $pdo->prepare('UPDATE admin_email_verifications SET failures=?,challenge_hash=? WHERE install_version=?')
                ->execute([$failures, $failures >= 5 ? null : $row['challenge_hash'], $account['install_version']]);
        }
        $pdo->commit(); json_response(['error' => '验证码无效、已过期或已使用，请检查或重新发送。'], 422);
    }
    $pdo->prepare('UPDATE admin_email_verifications SET verified_email_hash=?,verified_at=UTC_TIMESTAMP(),challenge_hash=NULL,challenge_email_hash=NULL,challenge_auth_version=NULL,expires_at=0,failures=0 WHERE install_version=?')
        ->execute([hash('sha256', $account['email']), $account['install_version']]);
    record_security_event($pdo, $account['install_version'], 'email_verified');
    recovery_directory_set($pdo,$GLOBALS['platform_tenant']['id']??'root',$account);
    $state = email_verification_state($pdo, $account, $enabled);
    $pdo->commit(); json_response(['data' => $state]);
} catch (InvalidArgumentException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Email verification failed: ' . get_class($error));
    json_response(['error' => '邮箱验证服务暂不可用，请稍后重试。'], 503);
}
