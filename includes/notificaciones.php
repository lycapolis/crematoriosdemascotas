<?php
/**
 * ═══════════════════════════════════════════════════════════
 * NOTIFICACIONES — orquestación de envíos al negocio
 * ═══════════════════════════════════════════════════════════
 *
 * Capa de decisión: "este lead ¿se notifica al negocio? ¿cómo?".
 * El transporte (SMTP / mail()) está en includes/mailer.php.
 * La plantilla HTML está en includes/plantillas-email/lead-nuevo-negocio.php.
 *
 * Funciones públicas:
 *   notificarNegocioLead(\PDO $pdo, int $leadId): array
 *     - Decide si el lead es notificable (tier, opt-in, throttle)
 *     - Render + envío
 *     - Marca leads_b2c.negocio_notificado = 1 si OK
 * ═══════════════════════════════════════════════════════════
 */

require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/notificaciones/despachador.php';
require_once __DIR__ . '/plantillas-email/lead-nuevo-negocio.php';
require_once __DIR__ . '/plantillas-email/teaser-leads-area.php';

if (!function_exists('notificarNegocioLead')) {

    /**
     * Procesa una notificación al negocio por un lead recién creado.
     * No bloqueante: cualquier error se loguea pero no rompe el flujo principal.
     * El resultado (enviado, omitido o fallido) queda en notificaciones_log.
     *
     * @return array{ok:bool, motivo?:string}
     *   motivo posibles: 'sin_crematorio', 'tier_no_elegible', 'avisos_desactivados',
     *                    'sin_email', 'suprimido', 'throttle', 'envio_fallido',
     *                    'ya_notificado', 'lead_no_existe'
     */
    function notificarNegocioLead(\PDO $pdo, int $leadId): array
    {
        $res = notificarEvento($pdo, 'lead.negocio', ['lead_id' => $leadId]);
        $r   = $res['email_negocio'] ?? null;
        if (!$r) {
            return ['ok' => false, 'motivo' => 'sin_resultado'];
        }
        if (($r['estado'] ?? '') === 'enviada') {
            return ['ok' => true];
        }
        $motivo = $r['motivo'] ?? null;
        if (($r['estado'] ?? '') === 'fallida' && !$motivo) {
            $motivo = 'envio_fallido';
        }
        return ['ok' => false, 'motivo' => $motivo ?: 'omitida'];
    }

    /**
     * Lead + ficha, con los alias que usa resolverEmailDestinoNegocio().
     * @return array<string, mixed>|null
     */
    function notifCargarLeadNegocio(\PDO $pdo, int $leadId): ?array
    {
        $stmt = $pdo->prepare("
            SELECT
                l.id, l.crematorio_id, l.channel_type, l.servicio, l.mascota_tamano,
                l.nombre, l.email, l.country_code, l.phone_code, l.whatsapp_number,
                l.ciudad_lead AS ciudad, l.mensaje, l.created_at,
                l.negocio_notificado, l.notas_admin,
                c.nombre   AS crem_nombre,
                c.slug     AS crem_slug,
                c.tier     AS crem_tier,
                c.email                AS crem_email_publico,
                c.email_notif_leads    AS crem_email_notif,
                c.recibe_notif_leads   AS crem_opt_in,
                c.emails_json          AS crem_emails_json
            FROM leads_b2c l
            LEFT JOIN crematorios c ON c.id = l.crematorio_id
            WHERE l.id = ?
            LIMIT 1
        ");
        $stmt->execute([$leadId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Reglas del email al negocio, sin enviar nada.
     * $automatico = true aplica el throttle (el cron y el formulario).
     * El reenvío del admin pasa false: un clic explícito no espera 60 segundos.
     *
     * @return array{
     *   ok:bool, motivo:?string, forzable:bool, destino:?string,
     *   avisos:array<int,string>, datos_completos:bool, cupo:?array, tier:string
     * }
     */
    function notifEvaluarEnvioNegocio(\PDO $pdo, array $row, ?string $emailForzado, bool $automatico): array
    {
        $vacio = [
            'ok' => false, 'motivo' => 'lead_no_existe', 'forzable' => false, 'destino' => null,
            'avisos' => [], 'datos_completos' => false, 'cupo' => null, 'tier' => '',
        ];
        if (empty($row['id'])) return $vacio;

        $tier           = (string)($row['crem_tier'] ?? '');
        $tiersReciben   = json_decode(defined('TIERS_RECIBEN_LEAD') ? TIERS_RECIBEN_LEAD : '[]', true) ?: [];
        $tiersCompletos = json_decode(defined('TIERS_LEAD_COMPLETO') ? TIERS_LEAD_COMPLETO : '[]', true) ?: [];
        $datosCompletos = in_array($tier, $tiersCompletos, true);
        $cremId         = (int)($row['crematorio_id'] ?? 0);
        $cupo           = ($datosCompletos || $cremId <= 0) ? null : notifCupoLeads($pdo, $cremId);
        $base = [
            'datos_completos' => $datosCompletos,
            'cupo'            => $cupo,
            'tier'            => $tier,
            'avisos'          => [],
            'destino'         => null,
            'forzable'        => false,
        ];

        if ($cremId <= 0) {
            return array_merge($base, ['ok' => false, 'motivo' => 'sin_crematorio']);
        }

        $motivo   = null;
        $forzable = false;
        if (!in_array($tier, $tiersReciben, true)) {
            $motivo   = 'tier_no_elegible';
            $forzable = true;
        } elseif ((int)($row['crem_opt_in'] ?? 1) !== 1) {
            $motivo   = 'avisos_desactivados';
            $forzable = true;
        }

        $destino = null;
        $forzado = $emailForzado !== null ? trim($emailForzado) : '';
        if ($forzado !== '') {
            $forzado = mb_strtolower($forzado);
            if (preg_match('/[\r\n]/', $forzado) || !filter_var($forzado, FILTER_VALIDATE_EMAIL)) {
                return array_merge($base, ['ok' => false, 'motivo' => 'email_invalido', 'forzable' => false, 'destino' => null]);
            }
            $destino = $forzado;
        } else {
            $destino = resolverEmailDestinoNegocio($row);
            if ($destino) $destino = mb_strtolower(trim($destino));
        }
        $base['destino'] = $destino;

        if ($motivo === null && !$destino) {
            $motivo = 'sin_email';
        }
        if ($motivo === null && $destino && notifEstaSuprimido($pdo, $destino, 'leads')) {
            $motivo = 'suprimido';
        }

        $avisos = [];
        if ($automatico && $motivo === null) {
            $throttleSeg = defined('LEAD_NOTIF_THROTTLE_SEG') ? (int)LEAD_NOTIF_THROTTLE_SEG : 60;
            if ($throttleSeg > 0) {
                $st = $pdo->prepare("
                    SELECT MAX(negocio_notificado_at) AS ultima
                    FROM leads_b2c
                    WHERE crematorio_id = ? AND negocio_notificado = 1 AND id <> ?
                ");
                $st->execute([$cremId, (int)$row['id']]);
                $ultima = $st->fetchColumn();
                if ($ultima && (time() - strtotime((string)$ultima)) < $throttleSeg) {
                    $motivo   = 'throttle';
                    $forzable = true;
                }
            }
        } elseif (!$automatico) {
            $throttleSeg = defined('LEAD_NOTIF_THROTTLE_SEG') ? (int)LEAD_NOTIF_THROTTLE_SEG : 60;
            if ($throttleSeg > 0 && $cremId > 0) {
                $st = $pdo->prepare("
                    SELECT MAX(negocio_notificado_at) AS ultima
                    FROM leads_b2c
                    WHERE crematorio_id = ? AND negocio_notificado = 1 AND id <> ?
                ");
                $st->execute([$cremId, (int)$row['id']]);
                $ultima = $st->fetchColumn();
                if ($ultima && (time() - strtotime((string)$ultima)) < $throttleSeg) {
                    $avisos[] = 'throttle';
                }
            }
        }

        return array_merge($base, [
            'ok'       => $motivo === null,
            'motivo'   => $motivo,
            'forzable' => $forzable,
            'avisos'   => $avisos,
            'destino'  => $destino,
        ]);
    }

    /** Destinatario de la fila de log cuando no hay un email válido (no rompe la clave única). */
    function notifDestinoLogNegocio(?string $email, int $cremId, int $leadId): string
    {
        if ($email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return mb_substr(mb_strtolower(trim($email)), 0, 190);
        }
        if ($cremId > 0) return 'crem:' . $cremId;
        return 'lead:' . max(0, $leadId);
    }

    /**
     * Si el lead ya está avisado, un fallo SMTP pendiente no debe seguir reintentándose.
     */
    function notifCerrarFallidasNegocio(\PDO $pdo, int $leadId): void
    {
        if ($leadId <= 0) return;
        $sql = "UPDATE notificaciones_log
                SET estado = 'omitida', motivo = 'ya_notificado'
                WHERE evento = 'lead.negocio' AND canal = 'email_negocio' AND estado = 'fallida'
                  AND (clave = ? OR lead_id = ?)";
        try {
            $pdo->prepare($sql)->execute(['lead.negocio:' . $leadId, $leadId]);
        } catch (\Throwable $e) {
            try {
                $pdo->prepare("UPDATE notificaciones_log
                               SET estado = 'omitida', motivo = 'ya_notificado'
                               WHERE evento = 'lead.negocio' AND canal = 'email_negocio' AND estado = 'fallida'
                                 AND clave = ?")
                    ->execute(['lead.negocio:' . $leadId]);
            } catch (\Throwable $e2) {
                error_log('[notif] cerrar fallidas negocio: ' . $e2->getMessage());
            }
        }
    }

    /**
     * Preparación del canal email_negocio para el evento lead.negocio.
     * Cada puerta (sin email, plan, avisos, baja, throttle) devuelve destinatario + omitir
     * para que el despachador escriba la fila. ya_notificado no crea fila nueva:
     * no debe tapar el envío que ya consta.
     *
     * @return array<string, mixed>
     */
    function notifPrepEmailNegocioLead(\PDO $pdo, array $datos): array
    {
        $leadId = (int)($datos['lead_id'] ?? 0);
        $row = $leadId > 0 ? notifCargarLeadNegocio($pdo, $leadId) : null;
        if (!$row) {
            return $leadId > 0
                ? ['destinatario' => 'lead:' . $leadId, 'omitir' => 'lead_no_existe']
                : ['omitir' => 'lead_no_existe'];
        }

        if ((int)$row['negocio_notificado'] === 1) {
            notifCerrarFallidasNegocio($pdo, $leadId);
            return ['omitir' => 'ya_notificado'];
        }

        $ev   = notifEvaluarEnvioNegocio($pdo, $row, null, true);
        $dest = notifDestinoLogNegocio($ev['destino'], (int)$row['crematorio_id'], $leadId);
        if (!$ev['ok']) {
            return ['destinatario' => $dest, 'omitir' => $ev['motivo'] ?: 'omitida'];
        }

        $tier = (string)$ev['tier'];
        $tpl  = renderEmailLeadNuevo(
            [
                'id'              => $row['id'],
                'nombre'          => $row['nombre'],
                'email'           => $row['email'],
                'country_code'    => $row['country_code'],
                'phone_code'      => $row['phone_code'],
                'whatsapp_number' => $row['whatsapp_number'],
                'ciudad'          => $row['ciudad'],
                'servicio'        => $row['servicio'],
                'mascota_tamano'  => $row['mascota_tamano'],
                'mensaje'         => $row['mensaje'],
                'channel_type'    => $row['channel_type'],
                'created_at'      => $row['created_at'],
            ],
            [
                'id'     => $row['crematorio_id'],
                'nombre' => $row['crem_nombre'],
                'slug'   => $row['crem_slug'],
                'tier'   => $tier,
            ],
            $ev['datos_completos'],
            $ev['cupo'],
            (string)$ev['destino']
        );
        $replyTo = $ev['datos_completos'] ? (string)$row['email'] : 'info@crematoriosdemascotas.com';
        $email   = (string)$ev['destino'];
        $nombre  = (string)$row['crem_nombre'];

        return [
            'destinatario'   => $email,
            'email_baja'     => $email,
            'categoria_baja' => 'leads',
            'enviar'         => function () use ($pdo, $leadId, $email, $tpl, $replyTo, $nombre) {
                $envio = enviarMailHtml(
                    $email,
                    $tpl['asunto'],
                    $tpl['html'],
                    $tpl['texto'],
                    $replyTo,
                    $nombre,
                    'html',
                    notifUrlPreferencias($email)
                );
                if (empty($envio['ok'])) return $envio;
                try {
                    $pdo->prepare("UPDATE leads_b2c SET negocio_notificado = 1, negocio_notificado_at = NOW() WHERE id = ? AND negocio_notificado = 0")
                        ->execute([$leadId]);
                } catch (\Throwable $e) {
                    error_log("[notif lead {$leadId}] no se pudo marcar negocio_notificado: " . $e->getMessage());
                }
                try {
                    notificarEvento($pdo, 'lead.entregado', ['lead_id' => $leadId]);
                } catch (\Throwable $e) {
                    error_log("[notif lead {$leadId}] evento lead.entregado: " . $e->getMessage());
                }
                return $envio;
            },
        ];
    }

    /**
     * Decide qué email del negocio usar para notificarle un lead.
     * Cascada:
     *   1. email_notif_leads (campo dedicado, prioritario)
     *   2. emails_json → primer email de tipo 'general'
     *   3. email (campo plano público)
     */
    function resolverEmailDestinoNegocio(array $crem): ?string
    {
        $candidatos = [];

        if (!empty($crem['crem_email_notif'])) {
            $candidatos[] = trim($crem['crem_email_notif']);
        }

        if (!empty($crem['crem_emails_json'])) {
            $emails = json_decode($crem['crem_emails_json'], true);
            if (is_array($emails)) {
                foreach ($emails as $e) {
                    if (!empty($e['email']) && (($e['tipo'] ?? 'general') === 'general')) {
                        $candidatos[] = trim($e['email']);
                    }
                }
            }
        }

        if (!empty($crem['crem_email_publico'])) {
            $candidatos[] = trim($crem['crem_email_publico']);
        }

        foreach ($candidatos as $c) {
            if ($c && filter_var($c, FILTER_VALIDATE_EMAIL)) return $c;
        }
        return null;
    }

    // ═══════════════════════════════════════════════════════════
    // TEASER OFUSCADO — Email batch a negocios sin tier de pago
    // ═══════════════════════════════════════════════════════════

    /**
     * Envía el teaser ofuscado a UN negocio.
     * No bloqueante: cualquier error se loguea y se devuelve motivo.
     *
     * @return array{ok:bool, motivo?:string, transporte?:string, stats?:array, error?:string}
     *   motivos: 'sin_negocio', 'tier_no_objetivo', 'avisos_desactivados', 'sin_email',
     *            'suprimido', 'throttle_frecuencia', 'sin_leads_area', 'envio_fallido', 'dry_run'
     */
    function enviarTeaserLeadsArea(\PDO $pdo, int $crematorioId, bool $dryRun = false, ?string $emailOverride = null): array
    {
        $paquete = ['email' => null, 'ultimo' => null];
        $res = notifEnviarTeaserLeadsArea($pdo, $crematorioId, $dryRun, $emailOverride, $paquete);
        if (!$dryRun && ($res['motivo'] ?? '') !== 'dry_run') {
            notifRegistrarTeaser($pdo, $crematorioId, $res, $paquete['email'], $paquete['ultimo']);
        }
        return $res;
    }

    /**
     * @param array{email:?string, ultimo:?string} $paquete  se rellena para el registro
     */
    function notifEnviarTeaserLeadsArea(\PDO $pdo, int $crematorioId, bool $dryRun, ?string $emailOverride, array &$paquete): array
    {
        // 1. Datos del negocio
        $stmt = $pdo->prepare("
            SELECT c.id, c.nombre, c.tier, c.ciudad, c.provincia_id,
                   c.email, c.email_notif_leads, c.recibe_notif_leads,
                   c.emails_json, c.teaser_ultimo_envio,
                   p.nombre AS provincia_nombre
            FROM crematorios c
            LEFT JOIN provincias p ON c.provincia_id = p.id
            WHERE c.id = ?
            LIMIT 1
        ");
        $stmt->execute([$crematorioId]);
        $crem = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$crem) return ['ok' => false, 'motivo' => 'sin_negocio'];
        $paquete['ultimo'] = $crem['teaser_ultimo_envio'] ?? null;

        // 2. Gate por tier objetivo
        $tiersObjetivo = json_decode(defined('TEASER_TIERS_OBJETIVO') ? TEASER_TIERS_OBJETIVO : '[]', true) ?: [];
        if (!in_array((string)$crem['tier'], $tiersObjetivo, true)) {
            return ['ok' => false, 'motivo' => 'tier_no_objetivo'];
        }

        // 3. Opt-in (avisos de leads desactivados en la ficha)
        if ((int)($crem['recibe_notif_leads'] ?? 1) !== 1) {
            return ['ok' => false, 'motivo' => 'avisos_desactivados'];
        }

        // 4. Throttle por frecuencia (no enviar dos teasers seguidos)
        $frecDias = defined('TEASER_FRECUENCIA_DIAS') ? (int)TEASER_FRECUENCIA_DIAS : 30;
        if (!$dryRun && !empty($crem['teaser_ultimo_envio']) && $frecDias > 0) {
            $ultEnvioTs = strtotime($crem['teaser_ultimo_envio']);
            if ($ultEnvioTs && (time() - $ultEnvioTs) < ($frecDias * 86400)) {
                return ['ok' => false, 'motivo' => 'throttle_frecuencia'];
            }
        }

        // 5. Resolver email destino
        $emailDestino = $emailOverride ?: resolverEmailDestinoNegocio([
            'crem_email_notif'    => $crem['email_notif_leads'],
            'crem_emails_json'    => $crem['emails_json'],
            'crem_email_publico'  => $crem['email'],
        ]);
        if (!$emailDestino) return ['ok' => false, 'motivo' => 'sin_email'];
        $paquete['email'] = $emailDestino;

        // 5b. Baja del email (total o de la categoría «informes»)
        if (notifEstaSuprimido($pdo, $emailDestino, 'informes')) {
            return ['ok' => false, 'motivo' => 'suprimido'];
        }

        // 6. Stats de leads en el área (ventana últimos N días)
        $stats = calcularStatsLeadsArea($pdo, $crem);

        $minLeads = defined('TEASER_MIN_LEADS_AREA') ? (int)TEASER_MIN_LEADS_AREA : 1;
        if ($stats['total_leads'] < $minLeads) {
            return ['ok' => false, 'motivo' => 'sin_leads_area', 'stats' => $stats];
        }

        // 7. Render plantilla
        $tpl = renderEmailTeaserLeadsArea(
            [
                'id'               => $crem['id'],
                'nombre'           => $crem['nombre'],
                'ciudad'           => $crem['ciudad'],
                'provincia_nombre' => $crem['provincia_nombre'],
            ],
            $stats,
            (string)$emailDestino
        );

        if ($dryRun) {
            return ['ok' => true, 'motivo' => 'dry_run', 'stats' => $stats, 'preview' => $tpl];
        }

        // 8. Envío
        $envio = enviarMailHtml($emailDestino, $tpl['asunto'], $tpl['html'], $tpl['texto'], null, $crem['nombre'], 'html', notifUrlPreferencias($emailDestino));
        if (!$envio['ok']) {
            error_log("[teaser crem {$crematorioId}] envío fallido: " . ($envio['error'] ?? '?'));
            return ['ok' => false, 'motivo' => 'envio_fallido', 'transporte' => $envio['transporte'] ?? '?', 'error' => $envio['error'] ?? null];
        }

        // 9. Marcar último envío
        $pdo->prepare("UPDATE crematorios SET teaser_ultimo_envio = NOW() WHERE id = ?")
            ->execute([$crematorioId]);

        return ['ok' => true, 'transporte' => $envio['transporte'], 'stats' => $stats];
    }

    /**
     * Calcula stats de leads en el área del negocio (ventana últimos N días).
     * Área = misma provincia. Si el negocio no tiene provincia_id, retorna stats vacíos.
     */
    function calcularStatsLeadsArea(\PDO $pdo, array $crem): array
    {
        $periodoDias = defined('TEASER_PERIODO_DIAS') ? (int)TEASER_PERIODO_DIAS : 30;
        $provinciaId = (int)($crem['provincia_id'] ?? 0);

        $stats = [
            'total_leads'  => 0,
            'periodo_dias' => $periodoDias,
            'por_ciudad'   => [],
            'por_servicio' => [],
            'leads_mockup' => [],
        ];

        if ($provinciaId < 1) return $stats;

        // Leads cuyo crematorio_id pertenece a la misma provincia que el receptor
        $sql = "SELECT l.servicio, l.mascota_tamano, l.ciudad_lead,
                       c.ciudad AS crem_ciudad
                FROM leads_b2c l
                LEFT JOIN crematorios c ON c.id = l.crematorio_id
                WHERE l.created_at >= NOW() - INTERVAL :dias DAY
                  AND (c.provincia_id = :pid OR l.ciudad_lead IS NOT NULL)";
        // Nota: incluímos también leads "genéricos" (sin crematorio_id) cuya ciudad_lead
        // coincide con la provincia — los filtramos en PHP por nombre de ciudad.

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':dias' => $periodoDias, ':pid' => $provinciaId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Filtrar leads relevantes y agregar
        $porCiudad   = [];
        $porServicio = [];
        $mockup      = [];

        foreach ($rows as $r) {
            $ciudad = $r['crem_ciudad'] ?? $r['ciudad_lead'] ?? null;
            if (!$ciudad) continue;

            // Para "leads genéricos sin crem_id" exigimos que la ciudad_lead coincida con
            // alguna ciudad de la provincia del receptor — usamos crem_ciudad si existe.
            // (Simplificación: si crem_ciudad ya está, asumimos misma provincia por el JOIN)
            if (empty($r['crem_ciudad']) && !empty($r['ciudad_lead'])) {
                // Skipped: no podemos confirmar misma provincia desde lead suelto.
                // Para evitar falsos positivos, ignoramos los leads sin crematorio_id.
                continue;
            }

            $stats['total_leads']++;
            $porCiudad[$ciudad]   = ($porCiudad[$ciudad] ?? 0) + 1;
            $svc = $r['servicio'] ?: 'Otro';
            $porServicio[$svc]    = ($porServicio[$svc] ?? 0) + 1;

            if (count($mockup) < 4) {
                $mockup[] = [
                    'ciudad'   => $ciudad,
                    'servicio' => $svc,
                    'tamano'   => $r['mascota_tamano'] ?? '',
                ];
            }
        }

        // Ordenar y formatear
        arsort($porCiudad);
        arsort($porServicio);

        $stats['por_ciudad'] = array_map(
            fn($ciu, $cnt) => ['ciudad' => $ciu, 'count' => $cnt],
            array_keys($porCiudad),
            array_values($porCiudad)
        );
        $stats['por_servicio'] = $porServicio;
        $stats['leads_mockup'] = $mockup;

        return $stats;
    }

    // ═══════════════════════════════════════════════════════════
    // PREVIEWS (herramienta admin/notif-leads-test.php)
    // Renderizan el email SIN enviar nada y SIN modificar ningún estado.
    // ═══════════════════════════════════════════════════════════

    /**
     * Email de un lead real tal como lo recibiría su negocio.
     * @return array{ok:bool, motivo?:string, tpl?:array, avisos?:string[]}
     */
    function previewEmailLeadNegocio(\PDO $pdo, int $leadId): array
    {
        $stmt = $pdo->prepare("
            SELECT l.id, l.crematorio_id, l.channel_type, l.servicio, l.mascota_tamano,
                   l.nombre, l.email, l.phone_code, l.whatsapp_number, l.ciudad_lead AS ciudad,
                   l.mensaje, l.created_at,
                   c.nombre AS crem_nombre, c.slug AS crem_slug, c.tier AS crem_tier,
                   c.email AS crem_email_publico, c.email_notif_leads AS crem_email_notif, c.emails_json AS crem_emails_json
            FROM leads_b2c l
            LEFT JOIN crematorios c ON c.id = l.crematorio_id
            WHERE l.id = ? LIMIT 1
        ");
        $stmt->execute([$leadId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return ['ok' => false, 'motivo' => 'lead_no_existe'];

        $avisos = [];
        if (!$row['crematorio_id']) {
            $avisos[] = 'Este lead no tiene negocio asociado (burbuja genérica): no se enviaría ningún email.';
        }
        $tier           = (string)($row['crem_tier'] ?? '');
        $tiersReciben   = json_decode(defined('TIERS_RECIBEN_LEAD') ? TIERS_RECIBEN_LEAD : '[]', true) ?: [];
        $tiersCompletos = json_decode(defined('TIERS_LEAD_COMPLETO') ? TIERS_LEAD_COMPLETO : '[]', true) ?: [];
        if ($row['crematorio_id'] && !in_array($tier, $tiersReciben, true)) {
            $avisos[] = "El plan del negocio ({$tier}) no recibe leads por email: en la práctica no se enviaría.";
        }
        $datosCompletos = in_array($tier, $tiersCompletos, true);
        $cupo = ($datosCompletos || !$row['crematorio_id']) ? null : notifCupoLeads($pdo, (int)$row['crematorio_id']);

        $tpl = renderEmailLeadNuevo(
            [
                'id' => $row['id'], 'nombre' => $row['nombre'], 'email' => $row['email'],
                'phone_code' => $row['phone_code'], 'whatsapp_number' => $row['whatsapp_number'],
                'ciudad' => $row['ciudad'], 'servicio' => $row['servicio'],
                'mascota_tamano' => $row['mascota_tamano'], 'mensaje' => $row['mensaje'],
                'channel_type' => $row['channel_type'], 'created_at' => $row['created_at'],
            ],
            ['id' => $row['crematorio_id'], 'nombre' => $row['crem_nombre'], 'slug' => $row['crem_slug'], 'tier' => $tier],
            $datosCompletos,
            $cupo,
            (string)(resolverEmailDestinoNegocio($row) ?: '')
        );
        if ($row['crematorio_id']) {
            $avisos[] = $datosCompletos
                ? 'Contacto completo (el plan del negocio muestra email y teléfono).'
                : 'Contacto enmascarado (el plan del negocio no muestra email ni teléfono completos).';
        }

        return ['ok' => true, 'tpl' => $tpl, 'avisos' => $avisos];
    }

    /**
     * Teaser de un negocio SIEMPRE visible: si no cumple las condiciones reales de envío
     * o no hay leads en su área, usa estadísticas de muestra y lo explica en 'avisos'.
     * @return array{ok:bool, motivo?:string, tpl?:array, avisos?:string[]}
     */
    function previewEmailTeaser(\PDO $pdo, int $crematorioId): array
    {
        $stmt = $pdo->prepare("
            SELECT c.id, c.nombre, c.tier, c.ciudad, c.provincia_id, c.email, c.email_notif_leads,
                   c.recibe_notif_leads, c.emails_json, p.nombre AS provincia_nombre
            FROM crematorios c
            LEFT JOIN provincias p ON c.provincia_id = p.id
            WHERE c.id = ? LIMIT 1
        ");
        $stmt->execute([$crematorioId]);
        $crem = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$crem) return ['ok' => false, 'motivo' => 'sin_negocio'];

        $avisos = [];
        $tiersObjetivo = json_decode(defined('TEASER_TIERS_OBJETIVO') ? TEASER_TIERS_OBJETIVO : '[]', true) ?: [];
        if (!in_array((string)$crem['tier'], $tiersObjetivo, true)) {
            $avisos[] = "Plan {$crem['tier']}: el teaser real solo se envía a los planes " . implode(' y ', $tiersObjetivo) . '.';
        }
        if ((int)($crem['recibe_notif_leads'] ?? 1) !== 1) {
            $avisos[] = 'Este negocio pidió no recibir notificaciones: no se enviaría.';
        }
        $emailPreview = resolverEmailDestinoNegocio([
            'crem_email_notif' => $crem['email_notif_leads'],
            'crem_emails_json' => $crem['emails_json'],
            'crem_email_publico' => $crem['email'],
        ]);
        if (!$emailPreview) {
            $avisos[] = 'El negocio no tiene ningún email válido: no se enviaría.';
        }

        $stats  = calcularStatsLeadsArea($pdo, $crem);
        $minimo = defined('TEASER_MIN_LEADS_AREA') ? (int)TEASER_MIN_LEADS_AREA : 1;
        if ($stats['total_leads'] < $minimo) {
            $avisos[] = 'No hay leads reales en su provincia en los últimos ' . $stats['periodo_dias']
                      . ' días: las cifras del email son de MUESTRA.';
            $stats = [
                'total_leads'  => 12,
                'periodo_dias' => $stats['periodo_dias'],
                'por_ciudad'   => [['ciudad' => $crem['ciudad'] ?: 'Madrid', 'count' => 7], ['ciudad' => 'Alcalá de Henares', 'count' => 5]],
                'por_servicio' => ['Perro' => 8, 'Gato' => 4],
                'leads_mockup' => [
                    ['ciudad' => $crem['ciudad'] ?: 'Madrid', 'servicio' => 'Perro', 'tamano' => '15 - 30 kg'],
                    ['ciudad' => $crem['ciudad'] ?: 'Madrid', 'servicio' => 'Gato',  'tamano' => '2 - 5 kg'],
                    ['ciudad' => 'Alcalá de Henares',         'servicio' => 'Perro', 'tamano' => '5 - 15 kg'],
                ],
            ];
        }

        $tpl = renderEmailTeaserLeadsArea(
            ['id' => $crem['id'], 'nombre' => $crem['nombre'], 'ciudad' => $crem['ciudad'], 'provincia_nombre' => $crem['provincia_nombre']],
            $stats,
            (string)($emailPreview ?: '')
        );
        return ['ok' => true, 'tpl' => $tpl, 'avisos' => $avisos];
    }
}
