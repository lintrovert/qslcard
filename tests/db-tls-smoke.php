<?php
declare(strict_types=1);
// Encrypted database connections (backend/lib/db-tls.php): a database account that only accepts TLS works with the option,
// a certificate that does not match is refused, and nothing falls back to an unencrypted connection.
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $password = getenv('QSL_TEST_DB_PASSWORD') ?: '';
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/local-cache.php';
require __DIR__ . '/../backend/lib/platform.php';
require __DIR__ . '/../backend/lib/backup.php';

$checks = 0;
$check = static function (bool $ok, string $what) use (&$checks): void { if (!$ok) throw new RuntimeException('FAILED: ' . $what); $checks++; };
$connect = static fn(array $db): PDO => new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port']), $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10] + db_tls_options($db));
$cipher = static fn(PDO $pdo): string => (string) $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM)[1];
$refused = static function (callable $work): bool { try { @$work(); return false; } catch (PDOException) { return true; } };

$check(db_tls_options([]) === [] && db_tls_options(['ssl' => false, 'ssl_ca' => '']) === [], 'no option leaves the connection as it was');
$check(db_tls_options(['ssl' => true, 'ssl_ca' => '/ca.pem'])[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] === true, 'a CA file always means a checked certificate');

$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$name = 'qsl_tls_' . bin2hex(random_bytes(4)); $secret = bin2hex(random_bytes(16)); $ca = tempnam(sys_get_temp_dir(), 'qslca');
$db = ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $name, 'password' => $secret, 'charset' => 'utf8mb4'];
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    foreach (['%', 'localhost'] as $host) {
        $admin->exec("CREATE USER '$name'@'$host' IDENTIFIED BY '$secret' REQUIRE SSL");
        $admin->exec("GRANT ALL PRIVILEGES ON `$name`.* TO '$name'@'$host'");
    }
    $check($refused(static fn() => $connect($db)), 'the account refuses an unencrypted connection');
    $check($cipher($connect(['ssl' => true] + $db)) !== '', "'ssl' => true connects, encrypted");

    // a certificate authority that did not sign the server's certificate
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$key) throw new RuntimeException('OpenSSL cannot create a test key: set OPENSSL_CONF (tests/local-env.ps1 does)');
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'Unrelated CA'], $key), null, $key, 2), $pem); file_put_contents($ca, $pem);
    $check($refused(static fn() => $connect(['ssl_ca' => $ca] + $db)), 'a certificate from another authority is refused');
    $check($refused(static fn() => $connect(['ssl_ca' => $ca, 'ssl' => true] + $db)), "'ssl' does not switch the certificate check off");
    $check($refused(static fn() => $connect(['ssl_ca' => $ca . '.missing'] + $db)), 'a missing CA file is refused');
    $open = ['username' => $user, 'password' => $password] + $db;   // an account that would also accept an unencrypted connection
    $check($refused(static fn() => $connect(['ssl_ca' => $ca] + $open)), 'no fallback to an unencrypted connection');

    // the site's own connections
    $GLOBALS['platform_root_config'] = ['db' => ['ssl' => true] + $db];
    $check($cipher(platform_db()) !== '', 'the site connects encrypted');
    $check((int) platform_db()->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() > 10, 'tables are created over the encrypted connection');
    $check($cipher(backup_connection(['ssl' => true] + $db)) !== '', 'backups connect encrypted');
    foreach (['backend/lib/bootstrap.php' => 1, 'backend/lib/platform.php' => 3, 'backend/lib/backup.php' => 1, 'backend/cli/init-vault-runtime.php' => 1] as $file => $count) {
        $source = (string) file_get_contents(dirname(__DIR__) . '/' . $file);
        $check(substr_count($source, 'new PDO(') === $count && substr_count($source, 'db_tls_options($db)') === $count, 'every connection in ' . $file . ' uses the TLS options');
    }
} finally {
    foreach (['%', 'localhost'] as $host) $admin->exec("DROP USER IF EXISTS '$name'@'$host'");
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    @unlink($ca);
}
echo "PASS: $checks checks: encrypted database connections, certificate check, no unencrypted fallback, site and backup connections.\n";
