<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/notifications.php';
require __DIR__ . '/../../backend/lib/reply-plans.php';
require __DIR__ . '/../../backend/lib/mailer.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    $pdo = db();
    $kind=$_GET['kind']??'shipping';
    require_once __DIR__ . '/../../backend/lib/mail-templates.php';
    require_once __DIR__ . '/../../backend/lib/visitor-mails.php';
    // mails to the other station: their trigger point and delay (days, 0 = right away), saved with any of the forms
    $visitorMail = static function () use ($pdo, $kind): ?array { return visitor_mail_known($kind) ? ['node' => visitor_mail_kinds()[$kind]['node'], 'delay_days' => visitor_mail_delay($pdo, $kind), 'default_delay' => visitor_mail_kinds()[$kind]['delay']] : null; };
    if ($_SERVER['REQUEST_METHOD'] === 'PUT' && visitor_mail_known($kind)) {
        $peek = json_decode((string) file_get_contents('php://input'), true);
        if (is_array($peek) && array_key_exists('delay_days', $peek) && $peek['delay_days'] !== visitor_mail_delay($pdo, $kind)) {
            visitor_mail_delay_save($pdo, $kind, $peek['delay_days']);
            business_audit($pdo, 'visitor_mail_delay', 'template', $kind, ['kind' => $kind]);
        }
    }
    if(!in_array($kind,['shipping','receipt'],true)&&!mail_template_known($kind))throw new InvalidArgumentException('邮件模板类型无效。');
    // the same ending on every mail: the automatic-mail line (in each body) and the signature added when sent
    $signatures=[];foreach(MAIL_TEMPLATE_LANGUAGES as $language)$signatures[$language]=site_mail_signature($language);
    if(mail_template_known($kind)){
        if($_SERVER['REQUEST_METHOD']==='PUT'){$old=mail_template_settings($pdo,$kind);$saved=mail_template_save($pdo,$kind,array_merge($old,read_json()));business_audit($pdo,'template_'.$kind,'template',$kind,['fields'=>business_audit_changed($old,$saved)]);}
        elseif($_SERVER['REQUEST_METHOD']!=='GET')json_response(['error'=>'不支持的请求方法。'],405);
        $spec=mail_template_kinds()[$kind];$footers=[];foreach(MAIL_TEMPLATE_LANGUAGES as $language)$footers[$language]=site_mail_footer($language);
        json_response(['data'=>['settings'=>mail_template_settings($pdo,$kind),'defaults'=>mail_template_defaults($kind),'footers'=>$footers,'signatures'=>$signatures,'signature_station'=>site_mail_station(),
            'switchable'=>$spec['switchable'],'variables'=>array_map(null,array_keys($spec['variables']),array_values($spec['variables'])),'required'=>$spec['required'],
            'mail_ready'=>!empty(app_config()['mail']['enabled']),'from_address'=>app_config()['mail']['from_address']??'','visitor_mail'=>$visitorMail()]]);
    }
    if($kind==='receipt'){
        if($_SERVER['REQUEST_METHOD']==='PUT'){$oldTemplates=reply_templates($pdo);reply_templates_save($pdo,read_json());business_audit($pdo,'template_receipt','template','receipt',['fields'=>business_audit_changed($oldTemplates,reply_templates($pdo))]);}
        elseif($_SERVER['REQUEST_METHOD']!=='GET')json_response(['error'=>'不支持的请求方法。'],405);
        $footers=[];foreach(['zh','en','ja','fr','ru'] as $language)$footers[$language]=site_mail_footer($language);
        json_response(['data'=>['settings'=>reply_templates($pdo),'defaults'=>reply_defaults(),'footers'=>$footers,'signatures'=>$signatures,'signature_station'=>site_mail_station(),'switchable'=>true,'mail_ready'=>!empty(app_config()['mail']['enabled']),'from_address'=>app_config()['mail']['from_address']??'','visitor_mail'=>$visitorMail()]]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
        $oldSettings = notification_settings($pdo);
        $data = notification_validate_settings(array_merge($oldSettings, read_json()));
        $pdo->beginTransaction();
        business_audit($pdo, 'template_shipping', 'template', 'shipping', ['fields' => business_audit_changed($oldSettings, $data)]);
        $pdo->prepare('INSERT INTO qsl_notification_settings (id,enabled,subject_zh,body_zh,subject_en,body_en) VALUES (1,?,?,?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),subject_zh=VALUES(subject_zh),body_zh=VALUES(body_zh),subject_en=VALUES(subject_en),body_en=VALUES(body_en)')
            ->execute([(int) $data['enabled'], $data['subject_zh'], $data['body_zh'], $data['subject_en'], $data['body_en']]);
        foreach (['ja','fr','ru'] as $language) $pdo->prepare('INSERT INTO qsl_notification_translations (language,subject,body) VALUES (?,?,?) ON DUPLICATE KEY UPDATE subject=VALUES(subject),body=VALUES(body)')->execute([$language,$data['subject_'.$language],$data['body_'.$language]]);
        mail_template_bilingual_save($pdo,'shipping',$data['bilingual']);
        $pdo->commit();
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => '不支持的请求方法。'], 405);
    $footers=[];foreach(['zh','en','ja','fr','ru'] as $language)$footers[$language]=site_mail_footer($language);
    json_response(['data' => ['settings' => notification_settings($pdo), 'defaults' => notification_defaults(), 'footers'=>$footers, 'signatures'=>$signatures,'signature_station'=>site_mail_station(), 'switchable'=>true, 'mail_ready' => !empty(app_config()['mail']['enabled']), 'from_address' => app_config()['mail']['from_address'] ?? '', 'visitor_mail' => $visitorMail()]]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { json_response(['error' => '通知设置暂时无法读取或保存。'], 503); }
