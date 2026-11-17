<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/receipt-alerts.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    $pdo = db(); $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'PUT') {
        $before = receipt_alert_settings($pdo);
        $after = receipt_alert_save($pdo, read_json());
        $changed = business_audit_changed($before, $after);
        if ($changed) business_audit($pdo, 'settings_receipt_alert', 'settings', 'receipt_alert', ['fields' => $changed]);
    } elseif ($method !== 'GET') json_response(['error' => '不支持的请求方法。'], 405);
    json_response(['data' => receipt_alert_settings($pdo) + ['recipient' => receipt_alert_recipient($pdo)]]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Receipt alert settings failed: ' . get_class($error)); json_response(['error' => '签收提醒设置暂时不可用。'], 503); }
