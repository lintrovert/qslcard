# PHPMailer

Source: https://github.com/PHPMailer/PHPMailer/tree/v7.1.1

Bundled unmodified files: src/PHPMailer.php, src/SMTP.php, src/Exception.php,
LICENSE, VERSION, composer.json. License: LGPL-2.1.

Only the SMTP and PHP mail() transports are used. OAuth dependencies are not
bundled: XOAUTH2 sign-in uses backend/lib/mail-oauth-token.php, which declares
the PHPMailer\PHPMailer\OAuthTokenProvider interface (src/OAuthTokenProvider.php
is not bundled) and fetches tokens itself. Replace these upstream files together
when updating this dependency, and keep that interface in step with upstream.
