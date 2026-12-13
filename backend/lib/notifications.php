<?php
declare(strict_types=1);
require_once __DIR__ . '/notification-language.php';
require_once __DIR__ . '/mail-content.php';
require_once __DIR__ . '/oqrs.php';

function notification_defaults(): array
{
    // the shipping notice goes to visitors: its line says "reply to {owner_email}" (the station owner)
    return site_mail_templates(array_merge([
        'enabled' => false,   // visitor mails are off until the owner switches them on
        'bilingual' => false,
        'subject_zh' => '{station} QSL 寄卡通知 - {card_id}',
        'body_zh' => "{callsign}，友台您好！\n\n感谢您的 QSL 来卡申请。您的卡片已完成登记，编号为 {card_id}，我们预计将在三天内（{dispatch_by} 前）寄出。\n\n这是一封寄送安排通知，并不表示卡片已经寄出或投递。收到 QSL 卡后，请扫描卡片上的二维码确认签收；如需留言，也可以在签收页面填写。\n\n感谢与您的通联，期待再次在空中相遇！\n73！\n{station}\n{site_name}",
        'subject_en' => '{station} QSL dispatch notice - {card_id}',
        'body_en' => "Hello {callsign},\n\nThank you for your QSL request. Your card has been registered with ID {card_id}. We expect to mail it within three days (by {dispatch_by}).\n\nThis is a dispatch planning notice, not confirmation that the card has already been mailed or delivered. After receiving the physical card, please scan its QR code to confirm receipt. You may also leave a message on that page.\n\nThank you for the QSO. We look forward to meeting you on the air again!\n73,\n{station}\n{site_name}"
    ], require __DIR__ . '/notification-translations.php'), true);
}

/** Shipping notices can go out: switched on here, mail configured, and 寄卡邮件通知 on for the whole site (站点功能). */
function notification_active(PDO $pdo, ?array $settings = null): bool
{
    if (!($settings ?? notification_settings($pdo))['enabled'] || empty(app_config()['mail']['enabled'])) return false;
    require_once __DIR__ . '/site-features.php';
    return site_feature('notifications');
}

function notification_settings(PDO $pdo): array
{
    $row = $pdo->query('SELECT enabled,subject_zh,body_zh,subject_en,body_en FROM qsl_notification_settings WHERE id=1')->fetch();
    $result = array_merge(notification_defaults(), $row ?: []); $result['enabled'] = (bool) $result['enabled'];
    $result['bilingual'] = mail_template_bilingual($pdo,'shipping');
    foreach ($pdo->query('SELECT language,subject,body FROM qsl_notification_translations')->fetchAll() as $translation) {
        $result['subject_' . $translation['language']] = $translation['subject'];
        $result['body_' . $translation['language']] = $translation['body'];
    }
    return site_mail_templates($result, true);
}

function notification_validate_settings(array $data): array
{
    if (!isset($data['enabled']) || !is_bool($data['enabled'])) throw new InvalidArgumentException('通知开关格式不正确。');
    if(!is_bool($data['bilingual']??false))throw new InvalidArgumentException('双语邮件开关格式不正确。');
    $result = ['enabled' => $data['enabled'], 'bilingual'=>$data['bilingual']??false];
    foreach (['subject_zh', 'body_zh', 'subject_en', 'body_en', 'subject_ja', 'body_ja', 'subject_fr', 'body_fr', 'subject_ru', 'body_ru'] as $key) {
        $value = $data[$key] ?? null; $subject = strpos($key, 'subject_') === 0;
        if(!$subject&&is_string($value))$value=site_mail_strip_footer($value);
        if (!is_string($value) || trim($value) === '' || strlen($value) > ($subject ? 600 : 16000) || strpos($value, "\0") !== false || ($subject && preg_match('/[\r\n]/', $value))) throw new InvalidArgumentException('邮件主题或正文为空、过长或格式不正确。');
        preg_match_all('/\{([^{}]+)\}/', $value, $matches);
        foreach ($matches[1] as $name) if (!in_array($name, ['callsign', 'card_id', 'station', 'site_name', 'created_date', 'dispatch_by', 'sent_date', 'carrier', 'tracking_no', 'tracking_url', 'tracking', 'owner_email'], true)) throw new InvalidArgumentException('不支持的模板变量：' . $name);
        $result[$key] = trim($value);
    }
    return site_mail_templates($result, true);
}

function notification_requests(string $callsign, int $id = 0): array
{
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $callsign)) throw new InvalidArgumentException('请先填写有效呼号。');
    $config = oqrs_config();
    if (empty($config['enabled'])) return [];
    $pdo = oqrs_db($config); $stations = oqrs_stations($pdo, $config);
    if (!$stations) return [];
    $ids = array_map('intval', array_column($stations, 'station_id'));
    $sql = 'SELECT id,`date`,`time`,band,mode,requestcallsign,station_id,email,note FROM oqrs WHERE requestcallsign=? AND station_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    $params = array_merge([$callsign], $ids);
    if ($id > 0) { $sql .= ' AND id=?'; $params[] = $id; }
    $stmt = $pdo->prepare($sql . ' ORDER BY id DESC LIMIT 50'); $stmt->execute($params);
    $connection = $config['database']??(require $config['database_config']);
    $source = json_encode([$connection['host'], $connection['port'], $connection['database']]);
    $result = [];
    foreach ($stmt->fetchAll() as $row) {
        $note = html_entity_decode($row['note'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $language = preg_match('/^\[QSL-NOTIFY-LANG:(zh|en|ja|fr|ru)\]\r?\n/', $note, $match) ? $match[1] : notification_language($row['requestcallsign']);
        unset($row['note']); $row['language'] = $language;
        $row['request_key'] = hash('sha256', $source . ':' . $row['id']);
        $result[] = $row;
    }
    return $result;
}

function notification_prepare(PDO $pdo, array $data, string $recordNo): ?array
{
    $notice = $data['notification'] ?? null;
    if ($notice === null) return null;
    if (!is_array($notice)) throw new InvalidArgumentException('寄卡通知格式不正确。');
    $email = $notice['email'] ?? ''; $key = null;
    $requestId = $notice['request_id'] ?? 0;
    if (filter_var($requestId, FILTER_VALIDATE_INT) === false || (int) $requestId < 0) throw new InvalidArgumentException('申请编号格式不正确。');
    if ((int) $requestId > 0) {
        $requests = notification_requests(strtoupper(trim((string) $data['call_sign'])), (int) $requestId);
        if (count($requests) !== 1) throw new InvalidArgumentException('未找到此呼号对应的来卡申请。');
        $email = $requests[0]['email']; $key = $requests[0]['request_key'];
    }
    if (!is_string($email) || strlen($email) > 254 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new InvalidArgumentException('通知邮箱格式不正确。');
    if ($email === '') return null;
    $language = $key ? $requests[0]['language'] : notification_language((string) $data['call_sign']);
    $call = strtoupper(trim((string) $data['call_sign']));
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call)) throw new InvalidArgumentException('通知需填写有效呼号。');
    return ['email' => $email, 'language' => $language, 'request_key' => $key, 'subject' => '', 'body' => ''];
}

/**
 * Tracking variables. {tracking} is one ready-made line in the mail's language, or empty when there is nothing
 * to tell (no tracking record, or an ordinary letter without a barcode), so templates never show blank labels.
 */
function notification_tracking_values(?array $tracking, string $language): array
{
    $values = ['{carrier}' => '', '{tracking_no}' => '', '{tracking_url}' => '', '{tracking}' => ''];
    if (!$tracking) return $values;
    $carrier = isset($tracking['carrier']) && function_exists('tracking_carrier_name') ? tracking_carrier_name($tracking['carrier'], $language)
        : ($language === 'zh' ? $tracking['carrier_name'] : $tracking['carrier_name_en']);
    $values['{carrier}'] = $carrier; $values['{tracking_no}'] = $tracking['tracking_no']; $values['{tracking_url}'] = $tracking['url'];
    if ($tracking['tracking_no'] === '') return $values;
    $lines = [
        'zh' => ['物流：%s，单号 %s', '（查询：%s）'], 'en' => ['Shipped by %s, tracking number %s', ' (track: %s)'],
        'ja' => ['配送：%s、追跡番号 %s', '（追跡：%s）'], 'fr' => ['Envoi : %s, numéro de suivi %s', ' (suivi : %s)'],
        'ru' => ['Отправлено: %s, трек-номер %s', ' (отслеживание: %s)'],
    ][$language] ?? ['Shipped by %s, tracking number %s', ' (track: %s)'];
    // An ordinary letter's number is only a barcode for matching the envelope; it cannot be tracked.
    if (($tracking['carrier'] ?? '') === 'cn_letter') $lines[0] = [
        'zh' => '物流：%s，条码 %s', 'en' => 'Shipped by %s, barcode %s', 'ja' => '配送：%s、バーコード %s',
        'fr' => 'Envoi : %s, code-barres %s', 'ru' => 'Отправлено: %s, штрихкод %s',
    ][$language] ?? 'Shipped by %s, barcode %s';
    $values['{tracking}'] = sprintf($lines[0], $carrier, $tracking['tracking_no']) . ($tracking['url'] !== '' ? sprintf($lines[1], $tracking['url']) : '');
    return $values;
}

function notification_render(array $settings, string $call, string $recordNo, ?string $preferred = null, ?string $sentDate = null, ?array $tracking = null): array
{
    $language = in_array($preferred, ['zh','en','ja','fr','ru'], true) ? $preferred : notification_language($call);
    $now = new DateTimeImmutable('now'); $config = app_config();
    $station = trim((string) ($config['wavelog']['callsign'] ?? '')) ?: ($config['app']['site_name'] ?? 'QSL');
    $dispatchBy = $now->modify('+3 days')->format('Y-m-d');
    // {sent_date}: the card's actual mailing date; for a card not yet mailed it falls back to the expected date.
    $sent = is_string($sentDate) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $sentDate) ? $sentDate : $dispatchBy;
    $values = ['{callsign}' => $call, '{card_id}' => $recordNo, '{station}' => $station, '{site_name}' => $config['app']['site_name'] ?? 'QSL', '{created_date}' => $now->format('Y-m-d'), '{dispatch_by}' => $dispatchBy, '{sent_date}' => $sent, '{owner_email}' => site_mail_owner_email()] + notification_tracking_values($tracking, $language);
    // Bilingual mails: the second part gets the tracking sentence in its own language.
    $secondary = site_mail_secondary_language($language);
    $secondaryValues = notification_tracking_values($tracking, $secondary);
    // A line holding only {tracking} disappears (with its line break) when there is nothing to tell.
    foreach ([$language => $values['{tracking}'], $secondary => $secondaryValues['{tracking}']] as $lang => $line) {
        if ($line === '' && isset($settings['body_' . $lang])) $settings['body_' . $lang] = preg_replace('/^[ \t]*\{tracking\}[ \t]*(?:\r?\n|$)/m', '', $settings['body_' . $lang]);
    }
    $subject = preg_replace('/[\r\n]+/', ' ', strtr($settings['subject_' . $language], $values));
    $body = site_mail_template_body($settings,$language,$values,$secondaryValues);
    if (strlen($subject) > 998 || strlen($body) > 64000) throw new InvalidArgumentException('邮件模板展开后过长。');
    return ['language' => $language, 'subject' => $subject, 'body' => $body];
}

function notification_enqueue(PDO $pdo, int $cardId, ?array $notice): void
{
    if (!$notice) return;
    try {
        $pdo->prepare("INSERT INTO qsl_card_notifications (card_id,request_key,email,language,subject,body,status,created_at) VALUES (?,?,?,?,?,?,'draft',UTC_TIMESTAMP())")->execute([$cardId, $notice['request_key'], $notice['email'], $notice['language'], $notice['subject'], $notice['body']]);
    } catch (PDOException $error) {
        if ($error->getCode() === '23000') throw new InvalidArgumentException('此来卡申请已关联寄卡通知，请打开已有寄送记录。');
        throw $error;
    }
}

function notification_update_draft(PDO $pdo, int $cardId, ?array $notice): void
{
    $stmt = $pdo->prepare('SELECT * FROM qsl_card_notifications WHERE card_id=? FOR UPDATE'); $stmt->execute([$cardId]); $old = $stmt->fetch();
    if ($old && $old['status'] !== 'draft') throw new InvalidArgumentException('通知已触发，不能再修改通知邮箱。');
    if ($old && $notice && $old['email'] === $notice['email'] && !$notice['request_key']) {
        $notice['request_key'] = $old['request_key'];
        if ($old['request_key']) $notice['language'] = $old['language'];
    }
    if ($old) $pdo->prepare('DELETE FROM qsl_card_notifications WHERE card_id=?')->execute([$cardId]);
    notification_enqueue($pdo, $cardId, $notice);
}

function notification_schedule(PDO $pdo, int $cardId): void
{
    $settings = notification_settings($pdo);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT n.*,c.call_sign,c.record_no,c.sent_date AS card_sent_date FROM qsl_cards c JOIN qsl_card_notifications n ON n.card_id=c.id WHERE c.id=? FOR UPDATE'); $stmt->execute([$cardId]); $row = $stmt->fetch();
        if (!$row || $row['status'] !== 'draft') { $pdo->commit(); return; }
        if (!notification_active($pdo, $settings)) throw new InvalidArgumentException('寄卡通知或邮件服务尚未启用。');
        require_once __DIR__ . '/tracking.php';
        $rendered = notification_render($settings, $row['call_sign'], $row['record_no'], $row['request_key'] ? $row['language'] : null, $row['card_sent_date'], tracking_get($pdo, $cardId, false));
        $pdo->prepare("UPDATE qsl_card_notifications SET subject=?,body=?,language=?,status='pending' WHERE card_id=?")->execute([$rendered['subject'], $rendered['body'], $rendered['language'], $cardId]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}

class NotificationConnectionException extends RuntimeException {}
function notification_transport(array $notice): void
{
    require_once __DIR__ . '/mailer.php';
    try { $mail = create_mailer(site_mail_config()); }
    catch (Throwable $error) { throw new NotificationConnectionException('Mail configuration unavailable'); }
    try {
        if ($mail->Mailer === 'smtp') {
            try { if (!$mail->smtpConnect()) throw new RuntimeException('SMTP unavailable'); }
            catch (Throwable $error) { throw new NotificationConnectionException('SMTP connection/authentication failed'); }
        }
        // shipping and receipt / reply notices go to visitors: their replies reach the station owner
        site_mail_reply_to($mail, site_mail_owner_email());
        $mail->addAddress($notice['email']); $mail->Subject = $notice['subject']; site_mail_apply($mail, $notice['body'], $notice['language'] ?? 'zh'); $mail->send();
    } finally { $mail->smtpClose(); }
}

function notification_dispatch(PDO $pdo, int $cardId, ?callable $sender = null): void
{
    if (!notification_active($pdo)) return;
    $stmt = $pdo->prepare("UPDATE qsl_card_notifications SET status='sending',attempts=attempts+1,attempted_at=UTC_TIMESTAMP(),last_error='' WHERE card_id=? AND status='pending' AND NOT EXISTS(SELECT 1 FROM qsl_reply_cards r JOIN qsl_reply_plans p ON p.id=r.plan_id WHERE r.card_id=qsl_card_notifications.card_id AND (p.approval<>'approved' OR (p.replied=0 AND p.scheduled=0)))");
    $stmt->execute([$cardId]); if ($stmt->rowCount() !== 1) return;
    $stmt = $pdo->prepare('SELECT * FROM qsl_card_notifications WHERE card_id=?'); $stmt->execute([$cardId]); $notice = $stmt->fetch();
    try { ($sender ?? 'notification_transport')($notice); $status = 'sent'; $error = ''; }
    catch (NotificationConnectionException $failure) { $status = 'failed'; $error = '邮件连接或认证失败，未提交邮件。'; }
    catch (Throwable $failure) { $status = 'unknown'; $error = '发送结果不确定，请核查邮箱或邮件服务日志后再决定是否重试。'; }
    $pdo->prepare("UPDATE qsl_card_notifications SET status=?,last_error=?,sent_at=IF(?='sent',UTC_TIMESTAMP(),NULL) WHERE card_id=? AND status='sending'")->execute([$status, $error, $status, $cardId]);
}
