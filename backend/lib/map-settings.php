<?php
declare(strict_types=1);

function qsl_map_settings(): array
{
    $row = db()->query('SELECT map_type,tile_url,origin_grid,attribution,show_labels FROM qsl_map_settings WHERE id=1')->fetch();
    return $row ?: ['map_type' => 'xyz', 'tile_url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
        'origin_grid' => app_config()['app']['origin_grid'] ?? 'OM89XP', 'attribution' => 'OpenStreetMap contributors', 'show_labels' => 0];
}

const QSL_MAP_KEYS = ['qso', 'dxcc', 'cards'];   // the QSO map, the DXCC map, the received-card map (and public gallery)

/** Tiles of one map: its own setting when it has one, otherwise the shared default (the station grid is always shared). */
function qsl_map_settings_for(string $map): array
{
    $default = qsl_map_settings();
    if (!in_array($map, QSL_MAP_KEYS, true)) return $default;
    $own = qsl_map_overrides()[$map] ?? null;
    return $own ? ['origin_grid' => $default['origin_grid']] + $own : $default;
}

/** Each map's own tiles, or null where the map uses the default. */
function qsl_map_overrides(): array
{
    $result = array_fill_keys(QSL_MAP_KEYS, null);
    try { $rows = db()->query('SELECT map_key,map_type,tile_url,attribution,show_labels FROM qsl_map_overrides')->fetchAll(); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return $result; throw $error; }   // 42S02: table not created yet (before the schema update)
    foreach ($rows as $row) if (array_key_exists($row['map_key'], $result)) $result[$row['map_key']] = ['map_type' => $row['map_type'], 'tile_url' => $row['tile_url'], 'attribution' => $row['attribution'], 'show_labels' => (int) $row['show_labels']];
    return $result;
}

function validate_map_settings(array $data): array
{
    $type = $data['map_type'] ?? '';
    $url = $data['tile_url'] ?? '';
    $attribution = $data['attribution'] ?? '';
    if (!in_array($type, ['xyz', 'tianditu_c', 'tianditu_w'], true) || !is_string($url) || strlen($url) > 2048 || !is_string($attribution) || strlen($attribution) > 180) {
        throw new InvalidArgumentException('地图设置格式不正确。');
    }
    $url = preg_replace('/^http:\/\//i', 'https://', trim($url));
    $parts = parse_url($url);
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || preg_match('/[\s<>"\x00-\x1F]/', $url)) {
        throw new InvalidArgumentException('地图地址必须是有效的 HTTPS 瓦片服务地址。');
    }
    if ($type === 'xyz') {
        foreach (['{z}', '{x}', '{y}'] as $part) { if (strpos($url, $part) === false) { throw new InvalidArgumentException('XYZ 地址需包含 {z}、{x}、{y}。'); } }
        preg_match_all('/\{([^}]+)\}/', $url, $matches);
        foreach ($matches[1] as $part) { if (!in_array($part, ['s', 'z', 'x', 'y', 'r'], true)) { throw new InvalidArgumentException('XYZ 地址包含不支持的占位符。'); } }
    } else {
        $suffix = $type === 'tianditu_c' ? 'c' : 'w';
        if (!preg_match('/^t[0-7]\.tianditu\.gov\.cn$/iD', $parts['host']) || !preg_match('~^/(img|vec|ter)_' . $suffix . '/wmts$~iD', $parts['path'] ?? '')) {
            throw new InvalidArgumentException('天地图地址和选择的坐标系不一致。');
        }
        parse_str($parts['query'] ?? '', $params);
        if (!isset($params['tk']) || !is_string($params['tk']) || !preg_match('/^[a-zA-Z0-9]+$/D', $params['tk'])) { throw new InvalidArgumentException('天地图地址缺少有效 tk。'); }
    }
    $details = incoming_details(['incoming_grid' => $data['origin_grid'] ?? '']);
    if ($details['incoming_grid'] === '') { throw new InvalidArgumentException('请填写原点网格坐标。'); }
    $labels = $data['show_labels'] ?? false;
    if (!in_array($labels, [false, true, 0, 1, '0', '1'], true)) { throw new InvalidArgumentException('注记开关无效。'); }
    return ['map_type' => $type, 'tile_url' => $url, 'origin_grid' => $details['incoming_grid'], 'attribution' => trim($attribution), 'show_labels' => (int) $labels];
}
