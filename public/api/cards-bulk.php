<?php
declare(strict_types=1);
// Bulk shipping records: from QSOs selected on the log page (JSON) or from a CSV upload (multipart). Preview, then commit.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/wavelog.php';
require __DIR__ . '/../../backend/lib/received.php';
require __DIR__ . '/../../backend/lib/card-bulk.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $pdo = db();
    $multipart = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') === 0;
    $input = $multipart ? (json_decode((string) ($_POST['data'] ?? ''), true) ?: []) : read_json();
    $commit = ($input['commit'] ?? false) === true;
    $action = $input['action'] ?? '';
    $wavelogAllowed = empty($GLOBALS['platform_tenant']) || platform_permissions($GLOBALS['platform_tenant'])['wavelog'];
    $bridge = $wavelogAllowed ? oqrs_config() : null;
    if ($action === 'csv') {
        $file = $_FILES['csv'] ?? null;
        if (!$file || !is_int($file['error'] ?? null) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('请选择 CSV 文件。');
        if ($file['size'] > 2 * 1024 * 1024) throw new InvalidArgumentException('CSV 文件不能超过 2MB。');
        $items = card_bulk_csv_items((string) file_get_contents($file['tmp_name']));
        if (!$wavelogAllowed) foreach ($items as $item) if (trim((string) ($item['qso_id'] ?? '')) !== '') throw new InvalidArgumentException('当前账号没有 Wavelog 权限，CSV 中不能包含 QSO 编号。');
    } elseif ($action === 'qsos') {
        if (!$wavelogAllowed) json_response(['error' => '当前账号没有 Wavelog 权限。'], 403);
        $ids = $input['qso_ids'] ?? null;
        if (!is_array($ids) || !$ids || count($ids) > 500) throw new InvalidArgumentException('请选择 1～500 条 QSO。');
        foreach (['sent_date', 'address', 'return_address'] as $key) if (isset($input[$key]) && !is_string($input[$key])) throw new InvalidArgumentException('参数格式不正确。');
        $qsos = card_bulk_qsos($pdo, array_map(static fn($id) => filter_var($id, FILTER_VALIDATE_INT) ?: 0, $ids), $bridge);
        $items = [];
        foreach (array_values($ids) as $index => $id) {
            $id = filter_var($id, FILTER_VALIDATE_INT);
            $items[] = ['line' => $index + 1, 'qso_id' => $id ? (string) $id : 'x', 'call_sign' => $id && isset($qsos[$id]) ? $qsos[$id]['call_sign'] : 'UNKNOWN',
                'sent_date' => $input['sent_date'] ?? '', 'address' => $input['address'] ?? '', 'return_address' => $input['return_address'] ?? ''];
        }
    } else throw new InvalidArgumentException('不支持的操作。');
    json_response(['data' => card_bulk_create($pdo, $items, $commit, $bridge)]);
} catch (InvalidArgumentException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Bulk card operation failed: ' . get_class($error) . ' ' . $error->getMessage() . ' @' . basename($error->getFile()) . ':' . $error->getLine());
    json_response(['error' => '服务器暂时不可用，请稍后重试。'], 500);
}
