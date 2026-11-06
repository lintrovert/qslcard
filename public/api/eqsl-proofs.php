<?php
declare(strict_types=1);
require __DIR__.'/../../backend/lib/bootstrap.php';require __DIR__.'/../../backend/lib/wavelog-receipt.php';handle_cors();header('Cache-Control: no-store');require_admin();
try {
    if($_SERVER['REQUEST_METHOD']==='POST'){
        $input=read_json();if(($input['confirm_received']??false)!==true)throw new InvalidArgumentException('请确认已人工核对发卡凭证。');
        if(isset($GLOBALS['platform_tenant'])&&!platform_permissions($GLOBALS['platform_tenant'])['wavelog'])json_response(['error'=>'Wavelog 功能权限已关闭。'],403);
        $s=db()->prepare('SELECT p.*,t.qso_id,t.source,t.band,t.mode FROM qsl_eqsl_proofs p JOIN qsl_eqsl_targets t ON t.proof_id=p.id WHERE p.id=?');$s->execute([$input['id']??'']);$proof=$s->fetch();if(!$proof)throw new InvalidArgumentException('凭证不存在。');
        $approved=receipt_approve(db(),$proof,$input);
        business_audit(db(),'eqsl_approve','eqsl_proof',(string)$proof['id'],['call_sign'=>(string)$proof['callsign']]);
        json_response(['data'=>$approved]);
    }
    if($_SERVER['REQUEST_METHOD']!=='GET')json_response(['error'=>'仅支持 GET 或 POST。'],405);
    if(isset($_GET['id'])){
        $stmt=db()->prepare('SELECT image_data FROM qsl_eqsl_proofs WHERE id=?');$stmt->execute([$_GET['id']]);$image=$stmt->fetchColumn();
        if($image===false)json_response(['error'=>'凭证不存在。'],404);
        header('Content-Type: image/jpeg');header('X-Content-Type-Options: nosniff');echo $image;exit;
    }
    json_response(['data'=>db()->query('SELECT p.id,callsign,station_id,qso_utc,frequency,email,message,created_at,t.band,t.qso_id,t.approved_at,COALESCE(r.qsl_route,\'\') AS reply_route,COALESCE(r.address,\'\') AS reply_address,r.plan_id FROM qsl_eqsl_proofs p JOIN qsl_eqsl_targets t ON t.proof_id=p.id LEFT JOIN qsl_eqsl_replies r ON r.proof_id=p.id ORDER BY created_at DESC LIMIT 200')->fetchAll()]);
}catch(InvalidArgumentException $e){json_response(['error'=>$e->getMessage()],422);}catch(Throwable $e){json_response(['error'=>'凭证读取或 Wavelog 状态更新未完成，请检查数据库连接和台站白名单后重试。'],503);}
