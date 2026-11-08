<?php
declare(strict_types=1);
require __DIR__.'/../../backend/lib/bootstrap.php';
require __DIR__.'/../../backend/lib/oqrs.php';
require_once __DIR__.'/../../backend/lib/registration-verification.php';
handle_cors(); header('Cache-Control: no-store');
try {
    $pdo=platform_db();
    if ($_SERVER['REQUEST_METHOD']==='GET') json_response(['data'=>['registration_open'=>(bool)$pdo->query('SELECT registration_open FROM qsl_platform_settings WHERE id=1')->fetchColumn(),'email_verification'=>registration_verification_required()]]);
    if ($_SERVER['REQUEST_METHOD']!=='POST') json_response(['error'=>'仅支持 GET 或 POST。'],405);
    oqrs_rate_limit($pdo,'platform-register:'.($_SERVER['REMOTE_ADDR']??''),'POST');
    $input=read_json();
    if (($input['action']??'')==='send_code') {
        // Same answer whether or not the address is already used, so it cannot be probed.
        // While public sign-up is closed, codes are only sent together with a usable invite code.
        if (!(bool)$pdo->query('SELECT registration_open FROM qsl_platform_settings WHERE id=1')->fetchColumn()) {
            $invite=$input['invite']??'';
            $s=$pdo->prepare('SELECT 1 FROM qsl_platform_invites i JOIN qsl_platform_settings p ON p.id=1 AND p.invites_enabled=1 WHERE i.token_hash=? AND i.used_by IS NULL AND i.revoked=0 AND i.banned=0 AND i.deleted=0 AND i.expires_at>UTC_TIMESTAMP()');
            $s->execute([hash('sha256',is_string($invite)?$invite:'')]);
            if (!$s->fetchColumn()) throw new InvalidArgumentException('公开注册未开放，请先填写有效邀请码再获取验证码。');
        }
        try { json_response(['data'=>['sent'=>true,'retry_after'=>registration_send_code($pdo,$input['email']??null)]]); }
        catch (RegistrationRetryException $e) { header('Retry-After: '.$e->wait); json_response(['error'=>'验证码发送过于频繁，请 '.$e->wait.' 秒后重试。','retry_after'=>$e->wait],429); }
        catch (RegistrationMailException $e) { error_log('Registration code mail failed'); json_response(['error'=>'验证邮件发送失败，请稍后重试或联系管理员。'],502); }
    }
    json_response(['data'=>platform_registration($input)],201);
} catch (InvalidArgumentException $e) {json_response(['error'=>$e->getMessage()],422);}
catch (Throwable $e) {json_response(['error'=>'账号开通未完成，请联系管理员检查数据库权限。请勿重复注册。'],503);}
