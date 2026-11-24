<?php
declare(strict_types=1);
// Mails to the other station (visitor-mails.php): all off by default, switch + delay per type, queued once and sent
// once when due (never repeated), the receipt reminder skipped once the card is confirmed, "card mailed" with the
// tracking line and the confirmation link, sending by hand even when switched off (logged, and the older per-type
// records kept in step), the overview for the card shipping page, and the Chinese "友台您好 / 您" wording. Isolated DB.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$GLOBALS['test_config'] = ['app' => ['site_name' => 'Test QSL', 'admin_email' => 'owner@example.test'], 'wavelog' => ['callsign' => 'BA1TEST'], 'mail' => ['enabled' => true], 'db' => ['database' => 'x']];
function app_config(): array { return $GLOBALS['test_config']; }
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/visitor-mails.php';
require __DIR__ . '/../backend/lib/notifications.php';
require __DIR__ . '/../backend/lib/reply-plans.php';
require __DIR__ . '/../backend/lib/request-mails.php';
require __DIR__ . '/../backend/lib/tracking.php';
$_SERVER['HTTP_HOST'] = 'qsl.example';
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$name = 'qsl_vmail_' . bin2hex(random_bytes(5));
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    ensure_qsl_schema($pdo, dirname(__DIR__));
    $sent = []; $sender = static function (array $m) use (&$sent) { $sent[] = $m; };

    // ---- defaults: every visitor mail off; delays 0, the reminder 30 days
    foreach (array_keys(visitor_mail_kinds()) as $kind) check(!visitor_mail_enabled($pdo, $kind), "$kind off by default");
    check(visitor_mail_delay($pdo, 'card_mailed') === 0 && visitor_mail_delay($pdo, 'receipt_reminder') === 30, 'Default delays');
    foreach ([[-1], [366], ['3'], [1.5]] as [$bad]) { try { visitor_mail_delay_save($pdo, 'card_mailed', $bad); throw new LogicException('accepted ' . json_encode($bad)); } catch (InvalidArgumentException $e) {} }
    try { visitor_mail_delay_save($pdo, 'receipt_reminder', 0); throw new LogicException('reminder 0 accepted'); } catch (InvalidArgumentException $e) {}

    // ---- Chinese wording: "{callsign}，友台您好！" and 您 in every mail to the other station
    foreach (['request_received', 'eyeball_received', 'card_mailed', 'receipt_reminder'] as $kind) { $zh = mail_template_defaults($kind)['body_zh']; check(str_starts_with($zh, '{callsign}，友台您好！') && !str_contains($zh, '你'), "$kind Chinese wording: " . mb_substr($zh, 0, 40)); }
    check(str_starts_with(notification_defaults()['body_zh'], '{callsign}，友台您好！') && !str_contains(notification_defaults()['body_zh'], '你') && notification_defaults()['enabled'] === false, 'Shipping notice: wording, off by default');
    check(str_starts_with(reply_defaults()['body_zh'], '{callsign}，友台您好！') && !str_contains(reply_defaults()['body_zh'], '你'), 'Receipt notice wording');

    // fixtures: a request (plan) with its card, mailed 40 days ago
    $pdo->exec("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,received,replied,scheduled,dispatched_date,address,email,notes,address_source,notice_language,notice_body,sync_status)
        VALUES('s','r',NULL,'JA1AAA','2026-01-01 00:00:00',1,'request','approved','20m','FT8','D',0,1,0,DATE(UTC_TIMESTAMP() - INTERVAL 40 DAY),'Tokyo','ja1@example.test','','request','zh','','none')");
    $plan = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO qsl_cards(record_no,call_sign,sent_date,address,incoming_card_received,status,public_token) VALUES('QSL-T-1','JA1AAA',DATE(UTC_TIMESTAMP() - INTERVAL 40 DAY),'Tokyo',0,'sent','" . str_repeat('a', 32) . "')");
    $card = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO qsl_reply_cards(plan_id,card_id) VALUES(?,?)')->execute([$plan, $card]);
    tracking_save($pdo, $card, ['carrier' => 'sf', 'tracking_no' => 'SF1234567890123']);
    $sentDate = (string) $pdo->query("SELECT sent_date FROM qsl_cards WHERE id=$card")->fetchColumn();

    // ---- switched off: nothing queued
    check(!visitor_mail_schedule($pdo, 'card_mailed', "card:$card") && (int) $pdo->query('SELECT COUNT(*) FROM qsl_mail_jobs')->fetchColumn() === 0, 'Off: nothing queued');

    // ---- on, no delay: queued, sent once when run, never repeated
    mail_template_switch_save($pdo, 'card_mailed', true);
    check(visitor_mail_schedule($pdo, 'card_mailed', "card:$card") && !visitor_mail_schedule($pdo, 'card_mailed', "card:$card"), 'Queued once per card');
    check(visitor_mail_run_due($pdo, 20, $sender) === 1 && count($sent) === 1 && visitor_mail_run_due($pdo, 20, $sender) === 0 && count($sent) === 1, 'Sent once, not again');
    $m = $sent[0];
    check($m['to'] === 'ja1@example.test' && $m['language'] === 'zh' && ($m['reply_to'] ?? '') === 'owner@example.test' && str_starts_with($m['body'], 'JA1AAA，友台您好！') && str_contains($m['body'], "已于 $sentDate 寄出") && str_contains($m['body'], 'SF1234567890123') && str_contains($m['body'], 'https://qsl.example/confirm?token=' . str_repeat('a', 32)), 'Card mailed: greeting, date, tracking, confirm link: ' . $m['body']);
    check((string) $pdo->query("SELECT status FROM qsl_mail_jobs WHERE kind='card_mailed'")->fetchColumn() === 'sent' && (int) $pdo->query("SELECT COUNT(*) FROM qsl_mail_log WHERE kind='card_mailed' AND status='sent' AND manual=0")->fetchColumn() === 1, 'Job sent, logged');

    // ---- with a delay: due later, counted from the mailing date for the reminder
    mail_template_switch_save($pdo, 'receipt_reminder', true); visitor_mail_delay_save($pdo, 'receipt_reminder', 60);
    visitor_mail_schedule($pdo, 'receipt_reminder', "card:$card", $sentDate);
    check(substr((string) $pdo->query("SELECT due_at FROM qsl_mail_jobs WHERE kind='receipt_reminder'")->fetchColumn(), 0, 10) === gmdate('Y-m-d', strtotime($sentDate . ' UTC') + 60 * 86400) && visitor_mail_run_due($pdo, 20, $sender) === 0, 'Reminder due 60 days after mailing, not yet');
    $pdo->exec("UPDATE qsl_mail_jobs SET due_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE kind='receipt_reminder'");
    $pdo->exec("UPDATE qsl_cards SET status='received',received_date=CURDATE() WHERE id=$card");
    check(visitor_mail_run_due($pdo, 20, $sender) === 0 && (string) $pdo->query("SELECT status FROM qsl_mail_jobs WHERE kind='receipt_reminder'")->fetchColumn() === 'skipped' && count($sent) === 1, 'Confirmed meanwhile: reminder skipped, never sent');
    $pdo->exec("UPDATE qsl_cards SET status='sent',received_date=NULL WHERE id=$card");
    $pdo->exec("DELETE FROM qsl_mail_jobs WHERE kind='receipt_reminder'");
    visitor_mail_schedule($pdo, 'receipt_reminder', "card:$card", gmdate('Y-m-d', time() - 61 * 86400));
    check(visitor_mail_run_due($pdo, 20, $sender) === 1 && str_contains($sent[1]['body'], '已寄出 40 天') && str_contains($sent[1]['body'], '本提醒只发送一次'), 'Reminder sent with the days since mailing: ' . $sent[1]['body']);

    // ---- by hand: even when switched off; logged; the older records follow; overview for the page
    mail_template_switch_save($pdo, 'card_mailed', false);
    check(visitor_mail_send($pdo, 'card_mailed', "card:$card", true, $sender)['status'] === 'sent' && count($sent) === 3, 'Sent by hand although switched off');
    check(visitor_mail_send($pdo, 'request_received', "plan:$plan", true, $sender)['status'] === 'sent' && str_starts_with($sent[3]['body'], 'JA1AAA，友台您好！') && $pdo->query("SELECT request_mail_at FROM qsl_reply_plans WHERE id=$plan")->fetchColumn() !== null, 'Request received by hand; marked so it is not sent again automatically');
    $pdo->prepare("INSERT INTO qsl_card_notifications (card_id,request_key,email,language,subject,body,status,created_at) VALUES (?,NULL,'ja1@example.test','zh','','','draft',UTC_TIMESTAMP())")->execute([$card]);
    check(visitor_mail_send($pdo, 'shipping', "card:$card", true, $sender)['status'] === 'sent' && (string) $pdo->query("SELECT status FROM qsl_card_notifications WHERE card_id=$card")->fetchColumn() === 'sent' && str_starts_with($sent[4]['body'], 'JA1AAA，友台您好！'), 'Shipping notice by hand; its record marked sent');
    $o = visitor_mail_overview($pdo, $card, null); $byKind = array_column($o['mails'], null, 'kind');
    check($o['email'] === 'ja1@example.test' && array_keys($byKind) === ['request_received', 'shipping', 'card_mailed', 'receipt_reminder'] && $byKind['card_mailed']['sent_at'] && $byKind['shipping']['sent_at'] && !$byKind['card_mailed']['enabled'], 'Overview: the mails that fit, what was sent: ' . json_encode($o));
    $pdo->exec("UPDATE qsl_cards SET status='received' WHERE id=$card");
    check(!in_array('receipt_reminder', array_column(visitor_mail_overview($pdo, null, $plan)['mails'], 'kind'), true), 'Confirmed cards: no reminder offered');
    check(visitor_mail_send($pdo, 'receipt_reminder', "card:$card", true, $sender)['status'] === 'skipped', 'Reminder refused once confirmed, even by hand');

    // ---- approval with a delay: queued instead of sent at once
    mail_template_switch_save($pdo, 'request_received', true); visitor_mail_delay_save($pdo, 'request_received', 2);
    $pdo->exec("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,received,replied,scheduled,address,email,notes,address_source,notice_language,notice_body,sync_status)
        VALUES('s','r',NULL,'K1ABC','2026-01-02 00:00:00',1,'request','approved','20m','FT8','D',0,0,1,'Boston','k1@example.test','','request','en','','none')");
    $plan2 = (int) $pdo->lastInsertId();
    request_mail_applicants_after_response($pdo, [$plan2]);
    check(substr((string) $pdo->query("SELECT due_at FROM qsl_mail_jobs WHERE kind='request_received' AND target='plan:$plan2'")->fetchColumn(), 0, 10) === gmdate('Y-m-d', time() + 2 * 86400), 'Approval with a 2-day delay: queued');
    $pdo->exec("UPDATE qsl_mail_jobs SET due_at=UTC_TIMESTAMP() WHERE target='plan:$plan2'");
    $before = count($sent);
    check(visitor_mail_run_due($pdo, 20, $sender) === 1 && count($sent) === $before + 1 && $sent[$before]['to'] === 'k1@example.test' && str_starts_with($sent[$before]['body'], 'Hello K1ABC'), 'Queued request mail sent when due, in the request language');
    check(request_mail_applicants($pdo, [$plan2], $sender) === 0, 'And never again');
    echo "PASS: visitor mails — all off by default, delays validated (reminder ≥ 1 day, 0–365), queued once per type and target and sent once when due, reminder counted from the mailing date and skipped once confirmed, card mailed with tracking and confirm link, by hand even when off (logged, older records kept in step), page overview, approval with a delay, Chinese wording “友台您好 / 您”. Isolated DB, fake sender.\n";
} finally { try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); } catch (Throwable $e) {} }
