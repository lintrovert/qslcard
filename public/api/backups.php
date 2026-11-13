<?php
declare(strict_types=1);
// Main-site administrator: create/verify/list/delete encrypted backups on the server. No download, no restore.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/web-backup.php';
handle_cors(); header('Cache-Control: no-store');
platform_root_only();
$root = dirname(__DIR__, 2);
try {
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') json_response(['data' => web_backup_status($root)]);
    if ($method !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $input = read_json(); $action = $input['action'] ?? '';
    $pdo = db();
    if ($action === 'init_key') {
        web_backup_init_key($root);
        business_audit($pdo, 'backup_key_created', 'backup', 'key', []);
        json_response(['data' => web_backup_status($root)]);
    }
    if ($action === 'create') {
        $result = web_backup_create($root);
        business_audit(db(), 'backup_created', 'backup', substr($result['name'], 4, 15), ['count' => (int) $result['rows'], 'status' => 'verified']);
        json_response(['data' => ['result' => $result] + web_backup_status($root)]);
    }
    $name = $input['name'] ?? null;
    if (!is_string($name) || !web_backup_name_valid($name)) throw new InvalidArgumentException('备份文件名无效。');
    if ($action === 'verify') {
        try { $result = web_backup_verify($root, $name); }
        catch (InvalidArgumentException $error) { business_audit($pdo, 'backup_verified', 'backup', substr($name, 4, 15), ['status' => 'failed']); throw $error; }
        business_audit($pdo, 'backup_verified', 'backup', substr($name, 4, 15), ['status' => 'ok']);
        json_response(['data' => ['result' => $result] + web_backup_status($root)]);
    }
    if ($action === 'delete') {
        web_backup_delete($root, $name, $input['confirm'] ?? null);
        business_audit($pdo, 'backup_deleted', 'backup', substr($name, 4, 15), []);
        json_response(['data' => web_backup_status($root)]);
    }
    throw new InvalidArgumentException('不支持的操作。');
} catch (InvalidArgumentException $error) {
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    $code = preg_match('/^[A-Z][A-Z0-9_]{1,100}$/D', $error->getMessage()) ? $error->getMessage() : get_class($error);
    error_log('Web backup failed: ' . $code);
    json_response(['error' => '备份操作未完成（' . $code . '），请检查备份目录权限和数据库连接。站点已恢复正常服务。', 'code' => $code], 503);
}
