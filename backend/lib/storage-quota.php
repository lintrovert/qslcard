<?php
declare(strict_types=1);
// Image storage quota for member accounts: card images, QSO images, eQSL images and visitors' eQSL proofs together.
// The system administrator's own station is unlimited. Per member: NULL = platform default, 0 = unlimited.

const STORAGE_TABLES = ['qsl_card_images' => 'OCTET_LENGTH(image_data)+OCTET_LENGTH(thumbnail)', 'qsl_qso_images' => 'OCTET_LENGTH(image_data)+OCTET_LENGTH(thumbnail)', 'qsl_eqsl_images' => 'OCTET_LENGTH(image_data)+OCTET_LENGTH(thumbnail)', 'qsl_eqsl_proofs' => 'OCTET_LENGTH(image_data)'];

class StorageQuotaException extends InvalidArgumentException {}

/** Limit in bytes for the current member, or null when unlimited (root station or quota 0). */
function storage_limit(): ?int {
    $tenant = $GLOBALS['platform_tenant'] ?? null;
    if (!$tenant) return null;
    $mb = $tenant['storage_quota_mb'] ?? null;
    if ($mb === null) $mb = (int) (platform_policy()['default_quota_mb'] ?? 200);
    return (int) $mb > 0 ? (int) $mb * 1048576 : null;
}
/** Exact bytes currently stored (reads the image columns; only called for members with a limit). */
function storage_usage(PDO $pdo): int {
    $sum = 0;
    foreach (STORAGE_TABLES as $table => $expr) $sum += (int) $pdo->query("SELECT COALESCE(SUM($expr),0) FROM $table")->fetchColumn();
    return $sum;
}
function storage_status(PDO $pdo): array {
    $limit = storage_limit();
    return ['limited' => $limit !== null, 'limit_bytes' => $limit, 'used_bytes' => $limit === null ? null : storage_usage($pdo)];
}
function storage_mb(int $bytes): string { return number_format($bytes / 1048576, 1); }
/** Refuses an upload that would go over the member's quota. Visitors get a neutral message without figures. */
function storage_quota_assert(PDO $pdo, int $incoming, bool $visitor = false): void {
    $limit = storage_limit();
    if ($limit === null) return;
    $used = storage_usage($pdo);
    if ($used + $incoming <= $limit) return;
    throw new StorageQuotaException($visitor
        ? '本站暂时无法接收凭证图片，请稍后再试或直接联系电台。'
        : '图片存储空间已满（已用 ' . storage_mb($used) . ' MB / 上限 ' . storage_mb($limit) . ' MB），请删除不需要的图片，或联系系统管理员提高配额。');
}
/** Approximate per-member usage for the administrator's list (table statistics, no image reads). */
function storage_usage_estimates(PDO $platform, array $databases): array {
    $databases = array_values(array_filter($databases, static fn($d) => is_string($d) && preg_match('/^qsl_u_[a-f0-9]{32}$/D', $d)));
    if (!$databases) return [];
    $s = $platform->prepare('SELECT TABLE_SCHEMA,SUM(DATA_LENGTH) FROM information_schema.TABLES WHERE TABLE_SCHEMA IN (' . implode(',', array_fill(0, count($databases), '?')) . ") AND TABLE_NAME IN ('" . implode("','", array_keys(STORAGE_TABLES)) . "') GROUP BY TABLE_SCHEMA");
    $s->execute($databases);
    return array_map('intval', $s->fetchAll(PDO::FETCH_KEY_PAIR));
}
