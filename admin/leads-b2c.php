<?php
/**
 * ═══════════════════════════════════════════════════════════
 * LEADS B2C — bandeja admin
 * Consumidores finales contactando negocios listados.
 * Capturados por el widget interno lead-capture (modal del sitio + burbuja).
 * ═══════════════════════════════════════════════════════════
 */

require_once 'auth.php';
require_once dirname(__DIR__) . '/includes/funciones.php';
require_once dirname(__DIR__) . '/includes/notificaciones/canales-lead.php';

requerirAutenticacion();
requierePermiso('solicitudes');

$admin = obtenerAdminActual();
$pdo   = obtenerConexion();

$ESTADOS  = ['nuevo', 'contactado', 'cerrado', 'descartado'];
$CANALES  = ['tel', 'wa', 'maps', 'web'];

// ─── POST: actualizar estado + notas (PRG) ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarTokenCSRF((string)($_POST['csrf_token'] ?? ''))) {
        $volverId = (int)($_POST['lead_id'] ?? 0);
        header('Location: leads-b2c.php?error=' . urlencode('La sesión ha caducado. Vuelve a intentarlo.') . ($volverId ? '&id=' . $volverId : ''));
        exit;
    }
    $lead_id     = (int) ($_POST['lead_id'] ?? 0);
    $nuevoEstado = in_array($_POST['estado'] ?? '', $ESTADOS, true) ? $_POST['estado'] : null;
    $notas       = trim($_POST['notas_admin'] ?? '');

    if ($lead_id && $nuevoEstado) {
        try {
            $up = $pdo->prepare("UPDATE leads_b2c SET estado = :e, notas_admin = :n WHERE id = :id");
            $up->execute([':e' => $nuevoEstado, ':n' => ($notas !== '' ? $notas : null), ':id' => $lead_id]);
            header('Location: leads-b2c.php?estado=' . urlencode($_POST['volver_estado'] ?? 'todas') . '&ok=' . urlencode('Lead actualizado'));
        } catch (PDOException $e) {
            header('Location: leads-b2c.php?error=' . urlencode('No se pudo actualizar'));
        }
        exit;
    }
    header('Location: leads-b2c.php?error=' . urlencode('Datos inválidos'));
    exit;
}

// ─── Filtros ────────────────────────────────────────────────────────────────
$estados_validos = array_merge($ESTADOS, ['todas']);
$estado_explicito = isset($_GET['estado']) && in_array($_GET['estado'], $estados_validos, true);
$filtro_estado = $estado_explicito ? $_GET['estado'] : 'nuevo';

if (!$estado_explicito) {
    $hayNuevos = (int) $pdo->query("SELECT COUNT(*) FROM leads_b2c WHERE estado = 'nuevo'")->fetchColumn();
    if ($hayNuevos === 0) $filtro_estado = 'todas';
}

$filtro_canal = (isset($_GET['canal']) && in_array($_GET['canal'], $CANALES, true)) ? $_GET['canal'] : '';
$filtro_aviso = (isset($_GET['aviso']) && in_array($_GET['aviso'], ['sin_avisar', 'fallos'], true)) ? $_GET['aviso'] : '';
$tieneLeadId  = notifTieneColumnaLeadId($pdo);

// ─── Query ──────────────────────────────────────────────────────────────────
$conds  = [];
$params = [];
if ($filtro_estado !== 'todas') { $conds[] = 'l.estado = :estado';      $params[':estado'] = $filtro_estado; }
if ($filtro_canal !== '')        { $conds[] = 'l.channel_type = :canal'; $params[':canal']  = $filtro_canal; }
if ($filtro_aviso === 'sin_avisar') {
    $conds[] = 'l.crematorio_id IS NOT NULL';
    $conds[] = 'l.negocio_notificado = 0';
    $conds[] = 'l.created_at >= :corte_aviso';
    $params[':corte_aviso'] = notifCorteAvisoNegocio();
} elseif ($filtro_aviso === 'fallos' && $tieneLeadId) {
    $conds[] = "EXISTS (SELECT 1 FROM notificaciones_log n
                        WHERE n.lead_id = l.id AND n.estado = 'fallida'
                          AND n.evento IN ('lead_b2c.recibido','lead_b2c.confirmacion','lead.negocio','lead.entrega','lead.entregado'))";
}
$where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';

$stmt = $pdo->prepare("SELECT l.*, c.nombre AS crematorio_nombre_actual, c.slug AS crematorio_slug, c.tier AS crem_tier
                       FROM leads_b2c l
                       LEFT JOIN crematorios c ON l.crematorio_id = c.id
                       $where
                       ORDER BY l.created_at DESC
                       LIMIT 200");
$stmt->execute($params);
$leads = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ─── Avisos por lead (log + entregas) ───────────────────────────────────────
$idDetalle = max(0, (int)($_GET['id'] ?? 0));
$leadDetalle = null;
if ($idDetalle > 0) {
    $stDet = $pdo->prepare("SELECT l.*, c.nombre AS crematorio_nombre_actual, c.slug AS crematorio_slug, c.tier AS crem_tier,
                                   c.email AS crem_email_publico, c.email_notif_leads AS crem_email_notif, c.emails_json AS crem_emails_json
                            FROM leads_b2c l
                            LEFT JOIN crematorios c ON l.crematorio_id = c.id
                            WHERE l.id = ?");
    $stDet->execute([$idDetalle]);
    $leadDetalle = $stDet->fetch(PDO::FETCH_ASSOC) ?: null;
}

$paraLog = [];
$vistosLog = [];
foreach (array_merge($leads, $leadDetalle ? [$leadDetalle] : []) as $filaLead) {
    $lid = (int)$filaLead['id'];
    if (isset($vistosLog[$lid])) continue;
    $vistosLog[$lid] = true;
    $paraLog[] = $filaLead;
}
$filasPorLead = notifCargarFilasLeads($pdo, $paraLog);
$entregasPorLead = [];
if ($paraLog) {
    $idsLog = array_map(fn($l) => (int)$l['id'], $paraLog);
    $phLog = implode(',', array_fill(0, count($idsLog), '?'));
    $stEnt = $pdo->prepare("SELECT lead_id, crematorio_id, created_at FROM lead_entregas WHERE lead_id IN ($phLog)");
    $stEnt->execute($idsLog);
    foreach ($stEnt->fetchAll(PDO::FETCH_ASSOC) as $en) {
        $entregasPorLead[(int)$en['lead_id']] = $en;
    }
}
$resumenLead = [];
$filasLead = [];
foreach ($paraLog as $filaLead) {
    $lid = (int)$filaLead['id'];
    $vis = notifFilasVisiblesLead($filaLead, $filasPorLead[$lid] ?? [], $entregasPorLead[$lid] ?? null);
    $filasLead[$lid] = $vis;
    $resumenLead[$lid] = notifResumenCanalesLead($filaLead, $vis);
}
if ($filtro_aviso === 'fallos' && !$tieneLeadId) {
    $leads = array_values(array_filter($leads, fn($l) => !empty($resumenLead[(int)$l['id']]['con_fallos'])));
}

$stSin = $pdo->prepare("SELECT COUNT(*) FROM leads_b2c
                        WHERE crematorio_id IS NOT NULL AND negocio_notificado = 0 AND created_at >= ?");
$stSin->execute([notifCorteAvisoNegocio()]);
$sinAvisarTotal = (int)$stSin->fetchColumn();

$csrf = generarTokenCSRF();
$qsAvisos = 'estado=' . urlencode($filtro_estado)
    . ($filtro_canal !== '' ? '&canal=' . urlencode($filtro_canal) : '')
    . ($filtro_aviso !== '' ? '&aviso=' . urlencode($filtro_aviso) : '');

// ─── Contadores por estado ──────────────────────────────────────────────────
$cont = $pdo->query("SELECT
    SUM(estado='nuevo')      AS nuevo,
    SUM(estado='contactado') AS contactado,
    SUM(estado='cerrado')    AS cerrado,
    SUM(estado='descartado') AS descartado,
    COUNT(*)                 AS total
    FROM leads_b2c")->fetch(PDO::FETCH_ASSOC);

// ─── Métricas dashboard (últimos 30 días) ───────────────────────────────────
$desde30 = date('Y-m-d H:i:s', strtotime('-30 days'));

$metricas = $pdo->prepare("SELECT
    COUNT(*) AS total_clicks,
    SUM(modal_action='sent')      AS forms_completados,
    SUM(modal_action='skipped')   AS forms_saltados,
    SUM(modal_action='cancelled') AS forms_cancelados,
    SUM(modal_action='click')     AS clicks_directos
    FROM outbound_clicks
    WHERE created_at >= ?");
$metricas->execute([$desde30]);
$metricas = $metricas->fetch(PDO::FETCH_ASSOC) ?: [];

$tasaConversion = ($metricas['total_clicks'] ?? 0) > 0
    ? round(((int)$metricas['forms_completados'] / (int)$metricas['total_clicks']) * 100, 1)
    : 0;

// Top 5 fichas con más clicks salientes (últimos 30 días)
$topFichas = $pdo->prepare("SELECT oc.crematorio_id, c.nombre, COUNT(*) AS total
    FROM outbound_clicks oc
    LEFT JOIN crematorios c ON oc.crematorio_id = c.id
    WHERE oc.created_at >= ? AND oc.crematorio_id IS NOT NULL
    GROUP BY oc.crematorio_id, c.nombre
    ORDER BY total DESC
    LIMIT 5");
$topFichas->execute([$desde30]);
$topFichas = $topFichas->fetchAll(PDO::FETCH_ASSOC);

// ─── Helpers de presentación ────────────────────────────────────────────────
function leadPill(string $e): string {
    return match ($e) {
        'nuevo'      => 'admin-pill--alerta',
        'contactado' => 'admin-pill--marca',
        'cerrado'    => 'admin-pill--exito',
        'descartado' => 'admin-pill--error',
        default      => '',
    };
}
function canalIcon(string $c): string {
    return match ($c) {
        'tel'  => 'phone',
        'wa'   => 'message-circle',
        'maps' => 'navigation',
        'web'  => 'globe',
        default => 'link',
    };
}
function canalLabel(string $c): string {
    return match ($c) {
        'tel'  => 'Teléfono',
        'wa'   => 'WhatsApp',
        'maps' => 'Maps',
        'web'  => 'Sitio web',
        default => $c,
    };
}
$ESTADO_LABEL = [
    'nuevo'      => 'Nuevo',
    'contactado' => 'Contactado',
    'cerrado'    => 'Cerrado',
    'descartado' => 'Descartado',
];

$titulo_pagina = 'Leads B2C - Admin';
include 'header.php';
?>

<div class="admin-page">

    <header class="admin-page-header">
        <div class="admin-page-header__intro">
            <h1 class="admin-page-title">Leads B2C</h1>
            <p class="admin-page-subtitle admin-page-subtitle--big">
                Consumidores finales capturados por el widget interno (modal + burbuja). Contactá, gestioná el estado y dejá notas.
            </p>
            <p class="admin-page-subtitle" style="margin-top:.35rem;">
                <a class="admin-link" href="?estado=<?php echo urlencode($filtro_estado); ?>&aviso=sin_avisar"><?php echo (int)$sinAvisarTotal; ?> leads sin aviso al negocio</a>
            </p>
        </div>
        <div class="admin-page-header__actions">
            <a href="notif-leads-test.php" class="boton dos pequeno" title="Probar plantillas de email de notificación">
                <i data-lucide="mail-check" class="icono"></i>
                Probar notificaciones
            </a>
        </div>
    </header>

    <?php if (!empty($_GET['ok'])): ?>
    <div class="panel" style="margin-bottom:var(--espacio-cuatro); border-left:3px solid var(--color-uno);"><?php echo htmlspecialchars($_GET['ok']); ?></div>
    <?php endif; ?>
    <?php if (!empty($_GET['error'])): ?>
    <div class="panel" style="margin-bottom:var(--espacio-cuatro); border-left:3px solid var(--color-siete);"><?php echo htmlspecialchars($_GET['error']); ?></div>
    <?php endif; ?>
    <?php if ($filtro_aviso === 'fallos' && !$tieneLeadId): ?>
    <div class="panel" style="margin-bottom:var(--espacio-cuatro);">Falta la migración <code>add_lead_id_notificaciones_log.sql</code>. El filtro de fallos solo mira los leads de esta página.</div>
    <?php endif; ?>

    <!-- ═══ Dashboard de métricas (últimos 30 días) ═══ -->
    <section class="panel" style="margin-bottom:var(--espacio-cuatro);">
        <h2 class="panel__title" style="margin-bottom:var(--espacio-tres);">
            <i data-lucide="bar-chart-3" class="icono"></i>
            Métricas — últimos 30 días
        </h2>
        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:var(--espacio-tres);">
            <div>
                <div style="font-size:1.75rem; font-weight:700; color:var(--admin-tinta-fuerte); line-height:1;"><?php echo (int)($metricas['total_clicks'] ?? 0); ?></div>
                <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); margin-top:.25rem;">Clicks salientes</div>
            </div>
            <div>
                <div style="font-size:1.75rem; font-weight:700; color:var(--color-uno); line-height:1;"><?php echo (int)($metricas['forms_completados'] ?? 0); ?></div>
                <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); margin-top:.25rem;">Leads completados</div>
            </div>
            <div>
                <div style="font-size:1.75rem; font-weight:700; color:var(--admin-tinta-fuerte); line-height:1;"><?php echo (int)($metricas['forms_saltados'] ?? 0); ?></div>
                <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); margin-top:.25rem;">Saltaron el form</div>
            </div>
            <div>
                <div style="font-size:1.75rem; font-weight:700; color:var(--admin-tinta-fuerte); line-height:1;"><?php echo (int)($metricas['forms_cancelados'] ?? 0); ?></div>
                <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); margin-top:.25rem;">Cancelaron el form</div>
            </div>
            <div>
                <div style="font-size:1.75rem; font-weight:700; color:var(--color-uno); line-height:1;"><?php echo $tasaConversion; ?>%</div>
                <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); margin-top:.25rem;">Tasa de conversión<br><small>(completados / clicks)</small></div>
            </div>
        </div>

        <?php if (!empty($topFichas)): ?>
        <div style="margin-top:var(--espacio-cuatro); padding-top:var(--espacio-tres); border-top:1px solid var(--admin-linea);">
            <h3 style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); font-weight:600; margin-bottom:var(--espacio-dos); text-transform:uppercase; letter-spacing:.3px;">Top 5 fichas con más clicks (30 días)</h3>
            <ol style="margin:0; padding-left:1.25rem; line-height:1.7;">
                <?php foreach ($topFichas as $tf): ?>
                <li>
                    <strong><?php echo (int)$tf['total']; ?></strong>
                    <?php echo $tf['nombre'] ? htmlspecialchars($tf['nombre']) : '<em>(ficha eliminada)</em>'; ?>
                </li>
                <?php endforeach; ?>
            </ol>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ Tabs por estado ═══ -->
    <nav class="admin-tabs">
        <?php
        $qsExtra = ($filtro_canal ? '&canal=' . urlencode($filtro_canal) : '')
                 . ($filtro_aviso ? '&aviso=' . urlencode($filtro_aviso) : '');
        foreach ([
            'nuevo'      => 'Nuevos',
            'contactado' => 'Contactados',
            'cerrado'    => 'Cerrados',
            'descartado' => 'Descartados',
            'todas'      => 'Todos',
        ] as $est => $lbl):
            $countKey = $est === 'todas' ? 'total' : $est;
        ?>
        <a href="?estado=<?php echo $est . $qsExtra; ?>" class="admin-tab<?php echo $filtro_estado===$est?' admin-tab--activo':''; ?>">
            <?php echo $lbl; ?> <span class="admin-tab__count"><?php echo (int)($cont[$countKey] ?? 0); ?></span>
        </a>
        <?php endforeach; ?>
    </nav>

    <!-- ═══ Filtro por canal ═══ -->
    <div style="display:flex; gap:.4rem; align-items:center; flex-wrap:wrap; margin-bottom:var(--espacio-cuatro); font-size:var(--admin-body-sm);">
        <span style="color:var(--admin-tinta-suave);">Filtrar por canal:</span>
        <a href="?estado=<?php echo urlencode($filtro_estado); ?><?php echo $filtro_aviso ? '&aviso=' . urlencode($filtro_aviso) : ''; ?>" class="boton <?php echo $filtro_canal===''?'uno':'dos'; ?> pequeno">Todos</a>
        <?php foreach ($CANALES as $c): ?>
        <a href="?estado=<?php echo urlencode($filtro_estado); ?>&canal=<?php echo $c; ?><?php echo $filtro_aviso ? '&aviso=' . urlencode($filtro_aviso) : ''; ?>" class="boton <?php echo $filtro_canal===$c?'uno':'dos'; ?> pequeno" style="display:inline-flex; gap:.3rem; align-items:center;">
            <i data-lucide="<?php echo canalIcon($c); ?>" style="width:14px;height:14px;"></i> <?php echo canalLabel($c); ?>
        </a>
        <?php endforeach; ?>
        <span style="color:var(--admin-tinta-suave); margin-left:.4rem;">Avisos:</span>
        <a href="?estado=<?php echo urlencode($filtro_estado); ?><?php echo $filtro_canal ? '&canal=' . urlencode($filtro_canal) : ''; ?>" class="boton <?php echo $filtro_aviso===''?'uno':'dos'; ?> pequeno">Todos</a>
        <a href="?estado=<?php echo urlencode($filtro_estado); ?><?php echo $filtro_canal ? '&canal=' . urlencode($filtro_canal) : ''; ?>&aviso=sin_avisar" class="boton <?php echo $filtro_aviso==='sin_avisar'?'uno':'dos'; ?> pequeno">Sin avisar al negocio</a>
        <a href="?estado=<?php echo urlencode($filtro_estado); ?><?php echo $filtro_canal ? '&canal=' . urlencode($filtro_canal) : ''; ?>&aviso=fallos" class="boton <?php echo $filtro_aviso==='fallos'?'uno':'dos'; ?> pequeno">Con fallos</a>
    </div>

    <?php if ($leadDetalle):
        $detId = (int)$leadDetalle['id'];
        $detRes = $resumenLead[$detId] ?? null;
        $detTimeline = notifTimelineLead($filasLead[$detId] ?? []);
        $detTeasers = !empty($leadDetalle['crematorio_id']) ? notifCargarTeasersFicha($pdo, (int)$leadDetalle['crematorio_id']) : [];
        $detEmailFicha = resolverEmailDestinoNegocio([
            'crem_email_notif' => $leadDetalle['crem_email_notif'] ?? null,
            'crem_emails_json' => $leadDetalle['crem_emails_json'] ?? null,
            'crem_email_publico' => $leadDetalle['crem_email_publico'] ?? null,
        ]);
        $hDet = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    ?>
    <section class="panel" id="detalle-lead" style="margin-bottom:var(--espacio-cuatro); border-left:3px solid var(--color-uno);">
        <div style="display:flex; justify-content:space-between; gap:var(--espacio-tres); flex-wrap:wrap;">
            <h2 class="panel__title" style="margin-bottom:var(--espacio-uno);">Avisos del lead #<?php echo $detId; ?> — <?php echo $hDet($leadDetalle['nombre']); ?></h2>
            <a class="admin-link" href="?<?php echo $hDet($qsAvisos); ?>">Cerrar detalle</a>
        </div>
        <?php if (notifLeadAnterior($leadDetalle)): ?>
        <p style="margin:.4rem 0 0; font-size:var(--admin-body-sm); color:var(--admin-tinta-suave);">Este lead es anterior al 15 de octubre de 2026, cuando el aviso al negocio empezó a quedar registrado. Donde no hay fila, se muestra «anterior al sistema», no un fallo.</p>
        <?php endif; ?>

        <?php if ($detRes): ?>
        <div style="display:flex; gap:.35rem; flex-wrap:wrap; margin-top:var(--espacio-tres);">
            <?php foreach ($detRes['canales'] as $c): ?>
            <span class="<?php echo $hDet($c['clase']); ?>"><?php echo $hDet($c['etiqueta'] . ': ' . $c['texto']); ?></span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <h3 style="margin:var(--espacio-cuatro) 0 var(--espacio-dos); font-size:var(--admin-body);">Línea de tiempo</h3>
        <?php if (!$detTimeline): ?>
            <p style="color:var(--admin-tinta-suave); font-size:var(--admin-body-sm);">No hay filas en el registro para este lead.</p>
        <?php else: ?>
        <div style="display:grid; gap:.6rem;">
            <?php foreach ($detTimeline as $ev): ?>
            <div style="display:grid; grid-template-columns:9.5rem 1fr; gap:.6rem; font-size:var(--admin-body-sm); border-top:1px solid var(--admin-linea); padding-top:.55rem;">
                <div style="color:var(--admin-tinta-suave);"><?php echo $hDet($ev['cuando'] !== '' ? date('d/m/Y H:i', strtotime($ev['cuando'])) : ''); ?></div>
                <div>
                    <strong><?php echo $hDet($ev['etiqueta']); ?></strong>
                    <span class="<?php echo $hDet($ev['clase']); ?>" style="margin-left:.35rem;"><?php echo $hDet($ev['estado_txt']); ?></span>
                    <?php if ($ev['motivo_txt'] !== ''): ?><span> · <?php echo $hDet($ev['motivo_txt']); ?></span><?php endif; ?>
                    <?php if ($ev['destinatario'] !== ''): ?>
                        <div>Destino: <?php echo $hDet($ev['destinatario']); ?></div>
                    <?php endif; ?>
                    <?php if ($ev['error'] !== ''): ?>
                        <div style="color:var(--color-siete);">Error: <?php echo $hDet($ev['error']); ?></div>
                    <?php endif; ?>
                    <?php if ($ev['admin'] !== '' || $ev['nota'] !== ''): ?>
                        <div><?php echo $hDet(trim($ev['admin'] . ($ev['nota'] !== '' ? ' — ' . $ev['nota'] : ''))); ?></div>
                    <?php endif; ?>
                    <?php if ($ev['inferido']): ?><div style="color:var(--admin-tinta-suave);">Deducido del registro que ya había, sin reenviar.</div><?php endif; ?>
                    <?php if ($ev['intentos'] > 1): ?><div style="color:var(--admin-tinta-suave);">Intentos: <?php echo (int)$ev['intentos']; ?></div><?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($detTeasers): ?>
        <h3 style="margin:var(--espacio-cuatro) 0 var(--espacio-dos); font-size:var(--admin-body);">Teasers de la ficha</h3>
        <p style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); margin-top:0;">Avisos de área del cron. No son de este lead.</p>
        <div style="display:grid; gap:.45rem;">
            <?php foreach (notifTimelineLead($detTeasers, true) as $ev): ?>
            <div style="font-size:var(--admin-body-sm);">
                <span style="color:var(--admin-tinta-suave);"><?php echo $hDet($ev['cuando'] !== '' ? date('d/m/Y H:i', strtotime($ev['cuando'])) : ''); ?></span>
                · <?php echo $hDet($ev['estado_txt']); ?>
                <?php if ($ev['motivo_txt'] !== ''): ?> · <?php echo $hDet($ev['motivo_txt']); ?><?php endif; ?>
                <?php if ($ev['destinatario'] !== ''): ?> · <?php echo $hDet($ev['destinatario']); ?><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php foreach (notifCanalesLead() as $canalPend): if (!empty($canalPend['implementado']) || empty($canalPend['nota'])) continue; ?>
        <p style="margin-top:var(--espacio-tres); font-size:var(--admin-body-sm); color:var(--admin-tinta-suave);"><?php echo $hDet($canalPend['nota']); ?></p>
        <?php endforeach; ?>

        <h3 style="margin:var(--espacio-cuatro) 0 var(--espacio-dos); font-size:var(--admin-body);">Acciones</h3>
        <p style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); margin-top:0;">Ninguna se ejecuta al pulsar aquí: la siguiente pantalla pide confirmación.</p>

        <form method="post" action="lead-b2c-accion.php" style="display:grid; gap:.6rem; margin-bottom:var(--espacio-cuatro); padding-bottom:var(--espacio-tres); border-bottom:1px solid var(--admin-linea);">
            <input type="hidden" name="csrf_token" value="<?php echo $hDet($csrf); ?>">
            <input type="hidden" name="lead_id" value="<?php echo $detId; ?>">
            <input type="hidden" name="accion" value="reenviar_negocio">
            <input type="hidden" name="volver_estado" value="<?php echo $hDet($filtro_estado); ?>">
            <input type="hidden" name="volver_canal" value="<?php echo $hDet($filtro_canal); ?>">
            <input type="hidden" name="volver_aviso" value="<?php echo $hDet($filtro_aviso); ?>">
            <strong>Reenviar email al negocio</strong>
            <p style="margin:0; font-size:var(--admin-body-sm); color:var(--admin-tinta-suave);">
                <?php if ($detEmailFicha): ?>
                    Email de la ficha: <?php echo $hDet($detEmailFicha); ?>. Déjalo vacío para usar ese.
                <?php else: ?>
                    Esta ficha no tiene email de avisos. Escribe uno para este envío.
                <?php endif; ?>
                <?php if (!empty($leadDetalle['crematorio_id'])): ?>
                    <a class="admin-link" href="editar-ficha-negocio.php?id=<?php echo (int)$leadDetalle['crematorio_id']; ?>">Abrir la ficha</a>
                <?php endif; ?>
            </p>
            <input type="email" name="email_alternativo" class="field__input" maxlength="190" placeholder="Otro email, solo para este envío" style="max-width:360px;">
            <label style="font-size:var(--admin-body-sm);"><input type="checkbox" name="guardar_email" value="1"> Guardar también ese email como email de avisos de la ficha</label>
            <label style="font-size:var(--admin-body-sm);"><input type="checkbox" name="forzar" value="1"> Enviar aunque el plan no reciba leads o los avisos estén desactivados</label>
            <div><button type="submit" class="boton uno pequeno">Revisar envío al negocio</button></div>
        </form>

        <div style="display:flex; gap:.5rem; flex-wrap:wrap; margin-bottom:var(--espacio-tres);">
            <form method="post" action="lead-b2c-accion.php">
                <input type="hidden" name="csrf_token" value="<?php echo $hDet($csrf); ?>">
                <input type="hidden" name="lead_id" value="<?php echo $detId; ?>">
                <input type="hidden" name="accion" value="reenviar_equipo">
                <input type="hidden" name="volver_estado" value="<?php echo $hDet($filtro_estado); ?>">
                <input type="hidden" name="volver_canal" value="<?php echo $hDet($filtro_canal); ?>">
                <input type="hidden" name="volver_aviso" value="<?php echo $hDet($filtro_aviso); ?>">
                <button type="submit" class="boton dos pequeno">Revisar aviso al equipo</button>
            </form>
            <form method="post" action="lead-b2c-accion.php">
                <input type="hidden" name="csrf_token" value="<?php echo $hDet($csrf); ?>">
                <input type="hidden" name="lead_id" value="<?php echo $detId; ?>">
                <input type="hidden" name="accion" value="reenviar_confirmacion">
                <input type="hidden" name="volver_estado" value="<?php echo $hDet($filtro_estado); ?>">
                <input type="hidden" name="volver_canal" value="<?php echo $hDet($filtro_canal); ?>">
                <input type="hidden" name="volver_aviso" value="<?php echo $hDet($filtro_aviso); ?>">
                <button type="submit" class="boton dos pequeno">Revisar confirmación al visitante</button>
            </form>
        </div>

        <form method="post" action="lead-b2c-accion.php" style="display:grid; gap:.5rem; max-width:520px;">
            <input type="hidden" name="csrf_token" value="<?php echo $hDet($csrf); ?>">
            <input type="hidden" name="lead_id" value="<?php echo $detId; ?>">
            <input type="hidden" name="accion" value="marcar_manual">
            <input type="hidden" name="volver_estado" value="<?php echo $hDet($filtro_estado); ?>">
            <input type="hidden" name="volver_canal" value="<?php echo $hDet($filtro_canal); ?>">
            <input type="hidden" name="volver_aviso" value="<?php echo $hDet($filtro_aviso); ?>">
            <label class="field__label" for="nota-manual-<?php echo $detId; ?>">Marcar como gestionado a mano</label>
            <input id="nota-manual-<?php echo $detId; ?>" type="text" name="nota" class="field__input" maxlength="500" placeholder="Nota opcional (llamada, WhatsApp propio…)">
            <div><button type="submit" class="boton dos pequeno">Revisar marcado manual</button></div>
        </form>
    </section>
    <?php elseif ($idDetalle > 0): ?>
    <div class="panel" style="margin-bottom:var(--espacio-cuatro);">No existe el lead #<?php echo $idDetalle; ?>.</div>
    <?php endif; ?>

    <!-- ═══ Listado de leads ═══ -->
    <?php if (empty($leads)): ?>
        <div class="panel" style="text-align:center; color:var(--admin-tinta-suave);">
            <i data-lucide="inbox" style="width:32px;height:32px;"></i>
            <p style="margin:var(--espacio-dos) 0 0;">No hay leads en este filtro.</p>
        </div>
    <?php else: foreach ($leads as $l):
        $cremNombre = $l['crematorio_nombre_actual'] ?: $l['crematorio_nombre'] ?: '';
        $cremUrl    = $l['crematorio_slug'] ? '/' . $l['crematorio_slug'] : '';
    ?>
        <section class="panel" style="margin-bottom:var(--espacio-cuatro);">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:var(--espacio-tres); flex-wrap:wrap;">
                <div style="min-width:0; flex:1;">
                    <h2 class="panel__title" style="margin-bottom:var(--espacio-uno);">
                        <i data-lucide="<?php echo canalIcon($l['channel_type'] ?? ''); ?>" class="icono"></i>
                        <?php echo htmlspecialchars($l['nombre']); ?>
                    </h2>
                    <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); display:flex; gap:.5rem; flex-wrap:wrap; align-items:center;">
                        <span><?php echo date('d/m/Y H:i', strtotime($l['created_at'])); ?></span>
                        <span>·</span>
                        <span><strong><?php echo canalLabel($l['channel_type'] ?? ''); ?></strong></span>
                        <?php if ($cremNombre): ?>
                        <span>·</span>
                        <span>
                            <?php if ($cremUrl): ?>
                            <a href="<?php echo htmlspecialchars(BASE_URL . $cremUrl); ?>" target="_blank" class="admin-link"><?php echo htmlspecialchars($cremNombre); ?></a>
                            <?php else: ?>
                            <?php echo htmlspecialchars($cremNombre); ?> <em>(ficha eliminada)</em>
                            <?php endif; ?>
                        </span>
                        <?php else: ?>
                        <span>·</span>
                        <span><em>Lead genérico (no de ficha)</em></span>
                        <?php endif; ?>
                    </div>
                </div>
                <span class="admin-pill <?php echo leadPill($l['estado']); ?>"><?php echo $ESTADO_LABEL[$l['estado']] ?? $l['estado']; ?></span>
            </div>

            <?php $resCard = $resumenLead[(int)$l['id']] ?? null; if ($resCard): ?>
            <div style="display:flex; gap:.35rem; flex-wrap:wrap; align-items:center; margin-top:var(--espacio-dos);">
                <?php foreach ($resCard['canales'] as $c): ?>
                <span class="<?php echo htmlspecialchars($c['clase']); ?>" title="<?php echo htmlspecialchars($c['title']); ?>"><?php echo htmlspecialchars($c['etiqueta'] . ': ' . $c['texto']); ?></span>
                <?php endforeach; ?>
                <a class="admin-link" href="?<?php echo htmlspecialchars($qsAvisos); ?>&id=<?php echo (int)$l['id']; ?>#detalle-lead">Ver avisos</a>
            </div>
            <?php if (($resCard['canales']['email_negocio']['motivo'] ?? '') === 'sin_email' && !empty($l['crematorio_id'])): ?>
            <div style="margin-top:.35rem; font-size:var(--admin-body-sm);">
                <a class="admin-link" href="editar-ficha-negocio.php?id=<?php echo (int)$l['crematorio_id']; ?>">Completar el email de la ficha</a>
            </div>
            <?php endif; ?>
            <?php endif; ?>

            <!-- Datos del lead -->
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:var(--espacio-tres); margin-top:var(--espacio-tres);">
                <div>
                    <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); font-weight:600;">Email</div>
                    <a href="mailto:<?php echo htmlspecialchars($l['email']); ?>" class="admin-link"><?php echo htmlspecialchars($l['email']); ?></a>
                </div>
                <?php if (!empty($l['whatsapp_number'])): ?>
                <div>
                    <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); font-weight:600;">Teléfono</div>
                    <a href="tel:+<?php echo htmlspecialchars(($l['phone_code']??'').($l['whatsapp_number']??'')); ?>" class="admin-link">
                        +<?php echo htmlspecialchars($l['phone_code'] ?? ''); ?> <?php echo htmlspecialchars($l['whatsapp_number']); ?>
                    </a>
                </div>
                <?php endif; ?>
                <?php if (!empty($l['ciudad_lead'])): ?>
                <div>
                    <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); font-weight:600;">Ciudad del usuario</div>
                    <?php echo htmlspecialchars($l['ciudad_lead']); ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($l['servicio'])): ?>
                <div>
                    <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); font-weight:600;">Mascota</div>
                    <?php echo htmlspecialchars($l['servicio']); ?>
                    <?php if (!empty($l['mascota_tamano'])): ?>
                    · <?php echo htmlspecialchars($l['mascota_tamano']); ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($l['mensaje'])): ?>
            <div style="margin-top:var(--espacio-tres);">
                <div style="font-size:var(--admin-body-sm); color:var(--admin-tinta-suave); font-weight:600; margin-bottom:.25rem;">Mensaje del usuario</div>
                <div style="background:var(--admin-papel-alt); border-radius:var(--admin-r-sm); padding:var(--espacio-tres); font-size:var(--admin-body-sm); line-height:1.55;">
                    <?php echo nl2br(htmlspecialchars($l['mensaje'])); ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Meta técnica colapsable -->
            <details style="margin-top:var(--espacio-tres); font-size:var(--admin-body-sm); color:var(--admin-tinta-suave);">
                <summary style="cursor:pointer;">Detalles técnicos</summary>
                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:var(--espacio-dos); margin-top:var(--espacio-dos);">
                    <?php if ($l['phone_agent']): ?><div><strong>Destino:</strong> <?php echo htmlspecialchars($l['phone_agent']); ?></div><?php endif; ?>
                    <?php if ($l['pagina_origen']): ?><div><strong>Página origen:</strong> <?php echo htmlspecialchars($l['pagina_origen']); ?></div><?php endif; ?>
                    <?php if ($l['ip']): ?><div><strong>IP:</strong> <?php echo htmlspecialchars($l['ip']); ?></div><?php endif; ?>
                    <?php if ($l['utm_source']): ?><div><strong>UTM source:</strong> <?php echo htmlspecialchars($l['utm_source']); ?></div><?php endif; ?>
                    <?php if ($l['utm_campaign']): ?><div><strong>UTM campaign:</strong> <?php echo htmlspecialchars($l['utm_campaign']); ?></div><?php endif; ?>
                    <div><strong>Webhook:</strong> <?php echo $l['webhook_enviado'] ? '✓ enviado' : '✗ falló'; ?></div>
                    <?php if (!empty($l['webhook_error'])): ?><div style="color:var(--color-siete);"><strong>Error:</strong> <?php echo htmlspecialchars($l['webhook_error']); ?></div><?php endif; ?>
                </div>
            </details>

            <!-- Form de actualización -->
            <form method="POST" style="margin-top:var(--espacio-cuatro); border-top:1px solid var(--admin-linea); padding-top:var(--espacio-tres); display:grid; gap:var(--espacio-tres);">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                <input type="hidden" name="lead_id" value="<?php echo (int)$l['id']; ?>">
                <input type="hidden" name="volver_estado" value="<?php echo htmlspecialchars($filtro_estado); ?>">
                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:var(--espacio-tres); align-items:end;">
                    <div class="field" style="margin-bottom:0;">
                        <label class="field__label">Estado</label>
                        <select name="estado" class="field__select">
                            <?php foreach ($ESTADOS as $e): ?>
                            <option value="<?php echo $e; ?>" <?php echo $l['estado']===$e?'selected':''; ?>><?php echo $ESTADO_LABEL[$e]; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="boton uno pequeno" style="justify-content:center;">
                        <i data-lucide="save" class="icono"></i> Guardar
                    </button>
                </div>
                <div class="field" style="margin-bottom:0;">
                    <label class="field__label">Notas internas</label>
                    <textarea name="notas_admin" class="field__textarea" rows="2" placeholder="Seguimiento, acuerdos, próximos pasos…"><?php echo htmlspecialchars($l['notas_admin'] ?? ''); ?></textarea>
                </div>
            </form>
        </section>
    <?php endforeach; endif; ?>

</div>

<?php include 'footer.php'; ?>
