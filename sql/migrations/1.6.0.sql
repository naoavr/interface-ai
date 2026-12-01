-- =====================================================================
-- IDDMask v1.6.0 — migração do esquema 1.5.0 para 1.6.0
--  * recuperação da palavra-passe por email (pedidos com validade de 1 h)
--  * sessões antigas terminam quando a palavra-passe muda
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS password_changed_at DATETIME NULL AFTER password_hash;

CREATE TABLE IF NOT EXISTS password_resets (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  token_hash      BINARY(32) NOT NULL COMMENT 'SHA-256 do código enviado por email (o código nunca é guardado)',
  expires_at      DATETIME NOT NULL,
  used_at         DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_reset_token (token_hash),
  KEY idx_reset_user (user_id, created_at),
  CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE settings SET v = '1.6.0' WHERE k = 'schema_version';
