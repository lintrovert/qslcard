<?php
declare(strict_types=1);
// Owner alert e-mail when a visitor confirms receipt by QR scan. One alert per card (first receipt only),
// sent only to the account's verified admin e-mail, after the visitor's response has been returned.
require_once __DIR__ . '/email-verification.php';
require_once __DIR__ . '/mail-content.php';

function receipt_alert_settings(PDO $pdo): array {
    $row = $pdo->query('SELECT enabled,include_message FROM qsl_receipt_alerts WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    return ['enabled' => (bool) ($row['enabled'] ?? false), 'include_message' => (bool) ($row['include_message'] ?? true)];
}

function receipt_alert_save(PDO $pdo, array $input): array {
    if (!is_bool($input['enabled'] ?? null) || !is_bool($input['include_message'] ?? null)) throw new InvalidArgumentException('请选择签收提醒开关。');
    $pdo->prepare('INSERT INTO qsl_receipt_alerts (id,enabled,include_message) VALUES (1,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),include_message=VALUES(include_message)')
        ->execute([(int) $input['enabled'], (int) $input['include_message']]);
    return receipt_alert_settings($pdo);
}

/** Where the alert would go and whether it can be sent; never throws for a missing setup. */
function receipt_alert_recipient(PDO $pdo): array {
    $config = app_config(); $app = $config['app'] ?? []; $mailEnabled = !empty($config['mail']['enabled']);
    if (empty($app['admin_password_hash'])) return ['email' => '', 'verified' => false, 'ready' => false, 'reason' => '当前为免账号模式，无法发送签收提醒。'];
    $account = admin_account($pdo, $app);
    $state = email_verification_state($pdo, $account, $mailEnabled);
    $reason = !$mailEnabled ? '本站未启用邮件发送。' : ($account['email'] === '' ? '请先在账号设置中填写管理员邮箱。' : (!$state['verified'] ? '管理员邮箱尚未验证，请先在账号设置中完成验证。' : ''));
    return ['email' => $account['email'], 'verified' => $state['verified'], 'ready' => $reason === '', 'reason' => $reason];
}

/** The alert (mail template "receipt_alert", in the station call sign's language): ['subject','body','language']. */
function receipt_alert_message(array $card, bool $includeMessage, string $siteName, ?PDO $pdo = null): array {
    require_once __DIR__ . '/mail-templates.php';
    $clean = static fn($v) => trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v) ?? '');
    $language = site_mail_station_language();
    $words = static fn(string $l): array => [
        'zh' => ['未记录', '对方留言：', '对方留下了留言，请登录系统查看。'], 'en' => ['not recorded', 'Their message:', 'They left a message; sign in to read it.'],
        'ja' => ['未記録', '相手のメッセージ：', '相手がメッセージを残しました。ログインしてご確認ください。'], 'fr' => ['non indiquée', 'Son message :', 'Un message a été laissé ; connectez-vous pour le lire.'],
        'ru' => ['не указана', 'Сообщение:', 'Оставлено сообщение; войдите, чтобы прочитать его.'],
    ][$l] ?? ['未记录', '对方留言：', '对方留下了留言，请登录系统查看。'];
    $message = $clean($card['visitor_message'] ?? '');
    // {message}: a block with its own blank lines (empty without a message)
    $block = static function (string $l) use ($message, $includeMessage, $words): string {
        if ($message === '') return '';
        $w = $words($l);
        return $includeMessage ? "\n" . $w[1] . "\n" . mb_substr($message, 0, 2000) . "\n" : "\n" . $w[2] . "\n";
    };
    $values = ['callsign' => $clean($card['call_sign']), 'card_id' => $clean($card['record_no']), 'sent_date' => $card['sent_date'] ?: $words($language)[0],
        'received_date' => $card['received_date'] ?: date('Y-m-d'), 'message' => $block($language), 'station' => site_mail_station(), 'site_name' => $siteName];
    $secondary = site_mail_secondary_language($language);
    $built = static function () use ($values, $language): array {   // without a database (tests): the built-in texts
        $d = mail_template_defaults('receipt_alert'); $map = []; foreach ($values as $k => $v) $map['{' . $k . '}'] = (string) $v;
        return ['language' => $language, 'subject' => preg_replace('/[\r\n]+/', ' ', strtr($d['subject_' . $language], $map)), 'body' => strtr($d['body_' . $language], $map)];
    };
    if (!$pdo) return $built();
    // the switch is checked by the caller (receipt alert settings); render even when the template row says otherwise
    $settings = mail_template_settings($pdo, 'receipt_alert');
    $map = static function (array $v): array { $o = []; foreach ($v as $k => $x) $o['{' . $k . '}'] = (string) $x; return $o; };
    $secondaryValues = array_replace($values, ['message' => $block($secondary), 'sent_date' => $card['sent_date'] ?: $words($secondary)[0]]);
    return ['language' => $language, 'subject' => mb_substr(preg_replace('/[\r\n]+/', ' ', strtr($settings['subject_' . $language], $map($values))), 0, 300),
        'body' => site_mail_template_body($settings, $language, $map($values), $map($secondaryValues))];
}

/** Returns 'disabled' | 'skipped' | 'sent' | 'failed'. Never throws: the visitor's receipt is already saved. */
function receipt_alert_dispatch(PDO $pdo, array $card, ?callable $sender = null): string {
    try {
        $settings = receipt_alert_settings($pdo);
        require_once __DIR__ . '/site-features.php';
        if (!$settings['enabled'] || !site_feature('receipt_alerts')) return 'disabled';   // also off for the whole site (站点功能)
        $recipient = receipt_alert_recipient($pdo);
        if (!$recipient['ready']) return 'skipped';
        $mail = receipt_alert_message($card, $settings['include_message'], (string) (app_config()['app']['site_name'] ?? 'QSL'), $pdo);
        ($sender ?? 'receipt_alert_transport')($recipient['email'], $mail['subject'], $mail['body'], $mail['language']);
        return 'sent';
    } catch (Throwable $error) {
        error_log('Receipt alert not sent: ' . get_class($error));
        return 'failed';
    }
}

function receipt_alert_transport(string $to, string $subject, string $body, string $language = 'zh'): void {
    require_once __DIR__ . '/mailer.php';
    $mail = create_mailer(site_mail_config());
    try { $mail->addAddress($to); $mail->Subject = $subject; site_mail_apply($mail, $body, $language); $mail->send(); }
    finally { $mail->smtpClose(); }
}
