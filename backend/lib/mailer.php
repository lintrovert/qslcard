<?php
declare(strict_types=1);
require_once __DIR__ . '/mail-content.php';
require_once __DIR__ . '/../vendor/phpmailer/src/Exception.php';
require_once __DIR__ . '/../vendor/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/../vendor/phpmailer/src/SMTP.php';

function create_mailer(array $config): \PHPMailer\PHPMailer\PHPMailer
{
    if (empty($config['enabled'])) { throw new RuntimeException('邮件功能未启用。'); }
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->CharSet = 'UTF-8';
    $mail->Encoding = 'base64';
    $mail->SMTPDebug = 0;
    $mail->Timeout = (int) ($config['timeout'] ?? 15);
    $mail->getSMTPInstance()->Timelimit = $mail->Timeout;
    if (($config['transport'] ?? 'smtp') === 'smtp') {
        $mail->isSMTP();
        $mail->Host = $config['host'];
        $mail->Port = (int) $config['port'];
        $mail->SMTPAuth = (bool) $config['auth'];
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        $mail->SMTPSecure = $config['encryption'] === 'none' ? '' : $config['encryption'];
        if ($mail->SMTPAuth && $mail->SMTPSecure === '') { throw new RuntimeException('SMTP 身份验证需要加密连接。'); }
        $mail->SMTPAutoTLS = $config['encryption'] !== 'none';
        $mail->SMTPOptions = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]];
        if ($mail->SMTPAuth && ($config['auth_type'] ?? 'password') === 'oauth') {
            // signed in with Google / Microsoft (mail-oauth.php): the authorized account signs in and sends
            require_once __DIR__ . '/mail-oauth-token.php';
            $owner = (string) ($config['oauth_owner'] ?? MAIL_OAUTH_SITE);
            $account = mail_oauth_account($owner);
            if ($account === null) { throw new MailOAuthError('发信邮箱尚未授权，请在设置中完成授权。'); }
            $mail->AuthType = 'XOAUTH2'; $mail->Username = $account['email']; $mail->Password = '';
            $mail->setOAuth(new QslMailOAuth($owner));
            $config['from_address'] = $account['email'];
        }
    } elseif ($config['transport'] === 'mail') {
        $mail->isMail();
    } else { throw new RuntimeException('不支持的邮件传输方式。'); }
    $mail->setFrom($config['from_address'], $config['from_name']);
    if (!empty($config['reply_to'])) { $mail->addReplyTo($config['reply_to']); }
    return $mail;
}

/**
 * $replyTo: who a reply reaches instead of the usual address, e.g. the applicant. $station: the call sign signing the
 * mail when it is not this account's (password mails of a member, sent at the platform level).
 */
function send_site_mail(string $recipient, string $subject, string $body, string $language = 'zh', ?string $replyTo = null, ?string $station = null): void
{
    $mail = create_mailer(site_mail_config());
    site_mail_reply_to($mail, $replyTo);
    $mail->addAddress($recipient);
    $mail->Subject = $subject;
    site_mail_apply($mail, $body, $language, $station);   // automatic-mail line + station / Powered By NPCTeam signature
    try { $mail->send(); }
    catch (\Throwable $error) {
        // an authorization that needs the person (expired, app removed) says so; nothing else of the server's answer is shown
        for ($cause = $error; $cause; $cause = $cause->getPrevious()) if ($cause instanceof MailOAuthError) throw new RuntimeException($cause->getMessage());
        // Never expose SMTP server responses, credentials or recipient data.
        throw new RuntimeException('邮件发送失败，请检查服务器、端口、加密方式及授权码。');
    } finally { $mail->smtpClose(); }
}

/**
 * The sending settings. System mails and mails to station owners keep the site's own Reply-To only when one is set
 * in Settings → Mail (and never on members' accounts); otherwise a reply reaches the sending mailbox. Mails to visitors
 * set the station owner as their Reply-To themselves (site_mail_reply_to with site_mail_owner_email).
 */
function site_mail_config(): array {
    $config=app_config();$mail=$config['mail']??[];
    if(!empty($GLOBALS['platform_tenant']))unset($mail['reply_to']);
    return $mail;
}
