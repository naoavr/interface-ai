-- =====================================================================
-- IDDMask v2.3.0 — migração do esquema 2.2.2 para 2.3.0
--  * vários fornecedores de IA: Anthropic, OpenAI, Google Gemini, Mistral e
--    servidor local compatível com OpenAI (Ollama, vLLM, LM Studio)
--  * o fornecedor de cada modelo fica em model_prices.provider
--  * chaves próprias por fornecedor (a da Anthropic continua em users.anthropic_key_enc)
--  * key_source 'local' para pedidos ao servidor local (sem custo e sem limite)
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE model_prices
  ADD COLUMN IF NOT EXISTS provider VARCHAR(16) NOT NULL DEFAULT 'anthropic' AFTER model;

CREATE TABLE IF NOT EXISTS user_keys (
  user_id         INT UNSIGNED NOT NULL,
  provider        VARCHAR(16) NOT NULL,
  key_enc         VARBINARY(512) NOT NULL COMMENT 'cifrada com a chave-mestra, AD = akey|<fornecedor>|<user_id>',
  key_hint        VARCHAR(16) NULL,
  set_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, provider),
  CONSTRAINT fk_ukeys_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE api_usage
  MODIFY COLUMN key_source ENUM('own','platform','none','local') NOT NULL DEFAULT 'own';

UPDATE settings SET v = '2.3.0' WHERE k = 'schema_version';
