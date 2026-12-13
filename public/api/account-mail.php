<?php
declare(strict_types=1);
// 用户设置 → 邮件: which mailbox this member's mails go out from. GET: the choice ("site" or "own") and the member's
// own settings without the password. PUT {"mode":"site"} returns to the site mailbox; PUT {"mode":"own", provider,
// host, port, encryption, username, password, from_name} saves their own (the password may be left blank to keep it).
// POST {"action":"test","settings":{…}} connects and logs in without sending. The system administrator's mails always
// use the site mailbox (系统设置 → 发信服务器), so for them this only reports that.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/account-mail.php';
handle_cors(); header('Cache-Control: no-store');
require_admin();
$siteReady = !empty(($GLOBALS['platform_root_config'] ?? app_config())['mail']['enabled']);
$owner = (string) ($GLOBALS['platform_tenant']['id'] ?? '');
if ($owner === '') json_response(['data' => ['member' => false, 'site_ready' => $siteReady]]);
$answer = static function () use ($owner, $siteReady): void {
    $own = account_mail_load($owner);
    json_response(['data' => ['member' => true, 'site_ready' => $siteReady, 'mode' => $own ? 'own' : 'site', 'settings' => $own ? account_mail_public($own) : null]]);
};
try {
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') $answer();
    $input = read_json();
    if ($method === 'POST') {
        if (($input['action'] ?? '') !== 'test' || !is_array($input['settings'] ?? null)) throw new InvalidArgumentException('不支持的操作。');
        $root = dirname(__DIR__, 2);
        $limit = qsl_cache_read('account-mail-test', $owner, $root);
        if (is_array($limit) && ($limit['count'] ?? 0) >= 5) json_response(['error' => '测试过于频繁，请一分钟后再试。'], 429);
        qsl_cache_write('account-mail-test', $owner, ['count' => (int) ($limit['count'] ?? 0) + 1], 60, $root);
        $candidate = account_mail_validate($input['settings'], account_mail_load($owner));
        mail_settings_test(['transport' => 'smtp', 'auth' => true, 'reply_to' => '', 'timeout' => 15] + $candidate);
        json_response(['data' => ['tested' => true, 'message' => 'SMTP 连接及登录成功，未发送邮件。']]);
    }
    if ($method !== 'PUT') json_response(['error' => '不支持的请求方法。'], 405);
    $mode = $input['mode'] ?? '';
    $before = account_mail_load($owner);
    if ($mode === 'site') {
        platform_db()->prepare('DELETE FROM qsl_account_mail WHERE owner=?')->execute([$owner]);
        if ($before) business_audit(db(), 'settings_mail', 'settings', 'mail', ['fields' => ['own_mailbox']]);
        $answer();
    }
    if ($mode !== 'own') throw new InvalidArgumentException('请选择发信邮箱。');
    $own = account_mail_validate($input, $before);
    platform_db()->prepare('INSERT INTO qsl_account_mail (owner,envelope,updated_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE envelope=VALUES(envelope),updated_at=VALUES(updated_at)')
        ->execute([$owner, vault_seal($owner, $own)]);
    $changed = $before ? business_audit_changed(account_mail_public($before), account_mail_public($own)) : ['own_mailbox'];
    if ($before && ($before['password'] ?? '') !== $own['password']) $changed[] = 'password';
    if ($changed) business_audit(db(), 'settings_mail', 'settings', 'mail', ['fields' => array_values(array_unique($changed))]);
    $answer();
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Account mail failed: ' . get_class($error)); json_response(['error' => '发信邮箱设置暂时无法保存，请稍后再试。原设置未被修改。'], 503); }
