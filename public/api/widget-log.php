<?php
declare(strict_types=1);
// Public Log box for other sites (a QRZ.com biography or any other site) in an iframe: /widgets/log/BA1TEST [?theme=light][&qso_count=10].
// Rendered here with no script at all (QRZ shows biographies in a sandbox without scripts, and frames inside it inherit
// that): totals, band / mode / year panels, a call-sign search and the latest QSOs, with paging and search answered
// inside the frame by plain links and a GET form. Closed unless the system administrator allows public logs and the
// account has switched this box on (设置 → 控件; independent of the Public Log page's own switch). What it shows follows
// the Public Log settings (time of day, search, page size); nothing private is shown.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/public-log.php';
require __DIR__ . '/../../backend/lib/widgets.php';
qsl_widget_frame_headers();
header('Content-Type: text/html; charset=utf-8');
header('Referrer-Policy: no-referrer');

$e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$light = ($_GET['theme'] ?? '') === 'light';
$count = filter_var($_GET['qso_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 50]]);
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$asked = $_GET['call'] ?? null;
$station = public_log_station();
$open = false; $data = null; $search = null; $searchError = '';
try {
    $permitted = empty($GLOBALS['platform_tenant']) || platform_permissions($GLOBALS['platform_tenant'])['wavelog'];
    $matches = !isset($_GET['station']) || (is_string($_GET['station']) && strtoupper(trim($_GET['station'])) === $station);
    if ($permitted && $matches) {
        $pdo = db(); $settings = public_log_settings($pdo); $bridge = oqrs_config();
        $open = widget_site_open('log') && widget_enabled($pdo, 'log') && public_log_allowed() && !empty($bridge['enabled']) && ($bridge['station_ids'] ?? []);
    }
    if ($open) {
        $showTime = $settings['show_time'] === 1;
        $size = $count ?: $settings['recent_count'];
        $data = ['summary' => public_log_summary($pdo, $bridge), 'recent' => public_log_recent($pdo, $bridge, $page, $size, $showTime)];
        if ($settings['search_enabled'] && is_string($asked) && trim($asked) !== '') {
            $call = public_log_call($asked);
            if ($call === null) $searchError = 'Not a valid call sign / 呼号格式不正确';
            elseif (!oqrs_rate_limit($pdo, 'public-log:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 'GET', false)) $searchError = 'Too many searches, try again later / 查询过于频繁，请稍后再试';
            else $search = public_log_search($pdo, $bridge, $call, $showTime);
        }
    }
} catch (Throwable $error) {
    error_log('Public log widget failed: ' . get_class($error));
    $open = false;
}
header('Cache-Control: ' . ($open && !is_string($asked) ? 'public, max-age=300' : 'no-store'));
if (!$open) http_response_code(404);
// links inside the frame keep the theme and size
$keep = array_filter(['theme' => $light ? 'light' : null, 'qso_count' => $count ?: null]);
$link = static fn(array $extra) => '?' . http_build_query($keep + $extra);
$number = static fn(int $n) => number_format($n);
$bar = static function (array $rows, int $limit) use ($e, $number): string {
    $rows = array_slice($rows, 0, $limit); $max = max(1, ...array_map(static fn($r) => $r['count'], $rows ?: [['count' => 1]]));
    $html = '';
    foreach ($rows as $r) $html .= '<li><span class="k">' . $e($r['key'] !== '' ? $r['key'] : '—') . '</span><span class="bar"><i style="width:' . round(100 * $r['count'] / $max, 1) . '%"></i></span><span class="n">' . $number($r['count']) . '</span></li>';
    return $html;
};
$mark = static function (array $pair, string $letter, string $name): string {   // P / E / L with ▲ sent and ▼ received
    $label = $name . ': ' . ($pair[0] ? 'sent' : 'not sent') . ', ' . ($pair[1] ? 'received' : 'not received');
    return '<span class="qsl" role="img" title="' . $label . '" aria-label="' . $label . '">' . $letter . '<b class="' . ($pair[0] ? 'on' : '') . '">▲</b><b class="' . ($pair[1] ? 'on' : '') . '">▼</b></span>';
};
?><!doctype html>
<html lang="en" data-theme="<?= $light ? 'light' : 'dark' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title><?= $e($station) ?> Logbook</title>
<style>
  /* dark = this site's dark theme; light = its light theme (same colours as the QSL request box) */
  :root { --bg: #14161b; --fg: #9a9ea8; --title: #e9ebef; --field: #0f1216; --line: #32353c; --accent: #59a0f9; --accent-text: #0b0d12; --soft: #1d2027; --ok: #4ade80; }
  :root[data-theme="light"] { --bg: #ffffff; --fg: #5d6573; --title: #1a1f2b; --field: #ffffff; --line: #dfe2e8; --accent: #2563eb; --accent-text: #ffffff; --soft: #f3f5f8; --ok: #15803d; }
  * { box-sizing: border-box; }
  html, body { margin: 0; background: var(--bg); color: var(--fg); font: 14px/1.45 system-ui, -apple-system, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif; }
  body { padding: 16px 18px; }
  header { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
  .logo { width: 44px; height: 44px; flex: none; border-radius: 10px; }
  h1 { margin: 0; font-size: 20px; line-height: 1.2; color: var(--title); font-weight: 600; }
  h2 { margin: 0 0 6px; font-size: 13px; color: var(--title); font-weight: 600; }
  .totals { display: flex; flex-wrap: wrap; gap: 4px 16px; margin: 2px 0 0; padding: 0; list-style: none; }
  .totals strong { color: var(--title); font-variant-numeric: tabular-nums; }
  .panels { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 12px; }
  .panel { border: 1px solid var(--line); border-radius: 10px; padding: 8px 10px; min-width: 0; }
  .panel ul { margin: 0; padding: 0; list-style: none; display: grid; gap: 3px; }
  .panel li { display: grid; grid-template-columns: 3.6em minmax(0, 1fr) auto; gap: 6px; align-items: center; font-size: 12px; }
  .panel .k { color: var(--title); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .panel .n { font-variant-numeric: tabular-nums; }
  .bar { height: 6px; border-radius: 0 3px 3px 0; background: var(--soft); overflow: hidden; }
  .bar i { display: block; height: 100%; background: var(--accent); border-radius: 0 3px 3px 0; }
  form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 10px; }
  input[type=text] { flex: 1; min-width: 120px; max-width: 240px; padding: 6px 10px; background: var(--field); color: var(--title); border: 1px solid var(--line); border-radius: 8px; font: inherit; text-transform: uppercase; }
  input[type=text]::placeholder { text-transform: none; color: var(--fg); opacity: .7; }
  input[type=text]:focus, button:focus-visible, a:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
  button { padding: 6px 16px; background: var(--accent); color: var(--accent-text); border: 0; border-radius: 8px; font: inherit; font-weight: 600; cursor: pointer; }
  a { color: var(--accent); }
  .result { border: 1px solid var(--line); border-radius: 10px; padding: 8px 10px; margin-bottom: 12px; }
  .result p { margin: 0 0 6px; }
  .error { color: #f87171; }
  :root[data-theme="light"] .error { color: #b91c1c; }
  table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
  th, td { padding: 4px 6px; text-align: left; border-bottom: 1px solid var(--line); white-space: nowrap; }
  th { font-size: 12px; font-weight: 600; color: var(--fg); }
  td.call { color: var(--title); font-weight: 600; }
  .qsl { margin-right: 6px; font-size: 11px; }
  .qsl b { font-weight: 400; opacity: .35; }
  .qsl b.on { color: var(--ok); opacity: 1; }
  .ok { color: var(--ok); font-weight: 600; }
  .scroll { overflow-x: auto; }
  nav { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-top: 8px; font-size: 13px; }
  .muted { opacity: .6; }
  @media (max-width: 600px) { body { padding: 10px; } .panels { grid-template-columns: 1fr 1fr; } .panels .panel:last-child { display: none; } .hide-s { display: none; } }
</style>
</head>
<body>
<?php if (!$open): ?>
  <header><img class="logo" src="/assets/qsl-logo.svg" alt=""><div><h1>Logbook / 通联日志</h1><p id="logClosed">This logbook is not available. / 通联日志未开放。</p></div></header>
<?php else: $t = $data['summary']['totals']; $recent = $data['recent']; ?>
  <header>
    <img class="logo" src="/assets/qsl-logo.svg" alt="">
    <div>
      <h1 id="logStation"><?= $e($station) ?> Logbook / 通联日志</h1>
      <ul class="totals" id="logTotals">
        <li><strong><?= $number($t['qsos']) ?></strong> QSOs</li>
        <li><strong><?= $number($t['calls']) ?></strong> calls / 呼号</li>
        <li>DXCC <strong><?= $number($t['dxcc_worked']) ?></strong> worked / 通联 · <strong><?= $number($t['dxcc_confirmed']) ?></strong> confirmed / 确认</li>
      </ul>
    </div>
  </header>
  <div class="panels">
    <section class="panel" aria-label="Bands / 波段"><h2>Bands / 波段</h2><ul><?= $bar($data['summary']['bands'], 6) ?></ul></section>
    <section class="panel" aria-label="Modes / 模式"><h2>Modes / 模式</h2><ul><?= $bar($data['summary']['modes'], 6) ?></ul></section>
    <section class="panel" aria-label="Years / 年份"><h2>Years / 年份</h2><ul><?= $bar(array_reverse($data['summary']['years']), 6) ?></ul></section>
  </div>
<?php if ($settings['search_enabled']): ?>
  <form id="logSearch" method="get" action="" role="search">
<?php foreach ($keep as $name => $value): ?>
    <input type="hidden" name="<?= $e($name) ?>" value="<?= $e($value) ?>">
<?php endforeach; ?>
    <input type="text" id="logCall" name="call" maxlength="32" autocomplete="off" spellcheck="false" value="<?= $e(is_string($asked) ? strtoupper(trim($asked)) : '') ?>" placeholder="Callsign / 呼号" aria-label="Search a call sign / 查询呼号">
    <button type="submit">Search / 查询</button>
  </form>
<?php if ($searchError !== ''): ?>
  <p class="result error" id="logSearchResult" role="status"><?= $e($searchError) ?></p>
<?php elseif ($search !== null): ?>
  <div class="result" id="logSearchResult" role="status">
<?php if (!$search['qsos']): ?>
    <p><strong><?= $e($search['call']) ?></strong>: not in the log / 日志中没有通联记录。</p>
<?php else: ?>
    <p><strong><?= $e($search['call']) ?></strong>: <?= $number($search['qsos']) ?> QSO<?= $search['qsos'] > 1 ? 's' : '' ?> · <?= $e($search['first']) ?><?= $search['last'] !== $search['first'] ? ' – ' . $e($search['last']) : '' ?></p>
    <div class="scroll"><table>
      <thead><tr><th>Band / 波段</th><th>Mode / 模式</th><th>QSOs</th><th>Confirmed / 确认</th></tr></thead>
      <tbody>
<?php foreach ($search['cells'] as $cell): $confirmed = array_keys(array_filter(['Paper' => $cell['paper'], 'eQSL' => $cell['eqsl'], 'LoTW' => $cell['lotw']])); ?>
        <tr><td><?= $e($cell['band']) ?></td><td><?= $e($cell['mode']) ?></td><td><?= $number($cell['qsos']) ?></td><td><?= $confirmed ? '<span class="ok">✓</span> ' . $e(implode(' · ', $confirmed)) : '<span class="muted">—</span>' ?></td></tr>
<?php endforeach; ?>
      </tbody>
    </table></div>
    <p style="margin:6px 0 0"><a id="logRequest" href="/request?<?= $e(http_build_query(['station' => $station, 'callsign' => $search['call']] + ($light ? ['theme' => 'light'] : []))) ?>" target="_blank" rel="noopener">Request a QSL card / 申请 QSL 卡片</a></p>
<?php endif; ?>
  </div>
<?php endif; endif; ?>
  <section aria-label="Latest QSOs / 最近通联">
    <div class="scroll"><table id="logRecent">
      <thead><tr><th>Date (UTC) / 日期</th><?= $showTime ? '<th>Time / 时间</th>' : '' ?><th>Call / 呼号</th><th>Band / 波段</th><th>Mode / 模式</th><th class="hide-s">RST S/R</th><th>QSL</th></tr></thead>
      <tbody>
<?php foreach ($recent['rows'] as $row): ?>
        <tr><td><?= $e($row['date']) ?></td><?= $showTime ? '<td>' . $e($row['time']) . '</td>' : '' ?><td class="call"><?= $e($row['call']) ?></td><td><?= $e($row['band']) ?></td><td><?= $e($row['mode']) ?></td>
          <td class="hide-s"><?= $e($row['rst_sent'] ?: '—') ?> / <?= $e($row['rst_rcvd'] ?: '—') ?></td><td><?= $mark($row['qsl']['paper'], 'P', 'Paper QSL') . $mark($row['qsl']['eqsl'], 'E', 'eQSL') . $mark($row['qsl']['lotw'], 'L', 'LoTW') ?></td></tr>
<?php endforeach; ?>
<?php if (!$recent['rows']): ?>
        <tr><td colspan="<?= $showTime ? 7 : 6 ?>" class="muted">No QSOs yet / 暂无通联记录</td></tr>
<?php endif; ?>
      </tbody>
    </table></div>
    <nav id="logPaging" aria-label="Pages / 分页">
      <span><?= $recent['page'] > 1 ? '<a id="logPrev" href="' . $e($link(['page' => $recent['page'] - 1])) . '">« Newer / 较新</a>' : '<span class="muted">« Newer / 较新</span>' ?></span>
      <span>Page <?= $number($recent['page']) ?> / <?= $number($recent['pages']) ?></span>
      <span><?= $recent['page'] < $recent['pages'] ? '<a id="logNext" href="' . $e($link(['page' => $recent['page'] + 1])) . '">Older / 较早 »</a>' : '<span class="muted">Older / 较早 »</span>' ?></span>
    </nav>
  </section>
<?php endif; ?>
</body>
</html>
