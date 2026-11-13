<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { json_response(['error' => '仅支持 POST。'], 405); }
try {
    $config = app_config();
    if (empty($config['mail']['enabled'])) { json_response(['error' => '邮件功能未启用。'], 422); }
    $recipient = !empty($config['app']['admin_password_hash']) ? admin_account(db(), $config['app'])['email'] : ($config['app']['admin_email'] ?? '');
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) { json_response(['error' => '请先配置管理员邮箱。'], 422); }
    $pdo = db();
    $key = hash('sha256', 'mail-test:' . ($config['app']['auth_version'] ?? 'legacy'));
    $pdo->beginTransaction();
    $pdo->prepare('INSERT IGNORE INTO admin_login_attempts (client_hash) VALUES (?)')->execute([$key]);
    $stmt = $pdo->prepare('SELECT blocked_until FROM admin_login_attempts WHERE client_hash=? FOR UPDATE');
    $stmt->execute([$key]);
    if ((int) $stmt->fetchColumn() > time()) { $pdo->commit(); header('Retry-After: 60'); json_response(['error' => '请等待一分钟后再测试。'], 429); }
    $pdo->prepare('UPDATE admin_login_attempts SET blocked_until=? WHERE client_hash=?')->execute([time() + 60, $key]);
    $pdo->commit();
    require __DIR__ . '/../../backend/lib/mailer.php'; require __DIR__ . '/../../backend/lib/mail-templates.php';
    // mail template "mail_test", in the station call sign's language
    $station = site_mail_station();
    $mail = mail_template_message($pdo, 'mail_test', site_mail_station_language(), ['station' => $station, 'site_name' => $config['app']['site_name'] ?? 'QSL']);
    send_site_mail($recipient, $mail['subject'], $mail['body'], $mail['language']);
    json_response(['data' => ['message' => '邮件已提交给发信服务，请检查管理员邮箱。']]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
    json_response(['error' => '邮件测试失败，请检查邮件配置和服务器环境。'], 502);
}
