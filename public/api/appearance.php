<?php
declare(strict_types=1);
require __DIR__.'/../../backend/lib/bootstrap.php';
require_once __DIR__.'/../../backend/lib/appearance.php';
// the site-wide footer: system administrator only (系统设置 → 系统功能)
handle_cors();header('Cache-Control: no-store');platform_root_only();
try{
    if($_SERVER['REQUEST_METHOD']==='PUT'){
        $data=appearance_validate(read_json());$changed=business_audit_changed(appearance_settings(),$data);
        appearance_db()->prepare('INSERT INTO qsl_appearance_settings (id,copyright_text,icp_number,police_number,police_url) VALUES (1,?,?,?,?) ON DUPLICATE KEY UPDATE copyright_text=VALUES(copyright_text),icp_number=VALUES(icp_number),police_number=VALUES(police_number),police_url=VALUES(police_url)')->execute(array_values($data));
        if($changed)business_audit(appearance_db(),'settings_appearance','settings','appearance',['fields'=>$changed]);
        qsl_public_cache_bump();   // visitor pages show the new footer at once
    }elseif($_SERVER['REQUEST_METHOD']!=='GET')json_response(['error'=>'不支持的请求方法。'],405);
    json_response(['data'=>appearance_settings()]);
}catch(InvalidArgumentException $e){json_response(['error'=>$e->getMessage()],422);}
catch(Throwable $e){error_log('Appearance settings failed: '.get_class($e));json_response(['error'=>'页脚设置暂不可用，请检查数据库连接与权限。'],503);}
