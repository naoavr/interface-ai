-- =====================================================================
-- IDDMask v2.6.0 — migração do esquema 2.5.0 para 2.6.0
--  * alertas (acontecimentos fora do normal por hora e por pessoa), por email aos administradores
--  * entrada única (SSO por OpenID Connect): ligação da conta ao fornecedor de identidade
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS alerts (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rule            VARCHAR(32) NOT NULL,
  user_id         INT UNSIGNED NULL,
  project_id      INT UNSIGNED NULL,
  count           INT UNSIGNED NOT NULL,
  threshold       INT UNSIGNED NOT NULL,
  emailed         TINYINT(1) NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_alerts_rule_user (rule, user_id, created_at),
  KEY idx_alerts_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS sso_provider VARCHAR(32) NULL AFTER email,
  ADD COLUMN IF NOT EXISTS sso_subject VARCHAR(255) NULL AFTER sso_provider;

INSERT IGNORE INTO settings (k, v) VALUES
  ('alert_downloads', '20'), ('alert_exports', '30'), ('alert_api', '300'),
  ('alert_login_failed', '10'), ('alert_policy', '10'), ('alert_emails', '');

UPDATE settings SET v = '2.6.0' WHERE k = 'schema_version';
