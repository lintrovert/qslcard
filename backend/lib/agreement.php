<?php
declare(strict_types=1);
// 最终用户协议: every account agrees to it before using the signed-in pages, and separately (optional) to this site sending
// data to third-party services (用户设置 → 第三方接口). Each answer is a row in the account's own database (qsl_agreements),
// never changed afterwards; the last one of each kind counts. The texts are in web/src/lib/agreement.ts: when they change,
// raise the version in both places and every account is asked again.
// Third-party services: what the owner does by hand needs the authorization (agreement_require_third_party); work in the
// background stops once the question was answered with no (accounts set up before there was a question go on until then).
require_once __DIR__ . '/local-cache.php';
require_once __DIR__ . '/business-audit.php';

const AGREEMENT_VERSION = '2026-12-23';

/** ['version', 'terms' (this version agreed), 'terms_at', 'third_party' ('agreed', 'declined', 'none' = never asked), 'third_party_at']; times in UTC. */
function agreement_state(PDO $pdo): array
{
    $last = [];
    foreach ($pdo->query('SELECT kind,version,agreed,created_at FROM qsl_agreements WHERE id IN (SELECT MAX(id) FROM qsl_agreements GROUP BY kind)')->fetchAll(PDO::FETCH_ASSOC) as $row) $last[$row['kind']] = $row;
    $terms = $last['terms'] ?? null; $third = $last['third_party'] ?? null; $agreed = $terms && (int) $terms['agreed'] === 1 && $terms['version'] === AGREEMENT_VERSION;
    return ['version' => AGREEMENT_VERSION, 'terms' => $agreed, 'terms_at' => $agreed ? $terms['created_at'] : null,
        'third_party' => $third ? ((int) $third['agreed'] === 1 ? 'agreed' : 'declined') : 'none', 'third_party_at' => $third['created_at'] ?? null];
}

function agreement_cache_key(): string
{
    return qsl_cache_database_key(app_config()['db'] ?? []) . ':' . AGREEMENT_VERSION;
}

/** The same for site.php, which every page asks first: a complete answer is kept on this server for an hour. */
function agreement_site_state(): array
{
    $kept = qsl_cache_read('agreement', agreement_cache_key())['data'] ?? null;
    if (is_array($kept) && isset($kept['terms'], $kept['third_party'])) return $kept;
    $state = agreement_state(db());
    if ($state['terms']) qsl_cache_write('agreement', agreement_cache_key(), $state, 3600);
    return $state;
}

function agreement_record(PDO $pdo, string $kind, bool $agreed, string $language): void
{
    $pdo->prepare('INSERT INTO qsl_agreements (kind,version,language,agreed,actor,created_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP())')
        ->execute([$kind, AGREEMENT_VERSION, $language, (int) $agreed, business_audit_actor()]);
    business_audit($pdo, $kind === 'terms' ? 'agreement_accept' : ($agreed ? 'third_party_agree' : 'third_party_withdraw'), 'settings', 'agreement', ['language' => $language]);
}

/**
 * Stores an answer: {action:'accept', version, third_party (bool)} for the agreement with the optional authorization,
 * {action:'third_party', version, agreed (bool)} for the authorization alone. $version: the text the page showed.
 */
function agreement_answer(PDO $pdo, array $data): array
{
    $language = in_array($data['language'] ?? '', ['zh', 'en', 'ja', 'fr', 'ru'], true) ? $data['language'] : 'zh';
    $third = $data[($data['action'] ?? '') === 'accept' ? 'third_party' : 'agreed'] ?? null;
    if (!in_array($data['action'] ?? '', ['accept', 'third_party'], true) || !is_bool($third)) throw new InvalidArgumentException('不支持的操作。');
    if (($data['version'] ?? '') !== AGREEMENT_VERSION) throw new DomainException('协议内容已更新，请刷新页面后重新确认。');
    $pdo->beginTransaction();
    try {
        if ($data['action'] === 'accept') agreement_record($pdo, 'terms', true, $language);
        agreement_record($pdo, 'third_party', $third, $language);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $state = agreement_state($pdo);
    qsl_cache_write('agreement', agreement_cache_key(), $state, $state['terms'] ? 3600 : 1);
    return $state;
}

/** For what the owner starts by hand (switching a service on, testing it, using it). */
function agreement_require_third_party(PDO $pdo): void
{
    if (agreement_state($pdo)['third_party'] !== 'agreed') throw new InvalidArgumentException('请先授权使用第三方服务（用户设置 → 第三方接口）。');
}

/** For work nobody is waiting for (scheduled look-ups, a visitor's page). */
function agreement_background_allowed(PDO $pdo): bool
{
    return agreement_state($pdo)['third_party'] !== 'declined';
}
