<?php
declare(strict_types=1);
require_once __DIR__.'/received.php';
require_once __DIR__.'/logbook.php';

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

/** This site's receipt of a log QSO (logbook_row): the shipping record linked to it, else its own receipt, with images. */
function qso_gallery_local(PDO $pdo, array $row): array {
    $source=qso_log_key($pdo);$id=(int)$row['qso_id'];
    $s=$pdo->prepare('SELECT * FROM qsl_qso_receipts WHERE source=? AND qso_id=?');$s->execute([$source,$id]);$receipt=$s->fetch();
    if($receipt && (strcasecmp($receipt['call_sign'],$row['call_sign'])!==0 || $receipt['qso_time']!==$row['time_on'] || (int)$receipt['station_id']!==(int)$row['station_id'])) {
        throw new InvalidArgumentException('本站收卡记录与该 QSO 的呼号、通联时间或台站不一致，请核对后再修改，避免覆盖原有图片。');
    }
    $s=$pdo->prepare('SELECT c.id,c.call_sign,c.incoming_card_received,d.incoming_received_at,d.incoming_grid FROM qsl_card_qsos l JOIN qsl_cards c ON c.id=l.card_id LEFT JOIN qsl_incoming_details d ON d.card_id=c.id WHERE l.source=? AND l.qso_id=?');
    $s->execute([$source,$id]);$card=$s->fetch();
    if($card && strcasecmp($card['call_sign'],$row['call_sign'])!==0)throw new InvalidArgumentException('关联寄送记录的呼号与 QSO 不一致，请核对。');
    $target=$card?:$receipt;
    $type=$card?'card':'qso';$images=[];
    if($target){
        $table=$card?'qsl_card_images':'qsl_qso_images';$column=$card?'card_id':'receipt_id';
        $s=$pdo->prepare('SELECT id,width,height FROM '.$table.' WHERE '.$column.'=? ORDER BY id');$s->execute([$target['id']]);$images=$s->fetchAll();
        if(!$card)foreach($images as &$image)$image['id']='qso:'.$image['id'];unset($image);
    }
    $grid=strtoupper(trim((string)($row['gridsquare']??'')));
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

/** The reverse, before a shipping record is deleted: the card received for its QSO becomes the QSO's own receipt again. */
function qso_gallery_release(PDO $pdo, int $cardId): void {
    $s=$pdo->prepare('SELECT c.incoming_card_received,d.incoming_received_at,d.incoming_grid,(SELECT COUNT(*) FROM qsl_card_images i WHERE i.card_id=c.id) AS images FROM qsl_cards c LEFT JOIN qsl_incoming_details d ON d.card_id=c.id WHERE c.id=? FOR UPDATE');$s->execute([$cardId]);$card=$s->fetch();
    if(!$card||(!(int)$card['incoming_card_received']&&!(int)$card['images']))return;
    $source=qso_log_key($pdo);$s=$pdo->prepare('SELECT qso_id FROM qsl_card_qsos WHERE card_id=? AND source=? ORDER BY qso_id');$s->execute([$cardId,$source]);
    foreach($s->fetchAll(PDO::FETCH_COLUMN) as $qsoId){
        $row=logbook_qso($pdo,(int)$qsoId);if(!$row)continue;
        $pdo->prepare('INSERT INTO qsl_qso_receipts(source,remote_source,qso_id,call_sign,qso_time,station_id,received,incoming_received_at,incoming_grid) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE received=VALUES(received),incoming_received_at=VALUES(incoming_received_at),incoming_grid=VALUES(incoming_grid)')
            ->execute([$source,$source,(int)$qsoId,$row['call_sign'],$row['time_on'],$row['station_id'],(int)$card['incoming_card_received'],$card['incoming_received_at'],$card['incoming_grid']??'']);
        $find=$pdo->prepare('SELECT id FROM qsl_qso_receipts WHERE source=? AND qso_id=?');$find->execute([$source,(int)$qsoId]);$receiptId=(int)$find->fetchColumn();
        $copy=$pdo->prepare('INSERT INTO qsl_qso_images(receipt_id,image_data,thumbnail,width,height,created_at) SELECT ?,image_data,thumbnail,width,height,created_at FROM qsl_card_images WHERE id=?');
        $images=$pdo->prepare('SELECT id FROM qsl_card_images WHERE card_id=? ORDER BY id');$images->execute([$cardId]);
        $wasHidden=$pdo->prepare("SELECT 1 FROM qsl_gallery_hidden WHERE kind='card' AND image_id=?");
        foreach($images->fetchAll(PDO::FETCH_COLUMN) as $oldId){
            $copy->execute([$receiptId,$oldId]);$newId=(int)$pdo->lastInsertId();
            $wasHidden->execute([$oldId]);if($wasHidden->fetchColumn())$pdo->prepare("INSERT IGNORE INTO qsl_gallery_hidden(kind,image_id) VALUES('qso',?)")->execute([$newId]);
        }
        return;   // the photos belong to one QSO
    }
}

function qso_gallery_save(PDO $pdo, array $row, bool $received, array $details): void {
    $local=qso_gallery_local($pdo,$row);
    $source=qso_log_key($pdo);$qsoId=(int)$row['qso_id'];
    if($local['type']==='card') {
        qso_gallery_adopt($pdo,$source,$qsoId,$local['id'],$row['call_sign']);
        $pdo->prepare('UPDATE qsl_cards SET incoming_card_received=? WHERE id=?')->execute([(int)$received,$local['id']]);
        save_incoming_details($pdo,$local['id'],$details);
    } else {
        $pdo->prepare('INSERT INTO qsl_qso_receipts(source,remote_source,qso_id,call_sign,qso_time,station_id,received,incoming_received_at,incoming_grid) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE received=VALUES(received),incoming_received_at=VALUES(incoming_received_at),incoming_grid=VALUES(incoming_grid)')
            ->execute([$source,$source,$qsoId,$row['call_sign'],$row['time_on'],$row['station_id'],(int)$received,$details['incoming_received_at'],$details['incoming_grid']]);
    }
}
