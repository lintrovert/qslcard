<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/received.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'];
    $rawId = $_GET['id'] ?? '';
    $qsoImage = is_string($rawId) && preg_match('/^qso:([1-9][0-9]*)$/D', $rawId, $match);
    $id = $qsoImage ? (int)$match[1] : (int)$rawId;
    $qso = $qsoImage || isset($_GET['receipt_id']);
    // the uploaded picture, checked and re-encoded, within the account's storage
    $upload = static function () use ($pdo): array {
        $file = $_FILES['image'] ?? null;
        if (!$file || !is_int($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            json_response(['error' => '图片上传失败，请检查服务器上传大小限制（upload_max_filesize / post_max_size）。'], 422);
        }
        if ($file['size'] > 8 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
            json_response(['error' => '单张图片不能超过 8MB。'], 422);
        }
        $image = normalize_qsl_image($file['tmp_name']);
        require_once __DIR__ . '/../../backend/lib/storage-quota.php';
        storage_quota_assert($pdo, strlen($image['data']) + strlen($image['thumb']));
        return $image;
    };
    // an edited picture (cut, turned) takes the place of the stored one, which keeps its id and whether it is public
    $replace = static function (string $table, string $ownerKey, int $imageId, string $type, string $prefix, array $details) use ($pdo, $upload): void {
        $image = $upload();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT $ownerKey FROM $table WHERE id=? FOR UPDATE"); $stmt->execute([$imageId]); $ownerId = $stmt->fetchColumn();
        if ($ownerId === false) { $pdo->rollBack(); json_response(['error' => '图片不存在。'], 404); }
        $pdo->prepare("UPDATE $table SET image_data=?,thumbnail=?,width=?,height=? WHERE id=?")->execute([$image['data'], $image['thumb'], $image['width'], $image['height'], $imageId]);
        business_audit($pdo, 'image_update', $type, $prefix . $ownerId, $details + ['ids' => [$imageId]]);
        $pdo->commit();
        json_response(['data' => ['width' => $image['width'], 'height' => $image['height']]]);
    };
    // pictures of received eQSLs (lib/eqsl-images.php): ids "eqsl:12", uploads by QSO number, which also mark the eQSL received
    $eqslImage = is_string($rawId) && preg_match('/^eqsl:([1-9][0-9]{0,18})$/D', $rawId, $match);
    if ($eqslImage || isset($_GET['eqsl_qso_id'])) {
        require_once __DIR__ . '/../../backend/lib/eqsl-images.php';
        if (!logbook_allowed()) json_response(['error' => '当前账号无通联日志权限。'], 403);
        if ($eqslImage && $method === 'GET') {
            $stmt = $pdo->prepare('SELECT ' . (($_GET['size'] ?? '') === 'thumb' ? 'thumbnail' : 'image_data') . ' FROM qsl_eqsl_images WHERE id=?');
            $stmt->execute([(int) $match[1]]); $bytes = $stmt->fetchColumn();
            if (!is_string($bytes)) json_response(['error' => '图片不存在。'], 404);
            header('Content-Type: image/jpeg');
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: inline; filename="eqsl-' . $match[1] . '.jpg"');
            echo $bytes;
            exit;
        }
        if ($eqslImage && $method === 'POST') $replace('qsl_eqsl_images', 'qso_id', (int) $match[1], 'qso', '', ['kind' => 'eqsl']);
        if ($eqslImage && $method === 'DELETE') {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT qso_id FROM qsl_eqsl_images WHERE id=? FOR UPDATE'); $stmt->execute([(int) $match[1]]); $qsoId = $stmt->fetchColumn();
            if ($qsoId !== false) {
                $pdo->prepare('DELETE FROM qsl_eqsl_images WHERE id=?')->execute([(int) $match[1]]);
                business_audit($pdo, 'image_delete', 'qso', (string) $qsoId, ['kind' => 'eqsl', 'ids' => [(int) $match[1]]]);
            }
            $pdo->commit();
            json_response(['data' => ['deleted' => $qsoId !== false]]);
        }
        $qsoId = filter_var($_GET['eqsl_qso_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($method !== 'POST' || !$qsoId) json_response(['error' => '请求方法或记录 ID 无效。'], 400);
        $image = $upload();
        $pdo->beginTransaction();
        [$newId, $received] = eqsl_image_add($pdo, $qsoId, $image);
        business_audit($pdo, 'image_upload', 'qso', (string) $qsoId, ['kind' => 'eqsl', 'ids' => [$newId]]);
        if ($received) business_audit($pdo, 'receipt_update', 'qso', (string) $qsoId, ['kind' => 'eqsl', 'received' => true]);
        $pdo->commit();
        json_response(['data' => ['id' => 'eqsl:' . $newId, 'width' => $image['width'], 'height' => $image['height'], 'hidden' => true, 'received' => $received]], 201);
    }
    $table = $qso ? 'qsl_qso_images' : 'qsl_card_images';
    $parent = $qso ? 'qsl_qso_receipts' : 'qsl_cards';
    $parentKey = $qso ? 'receipt_id' : 'card_id';
    $receivedColumn = $qso ? 'received' : 'incoming_card_received';
    $cardId = (int) ($_GET[$parentKey] ?? 0);
    if ($method === 'GET' && $id > 0) {
        $column = ($_GET['size'] ?? '') === 'thumb' ? 'thumbnail' : 'image_data';
        $stmt = $pdo->prepare("SELECT $column AS bytes FROM $table WHERE id=?");
        $stmt->execute([$id]);
        $image = $stmt->fetch();
        if (!$image) { json_response(['error' => '图片不存在。'], 404); }
        header('Content-Type: image/jpeg');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="qsl-' . $id . '.jpg"');
        echo $image['bytes'];
        exit;
    }
    if ($method === 'GET' && $cardId > 0) {
        $stmt = $pdo->prepare("SELECT id, width, height FROM $table WHERE $parentKey=? ORDER BY id");
        $stmt->execute([$cardId]);
        $images = $stmt->fetchAll();
        if ($qso) foreach ($images as &$item) $item['id'] = 'qso:' . $item['id'];
        unset($item);
        json_response(['data' => $images]);
    }
    if ($method === 'POST' && $cardId > 0) {
        $image = $upload();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT $receivedColumn FROM $parent WHERE id=? FOR UPDATE");
        $stmt->execute([$cardId]);
        if ((int) $stmt->fetchColumn() !== 1) { throw new InvalidArgumentException('请先保存记录并标记已收到对方来卡。'); }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $parentKey=?");
        $stmt->execute([$cardId]);
        if ((int) $stmt->fetchColumn() >= 6) { throw new InvalidArgumentException('每条记录最多保存 6 张图片。'); }
        $stmt = $pdo->prepare("INSERT INTO $table ($parentKey,image_data,thumbnail,width,height) VALUES (?,?,?,?,?)");
        $stmt->execute([$cardId, $image['data'], $image['thumb'], $image['width'], $image['height']]);
        $newId = (int) $pdo->lastInsertId();
        business_audit($pdo, 'image_upload', $qso ? 'qso' : 'card', ($qso ? 'receipt:' : '') . $cardId, ['ids' => [$newId]]);
        $pdo->commit();
        json_response(['data' => ['id' => $qso ? 'qso:' . $newId : $newId]], 201);
    }
    if ($method === 'POST' && $id > 0) $replace($table, $parentKey, $id, $qso ? 'qso' : 'card', $qso ? 'receipt:' : '', []);
    if ($method === 'DELETE' && $id > 0) {
        $pdo->beginTransaction();
        $owner = $pdo->prepare("SELECT $parentKey FROM $table WHERE id=? FOR UPDATE"); $owner->execute([$id]); $ownerId = $owner->fetchColumn();
        $stmt = $pdo->prepare("DELETE FROM $table WHERE id=?"); $stmt->execute([$id]);
        $pdo->prepare('DELETE FROM qsl_gallery_hidden WHERE kind=? AND image_id=?')->execute([$qso ? 'qso' : 'card', $id]);
        if ($ownerId !== false) business_audit($pdo, 'image_delete', $qso ? 'qso' : 'card', ($qso ? 'receipt:' : '') . $ownerId, ['ids' => [$id]]);
        $pdo->commit();
        json_response(['data' => ['deleted' => $stmt->rowCount() > 0]]);
    }
    json_response(['error' => '请求方法或记录 ID 无效。'], 400);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
    if ($error instanceof InvalidArgumentException) { json_response(['error' => $error->getMessage()], 422); }
    error_log('QSL image error: ' . get_class($error));
    json_response(['error' => '图片处理失败，请检查 GD 扩展、内存和数据库读写权限。'], 500);
}
