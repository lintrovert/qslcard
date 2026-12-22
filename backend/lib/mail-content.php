<?php
declare(strict_types=1);

// ---- The automatic-mail line at the end of every body (kept in the editable templates), in two forms:
//  - system mails (codes, password reset, test mail) and mails to station owners: "reply directly to this e-mail"
//    (no owner Reply-To: a reply reaches the sending mailbox, which the site's administrator checks);
//  - mails to visitors (shipping and receipt / reply notices, "request received"): "reply to {owner_email}", the
//    station owner's e-mail, which is also those mails' Reply-To.
function site_mail_footer(string $language='zh'): string {
    return ['zh'=>'这是一封系统自动发送邮件，如有查询请直接回复邮件。','en'=>'This is an automatically generated email. If you have any questions, please reply directly to this email.','ja'=>'このメールはシステムにより自動送信されています。お問い合わせは、このメールに直接ご返信ください。','fr'=>'Ce message est envoyé automatiquement. Pour toute question, veuillez répondre directement à cet e-mail.','ru'=>'Это письмо отправлено автоматически. Если у вас есть вопросы, ответьте непосредственно на это письмо.'][$language]??site_mail_footer('zh');
}

function site_mail_visitor_footer(string $language='zh'): string {
    return ['zh'=>'这是一封系统自动发送邮件，如有查询请回复 {owner_email}。','en'=>'This is an automatically generated email. If you have any questions, please reply to {owner_email}.','ja'=>'このメールはシステムにより自動送信されています。お問い合わせは {owner_email} までご返信ください。','fr'=>'Ce message est envoyé automatiquement. Pour toute question, veuillez répondre à {owner_email}.','ru'=>'Это письмо отправлено автоматически. Если у вас есть вопросы, напишите на {owner_email}.'][$language]??site_mail_visitor_footer('zh');
}

/** The visitor footers with the address filled in (any address), for recognising finished bodies. */
function site_mail_visitor_footer_patterns(): array {
    $out=[];foreach(['zh','en','ja','fr','ru'] as $lang){$p=explode('{owner_email}',site_mail_visitor_footer($lang));$out[]='/'.preg_quote($p[0],'/').'[^\s]+@[^\s]+?'.preg_quote($p[1],'/').'$/u';}
    return $out;
}

function site_mail_strip_footer(string $body): string {
    // earlier wordings of the line too, so saved templates switch to the current one
    $footers=['这是系统自动发送邮件，如有查询请直接回复邮件。','这是一封系统自动发送邮件，如有查询请直接回复邮件','这是系统自动发送邮件，如有查询请直接回复邮件','This is an automated email. If you have any questions, please reply directly to this email.',
        '这是一封系统自动发送邮件，如有查询请回复台站主人的邮件。','This is an automatically generated email. If you have any questions, please reply to the station owner’s email.','このメールはシステムにより自動送信されています。お問い合わせは、局のオーナーのメールへご返信ください。','Ce message est envoyé automatiquement. Pour toute question, veuillez répondre à l’e-mail du propriétaire de la station.','Это письмо отправлено автоматически. Если у вас есть вопросы, ответьте на письмо владельца станции.'];
    foreach(['zh','en','ja','fr','ru'] as $lang){$footers[]=site_mail_footer($lang);$footers[]=site_mail_visitor_footer($lang);}
    $body=rtrim($body);
    do {
        $removed=false;
        foreach($footers as $footer)if(str_ends_with($body,$footer)){$body=rtrim(substr($body,0,-strlen($footer)));$removed=true;break;}
        if(!$removed)foreach(site_mail_visitor_footer_patterns() as $pattern)if(preg_match($pattern,$body,$m,PREG_OFFSET_CAPTURE)){$body=rtrim(substr($body,0,$m[0][1]));$removed=true;break;}
    } while($removed);
    return $body;
}

/** Whether a body already ends with an automatic-mail line (either form, the visitor one with its address filled in). */
function site_mail_has_footer(string $body): bool {
    $body=rtrim($body);
    foreach(['zh','en','ja','fr','ru'] as $lang)if(str_ends_with($body,site_mail_footer($lang))||str_ends_with($body,site_mail_visitor_footer($lang)))return true;
    foreach(site_mail_visitor_footer_patterns() as $pattern)if(preg_match($pattern,$body))return true;
    return false;
}

function site_mail_secondary_language(string $language): string {return $language==='zh'?'en':'zh';}

/** Template bodies with the automatic-mail line at the end ($visitor: the "reply to {owner_email}" form). */
function site_mail_templates(array $templates,bool $visitor=false): array {
    foreach(['zh','en','ja','fr','ru'] as $language){
        $key='body_'.$language;
        if(isset($templates[$key]))$templates[$key]=site_mail_strip_footer($templates[$key])."\n\n".($visitor?site_mail_visitor_footer($language):site_mail_footer($language));
    }
    if($visitor)$templates['visitor']=true;
    return $templates;
}

/**
 * A body with its automatic-mail line. $visitor null (when sending): a body that already has a line keeps it, others
 * get the system line; true / false: the line is replaced by that form.
 */
function site_mail_body(string $body,string $language='zh',?bool $visitor=null): string {
    if($visitor===null){if(site_mail_has_footer($body))return rtrim($body);$visitor=false;}
    return site_mail_strip_footer($body)."\n\n".($visitor?site_mail_visitor_footer($language):site_mail_footer($language));
}

/** The station owner's e-mail (where visitors' replies go): the account's admin e-mail, else the sending address. */
function site_mail_owner_email(): string {
    $config=function_exists('app_config')?app_config():[];$email=(string)($config['app']['admin_email']??'');
    try{if(!empty($config['app']['admin_password_hash'])&&function_exists('admin_account')&&function_exists('db'))$email=(string)admin_account(db(),$config['app'])['email'];}catch(Throwable $e){}
    if(filter_var($email,FILTER_VALIDATE_EMAIL))return $email;
    $from=(string)($config['mail']['from_address']??'');return filter_var($from,FILTER_VALIDATE_EMAIL)?$from:'';
}

/** A reply to this message reaches $replyTo (a valid address) instead of the usual one; otherwise unchanged. */
function site_mail_reply_to(object $mail, ?string $replyTo): void {
    if ($replyTo === null || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) return;
    $mail->clearReplyTos(); $mail->addReplyTo($replyTo);
}

/** Renders a template body: the automatic-mail line first (its {owner_email} is then filled in like the others). */
function site_mail_template_body(array $templates,string $language,array $values,array $secondaryValues=[]): string {
    $visitor=!empty($templates['visitor']);
    if($visitor&&!isset($values['{owner_email}']))$values['{owner_email}']=site_mail_owner_email();
    // no owner address known: the usual "reply directly" line rather than "reply to" an empty address
    if($visitor&&($values['{owner_email}']??'')==='')$visitor=false;
    $body=strtr(site_mail_body($templates['body_'.$language],$language,$visitor),$values);
    if(empty($templates['bilingual']))return $body;
    $secondary=site_mail_secondary_language($language);
    $heading=$secondary==='en'?'English':'中文';
    $translation=strtr(site_mail_body($templates['body_'.$secondary],$secondary,$visitor),array_replace($values,$secondaryValues));
    return $body."\n\n--------------------\n".$heading."\n\n".$translation;
}

// ---- Every e-mail ends with the automatic-mail line (site_mail_footer, kept in the editable templates) and, added
// when it is sent, a signature: "<station call sign> QSL卡片管理系统 · Powered By NPCTeam", in the mail's language,
// where NPCTeam links to https://www.npcteam.com. Mails go out as HTML (the text escaped, line breaks kept, addresses
// as links) with the plain text as the alternative part; text-only mail apps show the address after NPCTeam.
const SITE_MAIL_POWERED_URL = 'https://www.npcteam.com';
const SITE_MAIL_POWERED_TEXT = 'Powered By NPCTeam - ' . SITE_MAIL_POWERED_URL;   // the signature's end in the text part

/** This account's call sign: a member's own, else the default station's ('' when unknown). */
function site_mail_callsign(): string {
    $call = trim((string) ($GLOBALS['platform_tenant']['callsign'] ?? ''));
    if ($call === '' && function_exists('db')) {
        require_once __DIR__ . '/stations.php';
        try { $call = station_callsign(db()); } catch (Throwable $error) { $call = ''; }
    }
    return strtoupper($call);
}

/** The station call sign the mail is from: this account's (member or site), else the site name. */
function site_mail_station(): string {
    $config = function_exists('app_config') ? app_config() : [];
    return site_mail_callsign() ?: trim((string) ($config['app']['site_name'] ?? 'QSL'));
}

/** Language of mails to this station (its own alerts, codes, test mail): its call sign's, Chinese without one. */
function site_mail_station_language(): string {
    $call = site_mail_callsign();
    if ($call === '') return 'zh';
    require_once __DIR__ . '/notification-language.php';
    return notification_language($call);
}

function site_mail_system_name(string $language): string {
    return ['zh'=>'QSL卡片管理系统','en'=>'QSL Card Management System','ja'=>'QSLカード管理システム','fr'=>'Système de gestion des cartes QSL','ru'=>'Система управления QSL-карточками'][$language] ?? 'QSL卡片管理系统';
}

/** Full address of a page on this site for mails (https + the host of the current request), else the bare path. */
function site_mail_url(string $path): string {
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    return preg_match('/^[A-Za-z0-9.-]+(?::\d{1,5})?$/D', $host) ? 'https://' . strtolower($host) . $path : $path;
}

/** "<station> QSL卡片管理系统 · Powered By NPCTeam" (what readers see; NPCTeam is the link). */
function site_mail_signature(string $language = 'zh', ?string $station = null): string {
    return trim(($station ?? site_mail_station()) . ' ' . site_mail_system_name($language)) . ' · Powered By NPCTeam';
}

/** Text part as sent: the automatic-mail line once, then the signature with the address once (finished bodies kept). */
/** $station: whose call sign signs the mail (default: this account's, site_mail_station). */
function site_mail_finish(string $body, string $language = 'zh', ?string $station = null): string {
    if (!in_array($language, ['zh','en','ja','fr','ru'], true)) $language = 'zh';
    if (str_contains($body, SITE_MAIL_POWERED_TEXT)) return rtrim($body);   // finished already
    return rtrim(site_mail_body($body, $language)) . "\n\n" . site_mail_signature($language, $station !== null && trim($station) !== '' ? strtoupper(trim($station)) : null) . ' - ' . SITE_MAIL_POWERED_URL;
}

/** HTML part from the finished text: escaped, line breaks kept, addresses as links, NPCTeam linking to its site. */
function site_mail_html(string $text): string {
    $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = str_replace(htmlspecialchars(SITE_MAIL_POWERED_TEXT, ENT_QUOTES, 'UTF-8'), "\x01", $html);
    $html = preg_replace('~https?://[^\s<>"\'）)]+~u', '<a href="$0">$0</a>', $html) ?? $html;
    $html = str_replace("\x01", 'Powered By <a href="' . SITE_MAIL_POWERED_URL . '">NPCTeam</a>', $html);
    return '<!doctype html><html><head><meta charset="utf-8"></head><body><div style="font-family:system-ui,-apple-system,\'Segoe UI\',\'PingFang SC\',\'Microsoft YaHei\',sans-serif;font-size:14px;line-height:1.6;color:#1a1f2b">'
        . nl2br($html, false) . '</div></body></html>';
}

/** Puts a body on a PHPMailer message: HTML (NPCTeam as a link) with the finished text as the plain alternative. */
function site_mail_apply(object $mail, string $body, string $language = 'zh', ?string $station = null): void {
    $text = site_mail_finish($body, $language, $station);
    $mail->isHTML(true);
    $mail->Body = site_mail_html($text);
    $mail->AltBody = $text;
}

function mail_template_bilingual(PDO $pdo,string $kind): bool {
    $s=$pdo->prepare('SELECT bilingual FROM qsl_mail_template_options WHERE kind=?');$s->execute([$kind]);return (bool)$s->fetchColumn();
}

/** On/off switch of a mail type kept with its options (NULL / no row / no column yet = $default). */
function mail_option_enabled(PDO $pdo,string $kind,bool $default=true): bool {
    try{$s=$pdo->prepare('SELECT mail_enabled FROM qsl_mail_template_options WHERE kind=?');$s->execute([$kind]);$v=$s->fetchColumn();}catch(Throwable $e){return $default;}
    return $v===false||$v===null?$default:(bool)$v;
}

function mail_option_enabled_save(PDO $pdo,string $kind,bool $enabled): void {
    $pdo->prepare('INSERT INTO qsl_mail_template_options(kind,bilingual,mail_enabled) VALUES(?,0,?) ON DUPLICATE KEY UPDATE mail_enabled=VALUES(mail_enabled)')->execute([$kind,(int)$enabled]);
}

function mail_template_bilingual_save(PDO $pdo,string $kind,bool $enabled): void {
    if(!in_array($kind,['shipping','receipt'],true))throw new InvalidArgumentException('邮件模板类型无效。');
    $pdo->prepare('INSERT INTO qsl_mail_template_options(kind,bilingual) VALUES(?,?) ON DUPLICATE KEY UPDATE bilingual=VALUES(bilingual)')->execute([$kind,(int)$enabled]);
}
