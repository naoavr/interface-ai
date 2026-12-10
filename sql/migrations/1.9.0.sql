-- =====================================================================
-- IDDMask v1.9.0 — migração do esquema 1.7.0 para 1.9.0
--  * tipos novos EMPRESA (empresas com forma jurídica) e IDENTIFICADOR
--    (n.º de cliente, conta, contrato, apólice, utente), ativos por omissão.
--    Projetos com uma lista de tipos gravada passam a incluí-los (podem ser
--    desligados em Definições do projeto).
-- =====================================================================

SET NAMES utf8mb4;

UPDATE projects
   SET mask_types = JSON_ARRAY_APPEND(mask_types, '$', 'EMPRESA')
 WHERE mask_types IS NOT NULL AND JSON_VALID(mask_types) AND NOT JSON_CONTAINS(mask_types, '"EMPRESA"');

UPDATE projects
   SET mask_types = JSON_ARRAY_APPEND(mask_types, '$', 'IDENTIFICADOR')
 WHERE mask_types IS NOT NULL AND JSON_VALID(mask_types) AND NOT JSON_CONTAINS(mask_types, '"IDENTIFICADOR"');

UPDATE settings SET v = '1.9.0' WHERE k = 'schema_version';
