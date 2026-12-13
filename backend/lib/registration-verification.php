<?php
declare(strict_types=1);
// Sign-up e-mail verification: a one-time code is mailed before the account exists. Applies to public and
// invite sign-ups whenever site mail is enabled; accounts created by the system administrator skip it.

function registration_verification_required(): bool {
    return !empty(($GLOBALS['platform_root_config'] ?? app_config())['mail']['enabled']);
}
function registration_email_hash(string $email): string { return hash('sha256', strtolower(trim($email))); }
function registration_code_normalize($code): string {
    if (!is_string($code) || strlen($code) > 64) return '';
    $code = (string) preg_replace('/[\s-]+/', '', $code);
    return preg_match('/^[0-9]{6}$/D', $code) ? $code : '';
}

/** Mails a fresh code. Returns seconds until another code may be requested. */
function registration_send_code(PDO $pdo, $email, ?callable $sender = null): int {
    if (!registration_verification_required()) throw new InvalidArgumentException('本站未启用邮件发送，注册无需邮箱验证。');
    if (!is_string($email) || strlen($email) > 254 || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('请填写有效邮箱。');
    $email = trim($email); $key = registration_email_hash($email); $now = time();
    // all addresses together (QSL_LIMITS['registration_codes']), so the form cannot be used to mail many strangers
    require_once __DIR__ . '/rate-limit.php';
    $busy = qsl_limit('registration_codes', 'platform');
    if ($busy > 0) { qsl_limit_audit($pdo, 'registration_code'); throw new RegistrationRetryException($busy); }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT IGNORE INTO qsl_registration_codes (email_hash) VALUES (?)')->execute([$key]);
        $s = $pdo->prepare('SELECT * FROM qsl_registration_codes WHERE email_hash=? FOR UPDATE'); $s->execute([$key]); $row = $s->fetch();
        $window = (int) $row['window_start']; $sends = (int) $row['sends'];
        if ($window + 3600 <= $now) { $window = $now; $sends = 0; }
        $wait = max(0, (int) $row['sent_at'] + 60 - $now);
        if ($sends >= 5) $wait = max($wait, $window + 3600 - $now);
        if ($wait > 0) { $pdo->commit(); throw new RegistrationRetryException($wait); }
        // six digits (10 minutes, at most 5 wrong tries, 5 sends an hour)
        $code = sprintf('%06d', random_int(0, 999999)); $hash = hash('sha256', $code);
        $pdo->prepare('UPDATE qsl_registration_codes SET code_hash=?,expires_at=?,failures=0,sent_at=?,window_start=?,sends=? WHERE email_hash=?')
            ->execute([$hash, $now + 600, $now, $window, $sends + 1, $key]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    $site = ($GLOBALS['platform_root_config'] ?? app_config())['app']['site_name'] ?? 'QSL';
    $display = $code;
    // mail template "registration_code" (always sent): Chinese, with the English copy by default (the registrant's
    // language is not known yet)
    require_once __DIR__ . '/mail-templates.php';
    $mail = mail_template_message($pdo, 'registration_code', 'zh', ['code' => $display, 'site_name' => $site]);
    try {
        if ($sender) $sender($email, $mail['subject'], $mail['body']);
        else { require_once __DIR__ . '/mailer.php'; send_site_mail($email, $mail['subject'], $mail['body'], $mail['language']); }
    } catch (Throwable $e) {
        $pdo->prepare('UPDATE qsl_registration_codes SET code_hash=NULL,expires_at=0 WHERE email_hash=? AND code_hash=?')->execute([$key, $hash]);
        throw new RegistrationMailException('Registration mail failed', 0, $e);
    }
    return 60;
}

/** Checks the code (counting failures, 5 wrong tries void it) without using it up. */
function registration_check_code(PDO $pdo, string $email, $code): string {
    $code = registration_code_normalize($code);
    if ($code === '') throw new InvalidArgumentException('请填写邮件中的 6 位数字验证码。');
    $key = registration_email_hash($email);
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM qsl_registration_codes WHERE email_hash=? FOR UPDATE'); $s->execute([$key]); $row = $s->fetch();
        $live = $row && $row['code_hash'] !== null && (int) $row['expires_at'] > time();
        if (!$live || !hash_equals($row['code_hash'], hash('sha256', $code))) {
            if ($live) { $failures = (int) $row['failures'] + 1; $pdo->prepare('UPDATE qsl_registration_codes SET failures=?,code_hash=IF(?>=5,NULL,code_hash) WHERE email_hash=?')->execute([$failures, $failures, $key]); }
            $pdo->commit();
            throw new InvalidArgumentException('验证码无效、已过期或已使用，请检查或重新获取。');
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return hash('sha256', $code);
}

/** Uses the code up inside the sign-up transaction; a parallel sign-up with the same code fails here. */
function registration_consume_code(PDO $pdo, string $email, string $codeHash): void {
    $s = $pdo->prepare('DELETE FROM qsl_registration_codes WHERE email_hash=? AND code_hash=? AND expires_at>?');
    $s->execute([registration_email_hash($email), $codeHash, time()]);
    if ($s->rowCount() !== 1) throw new InvalidArgumentException('验证码无效、已过期或已使用，请检查或重新获取。');
}

class RegistrationMailException extends RuntimeException {}
class RegistrationRetryException extends RuntimeException {
    public int $wait;
    public function __construct(int $wait) { parent::__construct('Retry later'); $this->wait = $wait; }
}
