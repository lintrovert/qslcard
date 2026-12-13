<?php
declare(strict_types=1);
// SMTP XOAUTH2 for PHPMailer: it asks this object for "user=<address>^Aauth=Bearer <token>^A^A" (base64) while signing
// in. PHPMailer's OAuthTokenProvider interface is declared here because its OAuth files are not bundled
// (backend/vendor/phpmailer/UPSTREAM.md); the token comes from mail-oauth.php.

namespace PHPMailer\PHPMailer {
    if (!interface_exists(OAuthTokenProvider::class, false)) {
        interface OAuthTokenProvider { public function getOauth64(); }
    }
}

namespace {
    require_once __DIR__ . '/mail-oauth.php';

    final class QslMailOAuth implements \PHPMailer\PHPMailer\OAuthTokenProvider
    {
        public function __construct(private readonly string $owner) {}

        public function getOauth64(): string
        {
            $token = mail_oauth_access_token($this->owner);
            return base64_encode('user=' . $token['email'] . "\001auth=Bearer " . $token['token'] . "\001\001");
        }
    }
}
