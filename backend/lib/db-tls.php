<?php
declare(strict_types=1);

/**
 * PDO options for an encrypted connection to the database server in $db (the 'db' block of backend/config.php).
 * 'ssl_ca' (path of a CA file): encrypted, the certificate and its host name are checked.
 * 'ssl' => true: encrypted, the certificate is not checked. For servers whose certificate names no host: PHP cannot check the CA alone.
 * Neither: not encrypted. A server without TLS is refused when either is set.
 */
function db_tls_options(array $db): array
{
    if (!empty($db['ssl_ca'])) return [PDO::MYSQL_ATTR_SSL_CA => $db['ssl_ca'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
    if (!empty($db['ssl'])) return [PDO::MYSQL_ATTR_SSL_CIPHER => 'DEFAULT', PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false];
    return [];
}
