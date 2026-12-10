-- =====================================================================
-- IDDMask v2.4.0 — migração do esquema 2.3.0 para 2.4.0
--  * modo API compatível com OpenAI (/v1/chat/completions, /v1/models):
--    chaves de acesso por pessoa e por projeto (só a impressão digital fica guardada)
--  * consumo do tipo 'api'
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS api_tokens (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  project_id      INT UNSIGNED NOT NULL COMMENT 'o mascaramento usa os marcadores e as regras deste projeto',
  name            VARCHAR(120) NOT NULL,
  token_hash      BINARY(32) NOT NULL COMMENT 'SHA-256 da chave; a chave só é mostrada uma vez',
  prefix          VARCHAR(16) NOT NULL COMMENT 'início da chave, para a reconhecer na lista',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at    DATETIME NULL,
  UNIQUE KEY uq_api_token (token_hash),
  KEY idx_api_user (user_id),
  CONSTRAINT fk_apit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_apit_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE api_usage
  MODIFY COLUMN kind ENUM('chat','batch','metadata','summary','api') NOT NULL DEFAULT 'chat';

UPDATE settings SET v = '2.4.0' WHERE k = 'schema_version';
