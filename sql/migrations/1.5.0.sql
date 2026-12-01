-- =====================================================================
-- IDDMask v1.5.0 — migração do esquema 1.2.0 para 1.5.0
--  * 2FA (TOTP) com códigos de recuperação
--  * resumo do histórico das conversas
--  * Batch API: modelo das tarefas em massa e dados do lote
--  * preços atuais dos modelos (editáveis na Administração)
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS totp_enabled_at DATETIME NULL AFTER totp_secret_enc,
  ADD COLUMN IF NOT EXISTS totp_last_step BIGINT UNSIGNED NULL AFTER totp_enabled_at;

CREATE TABLE IF NOT EXISTS user_recovery_codes (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  code_hash       VARCHAR(255) NOT NULL,
  used_at         DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_rc_user (user_id),
  CONSTRAINT fk_rc_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE conversations
  ADD COLUMN IF NOT EXISTS summary_upto BIGINT UNSIGNED NULL AFTER summary_masked;

ALTER TABLE projects
  ADD COLUMN IF NOT EXISTS batch_model VARCHAR(64) NOT NULL DEFAULT 'claude-haiku-5-5' AFTER default_model;

ALTER TABLE batches
  ADD COLUMN IF NOT EXISTS key_source ENUM('own','platform') NOT NULL DEFAULT 'own' AFTER model,
  ADD COLUMN IF NOT EXISTS scope JSON NULL AFTER key_source,
  ADD COLUMN IF NOT EXISTS error_msg VARCHAR(1000) NULL AFTER failed,
  ADD COLUMN IF NOT EXISTS cost_usd DECIMAL(12,6) NOT NULL DEFAULT 0 AFTER error_msg;

ALTER TABLE document_metadata
  ADD COLUMN IF NOT EXISTS batch_id INT UNSIGNED NULL AFTER document_id,
  ADD KEY IF NOT EXISTS idx_meta_key (meta_key);

-- Preços de dezembro de 2026 (USD por milhão de tokens), página oficial de preços da Anthropic.
-- Só são inseridos se o modelo ainda não existir: valores editados na Administração mantêm-se.
INSERT IGNORE INTO model_prices (model, input_per_mtok, output_per_mtok, cache_write_mult, cache_write_1h_mult, cache_read_mult, batch_mult) VALUES
  ('claude-opus-5-5',   4.0000, 20.0000, 1.250, 2.000, 0.050, 0.500),
  ('claude-sonnet-5-5', 2.0000, 10.0000, 1.250, 2.000, 0.050, 0.500),
  ('claude-haiku-5-5',  0.1000,  0.5000, 1.250, 2.000, 0.100, 0.500),
  ('claude-fable-5-2',  8.0000, 40.0000, 1.250, 2.000, 0.025, 0.500);

UPDATE settings SET v = '1.5.0' WHERE k = 'schema_version';
