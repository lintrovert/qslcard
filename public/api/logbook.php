<?php
declare(strict_types=1);
// LogBook list: one page of this account's log (newest first) with filters (station_id, band, mode, qso_since,
// qso_until, keyword), each row with its receipt marks and whether a shipping record or a reply plan belongs to it, so
// the log offers "edit" instead of creating a duplicate. resource=confirmation: paper cards received only.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/logbook.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => '仅支持 GET。'], 405);
try {
    if (!logbook_allowed()) json_response(['error' => '当前账号没有通联日志权限。'], 403);
    $resource = $_GET['resource'] ?? 'qso';
    if (!in_array($resource, ['qso', 'confirmation'], true)) json_response(['error' => '不支持的资源。'], 422);
    $query = ['page' => max(1, (int) ($_GET['page'] ?? 1)), 'per_page' => 25];
    foreach (['callsign', 'band', 'mode', 'station_id', 'qso_since', 'qso_until'] as $key) if (!empty($_GET[$key]) && is_string($_GET[$key])) $query[$key] = trim($_GET[$key]);
    $keyword = $_GET['keyword'] ?? '';
    if (!is_string($keyword) || strlen($keyword) > 32) json_response(['error' => '呼号关键词不能超过 32 个字符。'], 422);
    $pdo = db();
    $body = logbook_page($pdo, $resource, $query, trim($keyword));
    $ids = array_column($body['data'], 'id');
    if ($ids) {
        $key = qso_log_key($pdo); $marks = implode(',', array_fill(0, count($ids), '?'));
        $s = $pdo->prepare("SELECT qso_id,card_id FROM qsl_card_qsos WHERE source=? AND qso_id IN ($marks)"); $s->execute(array_merge([$key], $ids)); $cards = $s->fetchAll(PDO::FETCH_KEY_PAIR);
        $s = $pdo->prepare("SELECT qso_id,id FROM qsl_reply_plans WHERE source=? AND qso_id IN ($marks)"); $s->execute(array_merge([$key], $ids)); $plans = $s->fetchAll(PDO::FETCH_KEY_PAIR);
        $marksBy = logbook_indicators($pdo, $ids);
        foreach ($body['data'] as &$row) {
            $row['card_id'] = isset($cards[$row['id']]) ? (int) $cards[$row['id']] : null;
            $row['plan_id'] = isset($plans[$row['id']]) ? (int) $plans[$row['id']] : null;
            $row['receipt_indicators'] = $marksBy[$row['id']] ?? null;
        }
        unset($row);
    }
    json_response(['data' => ['rows' => $body['data'], 'meta' => $body['meta']]]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('LogBook list failed: ' . get_class($error)); json_response(['error' => '通联日志暂时无法读取，请检查数据库连接。'], 503); }
