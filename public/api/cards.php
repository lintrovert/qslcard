<?php

declare(strict_types=1);

require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/logbook.php';
require __DIR__ . '/../../backend/lib/received.php';
require __DIR__ . '/../../backend/lib/notifications.php';
require __DIR__ . '/../../backend/lib/qso-gallery.php';
require __DIR__ . '/../../backend/lib/tracking.php';
require __DIR__ . '/../../backend/lib/shipment-records.php';

handle_cors();
header('Cache-Control: no-store');
require_admin();

$method = $_SERVER['REQUEST_METHOD'];
try {
    $pdo = db();
    $cardSelect = 'SELECT c.*,r.plan_id AS reply_plan_id, d.incoming_received_at,d.incoming_grid,l.qso_id,n.email AS notification_email,n.language AS notification_language,n.status AS notification_status,n.last_error AS notification_error,n.sent_at AS notification_sent_at,t.carrier AS tracking_carrier,t.tracking_no,t.status AS tracking_status FROM qsl_cards c LEFT JOIN qsl_card_tracking t ON t.card_id=c.id LEFT JOIN qsl_reply_cards r ON r.card_id=c.id LEFT JOIN qsl_card_qsos l ON l.card_id=c.id LEFT JOIN qsl_incoming_details d ON d.card_id=c.id LEFT JOIN qsl_card_notifications n ON n.card_id=c.id';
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
        // a record without a request: a QSO card, an Eyeball card or an item, mailed already or ('pending') still to be mailed
        $pending = ($data['status'] ?? '') === 'pending';
        require_fields($data, $pending ? ['call_sign', 'address'] : ['call_sign', 'sent_date', 'address']);
        $kind = shipment_kind_input($data['kind'] ?? 'qso');
        if ($kind !== 'qso' && (int) ($data['qso_id'] ?? 0) > 0) throw new InvalidArgumentException('已关联 QSO 的记录不能修改类型。');
        $returnAddress = validate_return_address($data['return_address'] ?? '');
        $incomingCardReceived = $kind === 'item' ? 0 : validate_incoming_card_received($data['incoming_card_received'] ?? false);

        $qsoId = (int) ($data['qso_id'] ?? 0); $linkedQso = null;
        if ($qsoId > 0) {
            if (!logbook_allowed()) json_response(['error' => '当前账号无通联日志权限。'], 403);
            qso_gallery_lock($pdo, qso_log_key($pdo), $qsoId);
            $linkedQso = logbook_qso($pdo, $qsoId);
            if (!$linkedQso || strtoupper($linkedQso['call_sign']) !== strtoupper(trim($data['call_sign']))) {
                json_response(['error' => 'QSO 呼号不匹配，请重新选择日志。'], 422);
            }
            $existing = $pdo->prepare('SELECT card_id FROM qsl_card_qsos WHERE source=? AND qso_id=?');
            $existing->execute([qso_log_key($pdo), $qsoId]);
            if ($existing->fetchColumn()) {
                json_response(['error' => '该 QSO 已关联寄送记录。'], 409);
            }
        }

        $recordNo = generate_record_no($pdo);
        $notice = notification_prepare($pdo, $data, $recordNo);
        $token = generate_public_token($pdo);
        $sentDate = $pending ? null : normalize_date((string) $data['sent_date']);
        $receivedDate = $pending ? null : normalize_date($data['received_date'] ?? null);
        $status = $pending ? 'pending' : ($receivedDate ? 'received' : 'sent');

        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO qsl_cards
                (record_no, call_sign, sent_date, address, received_date, return_address, incoming_card_received, visitor_message, status, public_token, card_kind)
             VALUES
                (:record_no, :call_sign, :sent_date, :address, :received_date, :return_address, :incoming_card_received, :visitor_message, :status, :public_token, :card_kind)'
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
            ':card_kind' => $kind,
        ]);

        $newId = (int) $pdo->lastInsertId();
        notification_enqueue($pdo, $newId, $notice);
        save_incoming_details($pdo, $newId, $data);
        if ($qsoId > 0) {
            card_qso_snapshot($pdo, [$linkedQso]);
            $link = $pdo->prepare('INSERT INTO qsl_card_qsos (card_id,source,qso_id) VALUES (?,?,?)');
            $link->execute([$newId, qso_log_key($pdo), $qsoId]);
            qso_gallery_adopt($pdo, qso_log_key($pdo), $qsoId, $newId, strtoupper(trim($data['call_sign'])));
        }
        if (isset($data['tracking'])) { if (!is_array($data['tracking'])) throw new InvalidArgumentException('物流信息格式不正确。'); tracking_save($pdo, $newId, $data['tracking']); }
        business_audit($pdo, 'card_create', 'card', (string) $newId, ['call_sign' => strtoupper(trim((string) $data['call_sign'])), 'record_no' => $recordNo, 'status' => $status, 'kind' => $kind]);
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
        if($managed->fetchColumn())throw new InvalidArgumentException('此记录关联回卡申请，请在卡片寄送页编辑资料或确认寄出；收卡与图片请从日志编辑。');
        // one still to be mailed has no date yet: it gets one with 确认寄出
        $s = $pdo->prepare('SELECT status FROM qsl_cards WHERE id=?'); $s->execute([$id]); $waiting = $s->fetchColumn() === 'pending';
        require_fields($data, $waiting ? ['call_sign', 'address'] : ['call_sign', 'sent_date', 'address']);
        $returnAddress = validate_return_address($data['return_address'] ?? '');
        $incomingCardReceived = array_key_exists('incoming_card_received', $data)
            ? validate_incoming_card_received($data['incoming_card_received']) : null;

        $sentDate = $waiting ? null : normalize_date((string) $data['sent_date']);
        $linked = $pdo->prepare('SELECT q.call_sign FROM qsl_card_qsos l JOIN qsl_qso_snapshots q ON q.source=l.source AND q.qso_id=l.qso_id WHERE l.card_id=?');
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

        $kind = isset($data['kind']) ? shipment_kind_input($data['kind']) : null;
        if ($kind !== null && $kind !== 'qso' && $linkedCall) throw new InvalidArgumentException('已关联 QSO 的记录不能修改类型。');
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
        if ($kind !== null && $kind !== shipment_kind(null, $current)) $newValues['card_kind'] = $kind; else $kind = null;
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
                status = :status,
                card_kind = COALESCE(:card_kind, card_kind)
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
            ':card_kind' => $kind,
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

        // one made from a request is deleted with its request (shipments.php)
        json_response(['data' => ['deleted' => shipment_delete($pdo, [['card' => $id]]) > 0]]);
    }

    json_response(['error' => '不支持的请求方法。'], 405);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($error instanceof InvalidArgumentException) { json_response(['error' => $error->getMessage()], 422); }
    if ($error instanceof ReplyPlanConflict) { json_response(['error' => $error->getMessage()], 409); }
    error_log((string) $error);
    json_response(['error' => '服务器暂时不可用，请稍后重试。'], 500);
}
