-- =====================================================================
-- IDDMask v2.5.0 — migração do esquema 2.4.0 para 2.5.0
--  * políticas por tipo de dado, por projeto: mascarar (por omissão), remover,
--    avisar antes de enviar, bloquear o envio
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE projects
  ADD COLUMN IF NOT EXISTS policies JSON NULL COMMENT '{"TIPO": "remove|warn|block"}; tipos ausentes = mascarar' AFTER mask_types;

UPDATE settings SET v = '2.5.0' WHERE k = 'schema_version';
