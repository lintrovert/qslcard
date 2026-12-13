<?php
declare(strict_types=1);
// E-mails about card requests (texts: mail templates request_new / request_received / eyeball_received, editable on
// the mail template page in five languages, each with an on/off switch):
//  - to the station owner when a visitor submits a request (only new requests, not repeats), at the verified admin
//    e-mail, in the language of the station's call sign;
//  - to the applicant once their request is approved: a note that the request has been received (it never says it
//    was approved), in the language they chose on the request page, once per request.
// Both are sent after the response (the visitor and the admin do not wait for the mail server). Every mail also gets
// the automatic-mail line and the station / Powered By NPCTeam signature (mail-content.php).
require_once __DIR__ . '/mail-content.php';
require_once __DIR__ . '/notification-language.php';

const REQUEST_MAIL_LANGUAGES = ['zh', 'en', 'ja', 'fr', 'ru'];

function request_mail_words(string $language): array
{
    $words = [
        'zh' => [
            'eyeball_note' => '本站收到您寄出的卡片后，会安排寄出我们的 Eyeball 卡。',
            'kind' => '类型', 'kind_qso' => 'QSO 卡', 'kind_manual' => 'QSO 卡（日志中未找到，需人工核对）', 'kind_eqsl' => 'eQSL 卡', 'kind_eyeball' => 'Eyeball 卡',
            'qso' => '通联', 'route' => '寄送方式', 'route_D' => '直邮', 'route_B' => '卡片局', 'reply' => '纸卡回寄', 'sent' => '对方寄卡',
            'sent_none' => '尚未寄出', 'sent_letter' => '平信，无单号', 'sent_registered' => '挂号信，单号 {no}', 'sent_express' => '快递：{courier}，单号 {no}',
            'email' => '邮箱', 'message' => '留言', 'station_line' => '台站',
        ],
        'en' => [
            'eyeball_note' => 'Our Eyeball card will be mailed once your card has arrived.',
            'kind' => 'Type', 'kind_qso' => 'QSO card', 'kind_manual' => 'QSO card (not found in the log, to be checked by hand)', 'kind_eqsl' => 'eQSL card', 'kind_eyeball' => 'Eyeball card',
            'qso' => 'QSO', 'route' => 'Delivery', 'route_D' => 'Direct mail', 'route_B' => 'Bureau', 'reply' => 'Paper card back by', 'sent' => 'Their card',
            'sent_none' => 'Not mailed yet', 'sent_letter' => 'Ordinary Mail, no tracking number', 'sent_registered' => 'Registered Mail, tracking number {no}', 'sent_express' => 'Courier: {courier}, tracking number {no}',
            'email' => 'E-mail', 'message' => 'Message', 'station_line' => 'Station',
        ],
        'ja' => [
            'eyeball_note' => 'あなたのカードが届き次第、当局の Eyeball カードを発送します。',
            'kind' => '種類', 'kind_qso' => 'QSO カード', 'kind_manual' => 'QSO カード（ログに見つからず、手動で確認）', 'kind_eqsl' => 'eQSL カード', 'kind_eyeball' => 'Eyeball カード',
            'qso' => '交信', 'route' => '発送方法', 'route_D' => 'ダイレクト', 'route_B' => 'ビューロー', 'reply' => '紙カードの返送', 'sent' => '相手のカード',
            'sent_none' => '未発送', 'sent_letter' => '普通郵便、追跡番号なし', 'sent_registered' => '書留郵便、追跡番号 {no}', 'sent_express' => '宅配便：{courier}、追跡番号 {no}',
            'email' => 'メール', 'message' => 'メッセージ', 'station_line' => '局',
        ],
        'fr' => [
            'eyeball_note' => 'Notre carte Eyeball sera envoyée dès réception de la vôtre.',
            'kind' => 'Type', 'kind_qso' => 'Carte QSO', 'kind_manual' => 'Carte QSO (absente du journal, à vérifier à la main)', 'kind_eqsl' => 'Carte eQSL', 'kind_eyeball' => 'Carte Eyeball',
            'qso' => 'QSO', 'route' => 'Envoi', 'route_D' => 'Direct', 'route_B' => 'Bureau', 'reply' => 'Retour de la carte papier', 'sent' => 'Sa carte',
            'sent_none' => 'Pas encore postée', 'sent_letter' => 'Lettre ordinaire, sans numéro', 'sent_registered' => 'Lettre recommandée, numéro {no}', 'sent_express' => 'Coursier : {courier}, numéro {no}',
            'email' => 'E-mail', 'message' => 'Message', 'station_line' => 'Station',
        ],
        'ru' => [
            'eyeball_note' => 'Нашу карточку Eyeball отправим, как только придёт ваша.',
            'kind' => 'Тип', 'kind_qso' => 'Карточка QSO', 'kind_manual' => 'Карточка QSO (нет в журнале, проверка вручную)', 'kind_eqsl' => 'Карточка eQSL', 'kind_eyeball' => 'Карточка Eyeball',
            'qso' => 'QSO', 'route' => 'Доставка', 'route_D' => 'Прямой почтой', 'route_B' => 'Через бюро', 'reply' => 'Бумажная карточка обратно', 'sent' => 'Его карточка',
            'sent_none' => 'Ещё не отправлена', 'sent_letter' => 'Простое письмо, без номера', 'sent_registered' => 'Заказное письмо, трек-номер {no}', 'sent_express' => 'Курьер: {courier}, трек-номер {no}',
            'email' => 'Эл. почта', 'message' => 'Сообщение', 'station_line' => 'Станция',
        ],
    ];
    return $words[$language] ?? $words['zh'];
}

function request_mail_clean(mixed $value, int $max = 2000): string
{
    return mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? ''), 0, $max);
}

/** "2026-05-01 08:44 UTC · 20m FT8" */
function request_mail_qso_line(array $qso): string
{
    $time = request_mail_clean($qso['time'] ?? '', 19);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $time, $m)) $time = $m[1] . ' ' . $m[2] . ' UTC';
    $band = request_mail_clean($qso['band'] ?? '', 16); $mode = strtoupper(request_mail_clean($qso['mode'] ?? '', 16));
    return trim($time . (($band . $mode) !== '' ? ' · ' . trim($band . ' ' . $mode) : ''));
}

/**
 * The request's lines in one language. $request: kind (qso|manual|eqsl|eyeball), callsign, station, qsos (time, band,
 * mode), route (D|B|E), reply_route, email, message, sent (eyeball: method letter|registered|express|'', courier code, tracking).
 */
function request_mail_details(array $request, string $language, bool $forOwner): string
{
    $w = request_mail_words($language); $lines = [];
    $kind = in_array($request['kind'] ?? '', ['qso', 'manual', 'eqsl', 'eyeball'], true) ? $request['kind'] : 'qso';
    $lines[] = $w['kind'] . '：' . $w['kind_' . $kind];
    if (($request['station'] ?? '') !== '') $lines[] = $w['station_line'] . '：' . request_mail_clean($request['station'], 32);
    foreach (array_slice($request['qsos'] ?? [], 0, 50) as $qso) if (($line = request_mail_qso_line($qso)) !== '') $lines[] = $w['qso'] . '：' . $line;
    $route = $request['route'] ?? 'D';
    if ($kind === 'eqsl') { $reply = ($request['reply_route'] ?? 'B') === 'D' ? 'D' : 'B'; $lines[] = $w['reply'] . '：' . $w['route_' . $reply]; }
    elseif (in_array($route, ['D', 'B'], true)) $lines[] = $w['route'] . '：' . $w['route_' . $route];
    if ($kind === 'eyeball') {
        $sent = $request['sent'] ?? []; $method = $sent['method'] ?? '';
        $courier = '';
        if ($method === 'express') {
            $code = (string) ($sent['courier'] ?? '');
            $courier = $code === 'other' ? request_mail_clean($sent['courier_name'] ?? '', 40) : (function_exists('oqrs_eyeball_couriers') ? (array_column(oqrs_eyeball_couriers(), 'names', 'code')[$code][$language] ?? $code) : $code);
        }
        $text = $w['sent_' . (in_array($method, ['letter', 'registered', 'express'], true) ? $method : 'none')];
        $lines[] = $w['sent'] . '：' . strtr($text, ['{courier}' => $courier, '{no}' => request_mail_clean($sent['tracking'] ?? '', 40)]);
    }
    if ($forOwner) {
        if (($request['email'] ?? '') !== '') $lines[] = $w['email'] . '：' . request_mail_clean($request['email'], 254);
        if (($request['message'] ?? '') !== '') $lines[] = $w['message'] . '：' . request_mail_clean($request['message']);
    }
    // the colon follows the language (Chinese / Japanese full width, others ": ")
    if (!in_array($language, ['zh', 'ja'], true)) $lines = array_map(static fn($l) => preg_replace('/：/u', ': ', $l, 1), $lines);
    return implode("\n", $lines);
}

function request_mail_url(string $path): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    return preg_match('/^[A-Za-z0-9.-]+(?::\d{1,5})?$/D', $host) ? 'https://' . $host . $path : $path;
}

/**
 * The owner's alert for a new request (template "request_new"): ['to','subject','body','language'], or null when it
 * cannot or should not be sent (mail off, the type switched off, no verified admin e-mail).
 */
function request_mail_owner_message(PDO $pdo, array $request): ?array
{
    if (empty(app_config()['mail']['enabled'])) return null;
    require_once __DIR__ . '/receipt-alerts.php'; require_once __DIR__ . '/mail-templates.php';
    if (!mail_template_enabled($pdo, 'request_new')) return null;
    $recipient = receipt_alert_recipient($pdo);
    if (!$recipient['ready']) return null;
    $station = site_mail_station(); $language = site_mail_station_language();
    // replying to this mail answers the applicant (Reply-To = their e-mail) when they left one
    $applicant = filter_var($request['email'] ?? '', FILTER_VALIDATE_EMAIL) ? (string) $request['email'] : '';
    $hint = static fn(string $lang): string => $applicant === '' ? '' : strtr(request_mail_reply_hint($lang), ['{email}' => $applicant]) . "\n";
    $secondary = site_mail_secondary_language($language);
    $values = ['station' => $station, 'site_name' => (string) (app_config()['app']['site_name'] ?? 'QSL'), 'callsign' => request_mail_clean($request['callsign'] ?? '', 32), 'url' => request_mail_url('/shipments'),
        'details' => request_mail_details($request, $language, true), 'reply_hint' => $hint($language)];
    $message = mail_template_message($pdo, 'request_new', $language, $values, ['details' => request_mail_details($request, $secondary, true), 'reply_hint' => $hint($secondary)]);
    return $message ? $message + ['to' => $recipient['email'], 'reply_to' => $applicant] : null;
}

/** "Reply to this e-mail to reach the applicant ({email})." in five languages. */
function request_mail_reply_hint(string $language): string
{
    return [
        'zh' => '直接回复本邮件即可联系申请人（{email}）。', 'en' => 'Reply to this e-mail to reach the applicant ({email}).',
        'ja' => 'このメールに返信すると申請者（{email}）に届きます。', 'fr' => 'Répondez à cet e-mail pour joindre le demandeur ({email}).',
        'ru' => 'Ответьте на это письмо, чтобы связаться с заявителем ({email}).',
    ][$language] ?? 'Reply to this e-mail to reach the applicant ({email}).';
}

/**
 * The applicant's "request received" mail for one or more of their approved requests (same e-mail and call sign):
 * template "request_received" (QSO / eQSL cards) or "eyeball_received"; null when that type is switched off.
 */
function request_mail_applicant_message(PDO $pdo, array $plans, bool $eyeballWaitsForCard, bool $force = false): ?array
{
    require_once __DIR__ . '/mail-templates.php';
    $first = $plans[0];
    $language = in_array($first['notice_language'] ?? '', REQUEST_MAIL_LANGUAGES, true) ? $first['notice_language'] : notification_language((string) $first['call_sign']);
    $eyeball = ($first['origin'] ?? '') === 'eyeball';
    $request = ['kind' => $eyeball ? 'eyeball' : (($first['origin'] ?? '') === 'eqsl' ? 'eqsl' : 'qso'), 'route' => $first['qsl_route'] ?? 'D',
        'qsos' => $eyeball ? [] : array_map(static fn($p) => ['time' => $p['qso_time'], 'band' => $p['band'], 'mode' => $p['mode']], $plans)];
    if ($eyeball) $request['sent'] = request_mail_eyeball_sent((string) ($first['notes'] ?? ''));
    $note = static fn(string $lang): string => $eyeball && $eyeballWaitsForCard ? "\n" . request_mail_words($lang)['eyeball_note'] . "\n" : '';
    $secondary = site_mail_secondary_language($language);
    // a mail to a visitor: {owner_email} is the station owner's e-mail, and replies go there (Reply-To)
    $owner = site_mail_owner_email();
    $values = ['station' => site_mail_station(), 'callsign' => strtoupper(request_mail_clean($first['call_sign'], 32)), 'site_name' => (string) (app_config()['app']['site_name'] ?? 'QSL'),
        'details' => request_mail_details($request, $language, false), 'owner_email' => $owner];
    $kind = $eyeball ? 'eyeball_received' : 'request_received';
    if ($eyeball) $values['eyeball_note'] = $note($language);
    $message = mail_template_message($pdo, $kind, $language, $values, ['details' => request_mail_details($request, $secondary, false)] + ($eyeball ? ['eyeball_note' => $note($secondary)] : []), $force);
    return $message ? $message + ['to' => (string) $first['email'], 'reply_to' => $owner] : null;
}

/** How the visitor mailed their Eyeball card, read back from the first line of the request notes (oqrs.php). */
function request_mail_eyeball_sent(string $notes): array
{
    $line = explode("\n", $notes)[0];
    if (str_contains($line, '（平信')) return ['method' => 'letter'];
    if (preg_match('/（挂号信，单号 ([A-Z0-9-]+)）/u', $line, $m)) return ['method' => 'registered', 'tracking' => $m[1]];
    if (preg_match('/（快递：(.+)，单号 ([A-Z0-9-]+)）/u', $line, $m)) {
        $code = 'other'; foreach ((function_exists('oqrs_eyeball_couriers') ? oqrs_eyeball_couriers() : []) as $c) if ($c['names']['zh'] === $m[1]) $code = $c['code'];
        return ['method' => 'express', 'courier' => $code, 'courier_name' => $m[1], 'tracking' => $m[2]];
    }
    return ['method' => ''];
}

function request_mail_send(array $message, ?callable $sender = null): void
{
    if ($sender) { $sender($message); return; }
    require_once __DIR__ . '/mailer.php';
    send_site_mail($message['to'], $message['subject'], $message['body'], $message['language'], $message['reply_to'] ?? null);
}

/**
 * Mails the owner's new-request alert, at most QSL_LIMITS['request_alerts_site'] a day per site: past that the requests
 * still arrive (卡片寄送) unannounced, and the business audit notes it once. Returns whether the mail went out.
 */
function request_mail_owner_send(PDO $pdo, array $message, ?callable $sender = null): bool
{
    require_once __DIR__ . '/rate-limit.php';
    if (qsl_limit('request_alerts_site', qsl_limit_site()) > 0) { qsl_limit_audit($pdo, 'request_alert'); return false; }
    request_mail_send($message, $sender);
    return true;
}

/** After the response: tell the owner about a new request. Never throws (the request is already saved). */
function request_mail_owner_after_response(PDO $pdo, array $request): void
{
    register_shutdown_function(static function () use ($pdo, $request) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try { if ($message = request_mail_owner_message($pdo, $request)) request_mail_owner_send($pdo, $message); }
        catch (Throwable $error) { error_log('New request alert not sent: ' . get_class($error)); }
    });
}

/**
 * Applicants of these approved plans get one "request received" mail each (plans with the same e-mail and call sign
 * share one mail). Each plan is mailed at most once (request_mail_at). Returns the number of mails sent.
 */
function request_mail_applicants(PDO $pdo, array $planIds, ?callable $sender = null): int
{
    if (!$planIds || empty(app_config()['mail']['enabled'])) return 0;
    $ids = array_values(array_unique(array_map('intval', $planIds)));
    $s = $pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ") AND approval='approved' AND request_mail_at IS NULL AND email<>'' AND origin IN ('request','both','eqsl','eyeball') ORDER BY qso_time,id");
    $s->execute($ids); $groups = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $plan) {
        if (!filter_var($plan['email'], FILTER_VALIDATE_EMAIL)) continue;
        $groups[strtolower($plan['email']) . '|' . strtoupper($plan['call_sign']) . '|' . ($plan['origin'] === 'eyeball' ? 'eyeball' : 'qso')][] = $plan;
    }
    require_once __DIR__ . '/request-options.php'; require_once __DIR__ . '/oqrs.php';
    $waits = request_options($pdo)['eyeball_requires_card'] ?? true; $sent = 0;
    foreach ($groups as $plans) {
        // claim the plans first so two approvals at once never mail twice
        $claimed = [];
        foreach ($plans as $plan) { $u = $pdo->prepare('UPDATE qsl_reply_plans SET request_mail_at=UTC_TIMESTAMP() WHERE id=? AND request_mail_at IS NULL'); $u->execute([$plan['id']]); if ($u->rowCount() === 1) $claimed[] = $plan; }
        if (!$claimed) continue;
        $message = request_mail_applicant_message($pdo, $claimed, (bool) $waits);
        if (!$message) continue;   // this type is switched off: marked as handled, nothing sent
        try { request_mail_send($message, $sender); $sent++; }
        catch (Throwable $error) {
            error_log('Request received mail not sent: ' . get_class($error));
            $pdo->prepare('UPDATE qsl_reply_plans SET request_mail_at=NULL WHERE id IN (' . implode(',', array_fill(0, count($claimed), '?')) . ')')->execute(array_column($claimed, 'id'));
        }
    }
    return $sent;
}

function request_mail_applicants_after_response(PDO $pdo, array $planIds): void
{
    if (!$planIds) return;
    // types with a delay (Mail templates): queued, sent once when due (visitor-mails.php)
    require_once __DIR__ . '/visitor-mails.php';
    $now = [];
    $s = $pdo->prepare('SELECT id,origin FROM qsl_reply_plans WHERE id IN (' . implode(',', array_fill(0, count($planIds), '?')) . ')');
    $s->execute(array_values(array_map('intval', $planIds)));
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $plan) {
        $kind = $plan['origin'] === 'eyeball' ? 'eyeball_received' : 'request_received';
        if (visitor_mail_delay($pdo, $kind) > 0) visitor_mail_schedule($pdo, $kind, 'plan:' . $plan['id']); else $now[] = (int) $plan['id'];
    }
    $planIds = $now;
    if (!$planIds) return;
    register_shutdown_function(static function () use ($pdo, $planIds) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try { request_mail_applicants($pdo, $planIds); } catch (Throwable $error) { error_log('Request received mails not sent: ' . get_class($error)); }
    });
}
