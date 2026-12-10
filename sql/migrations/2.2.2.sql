-- =====================================================================
-- IDDMask v2.2.2 — migração do esquema 2.2.0 para 2.2.2
--  * tipo novo SEGREDO (chaves de API, tokens, chaves privadas, palavras-passe),
--    ativo por omissão; os projetos com lista de tipos gravada passam a incluí-lo
-- =====================================================================

SET NAMES utf8mb4;

UPDATE projects
   SET mask_types = JSON_ARRAY_APPEND(mask_types, '$', 'SEGREDO')
 WHERE mask_types IS NOT NULL AND JSON_VALID(mask_types) AND NOT JSON_CONTAINS(mask_types, '"SEGREDO"');

UPDATE settings SET v = '2.2.2' WHERE k = 'schema_version';
