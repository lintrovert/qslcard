<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../backend/lib/installer.php';
require __DIR__ . '/../backend/lib/mailer.php';
function assert_mail(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
function app_config(): array { global $testConfig; return $testConfig; }
$base = ['site_name'=>'Mail Test','station_callsign'=>'BA1TEST','admin_username'=>'admin','admin_password'=>'TestPassword123!','admin_password_confirm'=>'TestPassword123!','db_host'=>'127.0.0.1','db_port'=>'3306','db_name'=>'test','db_username'=>'root'];
$parsed = install_config($base);
assert_mail(!$parsed['backend']['mail']['enabled'] && $parsed['backend']['app']['admin_email'] === '', 'Optional defaults failed');
foreach (['admin_email' => 'bad', 'mail_enabled' => 'on'] as $key => $value) {
    $rejected = false;
    try { install_config(array_merge($base, [$key=>$value])); } catch (RuntimeException $e) { $rejected = true; }
    assert_mail($rejected, 'Invalid mail input accepted');
}
$smtp = ['mail_enabled'=>'on','mail_transport'=>'smtp','mail_from_address'=>'sender@example.test','smtp_host'=>'smtp.example.test','smtp_port'=>'587','smtp_encryption'=>'tls','smtp_auth'=>'on','smtp_username'=>'sender@example.test','smtp_password'=>'test-secret'];
$mailConfig = install_mail_config($smtp, 'Mail Test');
$mailer = create_mailer($mailConfig);
assert_mail($mailer->SMTPSecure === 'tls' && $mailer->SMTPAuth && $mailer->SMTPOptions['ssl']['verify_peer'], 'STARTTLS configuration failed');
$smtp['smtp_encryption'] = 'ssl'; $smtp['smtp_port'] = '465';
assert_mail(create_mailer(install_mail_config($smtp, 'Mail Test'))->SMTPSecure === 'ssl', 'SMTPS configuration failed');
$smtp['smtp_encryption'] = 'none'; $rejected = false;
try { install_mail_config($smtp, 'Mail Test'); } catch (RuntimeException $e) { $rejected = true; }
assert_mail($rejected, 'Plaintext authentication accepted');
$phpMail = install_mail_config(['mail_enabled'=>'on','mail_transport'=>'mail','mail_from_address'=>'sender@example.test'], 'Mail Test');
assert_mail(create_mailer($phpMail)->Mailer === 'mail', 'PHP mail transport failed');
$root = sys_get_temp_dir() . '/qsl-mail-' . bin2hex(random_bytes(6)); mkdir($root);
$proc = null;
try {
    $proc = proc_open([PHP_BINARY, __DIR__ . '/smtp-fixture.php', $root . '/port', $root . '/message'], [['pipe','r'],['file',$root . '/out','a'],['file',$root . '/err','a']], $pipes);
    for ($i=0; $i<50 && !file_exists($root . '/port'); $i++) { usleep(100000); }
    assert_mail(file_exists($root . '/port'), 'SMTP fixture did not start');
    $mailConfig['host'] = '127.0.0.1'; $mailConfig['port'] = (int) file_get_contents($root . '/port');
    $mailConfig['encryption'] = 'none'; $mailConfig['auth'] = false; $mailConfig['password'] = '';
    $testConfig = ['mail' => $mailConfig,'app'=>['admin_email'=>'owner@example.test']];
    send_site_mail('admin@example.test', 'QSL test', 'Local SMTP delivery test');
    assert_mail(file_exists($root . '/message'), 'SMTP delivery not received');
    $message = file_get_contents($root . '/message');
    // HTML with a plain-text alternative: read each part
    $part=static function(string $type)use($message):string{if(!preg_match('~Content-Type: '.preg_quote($type,'~').';[^\r\n]*\r?\nContent-Transfer-Encoding: base64\r?\n\r?\n([A-Za-z0-9+/=\r\n]+?)\r?\n\r?\n~',$message,$m))return '';return base64_decode(preg_replace('/\s+/','',$m[1]));};
    $body=$part('text/plain');$html=$part('text/html');
    assert_mail(str_contains($message,'admin@example.test')&&str_contains($body,'Local SMTP delivery test')&&str_ends_with(trim($body),site_mail_footer()."\n\n".site_mail_signature('zh').' - https://www.npcteam.com'),'SMTP message and footer incorrect');
    assert_mail(str_contains($html,'Powered By <a href="https://www.npcteam.com">NPCTeam</a>')&&str_contains($html,'Local SMTP delivery test'),'HTML part with the NPCTeam link');
    assert_mail(!str_contains($message,'Reply-To: owner@example.test'),'System mail: no owner Reply-To (replies reach the sending mailbox)');
    // a new request alert: a reply goes to the applicant instead (an invalid address changes nothing)
    $reply = new \PHPMailer\PHPMailer\PHPMailer(true); $reply->addReplyTo('owner@example.test');
    site_mail_reply_to($reply, 'not an address'); assert_mail(array_column($reply->getReplyToAddresses(),0) === ['owner@example.test'], 'Invalid Reply-To ignored');
    site_mail_reply_to($reply, 'applicant@example.test'); assert_mail(array_column($reply->getReplyToAddresses(),0) === ['applicant@example.test'], 'Reply-To replaced by the applicant');
    foreach(['zh','en','ja','fr','ru'] as $language)assert_mail(substr_count(site_mail_body(site_mail_body('Test',$language),$language),site_mail_footer($language))===1,'Footer duplicate');
    assert_mail(strpos($message, 'test-secret') === false, 'Secret in message');
    echo "PASS: optional settings, validation, TLS options, PHP mail configuration, local SMTP delivery, credential privacy\n";
} finally {
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
    foreach (['port','message','out','err'] as $file) { if (is_file($root . '/' . $file)) { unlink($root . '/' . $file); } }
    rmdir($root);
}
