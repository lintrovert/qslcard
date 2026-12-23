<?php
declare(strict_types=1);
// 用户设置 → 账号与安全 → 台站: this account's stations (call sign, grid, DXCC entity and zones, whether visitors may request cards for
// it, active, default). GET: the stations and the DXCC entity list for the form (?guess=CALL: DXCC and zones for a call
// sign). POST {action: save, id?, station} / {action: delete, id}.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/stations.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
$answer = static function (PDO $pdo): void {
    json_response(['data' => ['stations' => stations_list($pdo), 'entities' => array_map(static fn(array $e) => ['adif' => $e['adif'], 'name' => $e['name']], dxcc_entity_list())]]);
};
try {
    $pdo = db();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['guess'])) {
            $call = is_string($_GET['guess']) ? strtoupper(trim($_GET['guess'])) : '';
            json_response(['data' => preg_match('/^[A-Z0-9\/]{2,32}$/D', $call) ? dxcc_lookup($call) : null]);
        }
        $answer($pdo);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $input = read_json(); $action = $input['action'] ?? '';
    $id = isset($input['id']) ? filter_var($input['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
    if ($id === false) throw new InvalidArgumentException('台站不存在。');
    if ($action === 'save') {
        $saved = station_save($pdo, $id, is_array($input['station'] ?? null) ? $input['station'] : []);
        business_audit($pdo, $id ? 'station_update' : 'station_create', 'station', (string) $saved, ['call_sign' => strtoupper((string) ($input['station']['callsign'] ?? ''))]);
    } elseif ($action === 'delete' && $id) {
        station_delete($pdo, $id);
        business_audit($pdo, 'station_delete', 'station', (string) $id, []);
    } else throw new InvalidArgumentException('不支持的操作。');
    qsl_public_cache_bump();   // request page, public log and maps show the change at once
    $answer($pdo);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Stations error: ' . get_class($error)); json_response(['error' => '台站读写失败，请检查数据库连接及读写权限。'], 500); }
