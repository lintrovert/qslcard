<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$path = __DIR__ . '/../wavelog-db.config.php';
if (!is_file($path)) {
    fwrite(STDERR, "Missing backend/wavelog-db.config.php\n");
    exit(1);
}
$config = require $path;
try {
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 12];
    if (!empty($config['ssl_ca'])) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $config['ssl_ca'];
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']), $config['username'], $config['password'], $options);
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $server = $pdo->query('SELECT VERSION() AS version, DATABASE() AS database_name')->fetch();
    $tls = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch();
    $tables = $pdo->prepare('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME');
    $tables->execute([$config['database']]);
    $all = $tables->fetchAll();
    $result = ['server' => $server, 'tls_cipher' => $tls['Value'] ?? '', 'table_count' => count($all), 'tables' => $all, 'related' => []];
    $columns = $pdo->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $indexes = $pdo->prepare('SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    foreach ($all as $table) {
        $name = $table['TABLE_NAME'];
        if ($name !== 'TABLE_HRD_CONTACTS_V01' && !preg_match('/oqrs|qsl|station|logbook|^.*cloudlog$|^.*(qso|qsos)$/i', $name)) {
            continue;
        }
        $columns->execute([$config['database'], $name]);
        $indexes->execute([$config['database'], $name]);
        $entry = ['name' => $name, 'columns' => $columns->fetchAll(), 'indexes' => $indexes->fetchAll()];
        // Only aggregate counts; do not read contact details or message contents.
        $entry['count'] = (int) $pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $name) . '`')->fetchColumn();
        $result['related'][] = $entry;
    }
    $relations = $pdo->prepare('SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME,COLUMN_NAME');
    $relations->execute([$config['database']]);
    $result['foreign_keys'] = $relations->fetchAll();
    $result['oqrs_stations'] = $pdo->query('SELECT station_id, station_callsign, oqrs FROM station_profile')->fetchAll();
    $pdo->rollBack();
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $code = $error instanceof PDOException ? ($error->errorInfo[1] ?? $error->getCode()) : $error->getCode();
    fwrite(STDERR, 'Read-only inspection failed; driver code=' . $code . "; check network, credentials, database name and TLS settings.\n");
    exit(1);
}
