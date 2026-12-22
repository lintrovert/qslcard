<?php
declare(strict_types=1);
// Reply plans → the log: an approved, scheduled reply marks its QSO "card requested" (QSL_SENT R); once the card is
// mailed the QSO is marked sent (QSL_SENT Y, QSLSDATE = the mailing date). A QSO the log already shows as sent is never
// set back. Plans without a QSO (Eyeball cards) have no log entry to mark.
require_once __DIR__.'/reply-plans.php';
require_once __DIR__.'/logbook.php';
require_once __DIR__.'/qso-gallery.php';

function reply_plan_lock(PDO $pdo,array $row): void {qso_gallery_lock($pdo,$row['source'],$row['qso_id']?(int)$row['qso_id']:-(int)$row['id']);}

function reply_sync(PDO $pdo,int $id): void {
    $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);$plan=$s->fetch();if(!$plan||$plan['sync_status']!=='pending')return;
    if($plan['origin']==='eyeball'||!$plan['qso_id']){$pdo->prepare("UPDATE qsl_reply_plans SET sync_status='none',sync_error='' WHERE id=?")->execute([$id]);return;}
    try {
        reply_plan_lock($pdo,$plan);$s->execute([$id]);$plan=$s->fetch();if(!$plan||$plan['sync_status']!=='pending')return;
        if(!$plan['replied']&&(!$plan['scheduled']||$plan['approval']!=='approved'||(!$plan['received']&&$plan['origin']==='receipt'))){$pdo->prepare("UPDATE qsl_reply_plans SET sync_status='none' WHERE id=?")->execute([$id]);return;}
        $pdo->beginTransaction();
        $qso=logbook_qso($pdo,(int)$plan['qso_id'],true);
        if(!$qso)throw new InvalidArgumentException('日志中已找不到这条 QSO，请核对后重试。');
        if(strcasecmp($qso['call_sign'],$plan['call_sign'])!==0||$qso['time_on']!==$plan['qso_time']||$qso['station_id']!==(int)$plan['station_id'])throw new InvalidArgumentException('QSO 呼号、时间或台站与回卡安排不一致，请核对日志。');
        $fields=$qso['adif'];
        if($plan['replied']){
            $fields['QSL_SENT']='Y';
            if($plan['dispatched_date'])$fields['QSLSDATE']=str_replace('-','',(string)$plan['dispatched_date']);elseif($qso['qsl_sent']!=='Y')unset($fields['QSLSDATE']);
        } elseif(!in_array($qso['qsl_sent'],['Y','R'],true)){$fields['QSL_SENT']='R';$fields['QSLSDATE']=gmdate('Ymd');}
        if($fields!==$qso['adif'])logbook_store($pdo,(int)$plan['qso_id'],$fields,$qso['station_id']);
        $pdo->prepare("UPDATE qsl_reply_plans SET sync_status='ok',sync_error='' WHERE id=? AND revision=?")->execute([$id,$plan['revision']]);
        $pdo->commit();
    } catch(Throwable $error){
        if($pdo->inTransaction())$pdo->rollBack();
        $message=$error instanceof InvalidArgumentException?$error->getMessage():'写入日志失败，请稍后重试。';
        if(!$error instanceof InvalidArgumentException)error_log('Reply plan log mark failed: '.get_class($error));
        $pdo->prepare("UPDATE qsl_reply_plans SET sync_status='failed',sync_error=? WHERE id=?")->execute([mb_substr($message,0,500),$id]);
        return;
    }
}

/** Plans whose log mark failed or is still waiting (marks them again). */
function reply_retry_plans(PDO $pdo): int {
    $s=$pdo->prepare("SELECT id FROM qsl_reply_plans WHERE source=? AND sync_status IN ('pending','failed') ORDER BY id LIMIT 200");$s->execute([qso_log_key($pdo)]);
    $ids=array_map('intval',$s->fetchAll(PDO::FETCH_COLUMN));
    foreach($ids as $id){$pdo->prepare("UPDATE qsl_reply_plans SET sync_status='pending' WHERE id=? AND sync_status='failed'")->execute([$id]);reply_sync($pdo,$id);}
    return count($ids);
}
