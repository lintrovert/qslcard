<?php
declare(strict_types=1);
require __DIR__ . '/../backend/lib/wavelog.php';
function verify_search(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$calls = [];
$fetch = function ($resource, $query) use (&$calls) {
    $calls[] = [$resource, $query];
    $data = $query['page'] === 1
        ? [['id' => 1, 'call' => 'BA1TEST'], ['id' => 2, 'call' => 'VR2ABC'], ['id' => 3, 'call' => 'BA1TEST/P']]
        : [['id' => 4, 'call' => 'JA1BA1'], ['id' => 5, 'call' => 'TEST']];
    return ['data' => $data, 'meta' => ['has_more' => $query['page'] === 1]];
};
$query = ['page' => 1, 'per_page' => 2, 'qso_since' => '2026-01-01', 'qso_until' => '2026-10-30'];
$result = wavelog_keyword_search('qso', $query, 'ba1', $fetch);
verify_search(array_column($result['data'], 'id') === [1, 3], 'First page/case-insensitive match failed');
verify_search($result['meta']['total'] === 3 && $result['meta']['total_pages'] === 2 && $result['meta']['has_more'], 'Wrong global totals');
verify_search(count($calls) === 2 && $calls[1][1]['qso_since'] === $query['qso_since'] && $calls[1][1]['per_page'] === 5000 && !isset($calls[1][1]['callsign']), 'Upstream filters incorrect');
$query['page'] = 2;
$result = wavelog_keyword_search('qso', $query, 'Ba1', $fetch);
verify_search(array_column($result['data'], 'id') === [4] && !$result['meta']['has_more'], 'Later upstream page match missing');
$result = wavelog_keyword_search('qso', $query, '%', $fetch);
verify_search($result['meta']['total'] === 0 && $result['data'] === [], 'Keyword treated as wildcard');
$result = wavelog_keyword_search('qso', ['page' => 1, 'per_page' => 25], '/p', $fetch);
verify_search(array_column($result['data'], 'id') === [3], 'Portable suffix match failed');
$result = wavelog_keyword_search('confirmation', ['page' => 1, 'per_page' => 25, 'type' => 'qsl'], 'test', static function ($resource, $query) {
    verify_search($resource === 'confirmation' && $query['type'] === 'qsl', 'Confirmation filter lost');
    return ['data' => [['callsign' => 'BA1TEST']], 'meta' => ['has_more' => false]];
});
verify_search($result['meta']['total'] === 1, 'Confirmation callsign match failed');
try {
    wavelog_keyword_search('qso', ['per_page' => 25], 'BA1', static function () { return ['data' => [['call' => 'BA1TEST']], 'meta' => ['has_more' => true]]; });
    throw new RuntimeException('Search budget not enforced');
} catch (LengthException $expected) { }
echo "PASS: substring/case-insensitive match, cross-page totals, pagination, date filters, literal keywords, portable suffix, confirmation search, bounded scans\n";
