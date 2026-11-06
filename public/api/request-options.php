<?php
declare(strict_types=1);
require __DIR__.'/../../backend/lib/bootstrap.php';require __DIR__.'/../../backend/lib/request-options.php';
handle_cors();header('Cache-Control: no-store');require_admin();
try {
    if($_SERVER['REQUEST_METHOD']==='PUT'){
        $input=read_json();
        if(!is_bool($input['eqsl_enabled']??null))throw new InvalidArgumentException('请填写接收开关及提示内容（最多 6000 字节）。');
        $stored=request_notice_input($input);   // five languages (or the older single Chinese text)
        $before=request_options(db());
        // Eyeball cards only after the visitor's card arrives (left out = unchanged)
        $eyeball=$input['eyeball_requires_card']??$before['eyeball_requires_card'];
        if(!is_bool($eyeball))throw new InvalidArgumentException('请确认 Eyeball 卡寄出条件。');
        $changed=business_audit_changed(['eqsl_enabled'=>$before['eqsl_enabled'],'eqsl_notice'=>json_encode($before['eqsl_notices_written'],JSON_UNESCAPED_UNICODE),'eyeball_requires_card'=>$before['eyeball_requires_card']],['eqsl_enabled'=>$input['eqsl_enabled'],'eqsl_notice'=>$stored,'eyeball_requires_card'=>$eyeball]);
        db()->prepare('INSERT INTO qsl_request_options (id,eqsl_enabled,eqsl_notice,eyeball_requires_card) VALUES (1,?,?,?) ON DUPLICATE KEY UPDATE eqsl_enabled=VALUES(eqsl_enabled),eqsl_notice=VALUES(eqsl_notice),eyeball_requires_card=VALUES(eyeball_requires_card)')->execute([(int)$input['eqsl_enabled'],$stored,(int)$eyeball]);
        if($changed)business_audit(db(),'settings_requests','settings','requests',['fields'=>$changed]);
        qsl_public_cache_bump();   // the request page shows the new settings at once
    }elseif($_SERVER['REQUEST_METHOD']!=='GET')json_response(['error'=>'不支持的请求方法。'],405);
    json_response(['data'=>request_options(db())]);
}catch(InvalidArgumentException $e){json_response(['error'=>$e->getMessage()],422);}catch(Throwable $e){json_response(['error'=>'申请设置暂时无法读取或保存。'],503);}
