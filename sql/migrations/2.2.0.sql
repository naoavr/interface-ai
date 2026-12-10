-- =====================================================================
-- IDDMask v2.2.0 — migração do esquema 2.0.0 para 2.2.0
--  * equipas (dono + membros com papel) e projetos da equipa
--  * partilha avulsa de um projeto com outras contas, com papel
--  * conversas privadas que o autor pode partilhar com o projeto
-- Papéis: leitor < editor < gestor (o dono do projeto tem todos os direitos).
-- Os dados de um projeto (chave, ficheiros, regras) continuam ligados ao
-- dono do projeto; nos projetos de uma equipa o dono é o dono da equipa.
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS teams (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_id        INT UNSIGNED NOT NULL,
  name            VARCHAR(190) NOT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_teams_owner (owner_id),
  CONSTRAINT fk_teams_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS team_members (
  team_id         INT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NOT NULL,
  role            ENUM('leitor','editor','gestor') NOT NULL DEFAULT 'editor',
  added_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (team_id, user_id),
  KEY idx_tm_user (user_id),
  CONSTRAINT fk_tm_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_members (
  project_id      INT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NOT NULL,
  role            ENUM('leitor','editor','gestor') NOT NULL DEFAULT 'leitor',
  added_by        INT UNSIGNED NULL,
  added_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (project_id, user_id),
  KEY idx_pm_user (user_id),
  CONSTRAINT fk_pm_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_pm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE projects
  ADD COLUMN IF NOT EXISTS team_id INT UNSIGNED NULL AFTER user_id,
  ADD INDEX IF NOT EXISTS idx_projects_team (team_id);

-- apagar a equipa devolve os projetos ao dono (projetos pessoais)
ALTER TABLE projects
  ADD CONSTRAINT fk_projects_team FOREIGN KEY IF NOT EXISTS (team_id) REFERENCES teams(id) ON DELETE SET NULL;

ALTER TABLE conversations
  ADD COLUMN IF NOT EXISTS shared TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = visível (só leitura) aos membros do projeto' AFTER scope;

UPDATE settings SET v = '2.2.0' WHERE k = 'schema_version';
