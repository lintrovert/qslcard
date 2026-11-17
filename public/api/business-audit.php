<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => '仅支持 GET。'], 405);
try {
    json_response(['data' => business_audit_page(db(), $_GET)]);
} catch (InvalidArgumentException $error) {
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    error_log('Business audit read failed: ' . get_class($error));
    json_response(['error' => '无法读取业务操作记录，请稍后重试。'], 503);
}
