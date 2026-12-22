<?php
declare(strict_types=1);
// Mail templates (mail-templates.php): every type has five languages of built-in texts using only its own variables
// (codes present where needed), the automatic-mail line at the end; saving checks unknown / missing variables, keeps
// switches only where allowed (sign-in and security codes are always sent), and the saved texts are what is sent;
// receipt alerts share their switch with Settings → Mail; the receipt / reply notice switch. Isolated database only.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$GLOBALS['test_config'] = ['app' => ['site_name' => 'Test QSL'], 'mail' => ['enabled' => true]];
function app_config(): array { return $GLOBALS['test_config']; }
require __DIR__ . '/../backend/lib/mail-templates.php';

// the automatic-mail line now says replies go to the station owner; saved bodies with the earlier line switch over
// system mails and mails to station owners: "reply directly"; mails to visitors: "reply to {owner_email}"
check(str_contains(site_mail_footer('zh'), '直接回复') && str_contains(site_mail_visitor_footer('zh'), '{owner_email}'), 'Two footer forms');
foreach (['request_new', 'receipt_alert', 'mail_test', 'email_verification', 'registration_code', 'password_reset', 'password_changed'] as $kind) foreach (MAIL_TEMPLATE_LANGUAGES as $lang) check(str_ends_with(mail_template_defaults($kind)['body_' . $lang], site_mail_footer($lang)), "$kind $lang: reply directly");
foreach (['zh' => '这是一封系统自动发送邮件，如有查询请回复台站主人的邮件。', 'en' => 'This is an automatically generated email. If you have any questions, please reply to the station owner’s email.'] as $lang => $old) {
    check(site_mail_body("Body\n\n" . $old, $lang, false) === "Body\n\n" . site_mail_footer($lang), "Briefly used footer replaced ($lang)");
}
$kinds = mail_template_kinds();
check(array_keys($kinds) === ['request_new', 'request_received', 'eyeball_received', 'card_mailed', 'receipt_reminder', 'receipt_alert', 'mail_test', 'email_verification', 'registration_code', 'password_reset', 'password_changed'], 'All mail types');
foreach ($kinds as $kind => $spec) {
    $d = mail_template_defaults($kind);
    foreach (MAIL_TEMPLATE_LANGUAGES as $lang) {
        $line = empty($spec['visitor']) ? site_mail_footer($lang) : site_mail_visitor_footer($lang);   // visitors: "reply to {owner_email}"
        check(trim($d['subject_' . $lang]) !== '' && str_ends_with($d['body_' . $lang], $line), "$kind $lang: text and automatic-mail line");
        preg_match_all('/\{([^{}]+)\}/', $d['subject_' . $lang] . $d['body_' . $lang], $m);
        foreach ($m[1] as $name) check(isset($spec['variables'][$name]), "$kind $lang: unknown variable {$name}");
        foreach ($spec['required'] as $name) check(str_contains($d['body_' . $lang], '{' . $name . '}'), "$kind $lang: needs {{$name}}");
    }
    mail_template_validate($kind, $d);   // the built-in texts pass the editor's checks
}
foreach (['email_verification', 'registration_code', 'password_reset', 'password_changed', 'mail_test'] as $kind) check(!$kinds[$kind]['switchable'], "$kind is always sent");
foreach (['request_new', 'request_received', 'eyeball_received', 'receipt_alert'] as $kind) check($kinds[$kind]['switchable'], "$kind has a switch");
$bad = mail_template_defaults('email_verification');
foreach ([['body_en' => 'No code here'], ['subject_ja' => "Two\nlines"], ['body_fr' => 'Hello {nobody} {code}'], ['body_zh' => '']] as $change) {
    try { mail_template_validate('email_verification', array_replace($bad, $change)); throw new LogicException('accepted ' . json_encode($change)); } catch (InvalidArgumentException $e) {}
}
check(mail_template_validate('email_verification', ['enabled' => false] + $bad)['enabled'] === true, 'Always-sent types cannot be switched off');

$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$name = 'qsl_mailtpl_' . bin2hex(random_bytes(5));
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    foreach (['mail-template-options.sql', 'receipt-alerts.sql', 'stations.sql', 'qso-log.sql'] as $file) $pdo->exec(file_get_contents(__DIR__ . '/../database/' . $file));
    require_once __DIR__ . '/log-fixture.php'; fixture_station($pdo, 1, 'BA1TEST');
    function db(): PDO { return $GLOBALS['pdo']; }
    // before the new columns exist (older installs until the schema check runs): built-in texts, nothing breaks
    check(mail_template_settings($pdo, 'request_new')['subject_zh'] === '[{station}] 新的换卡申请：{callsign}', 'Defaults without the new columns');
    check(mail_option_enabled($pdo, 'receipt') === true, 'Receipt notice on by default');
    require_once __DIR__ . '/../backend/lib/schema.php';
    foreach (['mail_enabled', 'mail_texts'] as $column) { [$table, $definition] = qsl_platform_columns()[$column]; $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition"); }
    // rendering: values filled in, the footer once, a switched-off type gives nothing
    $msg = mail_template_message($pdo, 'mail_test', 'fr', ['station' => 'BA1TEST', 'site_name' => 'Test QSL']);
    check($msg['subject'] === 'Test QSL - Test d’envoi' && substr_count($msg['body'], site_mail_footer('fr')) === 1, 'Mail test fr: ' . json_encode($msg, JSON_UNESCAPED_UNICODE));
    check(str_ends_with(site_mail_finish($msg['body'], 'fr'), 'BA1TEST Système de gestion des cartes QSL · Powered By NPCTeam - https://www.npcteam.com'), 'Same ending on every mail');
    $reg = mail_template_message($pdo, 'registration_code', 'zh', ['code' => 'ABCD-1234', 'site_name' => 'Test QSL']);
    check(str_contains($reg['body'], "注册验证码：\nABCD-1234") && str_contains($reg['body'], "--------------------\nEnglish") && str_contains($reg['body'], "Sign-up code:\nABCD-1234"), 'Sign-up code: Chinese with the English copy');
    // save: edited texts are used, the switch is kept
    $edit = mail_template_settings($pdo, 'request_new'); $edit['subject_en'] = 'New request from {callsign}'; $edit['enabled'] = false;
    $saved = mail_template_save($pdo, 'request_new', $edit);
    check($saved['subject_en'] === 'New request from {callsign}' && $saved['enabled'] === false && str_ends_with($saved['body_en'], site_mail_footer('en')), 'Saved and read back');
    check(mail_template_message($pdo, 'request_new', 'en', ['callsign' => 'K1ABC']) === null, 'Switched off: no mail');
    mail_template_switch_save($pdo, 'request_new', true);
    check(mail_template_message($pdo, 'request_new', 'en', ['callsign' => 'K1ABC', 'station' => 'BA1TEST', 'details' => 'x', 'url' => 'u', 'site_name' => 's'])['subject'] === 'New request from K1ABC', 'Edited subject sent');
    // receipt alerts: one switch, shared with Settings → Mail
    require_once __DIR__ . '/../backend/lib/receipt-alerts.php';
    receipt_alert_save($pdo, ['enabled' => true, 'include_message' => false]);
    check(mail_template_settings($pdo, 'receipt_alert')['enabled'] === true, 'Receipt alert switch read from Settings → Mail');
    $alert = mail_template_settings($pdo, 'receipt_alert'); $alert['enabled'] = false; mail_template_save($pdo, 'receipt_alert', $alert);
    check(receipt_alert_settings($pdo) === ['enabled' => false, 'include_message' => false], 'Template page switch is the Settings → Mail switch (message option kept)');
    $card = ['call_sign' => 'JA1AAA', 'record_no' => 'QSL-1', 'sent_date' => null, 'received_date' => '2026-11-18', 'visitor_message' => 'Thanks'];
    $a = receipt_alert_message($card, true, 'Test QSL', $pdo);
    check($a['language'] === 'zh' && $a['subject'] === '[Test QSL] 已签收：JA1AAA QSL-1' && str_contains($a['body'], "寄出日期：未记录\n签收日期：2026-11-18\n\n对方留言：\nThanks\n\n—— Test QSL"), 'Receipt alert from the template: ' . $a['body']);
    $b = receipt_alert_message($card + ['visitor_message' => ''], false, 'Test QSL', $pdo);
    check(str_contains(receipt_alert_message(['visitor_message' => ''] + $card, true, 'Test QSL', $pdo)['body'], "签收日期：2026-11-18\n\n—— Test QSL"), 'No message: layout unchanged');
    // receipt / reply notice switch
    mail_option_enabled_save($pdo, 'receipt', false);
    check(mail_option_enabled($pdo, 'receipt') === false, 'Receipt notice switched off');
    echo "PASS: mail templates — nine more types with five-language built-in texts (own variables only, codes where needed, automatic-mail line), editor checks, always-sent security mails, switches, edited texts used, same ending on every mail, sign-up code with English copy, receipt alerts sharing the Settings → Mail switch, receipt / reply notice switch. Isolated database only.\n";
} finally { try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); } catch (Throwable $ignored) {} }
