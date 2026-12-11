<?php
declare(strict_types=1);
// The signed-in account's Public Log settings: on / off, time of day shown, call-sign search, map, QSOs per page.
// GET also says whether the system administrator allows public logs and gives the station call sign for the links.
// While public logs are not allowed the settings can still be read but not switched on.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/public-log.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
$answer = static function (PDO $pdo): void {
    $bridge = oqrs_config();
    json_response(['data' => public_log_settings($pdo) + ['allowed' => public_log_allowed(), 'station' => public_log_station(),
        'tenant' => $GLOBALS['platform_tenant']['id'] ?? null, 'configured' => !empty($bridge['enabled']) && (bool) ($bridge['station_ids'] ?? [])]]);
};
try {
    $pdo = db();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') $answer($pdo);
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') json_response(['error' => '不支持的请求方法。'], 405);
    $settings = validate_public_log_settings(read_json());
    if ($settings['enabled'] && !public_log_allowed()) throw new InvalidArgumentException('系统管理员尚未允许公开日志。');
    $pdo->beginTransaction();
    try {
        $changed = public_log_save($pdo, $settings);
        if ($changed) business_audit($pdo, 'settings_public_log', 'settings', 'public_log', ['fields' => $changed]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    if ($changed) qsl_public_cache_bump();   // visitors see the change at once
    $answer($pdo);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Public log settings error: ' . get_class($error)); json_response(['error' => '公开日志设置读写失败，请检查数据库连接及读写权限。'], 500); }
