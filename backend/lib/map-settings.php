<?php
declare(strict_types=1);

// Map tiles. The system administrator's settings are the site map. A member uses the site map unless they choose their
// own (qsl_map_settings.use_site_map: 1 = the site map, 0 = their own, NULL = not chosen yet: an account that never
// changed the built-in map follows the site map). A member never sees the site map's address or key; their pages and
// public pages still load its tiles.
const QSL_MAP_KEYS = ['qso', 'dxcc', 'cards'];   // the QSO map, the DXCC map, the received-card map (and public gallery)

function qsl_map_builtin(): array
{
    return ['map_type' => 'xyz', 'tile_url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', 'attribution' => 'OpenStreetMap contributors', 'show_labels' => 0];
}

/** True for a member account (whose map may follow the site map). */
function qsl_map_member(): bool
{
    return !empty($GLOBALS['platform_tenant']) && function_exists('platform_db') && isset($GLOBALS['platform_root_config']['db']);
}

/** This account's own map row, as stored (null when none yet). */
function qsl_map_row(): ?array
{
    $row = db()->query('SELECT map_type,tile_url,origin_grid,attribution,show_labels,use_site_map FROM qsl_map_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** This account's own tiles and station grid (the built-in map when none are saved). */
function qsl_map_stored(?array $row = null): array
{
    $row = $row ?? qsl_map_row();
    $grid = $row['origin_grid'] ?? (app_config()['app']['origin_grid'] ?? 'OM89XP');
    if (!$row) return ['map_type' => qsl_map_builtin()['map_type'], 'tile_url' => qsl_map_builtin()['tile_url'], 'origin_grid' => $grid] + qsl_map_builtin();
    return ['map_type' => $row['map_type'], 'tile_url' => $row['tile_url'], 'origin_grid' => $grid, 'attribution' => $row['attribution'], 'show_labels' => (int) $row['show_labels']];
}

/** Whether this account shows the site map (always false for the system administrator). */
function qsl_map_uses_site(?array $row = null): bool
{
    if (!qsl_map_member()) return false;
    $row = $row ?? qsl_map_row();
    if (!$row) return true;
    if ($row['use_site_map'] !== null) return (int) $row['use_site_map'] === 1;
    return $row['map_type'] === 'xyz' && $row['tile_url'] === qsl_map_builtin()['tile_url'];
}

/** The site map (the system administrator's tiles and per-map tiles), read from the system administrator's database. */
function qsl_map_site(): array
{
    static $site;
    if ($site) return $site;
    $pdo = platform_db();
    $row = $pdo->query('SELECT map_type,tile_url,attribution,show_labels FROM qsl_map_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $default = $row ? ['map_type' => $row['map_type'], 'tile_url' => $row['tile_url'], 'attribution' => $row['attribution'], 'show_labels' => (int) $row['show_labels']] : qsl_map_builtin();
    return $site = ['default' => $default, 'overrides' => qsl_map_overrides_from($pdo)];
}

/** Tiles every map of this account shows by default: its own, or the site map's. */
function qsl_map_settings(): array
{
    $row = qsl_map_row();
    $own = qsl_map_stored($row);
    return qsl_map_uses_site($row) ? ['origin_grid' => $own['origin_grid']] + qsl_map_site()['default'] : $own;
}

/** Tiles of one map: its own setting when it has one, otherwise the shared default (the station grid is always shared). */
function qsl_map_settings_for(string $map): array
{
    $default = qsl_map_settings();
    if (!in_array($map, QSL_MAP_KEYS, true)) return $default;
    $own = qsl_map_overrides()[$map] ?? null;
    return $own ? ['origin_grid' => $default['origin_grid']] + $own : $default;
}

/** Each map's own tiles, or null where the map uses the default: the site map's when this account follows it. */
function qsl_map_overrides(): array
{
    return qsl_map_uses_site() ? qsl_map_site()['overrides'] : qsl_map_overrides_from(db());
}

/** This account's own per-map tiles (what its settings page edits). */
function qsl_map_own_overrides(): array
{
    return qsl_map_overrides_from(db());
}

function qsl_map_overrides_from(PDO $pdo): array
{
    $result = array_fill_keys(QSL_MAP_KEYS, null);
    try { $rows = $pdo->query('SELECT map_key,map_type,tile_url,attribution,show_labels FROM qsl_map_overrides')->fetchAll(PDO::FETCH_ASSOC); }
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
