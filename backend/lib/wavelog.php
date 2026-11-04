<?php
declare(strict_types=1);

function wavelog_urls(): array
{
    $config = app_config()['wavelog'] ?? [];
    $site = rtrim(trim($config['site_url'] ?? ''), '/');
    $call = rawurlencode(strtoupper(trim($config['callsign'] ?? '')));
    return [
        'base_url' => rtrim(trim($config['base_url'] ?? '') ?: ($site ? $site . '/api/v2' : ''), '/'),
        'oqrs_url' => trim($config['oqrs_url'] ?? '') ?: ($site && $call ? $site . '/widgets/oqrs/' . $call : ''),
        'visitor_url' => trim($config['visitor_url'] ?? '') ?: ($site && $call ? $site . '/visitor/' . $call : ''),
    ];
}

function wavelog_source(): string
{
    return hash('sha256', wavelog_urls()['base_url']);
}

function wavelog_keyword_search(string $resource, array $query, string $keyword, ?callable $fetch = null): array
{
    $fetch = $fetch ?? 'wavelog_get';
    $page = max(1, (int) ($query['page'] ?? 1));
    $perPage = (int) ($query['per_page'] ?? 25);
    $offset = ($page - 1) * $perPage;
    unset($query['callsign'], $query['limit']);
    $query['per_page'] = 5000;
    $rows = [];
    $total = 0;
    $started = microtime(true);
    // The upstream callsign filter is exact-only. Scan all filtered pages before
    // returning totals; never present a current-page-only match as a full result.
    for ($upstreamPage = 1; ; $upstreamPage++) {
        if ($upstreamPage > 20 || microtime(true) - $started > 20) {
            throw new LengthException('Keyword search too large');
        }
        $query['page'] = $upstreamPage;
        $body = $fetch($resource, $query);
        if (!isset($body['data'], $body['meta']['has_more']) || !is_array($body['data'])) {
            throw new RuntimeException('Invalid keyword search response');
        }
        foreach ($body['data'] as $row) {
            $call = (string) ($row['call'] ?? $row['callsign'] ?? '');
            if (stripos($call, $keyword) === false) { continue; }
            if ($total >= $offset && count($rows) < $perPage) { $rows[] = $row; }
            $total++;
        }
        if (!$body['meta']['has_more']) { break; }
        if (!$body['data']) { throw new RuntimeException('Empty upstream page with more results'); }
    }
    return ['data' => $rows, 'meta' => [
        'page' => $page, 'per_page' => $perPage, 'count' => count($rows), 'total' => $total,
        'total_pages' => (int) ceil($total / $perPage), 'has_more' => $offset + $perPage < $total,
    ]];
}

function wavelog_scoped_query(array $config,string $resource,array $query): array {
    if(isset($config['station_ids'])&&$resource!=='token'){
        $allowed=array_values(array_filter(array_unique(array_map('intval',$config['station_ids'])),fn($id)=>$id>0));
        if(!$allowed)throw new RuntimeException('No Wavelog station scope');
        $query['station_id']=implode(',',$allowed);
    }
    return $query;
}
function wavelog_assert_scope(array $allowed,array $rows): void {
    foreach($rows as $row)if(!in_array((int)($row['station_id']??0),$allowed,true))throw new RuntimeException('Wavelog returned out-of-scope QSO');
}
function wavelog_get(string $resource, array $query = []): array
{
    if (!in_array($resource, ['token', 'qso', 'confirmation'], true)) {
        throw new RuntimeException('Unsupported resource');
    }
    $config = app_config()['wavelog'] ?? [];
    $base = wavelog_urls()['base_url'];
    $query=wavelog_scoped_query($config,$resource,$query);$allowed=array_map('intval',$config['station_ids']??[]);
    if (parse_url($base, PHP_URL_SCHEME) !== 'https' || empty($config['token'])) {
        json_response(['error' => '请在服务端配置 Wavelog HTTPS 地址和 API v2 密钥。'], 503);
    }
    $curl = curl_init($base . '/' . $resource . '?' . http_build_query($query));
    if(!empty($config['managed'])&&empty($config['trusted'])){
        require_once __DIR__.'/integration-settings.php';$host=parse_url($base,PHP_URL_HOST);$ips=integration_public_ips($host);$ip=$ips[0];
        curl_setopt($curl,CURLOPT_RESOLVE,[$host.':'.(parse_url($base,PHP_URL_PORT)?:443).':'.(str_contains($ip,':')?'['.$ip.']':$ip)]);
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $config['token']],
    ]);
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($raw === false) {
        json_response(['error' => '无法连接 Wavelog，请检查网络与 TLS 证书配置。'], 502);
    }
    $body = json_decode($raw, true);
    if ($status !== 200 || !is_array($body) || !isset($body['data'])) {
        $messages = [401 => 'Wavelog 密钥无效或已过期。', 403 => 'Wavelog 密钥缺少所需读取权限。', 429 => 'Wavelog 请求过于频繁，请稍后重试。'];
        json_response(['error' => $messages[$status] ?? 'Wavelog 返回异常响应。', 'upstream_status' => $status], $status === 429 ? 429 : 502);
    }
    if($resource==='qso'&&isset($config['station_ids']))wavelog_assert_scope($allowed,$body['data']);
    if($resource==='confirmation'&&isset($config['station_ids'])&&$body['data']){
        require_once __DIR__.'/oqrs.php';$bridge=oqrs_config();$table=$bridge['qso_table']??'TABLE_HRD_CONTACTS_V01';
        if(!preg_match('/^[A-Za-z0-9_]+$/D',$table))throw new RuntimeException('Invalid QSO table');
        $ids=array_values(array_unique(array_map('intval',array_column($body['data'],'qso_id'))));
        if(!$ids||in_array(0,$ids,true))throw new RuntimeException('Invalid confirmation QSO');
        $remote=oqrs_db($bridge);$s=$remote->prepare('SELECT COL_PRIMARY_KEY FROM `'.$table.'` WHERE COL_PRIMARY_KEY IN ('.implode(',',array_fill(0,count($ids),'?')).') AND station_id IN ('.implode(',',array_fill(0,count($allowed),'?')).')');$s->execute(array_merge($ids,$allowed));
        if(array_diff($ids,array_map('intval',$s->fetchAll(PDO::FETCH_COLUMN))))throw new RuntimeException('Wavelog returned out-of-scope confirmation');
    }
    return $body;
}
