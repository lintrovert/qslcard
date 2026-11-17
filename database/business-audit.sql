CREATE TABLE IF NOT EXISTS qsl_business_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    actor VARCHAR(64) NOT NULL,
    entity VARCHAR(24) NOT NULL,
    entity_id VARCHAR(64) NOT NULL DEFAULT '',
    action VARCHAR(32) NOT NULL,
    details TEXT NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_business_audit_entity (entity, entity_id, id),
    KEY idx_business_audit_action (action, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
