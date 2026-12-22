<?php
declare(strict_types=1);
require_once __DIR__.'/notifications.php';
require_once __DIR__.'/logbook.php';

class ReplyPlanConflict extends RuntimeException {}
function reply_allowed(): bool {return empty($GLOBALS['platform_tenant'])||platform_permissions($GLOBALS['platform_tenant'])['cards'];}
function reply_mail_allowed(): bool {return !empty(app_config()['mail']['enabled'])&&(empty($GLOBALS['platform_tenant'])||platform_permissions($GLOBALS['platform_tenant'])['notifications']);}
function reply_defaults(): array {
    $zh="{callsign}，友台您好！\n\n您的 QSL 卡片已妥收，感谢您寄来的卡片，也感谢与您的通联。\n\n我们已将回卡加入待寄安排，将向您寄出本站 QSL 卡片。{schedule}\n若邮寄地址尚未提供或需要修改，请回复 {owner_email} 告知完整收件地址；也欢迎补充收件人及其他邮寄要求。\n\n本邮件确认的是来卡收妥和回卡安排，不代表回卡已经寄出。寄出安排确认后，我们会按本站通知设置另行通知。\n\n73！\n{station}\n{site_name}";
    $en="Hello {callsign},\n\nYour QSL card has arrived safely. Thank you for the card and for our QSO.\n\nWe have added a return QSL card to our mailing plans. {schedule}\nIf your postal address has not been provided or needs updating, please reply to {owner_email} with your complete mailing address, recipient name and any mailing instructions.\n\nThis confirms receipt of your card and our plan to send a return card; it does not mean the return card has already been mailed. A separate dispatch notice may follow according to our notification settings.\n\n73,\n{station}\n{site_name}";
    $out=['enabled'=>true,'bilingual'=>false];
    foreach(['zh','en','ja','fr','ru'] as $lang){$out['subject_'.$lang]=$lang==='zh'?'{station} QSL 妥收及回卡安排 - {callsign}':'{station} QSL received and return card planned - {callsign}';$out['body_'.$lang]=$lang==='zh'?$zh:$en;}
    return site_mail_templates(array_replace($out,require __DIR__.'/reply-mail-translations.php'),true);   // to visitors: "reply to {owner_email}"
}
function reply_templates(PDO $pdo): array {
    $out=reply_defaults();$defaults=$out;foreach($pdo->query('SELECT language,subject,body FROM qsl_reply_mail_templates') as $row)if(in_array($row['language'],['zh','en','ja','fr','ru'],true)){
        if(in_array($row['language'],['ja','fr','ru'],true)&&$row['subject']===$defaults['subject_en']&&site_mail_strip_footer($row['body'])===site_mail_strip_footer($defaults['body_en']))continue;
        $out['subject_'.$row['language']]=$row['subject'];$out['body_'.$row['language']]=$row['body'];
    }$out['bilingual']=mail_template_bilingual($pdo,'receipt');$out['enabled']=mail_option_enabled($pdo,'receipt',false);return site_mail_templates($out,true);
}
function reply_templates_save(PDO $pdo,array $input): void {
    $data=array_replace(reply_templates($pdo),$input);
    if(!is_bool($data['bilingual']))throw new InvalidArgumentException('双语邮件开关格式不正确。');
    if(!is_bool($data['enabled']??true))throw new InvalidArgumentException('邮件开关格式不正确。');
    foreach(['zh','en','ja','fr','ru'] as $language)if(is_string($data['body_'.$language]??null))$data['body_'.$language]=site_mail_strip_footer($data['body_'.$language]);
    foreach(['zh','en','ja','fr','ru'] as $lang)foreach(['subject'=>200,'body'=>5000] as $field=>$limit){$value=$data[$field.'_'.$lang]??null;if(!is_string($value)||trim($value)===''||mb_strlen($value)>$limit)throw new InvalidArgumentException('邮件主题或正文为空或过长。');preg_match_all('/\{([a-z_]+)\}/',$value,$matches);foreach($matches[1] as $name)if(!in_array($name,['callsign','station','site_name','schedule','planned_date','qso_date','owner_email'],true))throw new InvalidArgumentException('不支持的模板变量：'.$name);}
    foreach(['zh','en','ja','fr','ru'] as $lang)if(preg_match('/[\r\n\x00-\x1F]/',$data['subject_'.$lang])||str_contains($data['body_'.$lang],"\0"))throw new InvalidArgumentException('邮件模板包含无效控制字符。');
    $data=site_mail_templates($data,true);
    $pdo->beginTransaction();try{$s=$pdo->prepare('INSERT INTO qsl_reply_mail_templates(language,subject,body) VALUES(?,?,?) ON DUPLICATE KEY UPDATE subject=VALUES(subject),body=VALUES(body)');foreach(['zh','en','ja','fr','ru'] as $lang)$s->execute([$lang,$data['subject_'.$lang],$data['body_'.$lang]]);mail_template_bilingual_save($pdo,'receipt',$data['bilingual']);mail_option_enabled_save($pdo,'receipt',$data['enabled']??true);$pdo->commit();}catch(Throwable $e){$pdo->rollBack();throw $e;}
}
function reply_mail_schedule(string $language,string $date): string {
    $pending=['zh'=>'具体寄出日期尚未确定。','en'=>'The mailing date has not yet been set.','ja'=>'発送日はまだ決まっていません。','fr'=>"La date d'envoi n'est pas encore fixée.",'ru'=>'Дата отправки пока не определена.'];
    $planned=['zh'=>'计划寄出日期：{date}。如有变动，将以实际安排为准。','en'=>'Planned mailing date: {date}. This date may change.','ja'=>'発送予定日：{date}。予定は変更になる場合があります。','fr'=>"Date d'envoi prévue : {date}. Cette date peut changer.",'ru'=>'Планируемая дата отправки: {date}. Дата может измениться.'];
    return $date===''?($pending[$language]??$pending['en']):strtr($planned[$language]??$planned['en'],['{date}'=>$date]);
}
function reply_input(array $input): array {
    $replied=$input['replied']??null;$scheduled=$input['scheduled']??false;$send=$input['send_notice']??false;
    if(($replied!==null&&!is_bool($replied))||!is_bool($scheduled)||!is_bool($send))throw new InvalidArgumentException('请确认回卡及邮件选项。');
    if($scheduled&&$replied!==false)throw new InvalidArgumentException('只有尚未回卡的记录可以排期。');
    $out=['replied'=>$replied,'scheduled'=>$scheduled,'send_notice'=>$send];
    foreach(['recipient_name'=>128,'address'=>2000,'email'=>254,'notes'=>2000,'planned_date'=>10,'dispatched_date'=>10] as $name=>$limit){$value=$input[$name]??'';if(!is_string($value)||mb_strlen($value)>$limit||str_contains($value,"\0"))throw new InvalidArgumentException('回卡资料格式无效：'.$name);$out[$name]=trim($value);}
    if($out['email']!==''&&!filter_var($out['email'],FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('邮箱格式不正确。');
    foreach(['planned_date','dispatched_date'] as $field)if($out[$field]!==''){$date=DateTimeImmutable::createFromFormat('!Y-m-d',$out[$field]);if(!$date||$date->format('Y-m-d')!==$out[$field]||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$out[$field])||$out[$field]<'1900-01-01')throw new InvalidArgumentException('回卡日期无效。');}
    if($out['dispatched_date']!==''&&($replied!==true||$out['dispatched_date']>date('Y-m-d')))throw new InvalidArgumentException('实际寄出日期不能晚于今天，且仅在已回卡时填写。');
    if($send&&(!$scheduled||$out['email']===''))throw new InvalidArgumentException('发送妥收邮件需要选择回卡排期并填写对方邮箱。');
    $revision=filter_var($input['revision']??0,FILTER_VALIDATE_INT);if($revision===false||$revision<0)throw new InvalidArgumentException('回卡记录版本无效。');$out['revision']=$revision;return $out;
}
function reply_public(array $row): array {
    foreach(['notice_body','notice_subject','notice_email','remote_source'] as $key)unset($row[$key]);
    foreach(['id','station_id','revision','notice_attempts'] as $key)$row[$key]=(int)$row[$key];$row['qso_id']=$row['qso_id']===null?null:(int)$row['qso_id'];if(array_key_exists('bundle_of',$row))$row['bundle_of']=$row['bundle_of']===null?null:(int)$row['bundle_of'];
    $row['received']=(bool)$row['received'];$row['replied']=$row['replied']===null?null:(bool)$row['replied'];$row['scheduled']=(bool)$row['scheduled'];return $row;
}
function reply_get(PDO $pdo,string $source,int $qsoId): ?array {
    $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE source=? AND qso_id=?');$s->execute([$source,$qsoId]);$row=$s->fetch();return $row?reply_public($row):null;
}
/** Saves the reply plan of a log QSO (logbook_row; $qso['_plan_id']: the plan to update). $input null: only the received flag. */
function reply_save(PDO $pdo,array $qso,bool $received,?array $input): ?int {
    $source=$remoteSource=qso_log_key($pdo);
    $s=isset($qso['_plan_id'])?$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=? AND source=? FOR UPDATE'):$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE source=? AND qso_id=? FOR UPDATE');$lookup=isset($qso['_plan_id'])?[$qso['_plan_id'],$source]:[$source,$qso['qso_id']];$s->execute($lookup);$old=$s->fetch();
    if($old&&($old['remote_source']!==$remoteSource||strcasecmp($old['call_sign'],$qso['call_sign'])!==0||$old['qso_time']!==$qso['time_on']||(int)$old['station_id']!==(int)$qso['station_id']))throw new InvalidArgumentException('回卡排期与当前 QSO 来源或身份不一致，请核对后再保存。');
    if($input===null){if($old)$pdo->prepare("UPDATE qsl_reply_plans SET received=?,notice_status=IF(?=0 AND notice_status='pending','none',notice_status),revision=revision+1 WHERE id=? AND received<>?")->execute([(int)$received,(int)$received,$old['id'],(int)$received]);return $old?(int)$old['id']:null;}
    if(!reply_allowed())throw new InvalidArgumentException('当前账号没有卡片寄送权限。');
    // a QSO mailed in another request's envelope follows that request (request-bundles.php)
    if($old&&!empty($old['bundle_of']))throw new ReplyPlanConflict('该 QSO 已并入另一申请一并寄出，请在卡片寄送页打开那条申请。');
    $data=reply_input($input);
    if($old&&$old['approval']!=='approved'&&($data['scheduled']||$data['replied']))throw new InvalidArgumentException('请先同意这条 QSL 申请，再安排回卡。');
    if($data['revision']!==(int)($old['revision']??0))throw new ReplyPlanConflict('回卡资料已在其他页面更新，请刷新后重试。');
    if($data['send_notice']&&(!$received||!reply_mail_allowed()))throw new InvalidArgumentException('请先确认已收妥，并启用邮件服务及邮件通知权限。');
    if($data['send_notice']&&!mail_option_enabled($pdo,'receipt',false))throw new InvalidArgumentException('妥收与回卡通知邮件已在邮件模板中关闭。');
    if(!$old&&!$received)return null;
    $details=[(int)$received,$data['replied']===null?null:(int)$data['replied'],(int)$data['scheduled'],$data['planned_date']?:null,$data['recipient_name'],$data['address'],$data['email'],$data['notes'],$data['dispatched_date']?:null];
    if($old){$pdo->prepare('UPDATE qsl_reply_plans SET received=?,replied=?,scheduled=?,planned_date=?,recipient_name=?,address=?,email=?,notes=?,dispatched_date=?,revision=revision+1 WHERE id=?')->execute(array_merge($details,[$old['id']]));$id=(int)$old['id'];}
    else{$pdo->prepare("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,received,replied,scheduled,planned_date,recipient_name,address,email,notes,dispatched_date,band,mode,notice_body) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'')")->execute(array_merge([$source,$remoteSource,$qso['qso_id'],$qso['call_sign'],$qso['time_on'],$qso['station_id']],$details,[$qso['band']??'',logbook_mode($qso)]));$id=(int)$pdo->lastInsertId();}
    $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);$saved=$s->fetch();
    $pdo->prepare("UPDATE qsl_reply_plans SET sync_status=?,sync_error='' WHERE id=?")->execute([($data['scheduled']||$data['replied'])?'pending':'none',$id]);
    if(!$received||!$data['scheduled'])$pdo->prepare("UPDATE qsl_reply_plans SET notice_status='none' WHERE id=? AND notice_status='pending'")->execute([$id]);
    if($data['send_notice']&&$saved['notice_status']==='none'){
        $lang=$saved['address_source']==='request'&&in_array($saved['notice_language'],['zh','en','ja','fr','ru'],true)?$saved['notice_language']:notification_language($qso['call_sign']);$templates=reply_templates($pdo);$config=app_config();
        $schedule=reply_mail_schedule($lang,$data['planned_date']);
        $values=['{callsign}'=>$qso['call_sign'],'{station}'=>(station_names($pdo)[(int)$qso['station_id']]??'')?:(station_callsign($pdo)?:(trim((string)($config['app']['admin_username']??''))?:'QSL')),'{site_name}'=>$config['app']['site_name']??'QSL','{schedule}'=>$schedule,'{planned_date}'=>$data['planned_date'],'{qso_date}'=>$qso['time_on'],'{owner_email}'=>site_mail_owner_email()];
        $subject=preg_replace('/[\r\n]+/',' ',strtr($templates['subject_'.$lang],$values));$body=site_mail_template_body($templates,$lang,$values,['{schedule}'=>reply_mail_schedule(site_mail_secondary_language($lang),$data['planned_date'])]);
        $pdo->prepare("UPDATE qsl_reply_plans SET notice_status='pending',notice_email=?,notice_language=?,notice_subject=?,notice_body=?,notice_error='' WHERE id=? AND notice_status='none'")->execute([$data['email'],$lang,$subject,$body,$id]);
    }
    return $id;
}
function reply_dispatch(PDO $pdo,int $id,?callable $sender=null): void {
    if(!reply_mail_allowed()||!mail_option_enabled($pdo,'receipt',false))return;
    $s=$pdo->prepare("UPDATE qsl_reply_plans SET notice_status='sending',notice_attempts=notice_attempts+1,notice_attempted_at=UTC_TIMESTAMP(),notice_error='' WHERE id=? AND notice_status='pending' AND received=1 AND replied=0 AND scheduled=1 AND approval='approved'");$s->execute([$id]);if($s->rowCount()!==1)return;
    $s=$pdo->prepare('SELECT notice_email AS email,notice_language AS language,notice_subject AS subject,notice_body AS body FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);$notice=$s->fetch();
    try{($sender??'notification_transport')($notice);$status='sent';$error='';}catch(NotificationConnectionException $e){$status='failed';$error='邮件连接或认证失败，未提交邮件。';}catch(Throwable $e){$status='unknown';$error='发送结果不确定，请核查收件箱或邮件服务日志后再重试。';}
    $pdo->prepare("UPDATE qsl_reply_plans SET notice_status=?,notice_error=?,notice_sent_at=IF(?='sent',UTC_TIMESTAMP(),NULL) WHERE id=? AND notice_status='sending'")->execute([$status,$error,$status,$id]);
}
// After the response: the plan's mark in the log (reply-sync.php), then the receipt mail (now or when due).
function reply_dispatch_after_response(PDO $pdo,int $id): void {
    register_shutdown_function(static function()use($pdo,$id){if(function_exists('fastcgi_finish_request'))fastcgi_finish_request();try{require_once __DIR__.'/reply-sync.php';{reply_sync($pdo,$id);
            // the other QSOs of its envelope (request-bundles.php), queued once the envelope is mailed
            $members=$pdo->prepare("SELECT id FROM qsl_reply_plans WHERE bundle_of=? AND sync_status='pending' ORDER BY id");$members->execute([$id]);foreach($members->fetchAll(PDO::FETCH_COLUMN) as $member)reply_sync($pdo,(int)$member);}
        // a delay set in Mail templates: queued once, sent when due (visitor-mails.php)
        require_once __DIR__.'/visitor-mails.php';
        if(visitor_mail_delay($pdo,'receipt')>0){$s=$pdo->prepare('SELECT notice_status FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);if($s->fetchColumn()==='pending')visitor_mail_schedule($pdo,'receipt','plan:'.$id);return;}
        reply_dispatch($pdo,$id);}catch(Throwable $e){error_log('QSL receipt notice or request sync requires review');}});
}
