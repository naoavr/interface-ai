-- =====================================================================
-- IDDMask v2.0.0 — migração do esquema 1.9.0 para 2.0.0
--  * verificação adicional com modelo local, por projeto (desligada por omissão)
--  * tipos novos DATA_NASCIMENTO e PROCESSO, ativos por omissão; os projetos com
--    lista de tipos gravada passam a incluí-los
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE projects
  ADD COLUMN IF NOT EXISTS llm_check TINYINT(1) NOT NULL DEFAULT 0 AFTER review_required;

UPDATE projects
   SET mask_types = JSON_ARRAY_APPEND(mask_types, '$', 'DATA_NASCIMENTO')
 WHERE mask_types IS NOT NULL AND JSON_VALID(mask_types) AND NOT JSON_CONTAINS(mask_types, '"DATA_NASCIMENTO"');

UPDATE projects
   SET mask_types = JSON_ARRAY_APPEND(mask_types, '$', 'PROCESSO')
 WHERE mask_types IS NOT NULL AND JSON_VALID(mask_types) AND NOT JSON_CONTAINS(mask_types, '"PROCESSO"');

-- correção: na v1.9.x as Definições gravavam a lista antiga sem EMPRESA e IDENTIFICADOR
UPDATE projects
   SET mask_types = JSON_ARRAY_APPEND(mask_types, '$', 'EMPRESA')
 WHERE mask_types IS NOT NULL AND JSON_VALID(mask_types) AND NOT JSON_CONTAINS(mask_types, '"EMPRESA"');

UPDATE projects
   SET mask_types = JSON_ARRAY_APPEND(mask_types, '$', 'IDENTIFICADOR')
 WHERE mask_types IS NOT NULL AND JSON_VALID(mask_types) AND NOT JSON_CONTAINS(mask_types, '"IDENTIFICADOR"');

UPDATE settings SET v = '2.0.0' WHERE k = 'schema_version';
