<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/mail-settings.php';
handle_cors(); header('Cache-Control: no-store');
platform_root_only();   // the outgoing mail server is shared by the whole site
try {
    $root = dirname(__DIR__, 2);
    $method = $_SERVER['REQUEST_METHOD'];
    $current = $GLOBALS['platform_root_config']['mail'] ?? app_config()['mail'] ?? [];
    if ($method === 'GET') json_response(['data' => mail_settings_public($current)]);
    $input = read_json();
    if ($method === 'POST') {
        if (($input['action'] ?? '') !== 'test') throw new InvalidArgumentException('不支持的操作。');
        $limit = qsl_cache_read('mail-settings-test', 'root', $root);
        if (is_array($limit) && ($limit['count'] ?? 0) >= 5) json_response(['error' => '测试过于频繁，请一分钟后再试。'], 429);
        qsl_cache_write('mail-settings-test', 'root', ['count' => (int) ($limit['count'] ?? 0) + 1], 60, $root);
        $candidate = mail_settings_validate($input['settings'] ?? [], $current);
        if ($candidate['transport'] !== 'smtp') json_response(['data' => ['tested' => false, 'message' => 'PHP mail() 方式无需连接测试，请保存后用“发送测试邮件”验证。']]);
        mail_settings_test($candidate);
        json_response(['data' => ['tested' => true, 'message' => 'SMTP 连接及登录成功，未发送邮件。']]);
    }
    if ($method !== 'PUT') json_response(['error' => '不支持的请求方法。'], 405);
    $candidate = mail_settings_validate($input, $current);
    // Compare on the full normalized field set so newly added keys also count as changes.
    $changed = business_audit_changed(mail_settings_public($current), array_diff_key(mail_settings_public($candidate), ['password_set' => true]));
    if (($current['password'] ?? '') !== $candidate['password']) $changed[] = 'password';
    $saved = site_config_write($root, static function (array $config) use ($candidate): array {
        $config['mail'] = array_replace($config['mail'] ?? [], $candidate);
        return $config;
    });
    if ($changed) business_audit(db(), 'settings_mail', 'settings', 'mail', ['fields' => array_values(array_unique($changed))]);
    json_response(['data' => mail_settings_public($saved['mail'])]);
} catch (InvalidArgumentException $error) {
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    error_log('Mail settings failed: ' . get_class($error) . ' ' . $error->getMessage());
    json_response(['error' => '邮件设置无法保存，请检查 backend 目录及 config.php 的写权限。原配置未被修改。'], 503);
}
