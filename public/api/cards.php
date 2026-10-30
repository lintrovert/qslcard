<?php

declare(strict_types=1);

require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/wavelog.php';
require __DIR__ . '/../../backend/lib/received.php';
require __DIR__ . '/../../backend/lib/notifications.php';
require __DIR__ . '/../../backend/lib/qso-gallery.php';
require __DIR__ . '/../../backend/lib/tracking.php';

handle_cors();
header('Cache-Control: no-store');
require_admin();

$method = $_SERVER['REQUEST_METHOD'];
try {
    $pdo = db();
    $cardSelect = 'SELECT c.*,r.plan_id AS reply_plan_id, d.incoming_received_at,d.incoming_grid,l.qso_id AS wavelog_qso_id,n.email AS notification_email,n.language AS notification_language,n.status AS notification_status,n.last_error AS notification_error,n.sent_at AS notification_sent_at,t.carrier AS tracking_carrier,t.tracking_no,t.status AS tracking_status FROM qsl_cards c LEFT JOIN qsl_card_tracking t ON t.card_id=c.id LEFT JOIN qsl_reply_cards r ON r.card_id=c.id LEFT JOIN qsl_wavelog_links l ON l.card_id=c.id LEFT JOIN qsl_incoming_details d ON d.card_id=c.id LEFT JOIN qsl_card_notifications n ON n.card_id=c.id';
    if ($method === 'GET') {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

        if ($id > 0) {
            $stmt = $pdo->prepare($cardSelect . ' WHERE c.id = ?');
            $stmt->execute([$id]);
            $card = $stmt->fetch();

            if (!$card) {
                json_response(['error' => '记录不存在。'], 404);
            }

            json_response(['data' => $card]);
        }

        $status = trim((string) ($_GET['status'] ?? ''));
        $keyword = trim((string) ($_GET['keyword'] ?? ''));
        $where = [];
        $params = [];

        if ($status !== '') {
            $where[] = 'c.status = ?';
            $params[] = $status;
        }

        if ($keyword !== '') {
            $where[] = '(c.call_sign LIKE ? OR c.record_no LIKE ? OR c.address LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql = $cardSelect;
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY c.created_at DESC, c.id DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        json_response(['data' => $stmt->fetchAll()]);
    }

    if ($method === 'POST') {
        $data = read_json();
        require_fields($data, ['call_sign', 'sent_date', 'address']);
        $returnAddress = validate_return_address($data['return_address'] ?? '');
        $incomingCardReceived = validate_incoming_card_received($data['incoming_card_received'] ?? false);

        $qsoId = (int) ($data['wavelog_qso_id'] ?? 0);
        if ($qsoId > 0) {
            qso_gallery_lock($pdo, wavelog_source(), $qsoId);
            if(isset($GLOBALS['integration_ready'])&&!$GLOBALS['integration_ready'])json_response(['error'=>'尚未配置 Wavelog，无法关联 QSO。'],403);
            $qso = $pdo->prepare('SELECT call_sign FROM wavelog_qsos WHERE source=? AND qso_id=?');
            $qso->execute([wavelog_source(), $qsoId]);
            $call = $qso->fetchColumn();
            if (!$call || strtoupper($call) !== strtoupper(trim($data['call_sign']))) {
                json_response(['error' => 'QSO 呼号不匹配，请重新选择日志。'], 422);
            }
            $existing = $pdo->prepare('SELECT card_id FROM qsl_wavelog_links WHERE source=? AND qso_id=?');
            $existing->execute([wavelog_source(), $qsoId]);
            if ($existing->fetchColumn()) {
                json_response(['error' => '该 QSO 已关联寄送记录。'], 409);
            }
        }

        $recordNo = generate_record_no($pdo);
        $notice = notification_prepare($pdo, $data, $recordNo);
        $token = generate_public_token($pdo);
        $sentDate = normalize_date((string) $data['sent_date']);
        $receivedDate = normalize_date($data['received_date'] ?? null);
        $status = $receivedDate ? 'received' : 'sent';

        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO qsl_cards
                (record_no, call_sign, sent_date, address, received_date, return_address, incoming_card_received, visitor_message, status, public_token)
             VALUES
                (:record_no, :call_sign, :sent_date, :address, :received_date, :return_address, :incoming_card_received, :visitor_message, :status, :public_token)'
        );
        $stmt->execute([
            ':record_no' => $recordNo,
            ':call_sign' => strtoupper(trim((string) $data['call_sign'])),
            ':sent_date' => $sentDate,
            ':address' => trim((string) $data['address']),
            ':received_date' => $receivedDate,
            ':return_address' => $returnAddress,
            ':incoming_card_received' => $incomingCardReceived,
            ':visitor_message' => trim((string) ($data['visitor_message'] ?? '')),
            ':status' => $status,
            ':public_token' => $token,
        ]);

        $newId = (int) $pdo->lastInsertId();
        notification_enqueue($pdo, $newId, $notice);
        save_incoming_details($pdo, $newId, $data);
        if ($qsoId > 0) {
            $link = $pdo->prepare('INSERT INTO qsl_wavelog_links (card_id,source,qso_id) VALUES (?,?,?)');
            $link->execute([$newId, wavelog_source(), $qsoId]);
            qso_gallery_adopt($pdo, wavelog_source(), $qsoId, $newId, strtoupper(trim($data['call_sign'])));
        }
        if (isset($data['tracking'])) { if (!is_array($data['tracking'])) throw new InvalidArgumentException('物流信息格式不正确。'); tracking_save($pdo, $newId, $data['tracking']); }
        business_audit($pdo, 'card_create', 'card', (string) $newId, ['call_sign' => strtoupper(trim((string) $data['call_sign'])), 'record_no' => $recordNo, 'status' => $status]);
        $pdo->commit();
        $stmt = $pdo->prepare($cardSelect . ' WHERE c.id = ?');
        $stmt->execute([$newId]);
        json_response(['data' => $stmt->fetch()], 201);
    }

    if ($method === 'PUT') {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0) {
            json_response(['error' => '缺少记录 ID。'], 400);
        }

        $data = read_json();
        $managed=$pdo->prepare('SELECT p.id FROM qsl_reply_cards r JOIN qsl_reply_plans p ON p.id=r.plan_id WHERE r.card_id=?');$managed->execute([$id]);
        if($managed->fetchColumn())throw new InvalidArgumentException('此记录关联回卡申请，请在卡片寄送页编辑资料或确认寄出；收卡与图片请从 Wavelog 日志编辑。');
        require_fields($data, ['call_sign', 'sent_date', 'address']);
        $returnAddress = validate_return_address($data['return_address'] ?? '');
        $incomingCardReceived = array_key_exists('incoming_card_received', $data)
            ? validate_incoming_card_received($data['incoming_card_received']) : null;

        $sentDate = normalize_date((string) $data['sent_date']);
        $linked = $pdo->prepare('SELECT q.call_sign FROM qsl_wavelog_links l JOIN wavelog_qsos q ON q.source=l.source AND q.qso_id=l.qso_id WHERE l.card_id=?');
        $linked->execute([$id]);
        $linkedCall = $linked->fetchColumn();
        if ($linkedCall && strtoupper($linkedCall) !== strtoupper(trim($data['call_sign']))) {
            json_response(['error' => '已关联 QSO 的呼号不可更改。'], 422);
        }
        $receivedDate = normalize_date($data['received_date'] ?? null);
        $status = $receivedDate ? 'received' : (trim((string) ($data['status'] ?? 'sent')) ?: 'sent');
        $statusInput = array_key_exists('status', $data) ? $data['status'] : null;
        if ($statusInput !== null && !in_array($statusInput, ['sent', 'received'], true)) {
            json_response(['error' => '状态只能是 sent 或 received。'], 422);
        }

        $noticeChange = isset($data['notification']);
        $notice = $noticeChange ? notification_prepare($pdo, $data, '') : null;
        $pdo->beginTransaction();
        $exists = $pdo->prepare('SELECT * FROM qsl_cards WHERE id=? FOR UPDATE');
        $exists->execute([$id]);
        $current = $exists->fetch();
        if (!$current) { $pdo->rollBack(); json_response(['error' => '记录不存在。'], 404); }
        if (!$noticeChange && strtoupper(trim($data['call_sign'])) !== $current['call_sign']) {
            $draft = $pdo->prepare("SELECT card_id FROM qsl_card_notifications WHERE card_id=? AND status='draft'");
            $draft->execute([$id]);
            if ($draft->fetchColumn()) throw new InvalidArgumentException('更改呼号时请同时重新确认或清空通知邮箱。');
        }
        if ($noticeChange) notification_update_draft($pdo, $id, $notice);
        // The editor no longer sends receipt dates; preserve concurrent QR confirmations.
        if (!array_key_exists('received_date', $data)) {
            $receivedDate = $current['received_date'];
            $status = $receivedDate ? 'received' : ($statusInput ?? $current['status']);
        }
        // Validate the final value: the preserved-receipt branch above can change it.
        // An unchanged stored status (e.g. 'pending' from a shipment request) is kept as is.
        if (!in_array($status, ['sent', 'received'], true) && $status !== $current['status']) {
            $pdo->rollBack();
            json_response(['error' => '状态只能是 sent 或 received。'], 422);
        }
        $newValues = [
            'call_sign' => strtoupper(trim((string) $data['call_sign'])), 'sent_date' => $sentDate, 'address' => trim((string) $data['address']),
            'received_date' => $receivedDate, 'return_address' => $returnAddress, 'visitor_message' => trim((string) ($data['visitor_message'] ?? '')), 'status' => $status,
        ];
        if ($incomingCardReceived !== null) $newValues['incoming_card_received'] = $incomingCardReceived;
        $changed = business_audit_changed($current, $newValues);
        if ($noticeChange) $changed[] = 'notification';
        foreach (['incoming_received_at', 'incoming_grid'] as $incomingField) if (array_key_exists($incomingField, $data)) { $changed[] = 'incoming_details'; break; }
        business_audit($pdo, 'card_update', 'card', (string) $id, ['call_sign' => $newValues['call_sign'], 'record_no' => (string) $current['record_no'], 'fields' => array_values(array_unique($changed))]);
        save_incoming_details($pdo, $id, $data);
        if (isset($data['tracking'])) { if (!is_array($data['tracking'])) throw new InvalidArgumentException('物流信息格式不正确。'); tracking_save($pdo, $id, $data['tracking']); }
        $stmt = $pdo->prepare(
            'UPDATE qsl_cards SET
                call_sign = :call_sign,
                sent_date = :sent_date,
                address = :address,
                received_date = :received_date,
                return_address = :return_address,
                incoming_card_received = COALESCE(:incoming_card_received, incoming_card_received),
                visitor_message = :visitor_message,
                status = :status
             WHERE id = :id'
        );
        $stmt->execute([
            ':call_sign' => strtoupper(trim((string) $data['call_sign'])),
            ':sent_date' => $sentDate,
            ':address' => trim((string) $data['address']),
            ':received_date' => $receivedDate,
            ':return_address' => $returnAddress,
            ':incoming_card_received' => $incomingCardReceived,
            ':visitor_message' => trim((string) ($data['visitor_message'] ?? '')),
            ':status' => $status,
            ':id' => $id,
        ]);

        $pdo->commit();
        $stmt = $pdo->prepare($cardSelect . ' WHERE c.id = ?');
        $stmt->execute([$id]);
        $card = $stmt->fetch();

        if (!$card) {
            json_response(['error' => '记录不存在。'], 404);
        }

        json_response(['data' => $card]);
    }

    if ($method === 'DELETE') {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0) {
            json_response(['error' => '缺少记录 ID。'], 400);
        }

        // Cards created from a request/reply plan are managed in the shipments page; deleting one here
        // would silently drop its record number, receipt and images and detach the plan.
        $managed = $pdo->prepare('SELECT plan_id FROM qsl_reply_cards WHERE card_id=?');
        $managed->execute([$id]);
        if ($managed->fetchColumn()) {
            json_response(['error' => '此记录关联回卡申请，不能在这里删除；请在卡片寄送页处理该申请。'], 409);
        }
        $pdo->beginTransaction();
        $old = $pdo->prepare('SELECT call_sign,record_no,status FROM qsl_cards WHERE id=? FOR UPDATE');
        $old->execute([$id]); $old = $old->fetch();
        $stmt = $pdo->prepare('DELETE FROM qsl_cards WHERE id = ?');
        $stmt->execute([$id]);
        if ($old) business_audit($pdo, 'card_delete', 'card', (string) $id, ['call_sign' => $old['call_sign'], 'record_no' => $old['record_no'], 'status' => $old['status']]);
        $pdo->commit();

        json_response(['data' => ['deleted' => $stmt->rowCount() > 0]]);
    }

    json_response(['error' => '不支持的请求方法。'], 405);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($error instanceof InvalidArgumentException) { json_response(['error' => $error->getMessage()], 422); }
    error_log((string) $error);
    json_response(['error' => '服务器暂时不可用，请稍后重试。'], 500);
}
