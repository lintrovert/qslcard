<?php

declare(strict_types=1);

require __DIR__ . '/../../backend/lib/bootstrap.php';

handle_cors();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$method = $_SERVER['REQUEST_METHOD'];
$token = $_GET['token'] ?? '';

if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
    json_response(['error' => '公开确认 token 无效。'], 400);
}

if (!in_array($method, ['GET', 'POST'], true)) json_response(['error' => '不支持的请求方法。'], 405);
// per network: opening pages (unknown links count too) and signing; signing also has a per-site total below
require_once __DIR__ . '/../../backend/lib/rate-limit.php';
qsl_limit_client($method === 'POST' ? 'confirm_sign_ip' : 'confirm_view_ip');

try {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM qsl_cards WHERE public_token = ?');
    $stmt->execute([$token]);
    $card = $stmt->fetch();

    if (!$card) {
        json_response(['error' => '没有找到对应的 QSL 记录。'], 404);
    }

    // Tracking for the recipient (tracking_public): live when the owner allows it, otherwise only the owner's last manual
    // lookup as a dated snapshot; never the owner's notes. Only opening the page (GET) may start a live lookup.
    require_once __DIR__ . '/../../backend/lib/tracking.php';
    $publicShape = static fn(array $c, bool $mayQuery = false): array => card_public_shape($c) + ['tracking' => tracking_public($pdo, (int) $c['id'], $mayQuery)];
    if ($method === 'GET') {
        json_response(['data' => $publicShape($card, true)]);
    }

    if ($method === 'POST') {
        $data = read_json();
        $message = $data['visitor_message'] ?? '';
        if (!is_string($message) || strlen($message) > 8000) {
            json_response(['error' => '留言格式不正确或内容过长。'], 422);
        }

        // A card that has not been mailed yet ('pending') cannot be received. A missing sent date alone
        // is not enough: Wavelog-completed or date-less "replied" cards are already mailed.
        if ($card['status'] === 'pending') {
            json_response(['error' => '这张卡片尚未寄出，暂时不能确认收到。'], 409);
        }
        qsl_limit_site_total('confirm_sign_site', $pdo, 'confirm');

        // Atomic transition: only the request that moves the card from 'sent' to 'received' is the first receipt,
        // so repeated taps or concurrent scans cannot trigger more than one owner alert.
        $transition = $pdo->prepare("UPDATE qsl_cards SET status='received', received_date=COALESCE(received_date, ?) WHERE public_token=? AND status='sent'");
        $transition->execute([date('Y-m-d'), $token]);
        $firstReceipt = $transition->rowCount() === 1;
        if (!$firstReceipt) $pdo->prepare("UPDATE qsl_cards SET received_date=? WHERE public_token=? AND status='received' AND received_date IS NULL")->execute([date('Y-m-d'), $token]);
        $messageChanged = false;
        if (trim($message) !== '') {
            $note = $pdo->prepare("UPDATE qsl_cards SET visitor_message=? WHERE public_token=? AND status<>'pending'");
            $note->execute([trim($message), $token]);
            $messageChanged = $note->rowCount() > 0;
        }
        if ($firstReceipt || $messageChanged) {
            $GLOBALS['qsl_business_audit_actor'] = 'visitor';
            $fields = $firstReceipt ? ['status', 'received_date'] : [];
            if ($messageChanged) $fields[] = 'visitor_message';
            business_audit($pdo, 'card_receipt', 'card', (string) $card['id'], ['call_sign' => $card['call_sign'], 'record_no' => $card['record_no'], 'fields' => $fields]);
        }
        if ($firstReceipt) {
            require_once __DIR__ . '/../../backend/lib/receipt-alerts.php';
            $cardId = (int) $card['id'];
            register_shutdown_function(static function () use ($pdo, $cardId): void {
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                $s = $pdo->prepare('SELECT * FROM qsl_cards WHERE id=?'); $s->execute([$cardId]); $fresh = $s->fetch();
                if (!$fresh) return;
                $result = receipt_alert_dispatch($pdo, $fresh);
                if (in_array($result, ['sent', 'failed'], true)) business_audit($pdo, 'receipt_alert', 'card', (string) $cardId, ['call_sign' => $fresh['call_sign'], 'record_no' => $fresh['record_no'], 'status' => $result]);
            });
        }

        $stmt = $pdo->prepare('SELECT * FROM qsl_cards WHERE public_token = ?');
        $stmt->execute([$token]);
        json_response(['data' => $publicShape($stmt->fetch())]);
    }

    json_response(['error' => '不支持的请求方法。'], 405);
} catch (Throwable $error) {
    error_log('QSL public confirmation failed: ' . get_class($error));
    json_response(['error' => '服务器暂时不可用，请稍后重试。'], 500);
}
