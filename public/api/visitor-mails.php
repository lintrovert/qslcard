<?php
declare(strict_types=1);
// Mails to the other station, by hand from the card shipping page: what each one did so far (GET), and send one now
// (POST), or take a scheduled one off the list (action "cancel"; it can still be sent by hand). Sending again something
// already sent needs "confirm_resend": the page asks first.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/visitor-mails.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    $pdo = db();
    $id = static function ($value): ?int { $v = filter_var($value, FILTER_VALIDATE_INT); return $v && $v > 0 ? (int) $v : null; };
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        json_response(['data' => visitor_mail_overview($pdo, $id($_GET['card_id'] ?? null), $id($_GET['plan_id'] ?? null)) + ['mail_ready' => !empty(app_config()['mail']['enabled'])]]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $input = read_json(); $kind = (string) ($input['kind'] ?? '');
    $cardId = $id($input['card_id'] ?? null); $planId = $id($input['plan_id'] ?? null);
    if (!visitor_mail_known($kind) || $kind === 'receipt') throw new InvalidArgumentException('不支持的邮件类型。');
    $overview = visitor_mail_overview($pdo, $cardId, $planId);
    $mail = null; foreach ($overview['mails'] as $item) if ($item['kind'] === $kind) $mail = $item;
    if (!$mail) throw new InvalidArgumentException('该记录不适用此邮件。');
    if (($input['action'] ?? '') === 'cancel') {
        $s = $pdo->prepare("UPDATE qsl_mail_jobs SET status='skipped',last_error='已取消' WHERE kind=? AND target IN (?,?) AND status='pending'");
        $s->execute([$kind, 'card:' . ($cardId ?? 0), 'plan:' . ($planId ?? 0)]);
        if (!$s->rowCount()) json_response(['error' => '此邮件未排定或已开始发送，请刷新。'], 409);
        // the mailing notice waits in its own table too: back to "not triggered"
        if ($kind === 'shipping' && $cardId) $pdo->prepare("UPDATE qsl_card_notifications SET status='draft' WHERE card_id=? AND status='scheduled'")->execute([$cardId]);
        business_audit($pdo, 'visitor_mail_cancel', $cardId ? 'card' : 'plan', (string) ($cardId ?? $planId), ['kind' => $kind]);
        json_response(['data' => visitor_mail_overview($pdo, $cardId, $planId)]);
    }
    if ($mail['sent_at'] && ($input['confirm_resend'] ?? false) !== true) json_response(['error' => '此邮件已发送，请确认后再次发送。', 'code' => 'ALREADY_SENT'], 409);
    $target = $cardId ? 'card:' . $cardId : 'plan:' . $planId;
    $result = visitor_mail_send($pdo, $kind, $target, true);
    if ($result['status'] === 'sent') {
        // the queued automatic one (if any) is not needed any more
        $pdo->prepare("UPDATE qsl_mail_jobs SET status='skipped',last_error='已手动发送' WHERE kind=? AND target IN (?,?) AND status='pending'")->execute([$kind, $target, $cardId ? 'plan:' . ($planId ?? 0) : 'card:' . ($cardId ?? 0)]);
        business_audit($pdo, 'visitor_mail_send', $cardId ? 'card' : 'plan', (string) ($cardId ?? $planId), ['kind' => $kind, 'status' => $mail['sent_at'] ? 'resent' : 'sent']);
    }
    if ($result['status'] === 'skipped') json_response(['error' => $result['reason']], 422);
    if ($result['status'] === 'failed') json_response(['error' => $result['reason']], 502);
    json_response(['data' => visitor_mail_overview($pdo, $cardId, $planId)]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Visitor mail failed: ' . get_class($error)); json_response(['error' => '邮件功能暂时不可用，请刷新后重试。'], 503); }
