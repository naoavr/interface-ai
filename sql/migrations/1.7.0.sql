-- =====================================================================
-- IDDMask v1.7.0 — migração do esquema 1.6.0 para 1.7.0
--  * limite de gasto mensal por utilizador e para a chave da plataforma
--  * avisos enviados (para não repetir o email no mesmo mês)
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS monthly_limit_usd DECIMAL(10,2) NULL COMMENT 'NULL = sem limite' AFTER allow_platform_key;

CREATE TABLE IF NOT EXISTS limit_notices (
  scope           VARCHAR(32) NOT NULL COMMENT 'user:<id> ou platform',
  period          CHAR(7) NOT NULL COMMENT 'AAAA-MM (UTC)',
  level           TINYINT UNSIGNED NOT NULL COMMENT 'percentagem atingida: aviso (ex. 80) ou 100',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (scope, period, level)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (k, v) VALUES
  ('platform_monthly_limit_usd', ''),
  ('limit_warn_pct', '80');

UPDATE settings SET v = '1.7.0' WHERE k = 'schema_version';
