-- ═══════════════════════════════════════════════════════════
-- MIGRATION: notificaciones_log.lead_id
-- ═══════════════════════════════════════════════════════════
-- Enlaza cada aviso de un lead con su fila de leads_b2c para el panel
-- (badges, filtro «con fallos», línea de tiempo). NULL en el resto de eventos.
--
-- Idempotente: se puede correr más de una vez.
-- Orden de deploy (phpMyAdmin, base seleccionada, utf8mb4):
--   1. Este archivo.
--   2. php admin/migrations/backfill_notif_leads_log.php
--      (solo CLI; --dry-run lista sin escribir). No reenvía ningún email.
--
--   mysql --default-character-set=utf8mb4 crematorios_mascotas < add_lead_id_notificaciones_log.sql
-- ═══════════════════════════════════════════════════════════

SET @db := DATABASE();

SET @hay := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'notificaciones_log' AND COLUMN_NAME = 'lead_id'
);
SET @sql := IF(@hay = 0,
    'ALTER TABLE notificaciones_log ADD COLUMN lead_id INT UNSIGNED NULL DEFAULT NULL AFTER destinatario',
    'SELECT 1');
PREPARE stmt_lead_id FROM @sql;
EXECUTE stmt_lead_id;
DEALLOCATE PREPARE stmt_lead_id;

SET @hay_idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'notificaciones_log' AND INDEX_NAME = 'idx_notif_lead'
);
SET @sql := IF(@hay_idx = 0,
    'ALTER TABLE notificaciones_log ADD INDEX idx_notif_lead (lead_id, estado)',
    'SELECT 1');
PREPARE stmt_lead_idx FROM @sql;
EXECUTE stmt_lead_idx;
DEALLOCATE PREPARE stmt_lead_idx;
