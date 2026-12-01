-- =====================================================================
-- IDDMask — esquema BASE da base de dados (versão 1.2.0)
-- As alterações seguintes estão em sql/migrations/ e são aplicadas por
-- "php cli/iddmask.php migrate" logo a seguir (instalação nova ou atualização).
-- Requer MariaDB 11.7+ (recomendado 11.8 LTS) por causa do tipo VECTOR.
--
-- Princípios:
--  * Multi-utilizador com isolamento total: cada projeto pertence a um
--    único utilizador (projects.user_id) e não há partilha entre contas.
--    Tudo o resto (pastas, documentos, entidades, blocos, conversas,
--    cache) pendura do projeto. O PHP verifica sempre o dono.
--  * Cada utilizador pode guardar a sua chave da API Anthropic, cifrada
--    com a chave-mestra (users.anthropic_key_enc).
--  * A base de dados NUNCA guarda texto real dos documentos: só texto
--    mascarado ([PESSOA_1], [NIF_3]...).
--  * Os valores reais existem apenas na tabela `entities`, cifrados
--    (value_enc) com a chave do projeto. A chave do projeto está cifrada
--    (key_enc) com a chave-mestra, que vive fora da BD (ficheiro de
--    configuração do PHP / variável de ambiente).
--  * value_hash = HMAC-SHA256(valor normalizado, chave do projeto) garante
--    que o mesmo valor recebe sempre o mesmo marcador dentro do projeto,
--    sem permitir pesquisar o valor real sem a chave.
--  * A cifra/decifra é feita no PHP (libsodium). A BD só guarda bytes.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Utilizadores e acessos
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email           VARCHAR(190) NOT NULL,
  name            VARCHAR(190) NOT NULL,
  password_hash   VARCHAR(255) NOT NULL,
  role            ENUM('admin','user') NOT NULL DEFAULT 'user',
  active          TINYINT(1) NOT NULL DEFAULT 1,
  totp_secret_enc VARBINARY(255) NULL,
  anthropic_key_enc    VARBINARY(512) NULL COMMENT 'chave API própria, cifrada (AD = user id)',
  anthropic_key_hint   VARCHAR(16) NULL COMMENT 'só os últimos 4 caracteres, para mostrar',
  anthropic_key_set_at DATETIME NULL,
  allow_platform_key   TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'pode usar a chave da plataforma quando não tem chave própria',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at   DATETIME NULL,
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Projetos
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS projects (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL COMMENT 'dono único do projeto',
  name            VARCHAR(190) NOT NULL,
  description     TEXT NULL,
  instructions    MEDIUMTEXT NULL COMMENT 'system prompt fixo do projeto (entra na prompt cache)',
  default_model   VARCHAR(64) NOT NULL DEFAULT 'claude-sonnet-5-5',
  mask_types      JSON NULL COMMENT 'tipos de entidade ativos; NULL = predefinição do serviço',
  min_score       DECIMAL(3,2) NOT NULL DEFAULT 0.00,
  chunk_words     SMALLINT UNSIGNED NOT NULL DEFAULT 500,
  chunk_overlap   SMALLINT UNSIGNED NOT NULL DEFAULT 50,
  review_required TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = documentos param em revisão antes de indexar',
  cache_ttl       ENUM('5m','1h') NOT NULL DEFAULT '5m' COMMENT 'TTL do prompt caching da Anthropic',
  full_doc_words  INT UNSIGNED NOT NULL DEFAULT 30000 COMMENT 'até este nº de palavras envia documentos inteiros (melhor cache); acima usa pesquisa',
  key_enc         VARBINARY(128) NOT NULL COMMENT 'chave do projeto cifrada com a chave-mestra',
  key_version     SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'versão da chave-mestra usada',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at     DATETIME NULL,
  KEY idx_projects_user (user_id, archived_at),
  CONSTRAINT fk_projects_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Pastas (parent_id = 0 -> raiz do projeto)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS folders (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id      INT UNSIGNED NOT NULL,
  parent_id       INT UNSIGNED NOT NULL DEFAULT 0,
  name            VARCHAR(255) NOT NULL,
  path            VARCHAR(1024) NOT NULL DEFAULT '' COMMENT 'caminho completo em cache, ex.: Contratos/2026',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_folders_name (project_id, parent_id, name),
  KEY idx_folders_parent (parent_id),
  KEY idx_folders_path (project_id, path(191)),
  CONSTRAINT fk_folders_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Documentos (folder_id = 0 -> raiz do projeto)
-- O ficheiro original fica em disco cifrado (storage_path).
-- O nome original fica só localmente; para a IA o documento é "DOC_<id>".
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS documents (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id      INT UNSIGNED NOT NULL,
  folder_id       INT UNSIGNED NOT NULL DEFAULT 0,
  original_name   VARCHAR(512) NOT NULL,
  storage_path    VARCHAR(512) NOT NULL,
  file_sha256     BINARY(32) NOT NULL,
  mime            VARCHAR(128) NOT NULL,
  size_bytes      BIGINT UNSIGNED NOT NULL,
  page_count      INT UNSIGNED NOT NULL DEFAULT 0,
  chars           INT UNSIGNED NOT NULL DEFAULT 0,
  ocr_used        TINYINT(1) NOT NULL DEFAULT 0,
  status          ENUM('pending','extracting','detecting','review','masking','embedding','ready','error')
                  NOT NULL DEFAULT 'pending',
  error_msg       VARCHAR(1000) NULL,
  emb_model       VARCHAR(64) NULL,
  uploaded_by     INT UNSIGNED NOT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at    DATETIME NULL,
  UNIQUE KEY uq_documents_hash (project_id, file_sha256) COMMENT 'deduplicação: o mesmo ficheiro não é processado (nem pago) duas vezes',
  KEY idx_documents_folder (project_id, folder_id),
  KEY idx_documents_status (status),
  CONSTRAINT fk_documents_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_documents_user    FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dados em revisão (texto extraído + entidades detetadas), CIFRADOS com a
-- chave do projeto. Apagados assim que o documento é confirmado e mascarado.
CREATE TABLE IF NOT EXISTS document_staging (
  document_id     INT UNSIGNED PRIMARY KEY,
  data_enc        LONGBLOB NOT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_staging_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Texto MASCARADO por página (permite reprocessar blocos sem voltar a extrair)
CREATE TABLE IF NOT EXISTS document_pages (
  document_id     INT UNSIGNED NOT NULL,
  page_no         INT UNSIGNED NOT NULL,
  ocr             TINYINT(1) NOT NULL DEFAULT 0,
  text_masked     MEDIUMTEXT NOT NULL,
  PRIMARY KEY (document_id, page_no),
  CONSTRAINT fk_pages_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Entidades (mapa de mascaramento do projeto)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS entities (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id      INT UNSIGNED NOT NULL,
  type            VARCHAR(32) NOT NULL,
  seq             INT UNSIGNED NOT NULL COMMENT 'numeração por tipo dentro do projeto',
  token           VARCHAR(64) NOT NULL COMMENT 'ex.: [PESSOA_12]',
  value_hash      BINARY(32) NOT NULL COMMENT 'HMAC-SHA256 do valor normalizado com a chave do projeto',
  value_enc       VARBINARY(2048) NOT NULL COMMENT 'valor real cifrado (nonce + ciphertext)',
  source          ENUM('auto','manual','always') NOT NULL DEFAULT 'auto',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_entities_value (project_id, value_hash),
  UNIQUE KEY uq_entities_token (project_id, token),
  UNIQUE KEY uq_entities_seq   (project_id, type, seq),
  CONSTRAINT fk_entities_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Variantes de escrita do mesmo valor (ex.: "JOÃO SILVA" e "João Silva") apontam para a mesma entidade
-- através do value_hash do normalizado; aqui ficam as formas exatas encontradas, para substituição.
CREATE TABLE IF NOT EXISTS entity_variants (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  entity_id       INT UNSIGNED NOT NULL,
  variant_hash    BINARY(32) NOT NULL COMMENT 'HMAC da forma exata',
  variant_enc     VARBINARY(2048) NOT NULL,
  UNIQUE KEY uq_variant (entity_id, variant_hash),
  CONSTRAINT fk_variants_entity FOREIGN KEY (entity_id) REFERENCES entities(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Onde cada entidade aparece (para "em que documentos aparece X" e para apagar com segurança)
CREATE TABLE IF NOT EXISTS document_entities (
  document_id     INT UNSIGNED NOT NULL,
  entity_id       INT UNSIGNED NOT NULL,
  occurrences     INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (document_id, entity_id),
  KEY idx_de_entity (entity_id),
  CONSTRAINT fk_de_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_de_entity   FOREIGN KEY (entity_id)   REFERENCES entities(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Regras de mascaramento do utilizador: termos a mascarar sempre / nunca.
-- project_id = 0 -> valem para todos os projetos desse utilizador.
-- O termo fica cifrado (AD = user id); term_hash = HMAC com chave derivada da chave-mestra.
CREATE TABLE IF NOT EXISTS mask_rules (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  project_id      INT UNSIGNED NOT NULL DEFAULT 0,
  rule_type       ENUM('always','never') NOT NULL,
  term_enc        VARBINARY(1024) NOT NULL,
  term_hash       BINARY(32) NOT NULL,
  entity_type     VARCHAR(32) NULL COMMENT 'só para always; NULL = TERMO',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rules (user_id, project_id, rule_type, term_hash),
  CONSTRAINT fk_rules_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Blocos para pesquisa (texto mascarado + embedding local)
-- Pesquisa exata por projeto (sem índice vetorial): rápida até dezenas
-- de milhares de blocos por projeto e sem perder resultados ao filtrar.
-- VECTOR(1024) tem de coincidir com EMBED_DIMS do serviço NLP.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS chunks (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id      INT UNSIGNED NOT NULL,
  folder_id       INT UNSIGNED NOT NULL DEFAULT 0,
  document_id     INT UNSIGNED NOT NULL,
  chunk_no        SMALLINT UNSIGNED NOT NULL,
  page_from       INT UNSIGNED NULL,
  page_to         INT UNSIGNED NULL,
  words           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  text_masked     MEDIUMTEXT NOT NULL,
  embedding       VECTOR(1024) NOT NULL,
  emb_model       VARCHAR(64) NOT NULL DEFAULT 'bge-m3',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_chunks_doc (document_id, chunk_no),
  KEY idx_chunks_project_folder (project_id, folder_id),
  CONSTRAINT fk_chunks_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_chunks_project  FOREIGN KEY (project_id)  REFERENCES projects(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Metadados extraídos pela IA (partes, datas, valores...) — já mascarados.
-- Permitem responder a perguntas por SQL, sem gastar tokens.
CREATE TABLE IF NOT EXISTS document_metadata (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id     INT UNSIGNED NOT NULL,
  meta_key        VARCHAR(64) NOT NULL,
  meta_value      TEXT NOT NULL,
  value_date      DATE NULL COMMENT 'preenchido quando o valor é uma data (filtros por prazo)',
  value_num       DECIMAL(18,4) NULL COMMENT 'preenchido quando o valor é numérico (montantes)',
  model           VARCHAR(64) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_meta_doc (document_id),
  KEY idx_meta_key_date (meta_key, value_date),
  KEY idx_meta_key_num (meta_key, value_num),
  CONSTRAINT fk_meta_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Conversas (tudo mascarado; reidentificação só na apresentação)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS conversations (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id      INT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NOT NULL,
  title           VARCHAR(255) NULL,
  scope           JSON NULL COMMENT 'pastas/documentos a que a conversa está limitada; NULL = projeto todo',
  summary_masked  MEDIUMTEXT NULL COMMENT 'resumo do histórico para não reenviar a conversa inteira',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_conv_project_user (project_id, user_id),
  CONSTRAINT fk_conv_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_conv_user    FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  conversation_id INT UNSIGNED NOT NULL,
  role            ENUM('user','assistant') NOT NULL,
  content_masked  MEDIUMTEXT NOT NULL,
  source_chunks   JSON NULL COMMENT 'ids dos blocos enviados como contexto',
  model           VARCHAR(64) NULL,
  from_cache      TINYINT(1) NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_msg_conv (conversation_id, id),
  CONSTRAINT fk_msg_conv FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Cache local de respostas (isolada por projeto)
-- cache_key = SHA-256(modelo + parâmetros + system + contexto mascarado + pergunta mascarada)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS response_cache (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id      INT UNSIGNED NOT NULL,
  cache_key       BINARY(32) NOT NULL,
  model           VARCHAR(64) NOT NULL,
  response_masked MEDIUMTEXT NOT NULL,
  input_tokens    INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens   INT UNSIGNED NOT NULL DEFAULT 0,
  hits            INT UNSIGNED NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_hit_at     DATETIME NULL,
  expires_at      DATETIME NULL,
  UNIQUE KEY uq_cache (project_id, cache_key),
  KEY idx_cache_expires (expires_at),
  CONSTRAINT fk_cache_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Consumo da API (custos por projeto/utilizador, eficácia da cache)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS api_usage (
  id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id            INT UNSIGNED NOT NULL,
  user_id               INT UNSIGNED NULL,
  conversation_id       INT UNSIGNED NULL,
  kind                  ENUM('chat','batch','metadata','summary') NOT NULL DEFAULT 'chat',
  key_source            ENUM('own','platform','none') NOT NULL DEFAULT 'own' COMMENT 'chave usada: própria do utilizador ou da plataforma',
  model                 VARCHAR(64) NOT NULL,
  input_tokens          INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens         INT UNSIGNED NOT NULL DEFAULT 0,
  cache_creation_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  cache_read_tokens     INT UNSIGNED NOT NULL DEFAULT 0,
  from_local_cache      TINYINT(1) NOT NULL DEFAULT 0,
  cost_usd              DECIMAL(12,6) NOT NULL DEFAULT 0,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_usage_project_date (project_id, created_at),
  KEY idx_usage_user_date (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preços por modelo (USD por milhão de tokens), editáveis no backoffice
CREATE TABLE IF NOT EXISTS model_prices (
  model                 VARCHAR(64) PRIMARY KEY,
  input_per_mtok        DECIMAL(10,4) NOT NULL,
  output_per_mtok       DECIMAL(10,4) NOT NULL,
  cache_write_mult      DECIMAL(5,3) NOT NULL DEFAULT 1.250,
  cache_write_1h_mult   DECIMAL(5,3) NOT NULL DEFAULT 2.000,
  cache_read_mult       DECIMAL(5,3) NOT NULL DEFAULT 0.100,
  batch_mult            DECIMAL(5,3) NOT NULL DEFAULT 0.500,
  active                TINYINT(1) NOT NULL DEFAULT 1,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Fila de trabalho (worker por cron/systemd)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS jobs (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type            ENUM('process_document','reindex_document','reindex_project','batch_submit','batch_poll','cleanup')
                  NOT NULL,
  user_id         INT UNSIGNED NULL,
  project_id      INT UNSIGNED NULL,
  document_id     INT UNSIGNED NULL,
  payload         JSON NULL,
  status          ENUM('queued','running','done','error') NOT NULL DEFAULT 'queued',
  attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts    TINYINT UNSIGNED NOT NULL DEFAULT 3,
  last_error      VARCHAR(1000) NULL,
  run_after       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_at       DATETIME NULL,
  locked_by       VARCHAR(64) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at     DATETIME NULL,
  KEY idx_jobs_pick (status, run_after),
  KEY idx_jobs_document (document_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Batch API (análise em massa a 50%)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS batches (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id          INT UNSIGNED NOT NULL,
  provider_batch_id   VARCHAR(128) NULL,
  task                VARCHAR(64) NOT NULL COMMENT 'ex.: metadata_extract, summary',
  model               VARCHAR(64) NOT NULL,
  status              ENUM('draft','submitted','in_progress','ended','imported','error','canceled')
                      NOT NULL DEFAULT 'draft',
  request_count       INT UNSIGNED NOT NULL DEFAULT 0,
  succeeded           INT UNSIGNED NOT NULL DEFAULT 0,
  failed              INT UNSIGNED NOT NULL DEFAULT 0,
  created_by          INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_at        DATETIME NULL,
  ended_at            DATETIME NULL,
  imported_at         DATETIME NULL,
  UNIQUE KEY uq_batches_provider (provider_batch_id),
  KEY idx_batches_project (project_id, status),
  CONSTRAINT fk_batches_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS batch_items (
  batch_id        INT UNSIGNED NOT NULL,
  custom_id       VARCHAR(64) NOT NULL,
  document_id     INT UNSIGNED NOT NULL,
  status          ENUM('pending','succeeded','errored','canceled','expired') NOT NULL DEFAULT 'pending',
  error_msg       VARCHAR(1000) NULL,
  PRIMARY KEY (batch_id, custom_id),
  KEY idx_bi_document (document_id),
  CONSTRAINT fk_bi_batch    FOREIGN KEY (batch_id)    REFERENCES batches(id)   ON DELETE CASCADE,
  CONSTRAINT fk_bi_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Auditoria (quem viu dados reais, quem enviou o quê)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_log (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NULL,
  project_id      INT UNSIGNED NULL,
  action          VARCHAR(64) NOT NULL COMMENT 'ex.: login, upload, reveal_entity, send_to_ai, export, delete',
  detail          JSON NULL,
  ip              VARBINARY(16) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_audit_project_date (project_id, created_at),
  KEY idx_audit_user_date (user_id, created_at),
  KEY idx_audit_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Definições gerais
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
  k               VARCHAR(64) PRIMARY KEY,
  v               TEXT NOT NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (k, v) VALUES
  ('schema_version', '1.2.0'),
  ('nlp_service_url', 'http://127.0.0.1:8090'),
  ('response_cache_ttl_days', '30'),
  ('search_top_k', '8'),
  ('retention_days_messages', '0');

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
-- Exemplo de pesquisa (o PHP envia o vetor da pergunta como JSON):
--
--   SELECT c.id, c.document_id, c.page_from, c.page_to, c.text_masked,
--          VEC_DISTANCE_COSINE(c.embedding, VEC_FromText(?)) AS dist
--   FROM chunks c
--   WHERE c.project_id = ?
--     /* AND c.folder_id IN (...) */
--   ORDER BY dist
--   LIMIT 8;
-- =====================================================================
