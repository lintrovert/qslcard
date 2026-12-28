<?php
declare(strict_types=1);
// Mails to the other station ("visitor mails"): each type has an on/off switch (all off by default), a trigger point
// and a delay in days (0 = right away). Each is sent at most once per card or request: a delayed one waits in
// qsl_mail_jobs (unique per type and target) and goes out with the PHP-native hourly tick (no cron). Any of them can
// also be sent by hand from the card shipping page, again with a confirmation when it was sent before.
//   request_received / eyeball_received  when a request is approved (request-mails.php)
//   shipping                             when the QR label is printed ("will be mailed within three days")
//   card_mailed                          when the card is confirmed as actually mailed
//   receipt                              when their card is registered as received and the notice is chosen
//   receipt_reminder                     N days (default 30) after mailing, only if the card is still not confirmed
require_once __DIR__ . '/mail-content.php';
require_once __DIR__ . '/mail-templates.php';

const VISITOR_MAIL_MAX_DELAY = 365;

function visitor_mail_kinds(): array
{
    return [
        'request_received' => ['name' => '申请已收到', 'node' => '同意 QSL 申请时', 'delay' => 0],
        'eyeball_received' => ['name' => 'Eyeball 申请已收到', 'node' => '同意 Eyeball 申请时', 'delay' => 0],
        'shipping' => ['name' => '寄卡通知（预计寄出）', 'node' => '打印二维码标签时', 'delay' => 0],
        'card_mailed' => ['name' => '卡片已寄出', 'node' => '确认实际寄出时', 'delay' => 0],
        'receipt' => ['name' => '妥收与回卡通知', 'node' => '登记收到对方卡片并选择发送时', 'delay' => 0],
        'receipt_reminder' => ['name' => '确认收卡提醒', 'node' => '寄出后对方仍未扫码签收时（从寄出日期算起）', 'delay' => 30],
    ];
}
function visitor_mail_known(string $kind): bool { return isset(visitor_mail_kinds()[$kind]); }

function visitor_mail_delay(PDO $pdo, string $kind): int
{
    $default = visitor_mail_kinds()[$kind]['delay'] ?? 0;
    try { $s = $pdo->prepare('SELECT mail_delay_days FROM qsl_mail_template_options WHERE kind=?'); $s->execute([$kind]); $v = $s->fetchColumn(); }
    catch (Throwable $error) { return $default; }
    return $v === false || $v === null ? $default : max(0, min(VISITOR_MAIL_MAX_DELAY, (int) $v));
}

function visitor_mail_delay_save(PDO $pdo, string $kind, $days): void
{
    if (!visitor_mail_known($kind)) throw new InvalidArgumentException('邮件模板类型无效。');
    if (!is_int($days) || $days < 0 || $days > VISITOR_MAIL_MAX_DELAY) throw new InvalidArgumentException('发送延迟须为 0～365 天。');
    if ($kind === 'receipt_reminder' && $days < 1) throw new InvalidArgumentException('确认收卡提醒须在寄出至少 1 天后发送。');
    $pdo->prepare('INSERT INTO qsl_mail_template_options (kind,bilingual,mail_delay_days) VALUES (?,0,?) ON DUPLICATE KEY UPDATE mail_delay_days=VALUES(mail_delay_days)')->execute([$kind, $days]);
}

/** Whether the automatic mail of a type is on (mail service configured and the type switched on). */
function visitor_mail_enabled(PDO $pdo, string $kind): bool
{
    if (empty(app_config()['mail']['enabled'])) return false;
    if ($kind === 'shipping') { require_once __DIR__ . '/notifications.php'; return notification_active($pdo); }
    if ($kind === 'receipt') return mail_option_enabled($pdo, 'receipt', false);
    return mail_template_enabled($pdo, $kind);
}

/**
 * At a trigger point: queue the mail of this type for the target (card:<id> / plan:<id>), due after the type's delay
 * counted from $from (UTC date / time, default now). Nothing when the type is off; never twice for one target.
 * Returns whether a job was queued. Due jobs run after the response.
 */
function visitor_mail_schedule(PDO $pdo, string $kind, string $target, ?string $from = null): bool
{
    if (!visitor_mail_known($kind) || !preg_match('/^(card|plan):[1-9][0-9]*$/D', $target) || !visitor_mail_enabled($pdo, $kind)) return false;
    require_once __DIR__ . '/shipment-records.php';
    if (shipment_target_is_item($pdo, $target)) return false;
    $start = $from !== null && strtotime($from . (strlen($from) === 10 ? ' 00:00:00' : '') . ' UTC') ? strtotime($from . (strlen($from) === 10 ? ' 00:00:00' : '') . ' UTC') : time();
    $due = gmdate('Y-m-d H:i:s', max($start + visitor_mail_delay($pdo, $kind) * 86400, 0));
    $s = $pdo->prepare("INSERT IGNORE INTO qsl_mail_jobs (kind,target,due_at,status,created_at) VALUES (?,?,?,'pending',UTC_TIMESTAMP())");
    $s->execute([$kind, $target, $due]);
    if ($s->rowCount() === 1 && $due <= gmdate('Y-m-d H:i:s')) visitor_mail_run_after_response($pdo);
    return $s->rowCount() === 1;
}

function visitor_mail_run_after_response(PDO $pdo): void
{
    static $registered = false;
    if ($registered || PHP_SAPI === 'cli') return;
    $registered = true;
    register_shutdown_function(static function () use ($pdo) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try { visitor_mail_run_due($pdo); } catch (Throwable $error) { error_log('Visitor mails not sent: ' . get_class($error)); }
    });
}

/** The card / request a target stands for, with the recipient's address and language. */
function visitor_mail_context(PDO $pdo, string $target): array
{
    require_once __DIR__ . '/notification-language.php';
    [$type, $id] = explode(':', $target) + [1 => 0]; $id = (int) $id;
    $plan = null; $card = null; $notice = null;
    if ($type === 'card') {
        $s = $pdo->prepare('SELECT * FROM qsl_cards WHERE id=?'); $s->execute([$id]); $card = $s->fetch(PDO::FETCH_ASSOC) ?: null;
        $s = $pdo->prepare('SELECT p.* FROM qsl_reply_plans p JOIN qsl_reply_cards rc ON rc.plan_id=p.id WHERE rc.card_id=?'); $s->execute([$id]); $plan = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    } else {
        $s = $pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?'); $s->execute([$id]); $plan = $s->fetch(PDO::FETCH_ASSOC) ?: null;
        $s = $pdo->prepare('SELECT c.* FROM qsl_cards c JOIN qsl_reply_cards rc ON rc.card_id=c.id WHERE rc.plan_id=?'); $s->execute([$id]); $card = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($card) { $s = $pdo->prepare('SELECT * FROM qsl_card_notifications WHERE card_id=?'); $s->execute([$card['id']]); $notice = $s->fetch(PDO::FETCH_ASSOC) ?: null; }
    $call = strtoupper((string) ($card['call_sign'] ?? $plan['call_sign'] ?? ''));
    $email = trim((string) ($notice['email'] ?? '')) ?: trim((string) ($plan['email'] ?? ''));
    $language = in_array($notice['language'] ?? '', MAIL_TEMPLATE_LANGUAGES, true) ? $notice['language']
        : (($plan['address_source'] ?? '') === 'request' && in_array($plan['notice_language'] ?? '', MAIL_TEMPLATE_LANGUAGES, true) ? $plan['notice_language'] : notification_language($call));
    return ['plan' => $plan, 'card' => $card, 'notice' => $notice, 'call' => $call, 'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '', 'language' => $language];
}

/** The confirmation page of a card (as on its QR label), for mails. */
function visitor_mail_confirm_url(array $card): string
{
    $query = 'token=' . rawurlencode((string) $card['public_token']);
    if (!empty($GLOBALS['platform_tenant']['id'])) $query .= '&tenant=' . rawurlencode((string) $GLOBALS['platform_tenant']['id']);
    return site_mail_url('/confirm?' . $query);
}

/**
 * The message of a type for a target: ['to','subject','body','language','reply_to'], or ['skip' => reason] when it
 * cannot or should not be sent. $force: by hand (sent even when the automatic mail is switched off).
 */
function visitor_mail_message(PDO $pdo, string $kind, array $ctx, bool $force): array
{
    if ($ctx['email'] === '') return ['skip' => '无可用的收件邮箱。'];
    $owner = site_mail_owner_email(); $language = $ctx['language'];
    $plan = $ctx['plan']; $card = $ctx['card'];
    if ($kind === 'request_received' || $kind === 'eyeball_received') {
        if (!$plan || !in_array($plan['origin'], ['request', 'both', 'eqsl', 'eyeball'], true)) return ['skip' => '该记录不是来卡申请。'];
        if (($plan['origin'] === 'eyeball') !== ($kind === 'eyeball_received')) return ['skip' => '申请类型与邮件类型不符。'];
        require_once __DIR__ . '/request-mails.php'; require_once __DIR__ . '/request-options.php'; require_once __DIR__ . '/oqrs.php';
        $message = request_mail_applicant_message($pdo, [$plan + ['email' => $ctx['email']]], (bool) (request_options($pdo)['eyeball_requires_card'] ?? true), $force);
        return $message ? array_replace($message, ['to' => $ctx['email']]) : ['skip' => '此类邮件已关闭。'];
    }
    if (!$card) return ['skip' => '该申请尚无寄送记录（打印标签或确认寄出后生成）。'];
    $values = ['callsign' => $ctx['call'], 'card_id' => (string) $card['record_no'], 'station' => site_mail_station(), 'site_name' => (string) (app_config()['app']['site_name'] ?? 'QSL'),
        'owner_email' => $owner, 'confirm_url' => visitor_mail_confirm_url($card)];
    $sentDate = (string) ($card['sent_date'] ?: ($plan['dispatched_date'] ?? ''));
    if ($kind === 'shipping') {
        require_once __DIR__ . '/notifications.php'; require_once __DIR__ . '/tracking.php';
        $settings = notification_settings($pdo);
        if (!$settings['enabled'] && !$force) return ['skip' => '此类邮件已关闭。'];
        $rendered = notification_render($settings, $ctx['call'], (string) $card['record_no'], $language, $sentDate ?: null, tracking_get($pdo, (int) $card['id'], false));
        return $rendered + ['to' => $ctx['email'], 'reply_to' => $owner];
    }
    if ($sentDate === '') return ['skip' => '卡片尚未寄出。'];
    if ($kind === 'card_mailed') {
        require_once __DIR__ . '/notifications.php'; require_once __DIR__ . '/tracking.php';
        $tracking = tracking_get($pdo, (int) $card['id'], false);
        $line = static fn(string $lang): string => notification_tracking_values($tracking, $lang)['{tracking}'];
        $message = mail_template_message($pdo, 'card_mailed', $language, $values + ['sent_date' => $sentDate, 'tracking' => $line($language)], ['tracking' => $line(site_mail_secondary_language($language))], $force);
        // a tracking line left empty disappears with its line break
        if ($message) $message['body'] = preg_replace("/\n\n\n+/", "\n\n", $message['body']);
        return $message ? $message + ['to' => $ctx['email'], 'reply_to' => $owner] : ['skip' => '此类邮件已关闭。'];
    }
    if ($kind === 'receipt_reminder') {
        if ($card['status'] === 'received') return ['skip' => '对方已确认签收。'];
        $days = max(1, (int) floor((time() - strtotime($sentDate . ' 00:00:00 UTC')) / 86400));
        $message = mail_template_message($pdo, 'receipt_reminder', $language, $values + ['sent_date' => $sentDate, 'days' => (string) $days], [], $force);
        return $message ? $message + ['to' => $ctx['email'], 'reply_to' => $owner] : ['skip' => '此类邮件已关闭。'];
    }
    return ['skip' => '此类邮件无法在此发送。'];
}

function visitor_mail_log(PDO $pdo, string $kind, string $target, string $email, string $status, bool $manual, string $error = ''): void
{
    $pdo->prepare('INSERT INTO qsl_mail_log (kind,target,email,status,manual,error,created_at) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())')
        ->execute([$kind, $target, $email, $status, (int) $manual, mb_substr($error, 0, 250)]);
}

/** Sends a type for a target now (by hand, or for a due job). Returns ['status' => sent|skipped|failed, 'reason' => …]. */
function visitor_mail_send(PDO $pdo, string $kind, string $target, bool $manual, ?callable $sender = null): array
{
    $ctx = visitor_mail_context($pdo, $target);
    if (!$ctx['plan'] && !$ctx['card']) return ['status' => 'skipped', 'reason' => '记录不存在。'];
    if (empty(app_config()['mail']['enabled'])) return ['status' => 'skipped', 'reason' => '邮件服务尚未启用。'];
    $message = visitor_mail_message($pdo, $kind, $ctx, $manual);
    if (isset($message['skip'])) return ['status' => 'skipped', 'reason' => $message['skip']];
    require_once __DIR__ . '/request-mails.php';
    try { request_mail_send($message, $sender); }
    catch (Throwable $error) {
        visitor_mail_log($pdo, $kind, $target, $ctx['email'], 'failed', $manual, '发送失败：' . get_class($error));
        return ['status' => 'failed', 'reason' => '邮件发送失败，请检查邮件服务后重试。'];
    }
    visitor_mail_log($pdo, $kind, $target, $ctx['email'], 'sent', $manual);
    // keep the older per-type records in step, so automatic sending will not repeat what was sent by hand
    if (($kind === 'request_received' || $kind === 'eyeball_received') && $ctx['plan']) $pdo->prepare('UPDATE qsl_reply_plans SET request_mail_at=COALESCE(request_mail_at,UTC_TIMESTAMP()) WHERE id=?')->execute([$ctx['plan']['id']]);
    if ($kind === 'shipping' && $ctx['card']) $pdo->prepare("UPDATE qsl_card_notifications SET status='sent',sent_at=UTC_TIMESTAMP(),last_error='' WHERE card_id=? AND status IN ('draft','pending','scheduled','skipped','failed','unknown')")->execute([$ctx['card']['id']]);
    return ['status' => 'sent', 'reason' => ''];
}

/** A due job: the type's own sending path where it has one (it keeps its once-only record), else visitor_mail_send. */
function visitor_mail_auto(PDO $pdo, string $kind, string $target, ?callable $sender = null): array
{
    [$type, $id] = explode(':', $target); $id = (int) $id;
    if (!visitor_mail_enabled($pdo, $kind)) return ['status' => 'skipped', 'reason' => '此类邮件已关闭。'];
    if (($kind === 'request_received' || $kind === 'eyeball_received') && $type === 'plan') {
        require_once __DIR__ . '/request-mails.php';
        return request_mail_applicants($pdo, [$id], $sender) > 0 ? ['status' => 'sent', 'reason' => ''] : ['status' => 'skipped', 'reason' => '已发送或无收件邮箱。'];
    }
    if ($kind === 'shipping' && $type === 'card') {
        require_once __DIR__ . '/notifications.php';
        $pdo->prepare("UPDATE qsl_card_notifications SET status='draft' WHERE card_id=? AND status='scheduled'")->execute([$id]);
        notification_schedule($pdo, $id);
        notification_dispatch($pdo, $id, $sender ? static function (array $notice) use ($sender) { $sender(['to' => $notice['email'], 'subject' => $notice['subject'], 'body' => $notice['body'], 'language' => $notice['language'], 'reply_to' => site_mail_owner_email()]); } : null);
        $s = $pdo->prepare('SELECT status FROM qsl_card_notifications WHERE card_id=?'); $s->execute([$id]); $status = (string) $s->fetchColumn();
        return ['status' => $status === 'sent' ? 'sent' : ($status === 'failed' || $status === 'unknown' ? 'failed' : 'skipped'), 'reason' => $status];
    }
    if ($kind === 'receipt' && $type === 'plan') {
        require_once __DIR__ . '/reply-plans.php';
        reply_dispatch($pdo, $id, $sender ? static function (array $notice) use ($sender) { $sender(['to' => $notice['email'], 'subject' => $notice['subject'], 'body' => $notice['body'], 'language' => $notice['language'], 'reply_to' => site_mail_owner_email()]); } : null);
        $s = $pdo->prepare('SELECT notice_status FROM qsl_reply_plans WHERE id=?'); $s->execute([$id]); $status = (string) $s->fetchColumn();
        return ['status' => $status === 'sent' ? 'sent' : ($status === 'failed' || $status === 'unknown' ? 'failed' : 'skipped'), 'reason' => $status];
    }
    return visitor_mail_send($pdo, $kind, $target, false, $sender);
}

/** Sends the jobs that are due (each once: sent, skipped or failed, never repeated). Returns how many were sent. */
function visitor_mail_run_due(PDO $pdo, int $limit = 20, ?callable $sender = null): int
{
    $s = $pdo->prepare("SELECT id,kind,target FROM qsl_mail_jobs WHERE status='pending' AND due_at<=UTC_TIMESTAMP() ORDER BY due_at,id LIMIT " . max(1, $limit));
    $s->execute(); $sent = 0;
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $job) {
        $claim = $pdo->prepare("UPDATE qsl_mail_jobs SET status='sending',attempts=attempts+1 WHERE id=? AND status='pending'"); $claim->execute([$job['id']]);
        if ($claim->rowCount() !== 1) continue;
        try { $result = visitor_mail_auto($pdo, $job['kind'], $job['target'], $sender); }
        catch (Throwable $error) { $result = ['status' => 'failed', 'reason' => get_class($error)]; }
        $pdo->prepare('UPDATE qsl_mail_jobs SET status=?,last_error=?,sent_at=IF(?=\'sent\',UTC_TIMESTAMP(),NULL) WHERE id=?')
            ->execute([$result['status'], mb_substr((string) ($result['reason'] ?? ''), 0, 250), $result['status'], $job['id']]);
        if ($result['status'] === 'sent') $sent++;
    }
    return $sent;
}

/** PHP-native schedule: called from site.php, at most once an hour per site, after the response is sent. */
function visitor_mail_background(): void
{
    try {
        if (PHP_SAPI === 'cli' || empty(app_config()['mail']['enabled'])) return;
        $dir = dirname(__DIR__) . '/cache';
        if (!is_dir($dir) || !is_writable($dir)) return;
        $path = $dir . '/visitor-mail-tick-' . substr(hash('sha256', (string) (app_config()['db']['database'] ?? '')), 0, 16) . '.txt';
        $handle = @fopen($path, 'c+'); if (!$handle) return;
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) return;
            clearstatcache(true, $path);
            if ((int) trim((string) stream_get_contents($handle)) > time() - 3600) return;
            ftruncate($handle, 0); rewind($handle); fwrite($handle, (string) time()); fflush($handle); @chmod($path, 0600);
        } finally { flock($handle, LOCK_UN); fclose($handle); }
        visitor_mail_run_after_response(db());
    } catch (Throwable $error) { error_log('Visitor mail scheduling skipped: ' . get_class($error)); }
}

/**
 * For the card shipping page: every visitor mail that fits a card / request, with what happened so far (sent by
 * this module, or by the type's older record), a queued time, and whether it can be sent now.
 */
function visitor_mail_overview(PDO $pdo, ?int $cardId, ?int $planId): array
{
    $targets = [];
    if ($cardId) $targets[] = 'card:' . $cardId;
    if ($planId) $targets[] = 'plan:' . $planId;
    if (!$targets) throw new InvalidArgumentException('请选择寄送记录或申请。');
    $ctx = visitor_mail_context($pdo, $targets[0]);
    if (!$ctx['plan'] && !$ctx['card']) throw new InvalidArgumentException('记录不存在。');
    if ($cardId && $ctx['card'] && $ctx['plan']) $targets[] = 'plan:' . $ctx['plan']['id'];
    if ($planId && $ctx['card']) $targets[] = 'card:' . $ctx['card']['id'];
    $targets = array_values(array_unique($targets));
    $in = implode(',', array_fill(0, count($targets), '?'));
    $log = $pdo->prepare("SELECT kind,status,manual,created_at FROM qsl_mail_log WHERE target IN ($in) ORDER BY id"); $log->execute($targets);
    $last = []; $sentAt = [];
    foreach ($log->fetchAll(PDO::FETCH_ASSOC) as $row) { $last[$row['kind']] = $row; if ($row['status'] === 'sent') $sentAt[$row['kind']] = $row['created_at']; }
    $jobs = $pdo->prepare("SELECT kind,due_at,status FROM qsl_mail_jobs WHERE target IN ($in)"); $jobs->execute($targets);
    $queued = []; foreach ($jobs->fetchAll(PDO::FETCH_ASSOC) as $row) if ($row['status'] === 'pending') $queued[$row['kind']] = $row['due_at'];
    $plan = $ctx['plan']; $card = $ctx['card']; $out = [];
    $fits = [
        'request_received' => $plan && in_array($plan['origin'], ['request', 'both', 'eqsl'], true),
        'eyeball_received' => $plan && $plan['origin'] === 'eyeball',
        'shipping' => (bool) $card,
        'card_mailed' => $card && (string) ($card['sent_date'] ?: ($plan['dispatched_date'] ?? '')) !== '',
        'receipt_reminder' => $card && (string) ($card['sent_date'] ?: ($plan['dispatched_date'] ?? '')) !== '' && $card['status'] !== 'received',
    ];
    foreach ($fits as $kind => $fit) {
        if (!$fit) continue;
        $sent = $sentAt[$kind] ?? null;
        // older records of the types that keep their own
        if (!$sent && $kind === 'shipping' && ($ctx['notice']['status'] ?? '') === 'sent') $sent = $ctx['notice']['sent_at'] ?: 'yes';
        if (!$sent && ($kind === 'request_received' || $kind === 'eyeball_received') && !empty($plan['request_mail_at'])) $sent = $plan['request_mail_at'];
        $out[] = ['kind' => $kind, 'name' => visitor_mail_kinds()[$kind]['name'], 'node' => visitor_mail_kinds()[$kind]['node'], 'enabled' => visitor_mail_enabled($pdo, $kind),
            'sent_at' => $sent, 'last_status' => $last[$kind]['status'] ?? null, 'queued_at' => $queued[$kind] ?? null, 'email' => $ctx['email']];
    }
    return ['email' => $ctx['email'], 'mails' => $out];
}
