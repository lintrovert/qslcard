<?php
declare(strict_types=1);
// Request e-mails (request-mails.php) and the footer every mail gets (mail-content.php): five languages; the owner's
// new-request mail (type, QSOs, route, Eyeball mailing details, e-mail, message, review link); the applicant's
// "request received" mail (never says approved; Eyeball note only when the station waits for the card; one mail for
// several QSOs; at most once per request; a failed send can be retried); the automatic-mail line and the
// "<station> QSL卡片管理系统 · Powered By NPCTeam" signature once, NPCTeam linking to the site (HTML mail, text part keeps the address). Isolated DB only.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$GLOBALS['test_config'] = ['app' => ['site_name' => 'Test QSL', 'admin_email' => 'owner@example.test'], 'mail' => ['enabled' => true]];
function app_config(): array { return $GLOBALS['test_config']; }
require __DIR__ . '/../backend/lib/request-mails.php';
require __DIR__ . '/../backend/lib/oqrs.php';
require __DIR__ . '/log-fixture.php';

$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$name = 'qsl_reqmail_' . bin2hex(random_bytes(5));
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
register_shutdown_function(static function () use ($admin, $name): void { $admin->exec("DROP DATABASE IF EXISTS `$name`"); });
$pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function db(): PDO { return $GLOBALS['pdo']; }
foreach (['stations.sql', 'qso-log.sql', 'reply-plans.sql', 'request-options.sql'] as $file) $pdo->exec(file_get_contents(__DIR__ . '/../database/' . $file));
fixture_station($pdo, 1, 'BA1TEST');

// ---- footer and signature on every mail
check(site_mail_station() === 'BA1TEST', 'Station call sign');
foreach (['zh' => 'BA1TEST QSL卡片管理系统', 'en' => 'BA1TEST QSL Card Management System', 'ja' => 'BA1TEST QSLカード管理システム', 'fr' => 'BA1TEST Système de gestion des cartes QSL', 'ru' => 'BA1TEST Система управления QSL-карточками'] as $lang => $name) {
    $text = site_mail_finish('Body', $lang);
    check(str_ends_with($text, site_mail_footer($lang) . "\n\n" . $name . ' · Powered By NPCTeam - https://www.npcteam.com'), "Footer + signature ($lang): $text");
    check(site_mail_finish($text, $lang) === $text, "Signature added once ($lang)");
    check(str_ends_with(site_mail_finish('Body', $lang, 'bv2xyz'), 'BV2XYZ ' . site_mail_system_name($lang) . ' · Powered By NPCTeam - https://www.npcteam.com'), "Another account's call sign when given ($lang)");
}
$fake = new class { public string $Body = ''; public string $AltBody = ''; public ?bool $html = null; public function isHTML(bool $on): void { $this->html = $on; } };
site_mail_apply($fake, 'Hi', 'ja');
check($fake->html === true && str_ends_with($fake->AltBody, 'BA1TEST QSLカード管理システム · Powered By NPCTeam - https://www.npcteam.com') && str_contains($fake->Body, 'BA1TEST QSLカード管理システム · Powered By <a href="https://www.npcteam.com">NPCTeam</a>') && !str_contains($fake->Body, '(https'), 'HTML mail: NPCTeam is the link; text part keeps the address');
$html = site_mail_html(site_mail_finish("Line <b>1</b>\nSee https://qsl.example/x?a=1&b=2", 'en'));
check(str_contains($html, '&lt;b&gt;1&lt;/b&gt;<br>') && str_contains($html, '<a href="https://qsl.example/x?a=1&amp;b=2">') && substr_count($html, 'npcteam.com') === 1, 'HTML part: text escaped, addresses linked: ' . $html);

// ---- owner's new-request mail (details per type)
$_SERVER['HTTP_HOST'] = 'qsl.example';
$qso = ['kind' => 'qso', 'callsign' => 'JA1AAA', 'route' => 'B', 'email' => 'ja1@example.test', 'message' => 'Thanks!', 'qsos' => [['time' => '2026-05-01 08:44:00', 'band' => '20m', 'mode' => 'FT8'], ['time' => '2026-06-01 23:30', 'band' => '15m', 'mode' => 'ssb']]];
$d = request_mail_details($qso, 'zh', true);
check($d === "类型：QSO 卡\n通联：2026-05-01 08:44 UTC · 20m FT8\n通联：2026-06-01 23:30 UTC · 15m SSB\n寄送方式：卡片局\n邮箱：ja1@example.test\n留言：Thanks!", 'Owner details zh: ' . $d);
check(str_starts_with(request_mail_details($qso, 'en', true), "Type: QSO card\nQSO: 2026-05-01 08:44 UTC · 20m FT8"), 'Owner details en');
$eye = ['kind' => 'eyeball', 'callsign' => 'BV2XYZ', 'route' => 'D', 'sent' => ['method' => 'express', 'courier' => 'sf', 'tracking' => 'SF123456']];
check(str_contains(request_mail_details($eye, 'zh', true), '对方寄卡：快递：顺丰速运，单号 SF123456') && str_contains(request_mail_details($eye, 'en', true), 'Their card: Courier: SF Express, tracking number SF123456'), 'Eyeball details with courier');
check(str_contains(request_mail_details(['kind' => 'eyeball', 'sent' => ['method' => 'letter']], 'fr', true), 'Lettre ordinaire'), 'Eyeball letter fr');
check(str_contains(request_mail_details(['kind' => 'eqsl', 'route' => 'E', 'reply_route' => 'D'], 'ru', true), 'Бумажная карточка обратно: Прямой почтой'), 'eQSL reply route ru');
require_once __DIR__ . '/../backend/lib/mail-templates.php';
// replies: applicant mails say a reply reaches the station; the owner's alert tells how to reach the applicant
foreach (REQUEST_MAIL_LANGUAGES as $lang) {
    foreach (['request_received', 'eyeball_received'] as $kind) check(str_ends_with(mail_template_defaults($kind)['body_' . $lang], site_mail_visitor_footer($lang)) && !preg_match('/台站主人|station owner/u', mail_template_defaults($kind)['body_' . $lang]), "Visitor footer with {owner_email} ($kind, $lang)");
    check(str_contains(mail_template_defaults('request_new')['body_' . $lang], '{reply_hint}') && str_contains(request_mail_reply_hint($lang), '{email}'), "Reply-to-applicant note ($lang)");
}
foreach (REQUEST_MAIL_LANGUAGES as $lang) {
    $w = request_mail_words($lang);
    foreach (['eyeball_note', 'kind_qso', 'kind_manual', 'kind_eqsl', 'kind_eyeball', 'route_D', 'route_B', 'sent_letter', 'sent_registered', 'sent_express', 'sent_none'] as $k) check(trim($w[$k] ?? '') !== '', "Text $k ($lang)");
    foreach (['request_received', 'eyeball_received'] as $kind) { $d = mail_template_defaults($kind);
        check(!preg_match('/审核通过|approved|承認|approuvée|одобрен/iu', $d['subject_' . $lang] . $d['body_' . $lang] . $w['eyeball_note']), "Applicant mail never says approved ($kind, $lang)"); }
}

// ---- database part: owner recipient, applicant mails
{
    require_once __DIR__ . '/../backend/lib/schema.php';
    $pdo->exec(file_get_contents(__DIR__ . '/../database/mail-template-options.sql'));
    foreach (['request_mail_at', 'eyeball_requires_card', 'mail_enabled', 'mail_texts'] as $column) { [$table, $definition] = qsl_platform_columns()[$column]; $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition"); }
    check(in_array('request_mail_at', array_column($pdo->query('SHOW COLUMNS FROM qsl_reply_plans')->fetchAll(), 'Field'), true), 'Column added');
    // no admin account (token mode): the owner alert is not sent
    check(request_mail_owner_message($pdo, $qso) === null, 'No verified admin e-mail: no owner alert');
    $plan = static function (array $p) use ($pdo): int {
        $p += ['source' => 's', 'remote_source' => 'r', 'qso_id' => null, 'call_sign' => 'JA1AAA', 'qso_time' => '2026-05-01 08:44:00', 'station_id' => 1, 'origin' => 'request', 'approval' => 'approved', 'band' => '20m', 'mode' => 'FT8', 'qsl_route' => 'B', 'address' => '', 'email' => 'ja1@example.test', 'notes' => '', 'notice_language' => 'ja', 'notice_body' => ''];
        $pdo->prepare('INSERT INTO qsl_reply_plans (' . implode(',', array_keys($p)) . ') VALUES (' . implode(',', array_fill(0, count($p), '?')) . ')')->execute(array_values($p));
        return (int) $pdo->lastInsertId();
    };
    $a = $plan([]); $b = $plan(['qso_time' => '2026-06-01 23:30:00', 'band' => '15m', 'mode' => 'SSB', 'qso_id' => 12]);
    $pending = $plan(['approval' => 'pending', 'call_sign' => 'K1ABC', 'email' => 'k1@example.test']);
    $noMail = $plan(['email' => '', 'call_sign' => 'DL1XX']);
    $eyeball = $plan(['origin' => 'eyeball', 'call_sign' => 'BV2XYZ', 'email' => 'bv@example.test', 'qsl_route' => 'D', 'band' => '', 'mode' => '', 'notice_language' => 'zh', 'notes' => "Eyeball：对方已寄出卡片（快递：顺丰速运，单号 SF123456）\n73"]);
    $sent = []; $sender = static function (array $m) use (&$sent) { $sent[] = $m; };
    // mails to the applicant are off until the owner switches them on (by default only the shipping notice is sent)
    check(!mail_template_enabled($pdo, 'request_received') && !mail_template_enabled($pdo, 'eyeball_received'), 'Applicant mails off by default');
    check(request_mail_applicants($pdo, [$plan(['call_sign' => 'JR1OFF', 'email' => 'off@example.test'])], $sender) === 0 && $sent === [], 'Default: nothing sent to the applicant');
    mail_template_switch_save($pdo, 'request_received', true); mail_template_switch_save($pdo, 'eyeball_received', true);
    check(request_mail_applicants($pdo, [$a, $b, $pending, $noMail], $sender) === 1 && count($sent) === 1, 'Two QSOs of one applicant: one mail; pending and no-e-mail requests skipped');
    $m = $sent[0];
    check($m['to'] === 'ja1@example.test' && $m['language'] === 'ja' && $m['subject'] === 'BA1TEST は QSL カード申請を受け付けました', 'Applicant mail in the chosen language: ' . json_encode($m, JSON_UNESCAPED_UNICODE));
    check(str_contains($m['body'], "JA1AAA 様") && str_contains($m['body'], '交信：2026-05-01 08:44 UTC · 20m FT8') && str_contains($m['body'], '交信：2026-06-01 23:30 UTC · 15m SSB') && str_contains($m['body'], '発送方法：ビューロー') && !str_contains($m['body'], 'ja1@example.test') && str_contains($m['body'], "BA1TEST\nTest QSL") && str_ends_with($m['body'], strtr(site_mail_visitor_footer('ja'), ['{owner_email}' => 'owner@example.test'])) && ($m['reply_to'] ?? '') === 'owner@example.test', 'Applicant body: ' . $m['body']);
    check(request_mail_applicants($pdo, [$a, $b], $sender) === 0 && count($sent) === 1, 'At most once per request');
    request_mail_applicants($pdo, [$eyeball], $sender);
    check(str_contains($sent[1]['body'], "\n\n本站收到您寄出的卡片后，会安排寄出我们的 Eyeball 卡。\n\n") && str_starts_with($sent[1]['subject'], 'BA1TEST 已收到您的 Eyeball 卡申请') && str_contains($sent[1]['body'], '对方寄卡：快递：顺丰速运，单号 SF123456') && str_contains($sent[1]['body'], '感谢您的 Eyeball 卡交换') && !str_contains($sent[1]['body'], '感谢与你的通联'), 'Eyeball applicant mail: ' . $sent[1]['body']);
    // station mails first: no "after your card arrives" note
    $pdo->exec('INSERT INTO qsl_request_options (id,eqsl_enabled,eqsl_notice,eyeball_requires_card) VALUES (1,0,\'\',0)');
    $eye2 = $plan(['origin' => 'eyeball', 'call_sign' => 'BV3AAA', 'email' => 'bv3@example.test', 'qsl_route' => 'D', 'band' => '', 'mode' => '', 'notice_language' => 'en', 'notes' => 'Eyeball：对方尚未寄卡']);
    request_mail_applicants($pdo, [$eye2], $sender);
    check(!str_contains($sent[2]['body'], 'once your card has arrived') && str_contains($sent[2]['body'], 'Their card: Not mailed yet'), 'Mail-first Eyeball: no note');
    // a failed send can be retried
    $c = $plan(['call_sign' => 'VK2AA', 'email' => 'vk@example.test', 'notice_language' => 'en']);
    request_mail_applicants($pdo, [$c], static function () { throw new RuntimeException('smtp down'); });
    check($pdo->query("SELECT request_mail_at FROM qsl_reply_plans WHERE id=$c")->fetchColumn() === null && request_mail_applicants($pdo, [$c], $sender) === 1, 'Failed send released for retry');
    // switched off in the mail templates: nothing sent (and not sent later either)
    mail_template_switch_save($pdo, 'request_received', false);
    check(request_mail_applicants($pdo, [$plan(['call_sign' => 'JH1XX', 'email' => 'jh@example.test'])], $sender) === 0, 'Switched off: nothing sent');
    mail_template_switch_save($pdo, 'request_received', true);
    // an edited template is used
    $edited = mail_template_settings($pdo, 'request_received'); $edited['subject_en'] = 'Got it, {callsign}'; mail_template_save($pdo, 'request_received', $edited);
    request_mail_applicants($pdo, [$plan(['call_sign' => 'G4AAA', 'email' => 'g4@example.test', 'notice_language' => 'en'])], $sender);
    check(end($sent)['subject'] === 'Got it, G4AAA', 'Edited template used');
    $GLOBALS['test_config']['mail']['enabled'] = false;
    check(request_mail_applicants($pdo, [$plan(['call_sign' => 'W1AW', 'email' => 'w1@example.test'])], $sender) === 0, 'Mail disabled: nothing sent');
    echo "PASS: request e-mails in five languages (owner: new request with type, QSOs, route, Eyeball mailing details, e-mail, message, review link; applicant: request received, never approved, Eyeball note only when waiting for the card, one mail for several QSOs, once per request, retry after a failure); footer + station / Powered By NPCTeam signature once on every mail (plain text). Isolated database only.\n";
}
