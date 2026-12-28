<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/notifications.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if(($_GET['action']??'')==='status'){
            $raw=$_GET['card_ids']??'';
            if(!is_string($raw)||strlen($raw)>2100||!preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D',$raw))throw new InvalidArgumentException('请提供有效卡片编号。');
            $ids=explode(',',$raw);if(count($ids)>100)throw new InvalidArgumentException('每次最多查询 100 条通知。');
            foreach($ids as $id)if(filter_var($id,FILTER_VALIDATE_INT)===false)throw new InvalidArgumentException('卡片编号超出范围。');
            $ids=array_values(array_unique(array_map('intval',$ids)));$pdo=db();
            $enabled=false;
            if(!empty(app_config()['mail']['enabled'])){$stored=$pdo->query('SELECT enabled FROM qsl_notification_settings WHERE id=1')->fetchColumn();$enabled=$stored===false?!empty(app_config()['notifications']['enabled']):(bool)$stored;}
            require_once __DIR__.'/../../backend/lib/site-features.php';$enabled=$enabled&&site_feature('notifications');   // 站点功能 off: nothing can be sent
            $sql="SELECT c.id,n.status,n.last_error,n.sent_at,n.attempted_at,n.attempts,(n.attempted_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 5 MINUTE)) AS stale,p.approval,p.replied,p.scheduled FROM qsl_cards c LEFT JOIN qsl_card_notifications n ON n.card_id=c.id LEFT JOIN qsl_reply_cards r ON r.card_id=c.id LEFT JOIN qsl_reply_plans p ON p.id=r.plan_id WHERE c.id IN (".implode(',',array_fill(0,count($ids),'?')).')';
            $s=$pdo->prepare($sql);$s->execute($ids);$rows=[];
            foreach($s->fetchAll() as $row){
                $status=$row['status']??'none';$allowed=$enabled&&($row['approval']===null||($row['approval']==='approved'&&($row['replied']||$row['scheduled'])));
                $stale=$status==='sending'&&(bool)$row['stale'];
                $rows[]=['id'=>(int)$row['id'],'status'=>$status,'last_error'=>$row['last_error']??'','sent_at'=>$row['sent_at'],'attempted_at'=>$row['attempted_at'],'attempts'=>(int)($row['attempts']??0),'stale'=>$stale,'can_send'=>$allowed&&in_array($status,['draft','pending','skipped','scheduled'],true),'can_skip'=>in_array($status,['draft','pending','scheduled'],true),'can_retry'=>$allowed&&(in_array($status,['failed','unknown'],true)||$stale),'confirm_required'=>$status==='unknown'||$stale];
            }
            json_response(['data'=>['rows'=>$rows,'enabled'=>$enabled,'time_basis'=>'UTC']]);
        }
        $rows = notification_requests(strtoupper(trim((string) ($_GET['callsign'] ?? ''))));
        foreach ($rows as &$row) unset($row['request_key']); unset($row);
        json_response(['data' => $rows]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $input = read_json(); $action = $input['action'] ?? 'retry';
    if (!in_array($action, ['print', 'send', 'dispatch', 'retry', 'skip', 'unskip'], true)) throw new InvalidArgumentException('不支持的通知操作。');
    $pdo = db();
    // one card's notice: "不发送" (never mailed when printing; still sendable by hand) and back. No mail service needed.
    if (in_array($action, ['skip', 'unskip'], true)) {
        $id = filter_var($input['card_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) throw new InvalidArgumentException('请选择寄送记录。');
        [$from, $to] = $action === 'skip' ? [['draft', 'pending', 'scheduled'], 'skipped'] : [['skipped'], 'draft'];
        $s = $pdo->prepare('UPDATE qsl_card_notifications SET status=?,last_error=\'\' WHERE card_id=? AND status IN (' . implode(',', array_fill(0, count($from), '?')) . ')');
        $s->execute(array_merge([$to, $id], $from));
        if ($s->rowCount() !== 1) json_response(['error' => $action === 'skip' ? '只有尚未发送的通知可以设为不发送。' : '此通知不是“不发送”状态。'], 409);
        business_audit($pdo, 'notice_' . $action, 'card', (string) $id, []);
        json_response(['data' => ['status' => $to, 'last_error' => '', 'sent_at' => null]]);
    }
    require_once __DIR__ . '/../../backend/lib/site-features.php';
    if (!site_feature('notifications')) throw new InvalidArgumentException('系统管理员已关闭寄卡邮件通知。');
    if (!notification_active($pdo)) throw new InvalidArgumentException('寄卡通知或邮件服务未启用。');
    if ($action === 'print') {
        $ids = $input['card_ids'] ?? null;
        if (!is_array($ids) || !$ids || count($ids) > 100) throw new InvalidArgumentException('每次打印最多触发 100 条通知。');
        foreach ($ids as $id) if (filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id < 1) throw new InvalidArgumentException('卡片编号格式不正确。');
        $result = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            shipment_notification_allowed($pdo,$id);
            // items: printing mails nobody, the text speaks of a QSL card (it can still be sent by hand)
            require_once __DIR__ . '/../../backend/lib/shipment-records.php';
            if (shipment_target_is_item($pdo, 'card:' . $id)) { $result[] = ['id' => $id, 'status' => 'none']; continue; }
            // a delay set in Mail templates: the notice waits ('scheduled') and goes out once when due
            require_once __DIR__ . '/../../backend/lib/visitor-mails.php';
            if (visitor_mail_delay($pdo, 'shipping') > 0) {
                $wait = $pdo->prepare("UPDATE qsl_card_notifications SET status='scheduled' WHERE card_id=? AND status='draft'"); $wait->execute([$id]);
                if ($wait->rowCount() === 1) visitor_mail_schedule($pdo, 'shipping', 'card:' . $id);
            } else notification_schedule($pdo, $id);
            $stmt = $pdo->prepare('SELECT status FROM qsl_card_notifications WHERE card_id=?'); $stmt->execute([$id]);
            $result[] = ['id' => $id, 'status' => $stmt->fetchColumn() ?: 'none'];
        }
        business_audit($pdo, 'notice_print', 'card', '', ['count' => count($result), 'ids' => array_column($result, 'id')]);
        json_response(['data' => $result]);
    }
    $id = filter_var($input['card_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) throw new InvalidArgumentException('请选择寄送记录。');
    shipment_notification_allowed($pdo,(int)$id);
    // sending by hand also covers a card set to "不发送"
    if ($action === 'send') { $pdo->prepare("UPDATE qsl_card_notifications SET status='draft' WHERE card_id=? AND status IN ('skipped','scheduled')")->execute([$id]); notification_schedule($pdo, $id); }
    if (in_array($action, ['send', 'dispatch'], true)) {
        notification_dispatch($pdo, $id);
        $stmt = $pdo->prepare('SELECT status,last_error,sent_at FROM qsl_card_notifications WHERE card_id=?'); $stmt->execute([$id]);
        $state = $stmt->fetch() ?: ['status' => 'none', 'last_error' => '', 'sent_at' => null];
        business_audit($pdo, 'notice_send', 'card', (string) $id, ['status' => (string) $state['status']]);
        json_response(['data' => $state]);
    }
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT *, attempted_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) AS stale FROM qsl_card_notifications WHERE card_id=? FOR UPDATE'); $stmt->execute([$id]); $row = $stmt->fetch();
    if (!$row || !in_array($row['status'], ['failed','unknown','sending'], true)) { $pdo->rollBack(); json_response(['error' => '此通知不处于失败或待核查状态，无法重试。'], 409); }
    if ($row['status'] === 'sending' && !$row['stale']) { $pdo->rollBack(); json_response(['error' => '通知正在发送，请稍后刷新。'], 409); }
    if (in_array($row['status'], ['sending', 'unknown'], true) && ($input['confirm_unknown'] ?? false) !== true) { $pdo->rollBack(); json_response(['error' => '发送结果不确定，须先核查收件箱或服务日志，确认后才能重试。'], 409); }
    $pdo->prepare("UPDATE qsl_card_notifications SET status='pending' WHERE card_id=?")->execute([$id]);
    business_audit($pdo, 'notice_retry', 'card', (string) $id, ['status' => (string) $row['status']]); $pdo->commit();
    notification_dispatch($pdo, $id);
    $stmt = $pdo->prepare('SELECT status,last_error,sent_at FROM qsl_card_notifications WHERE card_id=?'); $stmt->execute([$id]);
    json_response(['data' => $stmt->fetch()]);
} catch (InvalidArgumentException $error) { if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack(); json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack(); json_response(['error' => '通知服务暂不可用，请刷新查看发送状态。'], 503); }

function shipment_notification_allowed(PDO $pdo,int $id): void {
    $s=$pdo->prepare('SELECT p.approval,p.replied,p.scheduled FROM qsl_reply_cards r JOIN qsl_reply_plans p ON p.id=r.plan_id WHERE r.card_id=?');$s->execute([$id]);$plan=$s->fetch();
    if($plan&&($plan['approval']!=='approved'||(!$plan['replied']&&!$plan['scheduled'])))throw new InvalidArgumentException('请先同意申请并安排回卡，再发送寄卡通知。');
}
