-- =====================================================================
-- IDDMask v1.2.0 — migração do esquema 1.0.0 (v1.0.0 / v1.1.0) para 1.2.0
-- Aplicada automaticamente por: php cli/iddmask.php migrate
--
-- Multi-utilizador com isolamento total:
--  * projects.created_by passa a projects.user_id (dono único)
--  * project_members é removida (não há partilha entre contas)
--  * chave API Anthropic própria por utilizador
--  * regras de mascaramento por utilizador
-- =====================================================================

SET NAMES utf8mb4;

-- Utilizadores: chave própria
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS anthropic_key_enc    VARBINARY(512) NULL AFTER totp_secret_enc,
  ADD COLUMN IF NOT EXISTS anthropic_key_hint   VARCHAR(16) NULL AFTER anthropic_key_enc,
  ADD COLUMN IF NOT EXISTS anthropic_key_set_at DATETIME NULL AFTER anthropic_key_hint,
  ADD COLUMN IF NOT EXISTS allow_platform_key   TINYINT(1) NOT NULL DEFAULT 0 AFTER anthropic_key_set_at;

-- Projetos: dono único
ALTER TABLE projects DROP FOREIGN KEY IF EXISTS fk_projects_user;
ALTER TABLE projects DROP KEY IF EXISTS idx_projects_archived;
ALTER TABLE projects CHANGE COLUMN created_by user_id INT UNSIGNED NOT NULL;
ALTER TABLE projects
  ADD COLUMN IF NOT EXISTS review_required TINYINT(1) NOT NULL DEFAULT 1 AFTER chunk_overlap,
  ADD COLUMN IF NOT EXISTS cache_ttl       ENUM('5m','1h') NOT NULL DEFAULT '5m' AFTER review_required,
  ADD COLUMN IF NOT EXISTS full_doc_words  INT UNSIGNED NOT NULL DEFAULT 30000 AFTER cache_ttl,
  ADD KEY IF NOT EXISTS idx_projects_user (user_id, archived_at),
  ADD CONSTRAINT fk_projects_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;

DROP TABLE IF EXISTS project_members;

ALTER TABLE folders ADD KEY IF NOT EXISTS idx_folders_path (project_id, path(191));

CREATE TABLE IF NOT EXISTS document_staging (
  document_id     INT UNSIGNED PRIMARY KEY,
  data_enc        LONGBLOB NOT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_staging_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Regras: passam a ser por utilizador. As globais antigas (project_id = 0) não
-- tinham dono e são descartadas; as de projeto herdam o dono do projeto.
-- Os termos antigos estavam cifrados com outra chave, por isso as regras são recriadas vazias.
DROP TABLE IF EXISTS mask_rules;
CREATE TABLE mask_rules (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  project_id      INT UNSIGNED NOT NULL DEFAULT 0,
  rule_type       ENUM('always','never') NOT NULL,
  term_enc        VARBINARY(1024) NOT NULL,
  term_hash       BINARY(32) NOT NULL,
  entity_type     VARCHAR(32) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rules (user_id, project_id, rule_type, term_hash),
  CONSTRAINT fk_rules_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE conversations DROP FOREIGN KEY IF EXISTS fk_conv_user;
ALTER TABLE conversations ADD CONSTRAINT fk_conv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;

ALTER TABLE api_usage
  ADD COLUMN IF NOT EXISTS key_source ENUM('own','platform','none') NOT NULL DEFAULT 'own' AFTER kind;

ALTER TABLE jobs ADD COLUMN IF NOT EXISTS user_id INT UNSIGNED NULL AFTER type;

ALTER TABLE model_prices ADD COLUMN IF NOT EXISTS cache_write_1h_mult DECIMAL(5,3) NOT NULL DEFAULT 2.000 AFTER cache_write_mult;

UPDATE settings SET v = '1.2.0' WHERE k = 'schema_version';
