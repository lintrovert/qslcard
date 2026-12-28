<?php
declare(strict_types=1);
// Shipment tracking (admin): carriers/detection, per-record tracking + events, manual save, bulk status,
// on-demand lookup, and the optional automatic-lookup settings (API keys are write-only).
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/tracking.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    $pdo = db(); $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') {
        if (isset($_GET['settings'])) json_response(['data' => tracking_settings_public($pdo)]);
        if (isset($_GET['detect'])) json_response(['data' => ['carrier' => tracking_detect((string) $_GET['detect'])]]);
        $id = filter_var($_GET['card_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id) json_response(['data' => ['tracking' => tracking_get($pdo, $id), 'auto' => tracking_settings_public($pdo)['provider'] !== 'none']]);
        $carriers = [];
        foreach (tracking_carriers() as $code => [$zh, $en, $url, $k100]) $carriers[] = ['code' => $code, 'name' => $zh, 'name_en' => $en, 'has_link' => $url !== '' || $code === 'other'];
        json_response(['data' => ['carriers' => $carriers, 'default' => TRACKING_DEFAULT_CARRIER, 'statuses' => TRACKING_STATUSES, 'auto' => tracking_settings_public($pdo)['provider'] !== 'none']]);
    }
    $input = read_json(); $action = $input['action'] ?? 'save';
    if ($method === 'PUT' && isset($_GET['settings'])) {
        if (!empty($GLOBALS['platform_tenant']) && !platform_permissions($GLOBALS['platform_tenant'])['cards']) json_response(['error' => '当前账号无卡片寄送权限。'], 403);
        if (($input['provider'] ?? 'none') !== 'none') agreement_require_third_party($pdo);
        json_response(['data' => tracking_settings_save($pdo, $input)]);
    }
    if ($method !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    if ($action === 'bulk_status') {
        $ids = $input['card_ids'] ?? null; $status = $input['status'] ?? '';
        if (!is_array($ids) || !$ids || count($ids) > 500 || !in_array($status, TRACKING_STATUSES, true)) throw new InvalidArgumentException('请选择 1～500 条记录和有效的物流状态。');
        $ids = array_values(array_unique(array_map(static fn($v) => (int) (filter_var($v, FILTER_VALIDATE_INT) ?: 0), $ids)));
        if (in_array(0, $ids, true)) throw new InvalidArgumentException('记录编号无效。');
        $s = $pdo->prepare('SELECT id FROM qsl_cards WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'); $s->execute($ids);
        $found = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        $pdo->beginTransaction();
        try {
            $current = $pdo->prepare('SELECT carrier,tracking_no,custom_url FROM qsl_card_tracking WHERE card_id=?');
            foreach ($found as $id) { $current->execute([$id]); $t = $current->fetch(PDO::FETCH_ASSOC) ?: ['carrier' => TRACKING_DEFAULT_CARRIER, 'tracking_no' => '', 'custom_url' => '']; tracking_save($pdo, $id, $t + ['status' => $status]); }
            $pdo->commit();
        } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
        json_response(['data' => ['updated' => count($found)]]);
    }
    $id = filter_var($input['card_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) throw new InvalidArgumentException('缺少记录 ID。');
    $s = $pdo->prepare('SELECT id FROM qsl_cards WHERE id=?'); $s->execute([$id]);
    if (!$s->fetchColumn()) json_response(['error' => '记录不存在。'], 404);
    if ($action === 'refresh') { agreement_require_third_party($pdo); @set_time_limit(60); json_response(['data' => ['tracking' => tracking_refresh($pdo, $id, null, true), 'auto' => true]]); }
    if ($action === 'clear') {   // carrier, number, status and every event of this record
        $pdo->beginTransaction();
        try {
            foreach (['qsl_tracking_events', 'qsl_card_tracking'] as $table) $pdo->prepare("DELETE FROM $table WHERE card_id=?")->execute([$id]);
            business_audit($pdo, 'tracking_delete', 'card', (string) $id, []);
            $pdo->commit();
        } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
        json_response(['data' => ['tracking' => null, 'auto' => tracking_settings_public($pdo)['provider'] !== 'none']]);
    }
    if ($action !== 'save') throw new InvalidArgumentException('不支持的操作。');
    $pdo->beginTransaction();
    try { tracking_save($pdo, $id, $input); $pdo->commit(); }
    catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    json_response(['data' => ['tracking' => tracking_get($pdo, $id), 'auto' => tracking_settings_public($pdo)['provider'] !== 'none']]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Tracking operation failed: ' . get_class($error) . ' ' . $error->getMessage()); json_response(['error' => '物流功能暂时不可用。'], 503); }
