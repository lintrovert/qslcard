<?php
declare(strict_types=1);
require __DIR__.'/../../backend/lib/bootstrap.php';
require_once __DIR__.'/../../backend/lib/integration-settings.php';
handle_cors();header('Cache-Control: no-store');require_admin();
try {
    $actor=integration_owner();$root=$actor==='root';$method=$_SERVER['REQUEST_METHOD'];
    $input=$method==='GET'?$_GET:read_json();$owner=$input['owner']??$actor;
    if(!is_string($owner)||($owner!=='root'&&!preg_match('/^[a-f0-9]{32}$/D',$owner)))throw new InvalidArgumentException('账号编号无效。');
    if(!$root&&$owner!==$actor)json_response(['error'=>'无权操作其他账号配置。'],403);
    if($owner!=='root'&&(!($user=platform_user($owner))||$user['status']==='deleted'))throw new InvalidArgumentException('账号不存在或已删除。');
    if($method==='GET')json_response(['data'=>integration_metadata($owner)+['is_admin'=>$root]]);
    if($method!=='POST')json_response(['error'=>'仅支持 GET 或 POST。'],405);
    $action=$input['action']??'save';
    if($action==='test'){
        $source=$input['source']??'saved';if(!in_array($source,['saved','draft'],true))throw new InvalidArgumentException('测试来源无效。');
        require_once __DIR__.'/../../backend/lib/integration-diagnostics.php';
        oqrs_rate_limit(platform_db(),'integration-test:'.$actor,'POST');
        if($source==='draft'){
            if(($input['mode']??'')!=='own')throw new InvalidArgumentException('请先选择并填写自己的 Wavelog 配置。');
            $data=integration_validate($input,$root)['data'];
        }else $data=integration_load($owner);
        if(!integration_ready($data))throw new InvalidArgumentException('尚未配置可测试的 Wavelog，或主管理员授权已失效。');
        json_response(['data'=>integration_diagnose($data)+['source'=>$source]]);
    }
    if($action==='share'){
        if(!$root||$owner==='root')json_response(['error'=>'仅主管理员可向成员授权自己的 Wavelog。'],403);
        $main=integration_load('root');if(!integration_ready($main))throw new InvalidArgumentException('主管理员尚未完成 Wavelog 配置。');
        $ids=integration_stations($input['station_ids']??[]);
        if(array_diff($ids,$main['oqrs']['station_ids']))throw new InvalidArgumentException('只能授权主管理员已配置的台站编号。');
        $prepared=['mode'=>'shared','data'=>['station_ids'=>$ids]];
    }elseif($action==='save'){
        if(($input['confirm_replace']??false)!==true)throw new InvalidArgumentException('请确认覆盖原配置，原凭据不会回显。');
        $prepared=integration_validate($input,$root);
    }else throw new InvalidArgumentException('不支持的操作。');
    $pdo=platform_db();$pdo->beginTransaction();integration_write($owner,$prepared,$actor);$pdo->commit();
    json_response(['data'=>integration_metadata($owner)]);
}catch(InvalidArgumentException $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();json_response(['error'=>$e->getMessage()],422);}
catch(Throwable $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();error_log('Integration configuration failed: '.get_class($e));json_response(['error'=>'配置操作未完成，请检查密钥完整性、运行密钥初始化及数据库权限。'],503);}
