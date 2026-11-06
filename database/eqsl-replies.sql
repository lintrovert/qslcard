-- How the visitor wants a paper card back for an eQSL request, and the shipping plan created on approval.
CREATE TABLE IF NOT EXISTS qsl_eqsl_replies (
 proof_id CHAR(32) PRIMARY KEY,
 qsl_route CHAR(1) NOT NULL DEFAULT 'B',
 address TEXT NOT NULL,
 language VARCHAR(5) NOT NULL DEFAULT '',
 plan_id BIGINT UNSIGNED NULL,
 FOREIGN KEY (proof_id) REFERENCES qsl_eqsl_proofs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
