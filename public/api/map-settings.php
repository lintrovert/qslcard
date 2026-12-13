<?php
declare(strict_types=1);
// Map tiles: the shared default (fields at the top level, as before) and, per map (qso, dxcc, cards), either null
// (uses the default) or its own tiles. PUT without "overrides" leaves the per-map settings as they are.
// A member also gets "use_site" (whether their maps follow the site map) and "site" (its source type only: the
// address and key stay hidden); PUT {"use_site": true} switches to the site map and keeps their own tiles stored.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/received.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
$answer = static function (): void {
    $row = qsl_map_row();
    $data = qsl_map_stored($row) + ['overrides' => qsl_map_own_overrides()];
    if (qsl_map_member()) {
        $site = qsl_map_site()['default'];
        $data += ['use_site' => qsl_map_uses_site($row), 'site' => ['map_type' => $site['map_type'], 'keyed' => $site['map_type'] !== 'xyz' || strpos($site['tile_url'], '?') !== false]];
    }
    json_response(['data' => $data]);
};
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') $answer();
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') { json_response(['error' => '不支持的请求方法。'], 405); }
    $input = read_json();
    $row = qsl_map_row();
    $current = qsl_map_stored($row);
    $member = qsl_map_member();
    if (array_key_exists('use_site', $input) && (!$member || !is_bool($input['use_site']))) throw new InvalidArgumentException('地图设置格式不正确。');
    if ($member && ($input['use_site'] ?? false) === true) {
        // the site map: only the choice changes; this account's own tiles stay stored for switching back
        db()->prepare('INSERT INTO qsl_map_settings (id,map_type,tile_url,origin_grid,attribution,show_labels,use_site_map) VALUES (1,?,?,?,?,?,1)
            ON DUPLICATE KEY UPDATE use_site_map=1')->execute([$current['map_type'], $current['tile_url'], $current['origin_grid'], $current['attribution'], $current['show_labels']]);
        if (!qsl_map_uses_site($row)) business_audit(db(), 'settings_map', 'settings', 'map', ['fields' => ['use_site_map']]);
        $answer();
    }
    unset($input['use_site']);
    $input['origin_grid'] = $current['origin_grid'];
    $settings = validate_map_settings($input);
    $overrides = null;
    if (array_key_exists('overrides', $input)) {
        if (!is_array($input['overrides']) || array_diff(array_keys($input['overrides']), QSL_MAP_KEYS)) throw new InvalidArgumentException('地图设置格式不正确。');
        $overrides = [];
        foreach (QSL_MAP_KEYS as $key) {
            $own = $input['overrides'][$key] ?? null;
            if ($own === null) { $overrides[$key] = null; continue; }
            if (!is_array($own)) throw new InvalidArgumentException('地图设置格式不正确。');
            $valid = validate_map_settings(['origin_grid' => $current['origin_grid']] + $own);
            unset($valid['origin_grid']); $overrides[$key] = $valid;
        }
    }
    $changed = business_audit_changed($current, $settings);
    if ($member && qsl_map_uses_site($row)) $changed[] = 'use_site_map';
    $before = qsl_map_own_overrides();
    $pdo = db(); $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO qsl_map_settings (id,map_type,tile_url,origin_grid,attribution,show_labels,use_site_map) VALUES (1,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE map_type=VALUES(map_type),tile_url=VALUES(tile_url),attribution=VALUES(attribution),show_labels=VALUES(show_labels),use_site_map=VALUES(use_site_map)')
            ->execute([...array_values($settings), $member ? 0 : null]);
        if ($overrides !== null) {
            foreach ($overrides as $key => $own) {
                if ($own === $before[$key]) continue;
                $changed[] = 'map_' . $key;
                if ($own === null) { $pdo->prepare('DELETE FROM qsl_map_overrides WHERE map_key=?')->execute([$key]); continue; }
                $pdo->prepare('INSERT INTO qsl_map_overrides (map_key,map_type,tile_url,attribution,show_labels) VALUES (?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE map_type=VALUES(map_type),tile_url=VALUES(tile_url),attribution=VALUES(attribution),show_labels=VALUES(show_labels)')
                    ->execute([$key, $own['map_type'], $own['tile_url'], $own['attribution'], $own['show_labels']]);
            }
        }
        if ($changed) business_audit($pdo, 'settings_map', 'settings', 'map', ['fields' => $changed]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $answer();
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Map settings error: ' . get_class($error)); json_response(['error' => '地图设置读写失败，请检查数据库连接及读写权限。'], 500); }
