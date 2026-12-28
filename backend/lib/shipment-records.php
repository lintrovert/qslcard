<?php
declare(strict_types=1);
// Shipping records beyond a request's own course: what is mailed (QSO card, Eyeball card, item), records the owner adds
// without a request, marking those mailed, and deleting records and received cards. A record is a request / reply plan
// (qsl_reply_plans), a card (qsl_cards) or both; what is mailed is kept on each (plan_kind, card_kind; '' = as the
// request says).
require_once __DIR__ . '/shipment-requests.php';

const SHIPMENT_KINDS = ['qso', 'eyeball', 'item'];

/** What a record mails. $plan / $card: rows, or null when the record has none. */
function shipment_kind(?array $plan, ?array $card): string
{
    foreach ([$plan['plan_kind'] ?? '', $card['card_kind'] ?? ''] as $kind) if (in_array($kind, SHIPMENT_KINDS, true)) return $kind;
    return ($plan['origin'] ?? '') === 'eyeball' ? 'eyeball' : 'qso';
}

function shipment_kind_input($value): string
{
    if (!in_array($value, SHIPMENT_KINDS, true)) throw new InvalidArgumentException('请选择记录类型：QSO 卡、Eyeball 卡或物品。');
    return $value;
}

function shipment_card_has_qso(PDO $pdo, int $cardId): bool
{
    $s = $pdo->prepare('SELECT 1 FROM qsl_card_qsos WHERE card_id=? LIMIT 1'); $s->execute([$cardId]);
    return (bool) $s->fetchColumn();
}

/**
 * One record named by the page: {plan, revision} or {card}. Returns [plan row or null, card id or null], locked for the
 * caller's transaction. A card made from a request is reached through its request.
 */
function shipment_target(PDO $pdo, array $item): array
{
    if (isset($item['plan'])) {
        if (!is_int($item['plan']) || $item['plan'] < 1 || !is_int($item['revision'] ?? null)) throw new InvalidArgumentException('申请编号或版本无效。');
        $permissions = shipment_request_permissions();
        if (!$permissions['log']) throw new InvalidArgumentException('当前账号无通联日志权限。');
        $s = $pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=? FOR UPDATE'); $s->execute([$item['plan']]); $plan = $s->fetch();
        if (!$plan || $plan['source'] !== qso_log_key($pdo)) throw new ReplyPlanConflict('申请已删除，请刷新。');
        if ($plan['origin'] !== 'receipt' && !$permissions['requests']) throw new InvalidArgumentException('当前账号无申请审核权限。');
        if ((int) $plan['revision'] !== $item['revision']) throw new ReplyPlanConflict('记录已在其他页面更新，请刷新后重试。');
        if ($plan['bundle_of']) throw new ReplyPlanConflict('该 QSO 已并入另一申请一并寄出，请在该申请中操作。');
        return [$plan, shipment_plan_card($pdo, $plan)];
    }
    if (!is_int($item['card'] ?? null) || $item['card'] < 1) throw new InvalidArgumentException('记录编号无效。');
    $s = $pdo->prepare('SELECT id FROM qsl_cards WHERE id=? FOR UPDATE'); $s->execute([$item['card']]);
    if (!$s->fetchColumn()) throw new ReplyPlanConflict('记录已删除，请刷新。');
    $s = $pdo->prepare('SELECT plan_id FROM qsl_reply_cards WHERE card_id=?'); $s->execute([$item['card']]);
    if ($s->fetchColumn()) throw new ReplyPlanConflict('此记录关联申请，请刷新后在该申请中操作。');
    return [null, $item['card']];
}

/** Changes what a record mails (EB → ITEM …). A record of a QSO stays a QSO card. Returns the plan's new revision, or null. */
function shipment_set_kind(PDO $pdo, array $item, $kind): ?int
{
    $kind = shipment_kind_input($kind);
    $pdo->beginTransaction();
    try {
        [$plan, $cardId] = shipment_target($pdo, $item);
        if (($plan && $plan['qso_id']) || ($cardId && shipment_card_has_qso($pdo, $cardId))) throw new InvalidArgumentException('已关联 QSO 的记录不能修改类型。');
        $card = null; if ($cardId) { $s = $pdo->prepare('SELECT * FROM qsl_cards WHERE id=?'); $s->execute([$cardId]); $card = $s->fetch(); }
        $revision = $plan ? (int) $plan['revision'] : null;
        if (shipment_kind($plan, $card) !== $kind) {
            if ($plan) { $pdo->prepare('UPDATE qsl_reply_plans SET plan_kind=?,revision=revision+1 WHERE id=?')->execute([$kind, $plan['id']]); $revision++; }
            if ($cardId) $pdo->prepare('UPDATE qsl_cards SET card_kind=? WHERE id=?')->execute([$kind, $cardId]);
            business_audit($pdo, 'shipment_kind', $plan ? 'plan' : 'card', (string) ($plan['id'] ?? $cardId), ['call_sign' => $plan['call_sign'] ?? $card['call_sign'], 'kind' => $kind]);
        }
        $pdo->commit();
        return $revision;
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}

/** The owner's own record, not mailed yet → mailed on $date; its QSO is marked "card sent" in the log. */
function shipment_ship_card(PDO $pdo, int $cardId, $date): void
{
    if (!is_string($date) || $date === '') throw new InvalidArgumentException('请填写实际寄出日期。');
    $date = normalize_date($date);
    if ($date > gmdate('Y-m-d', time() + 86400)) throw new InvalidArgumentException('寄出日期不能晚于今天。');
    $pdo->beginTransaction();
    try {
        shipment_target($pdo, ['card' => $cardId]);
        $s = $pdo->prepare('SELECT call_sign,status FROM qsl_cards WHERE id=?'); $s->execute([$cardId]); $card = $s->fetch();
        if ($card['status'] !== 'pending') throw new ReplyPlanConflict('只有待寄出的记录可以确认寄出。');
        $pdo->prepare("UPDATE qsl_cards SET status='sent',sent_date=? WHERE id=?")->execute([$date, $cardId]);
        business_audit($pdo, 'card_ship', 'card', (string) $cardId, ['call_sign' => $card['call_sign'], 'sent_date' => $date]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    if (logbook_allowed()) {
        $s = $pdo->prepare('SELECT qso_id FROM qsl_card_qsos WHERE card_id=? AND source=?'); $s->execute([$cardId, qso_log_key($pdo)]);
        $marks = []; foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $qsoId) $marks[(int) $qsoId] = ['QSL_SENT' => 'Y', 'QSLSDATE' => str_replace('-', '', $date)];
        if ($marks) logbook_patch($pdo, $marks);
    }
    require_once __DIR__ . '/visitor-mails.php';
    try { visitor_mail_schedule($pdo, 'card_mailed', 'card:' . $cardId); visitor_mail_schedule($pdo, 'receipt_reminder', 'card:' . $cardId, $date); }
    catch (Throwable $error) { error_log('Visitor mails not queued: ' . get_class($error)); }
}

/**
 * Deletes a card record. The other station's card belongs to the QSO, not to our mailing: with a QSO it goes back to the
 * QSO's receipt, photos included; without one (Eyeball card, item) it goes with the record. Inside the caller's transaction.
 */
function shipment_delete_card(PDO $pdo, int $cardId): void
{
    qso_gallery_release($pdo, $cardId);
    $pdo->prepare("DELETE FROM qsl_gallery_hidden WHERE kind='card' AND image_id IN (SELECT id FROM qsl_card_images WHERE card_id=?)")->execute([$cardId]);
    $pdo->prepare("DELETE FROM qsl_mail_jobs WHERE target=? AND status='pending'")->execute(['card:' . $cardId]);
    $pdo->prepare('DELETE FROM qsl_cards WHERE id=?')->execute([$cardId]);
}

/**
 * Deletes records ($items: {plan, revision} or {card}), all or none. The other QSOs of a request's envelope: those added
 * only for it go with it, joined requests stand alone again. A QSO marked "queued" for a card that was not mailed loses
 * the mark; one marked "sent" keeps it. Returns how many records went.
 */
function shipment_delete(PDO $pdo, $items): int
{
    if (!is_array($items) || !$items || !array_is_list($items) || count($items) > 100) throw new InvalidArgumentException('每次最多删除 100 条记录。');
    $deleted = []; $queued = [];
    foreach ($items as $item) {   // before the transaction, like every other change of a plan
        if (!is_array($item)) throw new InvalidArgumentException('记录编号无效。');
        if (!is_int($item['plan'] ?? null)) continue;
        $s = $pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?'); $s->execute([$item['plan']]); if ($plan = $s->fetch()) reply_plan_lock($pdo, $plan);
    }
    $pdo->beginTransaction();
    try {
        foreach ($items as $item) {
            [$plan, $cardId] = shipment_target($pdo, $item);
            $s = $pdo->prepare('SELECT call_sign,record_no,status FROM qsl_cards WHERE id=?'); $s->execute([$cardId ?? 0]); $card = $s->fetch() ?: null;
            if ($plan) {
                foreach (request_bundle_members($pdo, (int) $plan['id'], true) as $member) {
                    if ($member['origin'] !== 'extra') { request_bundle_release($pdo, $member); continue; }
                    if ($memberCard = shipment_plan_card($pdo, $member)) shipment_delete_card($pdo, $memberCard);
                    $pdo->prepare('DELETE FROM qsl_reply_plans WHERE id=?')->execute([$member['id']]);
                    if (!$member['replied'] && $member['qso_id']) $queued[] = (int) $member['qso_id'];
                    $deleted[] = $member;
                }
                $pdo->prepare('UPDATE qsl_eqsl_replies SET plan_id=NULL WHERE plan_id=?')->execute([$plan['id']]);
                $pdo->prepare("DELETE FROM qsl_mail_jobs WHERE target=? AND status='pending'")->execute(['plan:' . $plan['id']]);
            }
            if ($cardId) shipment_delete_card($pdo, $cardId);
            if ($plan) {
                $pdo->prepare('DELETE FROM qsl_reply_plans WHERE id=?')->execute([$plan['id']]);
                if (!$plan['replied'] && $plan['qso_id']) $queued[] = (int) $plan['qso_id'];
                $deleted[] = $plan;
            }
            business_audit($pdo, $plan ? 'plan_delete' : 'card_delete', $plan ? 'plan' : 'card', (string) ($plan['id'] ?? $cardId),
                ['call_sign' => $plan['call_sign'] ?? $card['call_sign']] + ($card ? ['record_no' => $card['record_no'], 'status' => $card['status']] : []));
        }
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    try {
        $marks = [];
        foreach (array_unique($queued) as $qsoId) if (($qso = logbook_qso($pdo, $qsoId)) && $qso['qsl_sent'] === 'R') $marks[$qsoId] = ['QSL_SENT' => null, 'QSLSDATE' => null];
        if ($marks) logbook_patch($pdo, $marks);
    } catch (Throwable $error) { error_log('Log marks of deleted shipping records not cleared: ' . get_class($error)); }
    return count($items);
}

/**
 * Deletes a received card from the received list, photos and arrival date included; our own shipping record stays. $id as
 * listed there: "5" a shipping record, "qso:12" a QSO's receipt, "eqsl:7" a QSO's eQSL pictures (the eQSL stays received).
 */
function received_delete(PDO $pdo, string $id): void
{
    if (!preg_match('/^(?:(qso|eqsl):)?([1-9][0-9]{0,18})$/D', $id, $m)) throw new InvalidArgumentException('收卡记录编号无效。');
    [, $kind, $number] = $m; $number = (int) $number; $source = qso_log_key($pdo); $qsoId = 0;
    if ($kind !== '' && !logbook_allowed()) throw new InvalidArgumentException('当前账号无通联日志权限。');
    if ($kind === 'qso') {
        $s = $pdo->prepare('SELECT qso_id FROM qsl_qso_receipts WHERE id=? AND source=?'); $s->execute([$number, $source]); $qsoId = (int) $s->fetchColumn();
        if (!$qsoId) throw new InvalidArgumentException('收卡记录不存在，请刷新。');
    } elseif ($kind === '') {
        $s = $pdo->prepare('SELECT qso_id FROM qsl_card_qsos WHERE card_id=? AND source=? ORDER BY qso_id LIMIT 1'); $s->execute([$number, $source]); $qsoId = (int) $s->fetchColumn();
    }
    if ($qsoId) qso_gallery_lock($pdo, $source, $qsoId);
    $pdo->beginTransaction();
    try {
        if ($kind === 'eqsl') {
            $s = $pdo->prepare('DELETE FROM qsl_eqsl_images WHERE source=? AND qso_id=?'); $s->execute([$source, $number]);
            if (!$s->rowCount()) throw new InvalidArgumentException('收卡记录不存在，请刷新。');
            business_audit($pdo, 'receipt_delete', 'qso', (string) $number, ['kind' => 'eqsl', 'count' => $s->rowCount()]);
        } else {
            $call = '';
            if ($kind === '') {
                $s = $pdo->prepare('SELECT call_sign,incoming_card_received FROM qsl_cards WHERE id=? FOR UPDATE'); $s->execute([$number]); $card = $s->fetch();
                if (!$card || !(int) $card['incoming_card_received']) throw new InvalidArgumentException('收卡记录不存在，请刷新。');
                $call = $card['call_sign'];
                $pdo->prepare("DELETE FROM qsl_gallery_hidden WHERE kind='card' AND image_id IN (SELECT id FROM qsl_card_images WHERE card_id=?)")->execute([$number]);
                $pdo->prepare('DELETE FROM qsl_card_images WHERE card_id=?')->execute([$number]);
                $pdo->prepare('DELETE FROM qsl_incoming_details WHERE card_id=?')->execute([$number]);
                $pdo->prepare('UPDATE qsl_cards SET incoming_card_received=0 WHERE id=?')->execute([$number]);
                $pdo->prepare("UPDATE qsl_reply_plans p JOIN qsl_reply_cards r ON r.plan_id=p.id SET p.received=0,p.notice_status=IF(p.notice_status='pending','none',p.notice_status),p.revision=p.revision+1 WHERE r.card_id=? AND p.received=1")->execute([$number]);
            } else {
                $pdo->prepare("DELETE FROM qsl_gallery_hidden WHERE kind='qso' AND image_id IN (SELECT id FROM qsl_qso_images WHERE receipt_id=?)")->execute([$number]);
                $pdo->prepare('DELETE FROM qsl_qso_receipts WHERE id=?')->execute([$number]);
            }
            if ($qsoId && logbook_allowed() && ($qso = logbook_qso($pdo, $qsoId, true))) {
                $call = $qso['call_sign'];
                reply_save($pdo, $qso, false, null);
                logbook_receipt($pdo, $qsoId, 'paper', false, gmdate('Y-m-d'));
            }
            business_audit($pdo, 'receipt_delete', $qsoId ? 'qso' : 'card', (string) ($qsoId ?: $number), ['call_sign' => $call, 'kind' => 'paper']);
        }
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}

/** Whether a mail job's target ("card:5", "plan:7") is an item: the automatic mails speak of QSL cards, so items get none. */
function shipment_target_is_item(PDO $pdo, string $target): bool
{
    [$type, $id] = explode(':', $target) + ['', 0];
    $s = $pdo->prepare($type === 'plan' ? 'SELECT plan_kind FROM qsl_reply_plans WHERE id=?' : 'SELECT card_kind FROM qsl_cards WHERE id=?'); $s->execute([(int) $id]);
    return $s->fetchColumn() === 'item';
}
