<?php
/**
 * ═══════════════════════════════════════════════════════════
 * ACCIONES SOBRE UN LEAD B2C — reenvíos y gestión manual
 * ═══════════════════════════════════════════════════════════
 *
 * POST con sesión de admin, permiso «solicitudes» y token CSRF.
 * El primer envío muestra a quién se escribiría; solo el segundo, con
 * confirmar=1, manda el email o marca el lead. No gasta el cupo de
 * «Quiero recibir sus datos».
 */

require_once 'auth.php';
require_once dirname(__DIR__) . '/includes/funciones.php';
require_once dirname(__DIR__) . '/includes/notificaciones/canales-lead.php';

requerirAutenticacion();
requierePermiso('solicitudes');

$admin = obtenerAdminActual();
$pdo   = obtenerConexion();

$ESTADOS = ['nuevo', 'contactado', 'cerrado', 'descartado', 'todas'];
$CANALES = ['', 'tel', 'wa', 'maps', 'web'];
$AVISOS  = ['', 'sin_avisar', 'fallos'];

$src = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$leadId  = (int)($src['lead_id'] ?? 0);
$accion  = (string)($src['accion'] ?? '');
$volverEstado = in_array($src['volver_estado'] ?? '', $ESTADOS, true) ? $src['volver_estado'] : 'todas';
$volverCanal  = in_array($src['volver_canal'] ?? '', $CANALES, true) ? $src['volver_canal'] : '';
$volverAviso  = in_array($src['volver_aviso'] ?? '', $AVISOS, true) ? $src['volver_aviso'] : '';

$acciones = ['reenviar_negocio', 'reenviar_equipo', 'reenviar_confirmacion', 'marcar_manual', 'reenviar_whatsapp'];

function leadAccionVolver(int $leadId, string $estado, string $canal, string $aviso, string $tipo, string $msg): void
{
    $q = ['estado' => $estado, $tipo => $msg];
    if ($leadId > 0) $q['id'] = $leadId;
    if ($canal !== '') $q['canal'] = $canal;
    if ($aviso !== '') $q['aviso'] = $aviso;
    header('Location: leads-b2c.php?' . http_build_query($q));
    exit;
}

if (!in_array($accion, $acciones, true) || $leadId <= 0) {
    leadAccionVolver($leadId, $volverEstado, $volverCanal, $volverAviso, 'error', 'Acción no válida.');
}

$canalDef = notifCanalLeadPorAccion($accion);
if ($canalDef && empty($canalDef['implementado'])) {
    $titulo_pagina = 'Canal no disponible - Admin';
    include 'header.php';
    echo '<div class="admin-page"><div class="panel"><h1 class="panel__title">Canal no disponible</h1><p>'
        . htmlspecialchars((string)($canalDef['nota'] ?? 'Este canal todavía no está conectado.'))
        . '</p><p><a class="admin-link" href="leads-b2c.php?id=' . $leadId . '">Volver al lead</a></p></div></div>';
    include 'footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validarTokenCSRF((string)($_POST['csrf_token'] ?? ''))) {
    leadAccionVolver($leadId, $volverEstado, $volverCanal, $volverAviso, 'error', 'La sesión ha caducado. Vuelve a intentarlo.');
}

$confirmar = $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['confirmar']);
$alt    = trim((string)($src['email_alternativo'] ?? ''));
$guardar = !empty($src['guardar_email']);
$forzar  = !empty($src['forzar']);
$nota    = trim((string)($src['nota'] ?? ''));
$adminId = (int)($admin['id'] ?? 0);
$adminNombre = trim((string)($admin['nombre'] ?? ''));

if ($confirmar) {
    try {
        if ($accion === 'reenviar_negocio') {
            $res = notifReenviarNegocioAdmin($pdo, $leadId, $alt !== '' ? $alt : null, $guardar, $forzar, $adminId, $adminNombre);
        } elseif ($accion === 'reenviar_equipo') {
            $res = notifReenviarEquipoAdmin($pdo, $leadId, $adminId, $adminNombre);
        } elseif ($accion === 'reenviar_confirmacion') {
            $res = notifReenviarConfirmacionAdmin($pdo, $leadId, $adminId, $adminNombre);
        } else {
            $res = notifMarcarLeadManual($pdo, $leadId, $nota, $adminId, $adminNombre);
        }
    } catch (\Throwable $e) {
        error_log('[lead-b2c-accion] ' . $e->getMessage());
        leadAccionVolver($leadId, $volverEstado, $volverCanal, $volverAviso, 'error', 'No se pudo completar la acción.');
    }
    leadAccionVolver(
        $leadId,
        $volverEstado,
        $volverCanal,
        $volverAviso,
        !empty($res['ok']) ? 'ok' : 'error',
        (string)($res['mensaje'] ?? 'Hecho.')
    );
}

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$csrf = generarTokenCSRF();
$plan = null;
$destinoEquipo = defined('EMAIL_CONTACTO') ? (string)EMAIL_CONTACTO : 'info@crematoriosdemascotas.com';
$destinoConfirm = null;
$bloqueado = false;
$motivoTxt = '';
$forzable = false;

if ($accion === 'reenviar_negocio') {
    $plan = notifPlanReenvioNegocio($pdo, $leadId, $alt !== '' ? $alt : null, $forzar);
    if (!$plan['row']) {
        leadAccionVolver($leadId, $volverEstado, $volverCanal, $volverAviso, 'error', 'Ese lead no existe.');
    }
    $bloqueado = empty($plan['ok']);
    $motivoTxt = notifEtiquetaMotivo($plan['motivo'] ?? null);
    $forzable = !empty($plan['forzable']);
} elseif ($accion === 'reenviar_confirmacion') {
    $row = notifCargarLeadNegocio($pdo, $leadId);
    if (!$row) leadAccionVolver($leadId, $volverEstado, $volverCanal, $volverAviso, 'error', 'Ese lead no existe.');
    $destinoConfirm = trim((string)$row['email']);
    if (!filter_var($destinoConfirm, FILTER_VALIDATE_EMAIL)) {
        $bloqueado = true;
        $motivoTxt = 'email no válido';
    } elseif (notifEstaSuprimido($pdo, mb_strtolower($destinoConfirm))) {
        $bloqueado = true;
        $motivoTxt = 'suprimido';
    }
} elseif ($accion === 'marcar_manual' || $accion === 'reenviar_equipo') {
    $row = notifCargarLeadNegocio($pdo, $leadId);
    if (!$row) leadAccionVolver($leadId, $volverEstado, $volverCanal, $volverAviso, 'error', 'Ese lead no existe.');
}

$titulo_pagina = 'Confirmar acción - Leads B2C';
include 'header.php';
?>
<div class="admin-page">
    <header class="admin-page-header">
        <div class="admin-page-header__intro">
            <h1 class="admin-page-title">Confirmar acción</h1>
            <p class="admin-page-subtitle">Lead #<?php echo $leadId; ?>. Todavía no se ha enviado nada.</p>
        </div>
    </header>

    <section class="panel" style="max-width:640px;">
        <?php if ($accion === 'reenviar_negocio'): ?>
            <h2 class="panel__title">Email al negocio</h2>
            <?php if ($bloqueado): ?>
                <p>No se puede enviar: <strong><?php echo $h($motivoTxt); ?></strong>.</p>
                <?php if (($plan['motivo'] ?? '') === 'suprimido'): ?>
                    <p>Ese email está dado de baja. El reenvío no puede saltarse una baja. Puedes marcar el lead como gestionado a mano.</p>
                <?php elseif (($plan['motivo'] ?? '') === 'sin_email'): ?>
                    <p>La ficha no tiene un email de avisos. Escribe uno abajo, en el lead, o completa la ficha.</p>
                <?php elseif ($forzable): ?>
                    <p>Puedes enviarlo igualmente marcando la casilla. El plan o los avisos de la ficha seguirían sin cumplirse.</p>
                <?php endif; ?>
            <?php else: ?>
                <p>Se enviará ahora a <strong><?php echo $h($plan['destino']); ?></strong>.</p>
                <?php if ($alt !== ''): ?>
                    <p>El mensaje habla de la ficha del lead, aunque el destinatario sea otro. El botón «Quiero recibir sus datos» abre esa ficha y, si el plan tiene cupo, lo consume allí.</p>
                <?php else: ?>
                    <p>El botón «Quiero recibir sus datos» del email abre la ficha de este lead y, si el plan tiene cupo, lo consume allí. Enviar el email no gasta el cupo.</p>
                <?php endif; ?>
                <?php if ($guardar && $alt !== ''): ?>
                    <p>También se guardará en la ficha como email de avisos de leads, antes de intentar el envío.</p>
                <?php endif; ?>
                <?php if (!empty($plan['avisos']) && in_array('throttle', $plan['avisos'], true)): ?>
                    <p>Hace menos de un minuto que esta ficha recibió otro aviso. Este envío es manual y no espera.</p>
                <?php endif; ?>
                <?php if ($forzar && $forzable): ?>
                    <p>Has pedido enviarlo aunque el plan o los avisos no lo permitirían en automático.</p>
                <?php endif; ?>
            <?php endif; ?>
        <?php elseif ($accion === 'reenviar_equipo'): ?>
            <h2 class="panel__title">Aviso al equipo</h2>
            <p>Se enviará ahora a <strong><?php echo $h($destinoEquipo); ?></strong>. No vuelve a llamar al webhook.</p>
        <?php elseif ($accion === 'reenviar_confirmacion'): ?>
            <h2 class="panel__title">Confirmación al visitante</h2>
            <?php if ($bloqueado): ?>
                <p>No se puede enviar: <strong><?php echo $h($motivoTxt); ?></strong>.</p>
            <?php else: ?>
                <p>Se enviará ahora a <strong><?php echo $h($destinoConfirm); ?></strong>.</p>
            <?php endif; ?>
        <?php else: ?>
            <h2 class="panel__title">Gestionado a mano</h2>
            <p>El lead saldrá de «sin avisar al negocio». No se envía email y no se gasta el cupo de «Quiero recibir sus datos».</p>
            <?php if ($nota !== ''): ?><p>Nota: <?php echo $h($nota); ?></p><?php endif; ?>
        <?php endif; ?>

        <form method="post" action="lead-b2c-accion.php" style="margin-top:var(--espacio-cuatro); display:flex; gap:.5rem; flex-wrap:wrap; align-items:center;">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
            <input type="hidden" name="lead_id" value="<?php echo $leadId; ?>">
            <input type="hidden" name="accion" value="<?php echo $h($accion); ?>">
            <input type="hidden" name="volver_estado" value="<?php echo $h($volverEstado); ?>">
            <input type="hidden" name="volver_canal" value="<?php echo $h($volverCanal); ?>">
            <input type="hidden" name="volver_aviso" value="<?php echo $h($volverAviso); ?>">
            <input type="hidden" name="email_alternativo" value="<?php echo $h($alt); ?>">
            <input type="hidden" name="nota" value="<?php echo $h($nota); ?>">
            <?php if ($guardar): ?><input type="hidden" name="guardar_email" value="1"><?php endif; ?>
            <?php if ($forzar): ?><input type="hidden" name="forzar" value="1"><?php endif; ?>

            <?php if ($bloqueado && $accion === 'reenviar_negocio' && $forzable && !empty($plan['destino']) && ($plan['motivo'] ?? '') !== 'suprimido'): ?>
                <input type="hidden" name="forzar" value="1">
                <input type="hidden" name="confirmar" value="1">
                <button type="submit" class="boton uno pequeno" onclick="return confirm('¿Enviar de todos modos?');">Enviar de todos modos</button>
            <?php elseif (!$bloqueado): ?>
                <input type="hidden" name="confirmar" value="1">
                <button type="submit" class="boton uno pequeno" onclick="return confirm('<?php
                    echo $accion === 'marcar_manual'
                        ? '¿Marcar este lead como gestionado a mano?'
                        : '¿Enviar ahora?';
                ?>');"><?php echo $accion === 'marcar_manual' ? 'Marcar como gestionado a mano' : 'Enviar ahora'; ?></button>
            <?php endif; ?>
            <a class="boton dos pequeno" href="leads-b2c.php?<?php echo $h(http_build_query(array_filter([
                'id' => $leadId, 'estado' => $volverEstado, 'canal' => $volverCanal, 'aviso' => $volverAviso,
            ], fn($v) => $v !== '' && $v !== null))); ?>">Volver sin enviar</a>
        </form>
    </section>
</div>
<?php include 'footer.php'; ?>
