<?php
/**
 * ═══════════════════════════════════════════════════════════
 * BACKFILL — registro de avisos de leads ya existentes
 * ═══════════════════════════════════════════════════════════
 *
 * Infiere filas de notificaciones_log para el email al negocio y para las
 * entregas «Quiero recibir sus datos». No envía correos y no modifica leads_b2c.
 *
 * Leads anteriores al 15-oct-2026 (aviso al negocio aún no activo) quedan como
 * omitida / anterior_al_sistema, no como fallo.
 *
 * Idempotente: si la fila ya existe, no la pisa.
 *
 * ─── Uso (solo CLI, en el servidor, después de la migración SQL) ──
 *   php admin/migrations/backfill_notif_leads_log.php
 *   php admin/migrations/backfill_notif_leads_log.php --dry-run
 *
 * Requiere includes/config.php (no está en git).
 * ═══════════════════════════════════════════════════════════
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Este script solo se ejecuta por CLI.\n");
}

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/conexion_db.php';
require_once __DIR__ . '/../../includes/notificaciones/canales-lead.php';

$dry = in_array('--dry-run', $argv ?? [], true);
$pdo = obtenerConexion();
if (!$pdo) {
    fwrite(STDERR, "ERROR: sin conexión a la base de datos.\n");
    exit(1);
}

try {
    $r = notifBackfillLogLeads($pdo, $dry);
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}

echo ($dry ? "DRY-RUN — no se ha escrito nada\n" : "Backfill aplicado\n");
echo "  Avisos al negocio insertados: {$r['negocio']}\n";
echo "  Ya tenían fila de negocio:    {$r['ya']}\n";
echo "  Entregas de datos insertadas: {$r['entregas']}\n";
echo "  Motivos deducidos:\n";
foreach ($r['motivos'] as $motivo => $n) {
    echo "    {$motivo}: {$n}\n";
}
exit(0);
