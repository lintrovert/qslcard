<?php
declare(strict_types=1);
require_once __DIR__.'/received.php';
require_once __DIR__.'/wavelog.php';

function qso_gallery_allowed(): bool {
    return empty($GLOBALS['platform_tenant']) || platform_permissions($GLOBALS['platform_tenant'])['gallery'];
}

/**
 * Serialises changes to one QSO's receipt / reply plan. Held until the request ends: connections may be reused by the
 * next request (PHP-FPM), so the lock is released explicitly when this request finishes.
 */
function qso_gallery_lock(PDO $pdo, string $source, int $id): void {
    $name='qsl-gallery-'.substr(hash('sha256',$pdo->query('SELECT DATABASE()')->fetchColumn().$source.':'.$id),0,48);
    $s=$pdo->prepare('SELECT GET_LOCK(?,10)');
    $s->execute([$name]);
    if((int)$s->fetchColumn()!==1)throw new RuntimeException('QSO gallery busy');
    if(empty($GLOBALS['qsl_held_locks']))register_shutdown_function('qsl_release_held_locks');
    $GLOBALS['qsl_held_locks'][]=[$pdo,$name];
}

function qsl_release_held_locks(): void {
    foreach($GLOBALS['qsl_held_locks']??[] as [$pdo,$name]){try{$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);}catch(Throwable $e){}}
    $GLOBALS['qsl_held_locks']=[];
}

function qso_gallery_local(PDO $pdo, array $row, string $remoteSource): array {
    $source=wavelog_source();$id=(int)$row['COL_PRIMARY_KEY'];
    $s=$pdo->prepare('SELECT * FROM qsl_qso_receipts WHERE source=? AND qso_id=?');$s->execute([$source,$id]);$receipt=$s->fetch();
    if($receipt && ($receipt['remote_source']!==$remoteSource || strcasecmp($receipt['call_sign'],$row['COL_CALL'])!==0 || $receipt['qso_time']!==$row['COL_TIME_ON'] || (int)$receipt['station_id']!==(int)$row['station_id'])) {
        throw new InvalidArgumentException('本站收卡记录与当前 Wavelog QSO 的来源或身份不一致，请核对数据库、呼号、通联时间和台站，勿覆盖旧图片。');
    }
    $s=$pdo->prepare('SELECT c.id,c.call_sign,c.incoming_card_received,d.incoming_received_at,d.incoming_grid FROM qsl_wavelog_links l JOIN qsl_cards c ON c.id=l.card_id LEFT JOIN qsl_incoming_details d ON d.card_id=c.id WHERE l.source=? AND l.qso_id=?');
    $s->execute([$source,$id]);$card=$s->fetch();
    if($card && strcasecmp($card['call_sign'],$row['COL_CALL'])!==0)throw new InvalidArgumentException('关联寄送记录的呼号不匹配，请核对 Wavelog 来源。');
    $target=$card?:$receipt;
    $type=$card?'card':'qso';$images=[];
    if($target){
        $table=$card?'qsl_card_images':'qsl_qso_images';$column=$card?'card_id':'receipt_id';
        $s=$pdo->prepare('SELECT id,width,height FROM '.$table.' WHERE '.$column.'=? ORDER BY id');$s->execute([$target['id']]);$images=$s->fetchAll();
        if(!$card)foreach($images as &$image)$image['id']='qso:'.$image['id'];unset($image);
    }
    $grid=strtoupper(trim((string)($row['COL_GRIDSQUARE']??'')));
    if(!preg_match('/^[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?$/D',$grid))$grid='';
    return ['type'=>$type,'id'=>$target?(int)$target['id']:null,'received'=>(bool)($card?$card['incoming_card_received']:($receipt['received']??false)),
        'incoming_received_at'=>$target['incoming_received_at']??null,'incoming_grid'=>$target['incoming_grid']??$grid,'images'=>$images];
}

function qso_gallery_adopt(PDO $pdo, string $source, int $qsoId, int $cardId, string $call): void {
    $s=$pdo->prepare('SELECT * FROM qsl_qso_receipts WHERE source=? AND qso_id=? FOR UPDATE');$s->execute([$source,$qsoId]);$receipt=$s->fetch();
    if(!$receipt)return;
    if(strcasecmp($receipt['call_sign'],$call)!==0)throw new InvalidArgumentException('已有收卡记录呼号不匹配，请核对后再关联。');
    $s=$pdo->prepare('SELECT id FROM qsl_cards WHERE id=? FOR UPDATE');$s->execute([$cardId]);
    $s=$pdo->prepare('SELECT (SELECT COUNT(*) FROM qsl_card_images WHERE card_id=?) + (SELECT COUNT(*) FROM qsl_qso_images WHERE receipt_id=?)');$s->execute([$cardId,$receipt['id']]);
    if((int)$s->fetchColumn()>6)throw new InvalidArgumentException('合并后超过 6 张图片，请先整理图片。');
    // Copy one by one so a public-gallery "hidden" mark follows the image to its new id.
    $ids=$pdo->prepare('SELECT id FROM qsl_qso_images WHERE receipt_id=? ORDER BY id');$ids->execute([$receipt['id']]);
    $copy=$pdo->prepare('INSERT INTO qsl_card_images(card_id,image_data,thumbnail,width,height,created_at) SELECT ?,image_data,thumbnail,width,height,created_at FROM qsl_qso_images WHERE id=?');
    $wasHidden=$pdo->prepare("SELECT 1 FROM qsl_gallery_hidden WHERE kind='qso' AND image_id=?");
    foreach($ids->fetchAll(PDO::FETCH_COLUMN) as $oldId){
        $copy->execute([$cardId,$oldId]);$newId=(int)$pdo->lastInsertId();
        $wasHidden->execute([$oldId]);
        if($wasHidden->fetchColumn())$pdo->prepare("INSERT IGNORE INTO qsl_gallery_hidden(kind,image_id) VALUES('card',?)")->execute([$newId]);
        $pdo->prepare("DELETE FROM qsl_gallery_hidden WHERE kind='qso' AND image_id=?")->execute([$oldId]);
    }
    $pdo->prepare('UPDATE qsl_cards SET incoming_card_received=? WHERE id=?')->execute([$receipt['received'],$cardId]);
    save_incoming_details($pdo,$cardId,$receipt);
    $pdo->prepare('DELETE FROM qsl_qso_receipts WHERE id=?')->execute([$receipt['id']]);
}

function qso_gallery_save(PDO $pdo, array $row, string $remoteSource, bool $received, array $details): void {
    $local=qso_gallery_local($pdo,$row,$remoteSource);
    $source=wavelog_source();$qsoId=(int)$row['COL_PRIMARY_KEY'];
    if($local['type']==='card') {
        qso_gallery_adopt($pdo,$source,$qsoId,$local['id'],$row['COL_CALL']);
        $pdo->prepare('UPDATE qsl_cards SET incoming_card_received=? WHERE id=?')->execute([(int)$received,$local['id']]);
        save_incoming_details($pdo,$local['id'],$details);
    } else {
        $pdo->prepare('INSERT INTO qsl_qso_receipts(source,remote_source,qso_id,call_sign,qso_time,station_id,received,incoming_received_at,incoming_grid) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE received=VALUES(received),incoming_received_at=VALUES(incoming_received_at),incoming_grid=VALUES(incoming_grid)')
            ->execute([$source,$remoteSource,$qsoId,$row['COL_CALL'],$row['COL_TIME_ON'],$row['station_id'],(int)$received,$details['incoming_received_at'],$details['incoming_grid']]);
    }
}
