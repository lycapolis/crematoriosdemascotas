<?php
/**
 * ═══════════════════════════════════════════════════════════
 * CANALES DE AVISO DE UN LEAD B2C
 * ═══════════════════════════════════════════════════════════
 *
 * Un canal = una forma de avisar (email al equipo, confirmación, email al
 * negocio, webhook, entrega de datos, teaser, gestión manual). Cada uno tiene
 * estado, motivo y, si está implementado, una acción de reenvío.
 *
 * WhatsApp (fase 3) está declarado y apagado: el sitio disparará un webhook a
 * n8n, que enviará una plantilla aprobada de WhatsApp Business API y lo
 * registrará en Omni. No se envía nada por aquí.
 *
 * El corte del 15-oct-2026 es el día en que el aviso al negocio quedó activo.
 * Antes de eso el admin dice «anterior al sistema», no «fallo».
 * ═══════════════════════════════════════════════════════════
 */

require_once __DIR__ . '/../notificaciones.php';

if (!function_exists('notifCanalesLead')) {

    /** Momento a partir del cual un lead sin aviso al negocio es un hueco real, no historia. */
    function notifCorteAvisoNegocio(): string
    {
        return '2026-10-15 00:00:00';
    }

    /**
     * Catálogo. Añadir un canal (p. ej. whatsapp_negocio) es una entrada más:
     * etiqueta, evento, si se muestra en la lista y con qué acción se reenvía.
     *
     * @return array<string, array<string, mixed>>
     */
    function notifCanalesLead(): array
    {
        return [
            'email_equipo' => [
                'id' => 'email_equipo', 'etiqueta' => 'Equipo', 'evento' => 'lead_b2c.recibido',
                'reenvio' => 'reenviar_equipo', 'implementado' => true, 'en_lista' => true,
            ],
            'email_usuario' => [
                'id' => 'email_usuario', 'etiqueta' => 'Confirmación', 'evento' => 'lead_b2c.confirmacion',
                'reenvio' => 'reenviar_confirmacion', 'implementado' => true, 'en_lista' => true,
            ],
            'email_negocio' => [
                'id' => 'email_negocio', 'etiqueta' => 'Negocio', 'evento' => 'lead.negocio',
                'reenvio' => 'reenviar_negocio', 'implementado' => true, 'en_lista' => true,
            ],
            'webhook' => [
                'id' => 'webhook', 'etiqueta' => 'Webhook', 'evento' => 'lead_b2c.recibido',
                'reenvio' => null, 'implementado' => true, 'en_lista' => true,
            ],
            'entrega' => [
                'id' => 'entrega', 'etiqueta' => 'Datos', 'evento' => 'lead.entrega',
                'reenvio' => null, 'implementado' => true, 'en_lista' => true,
            ],
            'email_teaser' => [
                'id' => 'email_teaser', 'etiqueta' => 'Teaser', 'evento' => 'lead.teaser',
                'reenvio' => null, 'implementado' => true, 'en_lista' => false,
            ],
            'manual' => [
                'id' => 'manual', 'etiqueta' => 'Manual', 'evento' => 'lead.manual',
                'reenvio' => 'marcar_manual', 'implementado' => true, 'en_lista' => false,
            ],
            'whatsapp_negocio' => [
                'id' => 'whatsapp_negocio', 'etiqueta' => 'WhatsApp', 'evento' => 'lead.whatsapp',
                'reenvio' => 'reenviar_whatsapp', 'implementado' => false, 'en_lista' => false, 'fase' => 3,
                'nota' => 'WhatsApp (fase 3, sin activar): el sitio enviará un webhook a n8n para una plantilla aprobada de WhatsApp Business y el registro en Omni. El canal ya reserva estado, motivo y reenvío.',
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    function notifCanalLeadPorAccion(string $accion): ?array
    {
        foreach (notifCanalesLead() as $c) {
            if (($c['reenvio'] ?? null) === $accion) return $c;
        }
        return null;
    }

    function notifEtiquetaMotivo(?string $motivo): string
    {
        $map = [
            'sin_email'             => 'sin email',
            'email_invalido'        => 'email no válido',
            'tier_no_elegible'      => 'plan no elegible',
            'tier_no_objetivo'      => 'plan no objetivo',
            'avisos_desactivados'   => 'avisos desactivados',
            'opt_out'               => 'avisos desactivados',
            'negocio_opt_out'       => 'avisos desactivados',
            'suprimido'             => 'suprimido',
            'baja'                  => 'suprimido',
            'throttle'              => 'throttle',
            'throttle_frecuencia'   => 'throttle',
            'ya_notificado'         => 'ya notificado',
            'envio_fallido'         => 'envío fallido',
            'sin_crematorio'        => 'sin ficha',
            'sin_negocio'           => 'sin ficha',
            'anterior_al_sistema'   => 'anterior al sistema',
            'marcado_admin'         => 'gestionado a mano',
            'duplicado'             => 'ya registrado',
            'cupo_agotado'          => 'cupo agotado',
            'sin_leads_area'        => 'sin leads en el área',
            'sin_constancia'        => 'sin constancia',
            'sin_destinos'          => 'sin destinos',
            'evento_desactivado'    => 'evento apagado',
            'sin_datos'             => 'sin datos',
            'lead_no_existe'        => 'lead inexistente',
            'inferido_marca'        => 'marca del lead',
        ];
        if ($motivo === null || $motivo === '') return '';
        return $map[$motivo] ?? str_replace('_', ' ', $motivo);
    }

    function notifEtiquetaEstado(string $estado): string
    {
        return match ($estado) {
            'enviada'        => 'enviado',
            'omitida'        => 'omitido',
            'fallida'        => 'fallo',
            'pendiente'      => 'en curso',
            'anterior'       => 'anterior al sistema',
            'no_aplica'      => 'no aplica',
            'sin_constancia' => 'sin constancia',
            'manual'         => 'a mano',
            default          => $estado,
        };
    }

    function notifClaseEstado(string $estado): string
    {
        return match ($estado) {
            'enviada'   => 'admin-pill admin-pill--exito',
            'omitida'   => 'admin-pill admin-pill--alerta',
            'fallida'   => 'admin-pill admin-pill--error',
            'pendiente' => 'admin-pill admin-pill--marca',
            'manual'    => 'admin-pill admin-pill--info',
            default     => 'admin-pill',
        };
    }

    /** En la lista el email va enmascarado; en el detalle, completo. wh:1 y crem:3 se dejan igual. */
    function notifEnmascararDestino(string $dest): string
    {
        $dest = trim($dest);
        if ($dest === '' || !str_contains($dest, '@')) return $dest;
        [$u, $d] = explode('@', $dest, 2);
        $ini = $u === '' ? '*' : mb_substr($u, 0, 1);
        return $ini . '***@' . $d;
    }

    /** Quita la contraseña SMTP si alguna vez se colara en el texto de error. */
    function notifErrorVisible(?string $error): string
    {
        $error = trim((string)$error);
        if ($error === '') return '';
        if (defined('SMTP_PASS') && SMTP_PASS !== '' && str_contains($error, (string)SMTP_PASS)) {
            $error = str_replace((string)SMTP_PASS, '***', $error);
        }
        return $error;
    }

    function notifLeadAnterior(array $lead): bool
    {
        return (string)($lead['created_at'] ?? '') < notifCorteAvisoNegocio();
    }

    /**
     * Filas del log que pertenecen a estos leads (envío original, reenvío, confirmación del día).
     * Los teasers no van aquí: no son de un lead.
     *
     * @param array<int, array<string, mixed>> $leads
     * @return array<int, array<int, array<string, mixed>>>  lead_id => filas
     */
    function notifCargarFilasLeads(\PDO $pdo, array $leads): array
    {
        $porId = [];
        $ids = [];
        $claves = [];
        foreach ($leads as $l) {
            $id = (int)($l['id'] ?? 0);
            if ($id <= 0) continue;
            $porId[$id] = $l;
            $ids[] = $id;
            $claves[] = 'lead_b2c.recibido:' . $id;
            $claves[] = 'lead.negocio:' . $id;
            $claves[] = 'lead.entrega:' . $id;
            $claves[] = 'lead.entregado:' . $id;
            $crem = (int)($l['crematorio_id'] ?? 0);
            $dia  = date('Ymd', strtotime((string)($l['created_at'] ?? 'now')));
            $claves[] = 'lead_b2c.confirmacion:' . $crem . ':' . $dia;
        }
        if (!$ids) return [];

        $eventos = ['lead_b2c.recibido', 'lead_b2c.confirmacion', 'lead.negocio', 'lead.entrega', 'lead.manual', 'lead.entregado'];
        $phE = implode(',', array_fill(0, count($eventos), '?'));
        $phC = implode(',', array_fill(0, count($claves), '?'));
        $params = array_merge($eventos, $claves);
        $sql = "SELECT * FROM notificaciones_log WHERE evento IN ($phE) AND clave IN ($phC)";
        if (notifTieneColumnaLeadId($pdo)) {
            $phI = implode(',', array_fill(0, count($ids), '?'));
            $sql = "SELECT * FROM notificaciones_log WHERE evento IN ($phE) AND (clave IN ($phC) OR lead_id IN ($phI))";
            $params = array_merge($params, $ids);
        }
        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $filas = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('[notif] cargar filas leads: ' . $e->getMessage());
            $filas = [];
        }

        // Reenvíos y marcas manuales (clave con hora) que no entraron por lead_id.
        try {
            $st = $pdo->prepare("SELECT * FROM notificaciones_log
                                 WHERE evento IN ($phE)
                                   AND (clave LIKE '%reenvio:%' OR clave LIKE 'lead.manual:%' OR evento = 'lead.manual')");
            $st->execute($eventos);
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $f) {
                $filas[] = $f;
            }
        } catch (\Throwable $e) {
            error_log('[notif] cargar reenvíos: ' . $e->getMessage());
        }

        $out = [];
        foreach ($ids as $id) $out[$id] = [];
        $vistos = [];
        foreach ($filas as $f) {
            $k = ($f['id'] ?? '') . '|' . $f['clave'] . '|' . $f['canal'] . '|' . $f['destinatario'];
            if (isset($vistos[$k])) continue;
            $vistos[$k] = true;
            foreach (notifIdsDeFila($f, $porId) as $id) {
                if (isset($out[$id])) $out[$id][] = $f;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $fila
     * @param array<int, array<string, mixed>> $leadsPorId
     * @return array<int, int>
     */
    function notifIdsDeFila(array $fila, array $leadsPorId): array
    {
        $ids = [];
        $lid = (int)($fila['lead_id'] ?? 0);
        if ($lid > 0 && isset($leadsPorId[$lid])) $ids[] = $lid;

        $clave = (string)($fila['clave'] ?? '');
        if (preg_match('/^(?:lead\.negocio|lead\.entrega|lead\.entregado|lead_b2c\.recibido):(\d+)$/', $clave, $m)) {
            $ids[] = (int)$m[1];
        }
        if (preg_match('/^(?:lead\.negocio\.reenvio|lead_b2c\.recibido\.reenvio|lead_b2c\.confirmacion\.reenvio|lead\.manual):(\d+):/', $clave, $m)) {
            $ids[] = (int)$m[1];
        }
        if (preg_match('/^lead_b2c\.confirmacion:(\d+):(\d{8})$/', $clave, $m)) {
            $crem = (int)$m[1];
            $dia  = $m[2];
            $dest = mb_strtolower(trim((string)($fila['destinatario'] ?? '')));
            foreach ($leadsPorId as $lead) {
                if ((int)($lead['crematorio_id'] ?? 0) !== $crem) continue;
                if (date('Ymd', strtotime((string)$lead['created_at'])) !== $dia) continue;
                if (mb_strtolower(trim((string)($lead['email'] ?? ''))) !== $dest) continue;
                $ids[] = (int)$lead['id'];
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /** @return array<int, array<string, mixed>> */
    function notifCargarTeasersFicha(\PDO $pdo, int $crematorioId, int $limite = 15): array
    {
        if ($crematorioId <= 0) return [];
        try {
            $st = $pdo->prepare("SELECT * FROM notificaciones_log
                                 WHERE evento = 'lead.teaser' AND clave LIKE ?
                                 ORDER BY id DESC LIMIT " . (int)$limite);
            $st->execute(['lead.teaser:' . $crematorioId . ':%']);
            return $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $filas
     * @param array<string, mixed>|null $entrega  fila de lead_entregas, si la hay
     * @return array<int, array<string, mixed>>
     */
    function notifFilasVisiblesLead(array $lead, array $filas, ?array $entrega): array
    {
        $hayEntrega = false;
        $hayWebhook = false;
        foreach ($filas as $f) {
            if (($f['canal'] ?? '') === 'entrega' || ($f['evento'] ?? '') === 'lead.entrega') $hayEntrega = true;
            if (($f['canal'] ?? '') === 'webhook' && ($f['evento'] ?? '') === 'lead_b2c.recibido') $hayWebhook = true;
        }
        if (!$hayEntrega && $entrega) {
            $filas[] = [
                'id' => 0,
                'evento' => 'lead.entrega',
                'clave' => 'lead.entrega:' . (int)$lead['id'],
                'canal' => 'entrega',
                'destinatario' => 'crem:' . (int)($entrega['crematorio_id'] ?? 0),
                'estado' => 'enviada',
                'motivo' => null,
                'error' => null,
                'intentos' => 1,
                'created_at' => $entrega['created_at'] ?? $lead['created_at'],
                'enviado_en' => $entrega['created_at'] ?? null,
                'lead_id' => (int)$lead['id'],
                'datos' => json_encode(['origen' => 'lead_entregas', 'inferido' => true], JSON_UNESCAPED_UNICODE),
            ];
        }
        if (!$hayWebhook && (int)($lead['webhook_enviado'] ?? 0) === 1) {
            $filas[] = [
                'id' => 0,
                'evento' => 'lead_b2c.recibido',
                'clave' => 'lead_b2c.recibido:' . (int)$lead['id'],
                'canal' => 'webhook',
                'destinatario' => 'wh:marca',
                'estado' => 'enviada',
                'motivo' => 'inferido_marca',
                'error' => null,
                'intentos' => 0,
                'created_at' => $lead['created_at'],
                'enviado_en' => $lead['created_at'],
                'lead_id' => (int)$lead['id'],
                'datos' => json_encode(['origen' => 'marca_lead', 'inferido' => true], JSON_UNESCAPED_UNICODE),
            ];
        } elseif (!$hayWebhook && !empty($lead['webhook_error']) && !notifLeadAnterior($lead)) {
            $filas[] = [
                'id' => 0,
                'evento' => 'lead_b2c.recibido',
                'clave' => 'lead_b2c.recibido:' . (int)$lead['id'],
                'canal' => 'webhook',
                'destinatario' => 'wh:marca',
                'estado' => 'fallida',
                'motivo' => null,
                'error' => (string)$lead['webhook_error'],
                'intentos' => 0,
                'created_at' => $lead['created_at'],
                'enviado_en' => null,
                'lead_id' => (int)$lead['id'],
                'datos' => json_encode(['origen' => 'marca_lead', 'inferido' => true], JSON_UNESCAPED_UNICODE),
            ];
        }
        return $filas;
    }

    /**
     * @param array<int, array<string, mixed>> $filas
     * @return array{canales: array<string, array<string, mixed>>, con_fallos: bool}
     */
    function notifResumenCanalesLead(array $lead, array $filas): array
    {
        $canales = [];
        $fallos = false;
        foreach (notifCanalesLead() as $id => $def) {
            if (empty($def['en_lista'])) continue;
            $item = notifResumenUnCanal($id, $lead, $filas);
            $canales[$id] = $item;
            if ($item['estado'] === 'fallida') $fallos = true;
        }
        return ['canales' => $canales, 'con_fallos' => $fallos];
    }

    /**
     * @param array<int, array<string, mixed>> $filas
     * @return array{estado:string, clase:string, texto:string, motivo:?string, motivo_txt:string, destinatario:string, title:string}
     */
    function notifResumenUnCanal(string $canalId, array $lead, array $filas): array
    {
        $def = notifCanalesLead()[$canalId];
        $propias = array_values(array_filter($filas, fn($f) => notifFilaEsCanal($f, $canalId)));
        $mejor = notifElegirFila($propias);

        $estado = 'sin_constancia';
        $motivo = null;
        $dest = '';

        if ($mejor) {
            $estado = (string)$mejor['estado'];
            $motivo = $mejor['motivo'] !== null && $mejor['motivo'] !== '' ? (string)$mejor['motivo'] : null;
            $dest = (string)($mejor['destinatario'] ?? '');
            if (in_array($motivo, ['anterior_al_sistema'], true)) $estado = 'anterior';
            elseif ($motivo === 'sin_constancia') $estado = 'sin_constancia';
            elseif ($canalId === 'email_negocio' && $motivo === 'sin_crematorio') $estado = 'no_aplica';
        } else {
            $estado = notifEstadoSiNoHayFila($canalId, $lead);
        }

        if ($canalId === 'email_negocio' && $estado !== 'enviada') {
            $manual = notifElegirFila(array_values(array_filter($filas, fn($f) => ($f['canal'] ?? '') === 'manual' && ($f['estado'] ?? '') === 'enviada')));
            if ($manual) {
                $estado = 'manual';
                $motivo = 'marcado_admin';
                $dest = (string)($manual['destinatario'] ?? $dest);
            } elseif ((int)($lead['negocio_notificado'] ?? 0) === 1 && $estado !== 'fallida') {
                $estado = 'enviada';
                $motivo = $motivo ?: 'inferido_marca';
            }
        }

        if ($canalId === 'entrega' && $estado === 'sin_constancia') {
            $textoEstado = 'sin entrega';
        } else {
            $textoEstado = notifEtiquetaEstado($estado);
        }
        $motivoTxt = ($estado === 'enviada' && $motivo === 'inferido_marca') ? '' : notifEtiquetaMotivo($motivo);
        $texto = $motivoTxt !== '' && !in_array($estado, ['anterior', 'no_aplica', 'sin_constancia', 'manual'], true)
            ? $textoEstado . ' · ' . $motivoTxt
            : ($estado === 'manual' ? 'a mano' : ($motivoTxt !== '' && $estado === 'omitida' ? $textoEstado . ' · ' . $motivoTxt : $textoEstado));

        if ($estado === 'omitida' && $motivoTxt !== '') $texto = 'omitido · ' . $motivoTxt;
        if ($estado === 'fallida') $texto = 'fallo' . ($motivoTxt !== '' ? ' · ' . $motivoTxt : '');
        if ($estado === 'enviada') $texto = 'enviado';
        if ($estado === 'anterior') $texto = 'anterior al sistema';
        if ($estado === 'no_aplica') $texto = 'no aplica';
        if ($estado === 'sin_constancia') $texto = $canalId === 'entrega' ? 'sin entrega' : 'sin constancia';
        if ($estado === 'manual') $texto = 'a mano';
        if ($estado === 'pendiente') $texto = 'en curso';

        $title = $def['etiqueta'] . ' · ' . $texto;
        if ($dest !== '') $title .= ' · ' . notifEnmascararDestino($dest);

        return [
            'estado' => $estado,
            'clase' => notifClaseEstado($estado),
            'texto' => $texto,
            'motivo' => $motivo,
            'motivo_txt' => $motivoTxt,
            'destinatario' => $dest,
            'title' => $title,
            'etiqueta' => $def['etiqueta'],
        ];
    }

    /** @param array<string, mixed> $fila */
    function notifFilaEsCanal(array $fila, string $canalId): bool
    {
        $canal = (string)($fila['canal'] ?? '');
        $evento = (string)($fila['evento'] ?? '');
        return match ($canalId) {
            'email_equipo'  => $canal === 'email_equipo' && $evento === 'lead_b2c.recibido',
            'email_usuario' => $canal === 'email_usuario' && str_starts_with($evento, 'lead_b2c.confirmacion'),
            'email_negocio' => $canal === 'email_negocio',
            'webhook'       => $canal === 'webhook' && $evento === 'lead_b2c.recibido',
            'entrega'       => $canal === 'entrega' || $evento === 'lead.entrega',
            'manual'        => $canal === 'manual',
            'email_teaser'  => $canal === 'email_teaser' || $evento === 'lead.teaser',
            default         => $canal === $canalId,
        };
    }

    function notifEstadoSiNoHayFila(string $canalId, array $lead): string
    {
        $anterior = notifLeadAnterior($lead);
        $conFicha = (int)($lead['crematorio_id'] ?? 0) > 0;
        if ($canalId === 'email_negocio') {
            if (!$conFicha) return 'no_aplica';
            if ($anterior) return 'anterior';
            return 'sin_constancia';
        }
        if ($canalId === 'entrega') {
            if (!$conFicha) return 'no_aplica';
            $tier = (string)($lead['crem_tier'] ?? '');
            $completos = json_decode(defined('TIERS_LEAD_COMPLETO') ? TIERS_LEAD_COMPLETO : '[]', true) ?: [];
            if ($tier !== '' && in_array($tier, $completos, true)) return 'no_aplica';
            return 'sin_constancia';
        }
        if ($anterior) return 'anterior';
        return 'sin_constancia';
    }

    /**
     * Prioridad: enviado > fallo > omitido (salvo «ya notificado» / duplicado si hay otra fila).
     * @param array<int, array<string, mixed>> $filas
     * @return array<string, mixed>|null
     */
    function notifElegirFila(array $filas): ?array
    {
        if (!$filas) return null;
        $rank = ['enviada' => 4, 'fallida' => 3, 'omitida' => 2, 'pendiente' => 1];
        $utiles = array_values(array_filter($filas, function ($f) use ($filas) {
            $m = (string)($f['motivo'] ?? '');
            if (!in_array($m, ['duplicado', 'ya_notificado'], true)) return true;
            return count($filas) === 1;
        }));
        if (!$utiles) $utiles = $filas;
        usort($utiles, function ($a, $b) use ($rank) {
            $ra = $rank[$a['estado'] ?? ''] ?? 0;
            $rb = $rank[$b['estado'] ?? ''] ?? 0;
            if ($ra !== $rb) return $rb <=> $ra;
            return ((int)($b['id'] ?? 0)) <=> ((int)($a['id'] ?? 0));
        });
        return $utiles[0];
    }

    /**
     * @param array<int, array<string, mixed>> $filas
     * @return array<int, array<string, mixed>>
     */
    function notifTimelineLead(array $filas, bool $incluirTeasers = false): array
    {
        $items = [];
        foreach ($filas as $f) {
            if (!$incluirTeasers && ($f['evento'] ?? '') === 'lead.teaser') continue;
            $datos = [];
            if (!empty($f['datos'])) {
                $datos = json_decode((string)$f['datos'], true) ?: [];
            }
            $estado = (string)($f['estado'] ?? '');
            $motivo = $f['motivo'] !== null && $f['motivo'] !== '' ? (string)$f['motivo'] : null;
            $ui = $estado;
            if ($motivo === 'anterior_al_sistema') $ui = 'anterior';
            $etiqueta = notifEtiquetaFila($f);
            $items[] = [
                'id' => (int)($f['id'] ?? 0),
                'cuando' => (string)($f['enviado_en'] ?: $f['created_at'] ?? ''),
                'etiqueta' => $etiqueta,
                'destinatario' => (string)($f['destinatario'] ?? ''),
                'estado' => $ui,
                'clase' => notifClaseEstado($ui),
                'estado_txt' => $ui === 'anterior' ? 'anterior al sistema' : notifEtiquetaEstado($estado),
                'motivo_txt' => notifEtiquetaMotivo($motivo),
                'error' => notifErrorVisible($f['error'] ?? ''),
                'intentos' => (int)($f['intentos'] ?? 0),
                'origen' => (string)($datos['origen'] ?? ''),
                'admin' => (string)($datos['admin_nombre'] ?? ''),
                'nota' => (string)($datos['nota'] ?? ''),
                'inferido' => !empty($datos['inferido']) || !empty($datos['backfill']),
            ];
        }
        usort($items, fn($a, $b) => [$a['cuando'], $a['id']] <=> [$b['cuando'], $b['id']]);
        return $items;
    }

    /** @param array<string, mixed> $fila */
    function notifEtiquetaFila(array $fila): string
    {
        $evento = (string)($fila['evento'] ?? '');
        $canal = (string)($fila['canal'] ?? '');
        if ($evento === 'lead.entregado') return 'Webhook (lead entregado)';
        if ($evento === 'lead.teaser' || $canal === 'email_teaser') return 'Teaser';
        if ($canal === 'manual' || $evento === 'lead.manual') return 'Manual';
        foreach (notifCanalesLead() as $def) {
            if ($def['id'] === $canal) return (string)$def['etiqueta'];
        }
        return $canal !== '' ? $canal : $evento;
    }

    function notifClaveReenvio(string $prefijo, int $leadId): string
    {
        $marca = str_replace('.', '', sprintf('%.4f', microtime(true)));
        return $prefijo . ':' . $leadId . ':' . $marca;
    }

    /**
     * Qué haría un reenvío al negocio, sin enviar.
     * @return array<string, mixed>
     */
    function notifPlanReenvioNegocio(\PDO $pdo, int $leadId, ?string $emailAlternativo, bool $forzar): array
    {
        $row = notifCargarLeadNegocio($pdo, $leadId);
        if (!$row) {
            return ['ok' => false, 'motivo' => 'lead_no_existe', 'destino' => null, 'forzable' => false, 'avisos' => [], 'row' => null];
        }
        $alt = $emailAlternativo !== null ? trim($emailAlternativo) : '';
        $ev = notifEvaluarEnvioNegocio($pdo, $row, $alt !== '' ? $alt : null, false);
        $procede = !empty($ev['ok']);
        $motivo = $ev['motivo'] ?? null;
        if (!$procede && $forzar && !empty($ev['forzable']) && !empty($ev['destino'])) {
            $procede = true;
            $motivo = null;
        } elseif (!$procede && $forzar && !empty($ev['forzable']) && empty($ev['destino'])) {
            $motivo = 'sin_email';
        }
        return [
            'ok' => $procede,
            'motivo' => $motivo,
            'forzable' => !empty($ev['forzable']),
            'destino' => $ev['destino'] ?? null,
            'avisos' => $ev['avisos'] ?? [],
            'row' => $row,
            'ev' => $ev,
            'alternativo' => $alt,
        ];
    }

    /**
     * Reenvío del email al negocio. No usa notificarNegocioLead(): esa función
     * se niega si el lead ya está avisado y no acepta otro destinatario.
     * El cupo de «Quiero recibir sus datos» no se toca.
     *
     * @return array{ok:bool, motivo:?string, destino:?string, mensaje:string}
     */
    function notifReenviarNegocioAdmin(\PDO $pdo, int $leadId, ?string $emailAlternativo, bool $guardarEnFicha, bool $forzar, int $adminId, string $adminNombre): array
    {
        $plan = notifPlanReenvioNegocio($pdo, $leadId, $emailAlternativo, $forzar);
        $row = $plan['row'];
        $datos = [
            'origen' => 'admin',
            'admin_id' => $adminId,
            'admin_nombre' => $adminNombre,
            'lead_id' => $leadId,
            'alternativo' => ($plan['alternativo'] ?? '') !== '',
            'guardar_en_ficha' => $guardarEnFicha,
            'forzado' => $forzar,
        ];
        if (!$row) {
            return ['ok' => false, 'motivo' => 'lead_no_existe', 'destino' => null, 'mensaje' => 'Ese lead no existe.'];
        }
        if (empty($plan['ok'])) {
            $motivo = (string)($plan['motivo'] ?? 'omitida');
            notifRegistrarResultado($pdo, [
                'evento' => 'lead.negocio',
                'clave' => notifClaveReenvio('lead.negocio.reenvio', $leadId),
                'canal' => 'email_negocio',
                'destinatario' => notifDestinoLogNegocio($plan['destino'] ?? null, (int)$row['crematorio_id'], $leadId),
                'estado' => 'omitida',
                'motivo' => $motivo,
                'lead_id' => $leadId,
                'datos' => $datos + ['bloqueado' => true],
                'intentos' => 1,
            ]);
            return [
                'ok' => false,
                'motivo' => $motivo,
                'destino' => $plan['destino'] ?? null,
                'mensaje' => 'No se envió: ' . (notifEtiquetaMotivo($motivo) ?: $motivo) . '.',
            ];
        }

        $email = (string)$plan['destino'];
        $alt = (string)($plan['alternativo'] ?? '');
        if ($guardarEnFicha && $alt !== '' && (int)$row['crematorio_id'] > 0) {
            $pdo->prepare("UPDATE crematorios SET email_notif_leads = ? WHERE id = ?")
                ->execute([$alt, (int)$row['crematorio_id']]);
        }

        $ev = $plan['ev'];
        $tpl = renderEmailLeadNuevo(
            [
                'id' => $row['id'], 'nombre' => $row['nombre'], 'email' => $row['email'],
                'country_code' => $row['country_code'], 'phone_code' => $row['phone_code'],
                'whatsapp_number' => $row['whatsapp_number'], 'ciudad' => $row['ciudad'],
                'servicio' => $row['servicio'], 'mascota_tamano' => $row['mascota_tamano'],
                'mensaje' => $row['mensaje'], 'channel_type' => $row['channel_type'],
                'created_at' => $row['created_at'],
            ],
            [
                'id' => $row['crematorio_id'], 'nombre' => $row['crem_nombre'],
                'slug' => $row['crem_slug'], 'tier' => $ev['tier'],
            ],
            !empty($ev['datos_completos']),
            $ev['cupo'] ?? null,
            $email
        );
        $replyTo = !empty($ev['datos_completos']) ? (string)$row['email'] : 'info@crematoriosdemascotas.com';
        $envio = enviarMailHtml($email, $tpl['asunto'], $tpl['html'], $tpl['texto'], $replyTo, (string)$row['crem_nombre'], 'html', notifUrlPreferencias($email));

        $baseLog = [
            'evento' => 'lead.negocio',
            'clave' => notifClaveReenvio('lead.negocio.reenvio', $leadId),
            'canal' => 'email_negocio',
            'destinatario' => $email,
            'lead_id' => $leadId,
            'datos' => $datos,
            'intentos' => 1,
        ];
        if (empty($envio['ok'])) {
            error_log('[notif admin lead ' . $leadId . '] reenvío negocio: ' . ($envio['error'] ?? '?'));
            notifRegistrarResultado($pdo, $baseLog + [
                'estado' => 'fallida',
                'motivo' => 'envio_fallido',
                'error' => $envio['error'] ?? 'error desconocido',
            ]);
            return ['ok' => false, 'motivo' => 'envio_fallido', 'destino' => $email, 'mensaje' => 'No se pudo enviar el email. El fallo quedó registrado.'];
        }

        $ya = (int)$row['negocio_notificado'] === 1;
        $pdo->prepare("UPDATE leads_b2c
                       SET negocio_notificado = 1,
                           negocio_notificado_at = IF(negocio_notificado = 1, negocio_notificado_at, NOW())
                       WHERE id = ?")->execute([$leadId]);
        if (!$ya) {
            try {
                notificarEvento($pdo, 'lead.entregado', ['lead_id' => $leadId]);
            } catch (\Throwable $e) {
                error_log('[notif admin lead ' . $leadId . '] lead.entregado: ' . $e->getMessage());
            }
        }
        notifRegistrarResultado($pdo, $baseLog + ['estado' => 'enviada', 'motivo' => null]);
        $extra = $guardarEnFicha && $alt !== '' ? ' También quedó guardado como email de avisos de la ficha.' : '';
        return ['ok' => true, 'motivo' => null, 'destino' => $email, 'mensaje' => 'Email al negocio enviado a ' . $email . '.' . $extra];
    }

    /** @return array{ok:bool, motivo:?string, destino:?string, mensaje:string} */
    function notifReenviarEquipoAdmin(\PDO $pdo, int $leadId, int $adminId, string $adminNombre): array
    {
        $st = $pdo->prepare("SELECT * FROM leads_b2c WHERE id = ? LIMIT 1");
        $st->execute([$leadId]);
        $lead = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$lead) {
            return ['ok' => false, 'motivo' => 'lead_no_existe', 'destino' => null, 'mensaje' => 'Ese lead no existe.'];
        }
        $destino = defined('EMAIL_CONTACTO') ? (string)EMAIL_CONTACTO : 'info@crematoriosdemascotas.com';
        $p = notifEquipoDesdeLead($lead);
        $tpl = renderEmailEquipoConversion($p);
        $envio = enviarMailHtml($destino, $tpl['asunto'], $tpl['html'], $tpl['texto'], $p['reply_to'] ?? null, 'Equipo');
        $log = [
            'evento' => 'lead_b2c.recibido',
            'clave' => notifClaveReenvio('lead_b2c.recibido.reenvio', $leadId),
            'canal' => 'email_equipo',
            'destinatario' => $destino,
            'lead_id' => $leadId,
            'datos' => ['origen' => 'admin', 'admin_id' => $adminId, 'admin_nombre' => $adminNombre, 'lead_id' => $leadId],
            'intentos' => 1,
        ];
        if (empty($envio['ok'])) {
            error_log('[notif admin lead ' . $leadId . '] reenvío equipo: ' . ($envio['error'] ?? '?'));
            notifRegistrarResultado($pdo, $log + ['estado' => 'fallida', 'motivo' => 'envio_fallido', 'error' => $envio['error'] ?? 'error desconocido']);
            return ['ok' => false, 'motivo' => 'envio_fallido', 'destino' => $destino, 'mensaje' => 'No se pudo enviar el aviso al equipo. El fallo quedó registrado.'];
        }
        notifRegistrarResultado($pdo, $log + ['estado' => 'enviada']);
        return ['ok' => true, 'motivo' => null, 'destino' => $destino, 'mensaje' => 'Aviso al equipo enviado a ' . $destino . '.'];
    }

    /** @return array{ok:bool, motivo:?string, destino:?string, mensaje:string} */
    function notifReenviarConfirmacionAdmin(\PDO $pdo, int $leadId, int $adminId, string $adminNombre): array
    {
        $row = notifCargarLeadNegocio($pdo, $leadId);
        if (!$row) {
            return ['ok' => false, 'motivo' => 'lead_no_existe', 'destino' => null, 'mensaje' => 'Ese lead no existe.'];
        }
        $email = mb_strtolower(trim((string)$row['email']));
        $datos = ['origen' => 'admin', 'admin_id' => $adminId, 'admin_nombre' => $adminNombre, 'lead_id' => $leadId];
        $logBase = [
            'evento' => 'lead_b2c.confirmacion',
            'clave' => notifClaveReenvio('lead_b2c.confirmacion.reenvio', $leadId),
            'canal' => 'email_usuario',
            'lead_id' => $leadId,
            'datos' => $datos,
            'intentos' => 1,
        ];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $dest = $email !== '' ? mb_substr($email, 0, 190) : ('lead:' . $leadId);
            notifRegistrarResultado($pdo, $logBase + ['destinatario' => $dest, 'estado' => 'omitida', 'motivo' => 'email_invalido']);
            return ['ok' => false, 'motivo' => 'email_invalido', 'destino' => null, 'mensaje' => 'No se envió: el visitante no tiene un email válido.'];
        }
        if (notifEstaSuprimido($pdo, $email)) {
            notifRegistrarResultado($pdo, $logBase + ['destinatario' => $email, 'estado' => 'omitida', 'motivo' => 'suprimido']);
            return ['ok' => false, 'motivo' => 'suprimido', 'destino' => $email, 'mensaje' => 'No se envió: ese email está dado de baja de los avisos.'];
        }
        $negocio = null;
        if (!empty($row['crematorio_id'])) {
            $negocio = ['nombre' => $row['crem_nombre'] ?? '', 'slug' => $row['crem_slug'] ?? ''];
        }
        $tpl = renderEmailLeadConfirmacion(
            ['nombre' => mb_substr(trim((string)$row['nombre']), 0, 60), 'email' => $email],
            $negocio
        );
        $envio = enviarMailHtml($email, $tpl['asunto'], $tpl['html'], $tpl['texto'], 'info@crematoriosdemascotas.com', (string)$row['nombre'], 'html', notifUrlBaja($email));
        if (empty($envio['ok'])) {
            error_log('[notif admin lead ' . $leadId . '] reenvío confirmación: ' . ($envio['error'] ?? '?'));
            notifRegistrarResultado($pdo, $logBase + ['destinatario' => $email, 'estado' => 'fallida', 'motivo' => 'envio_fallido', 'error' => $envio['error'] ?? 'error desconocido']);
            return ['ok' => false, 'motivo' => 'envio_fallido', 'destino' => $email, 'mensaje' => 'No se pudo enviar la confirmación. El fallo quedó registrado.'];
        }
        notifRegistrarResultado($pdo, $logBase + ['destinatario' => $email, 'estado' => 'enviada']);
        return ['ok' => true, 'motivo' => null, 'destino' => $email, 'mensaje' => 'Confirmación enviada a ' . $email . '.'];
    }

    /**
     * Gestionado a mano: sale de «sin avisar» y no crea fila en lead_entregas (no gasta cupo).
     * @return array{ok:bool, mensaje:string}
     */
    function notifMarcarLeadManual(\PDO $pdo, int $leadId, string $nota, int $adminId, string $adminNombre): array
    {
        $row = notifCargarLeadNegocio($pdo, $leadId);
        if (!$row) return ['ok' => false, 'mensaje' => 'Ese lead no existe.'];
        $nota = mb_substr(trim($nota), 0, 500);
        $cremId = (int)($row['crematorio_id'] ?? 0);
        notifRegistrarResultado($pdo, [
            'evento' => 'lead.manual',
            'clave' => notifClaveReenvio('lead.manual', $leadId),
            'canal' => 'manual',
            'destinatario' => $cremId > 0 ? 'crem:' . $cremId : 'lead:' . $leadId,
            'estado' => 'enviada',
            'motivo' => 'marcado_admin',
            'lead_id' => $leadId,
            'datos' => [
                'origen' => 'admin',
                'admin_id' => $adminId,
                'admin_nombre' => $adminNombre,
                'nota' => $nota,
            ],
            'intentos' => 1,
        ]);
        $pdo->prepare("UPDATE leads_b2c
                       SET negocio_notificado = 1,
                           negocio_notificado_at = IF(negocio_notificado = 1, negocio_notificado_at, NOW())
                       WHERE id = ?")->execute([$leadId]);
        $linea = '[' . date('Y-m-d H:i') . '] Gestionado a mano';
        if ($adminNombre !== '') $linea .= ' (' . $adminNombre . ')';
        if ($nota !== '') $linea .= ': ' . $nota;
        $prev = trim((string)($row['notas_admin'] ?? ''));
        $nuevo = $prev === '' ? $linea : $prev . "\n" . $linea;
        $pdo->prepare("UPDATE leads_b2c SET notas_admin = ? WHERE id = ?")->execute([$nuevo, $leadId]);
        notifCerrarFallidasNegocio($pdo, $leadId);
        return ['ok' => true, 'mensaje' => 'Lead marcado como gestionado a mano. No se gastó el cupo de datos.'];
    }

    /**
     * Rellena el log con lo que se puede deducir. No envía nada y no cambia leads_b2c.
     * @return array{negocio:int, entregas:int, ya:int, motivos:array<string,int>}
     */
    function notifBackfillLogLeads(\PDO $pdo, bool $dryRun = false): array
    {
        if (!notifTieneColumnaLeadId($pdo)) {
            throw new \RuntimeException('Falta la columna notificaciones_log.lead_id. Corre antes add_lead_id_notificaciones_log.sql.');
        }
        $out = ['negocio' => 0, 'entregas' => 0, 'ya' => 0, 'motivos' => []];
        $leads = $pdo->query("
            SELECT l.id, l.crematorio_id, l.created_at, l.negocio_notificado, l.negocio_notificado_at,
                   c.nombre AS crem_nombre, c.slug AS crem_slug, c.tier AS crem_tier,
                   c.email AS crem_email_publico, c.email_notif_leads AS crem_email_notif,
                   c.recibe_notif_leads AS crem_opt_in, c.emails_json AS crem_emails_json
            FROM leads_b2c l
            LEFT JOIN crematorios c ON c.id = l.crematorio_id
            ORDER BY l.id
        ")->fetchAll(\PDO::FETCH_ASSOC);

        $corte = notifCorteAvisoNegocio();
        $existe = $pdo->prepare("SELECT 1 FROM notificaciones_log WHERE clave = ? AND canal = 'email_negocio' LIMIT 1");
        foreach ($leads as $lead) {
            $id = (int)$lead['id'];
            $clave = 'lead.negocio:' . $id;
            $existe->execute([$clave]);
            if ($existe->fetchColumn()) {
                $out['ya']++;
                continue;
            }
            $cremId = (int)($lead['crematorio_id'] ?? 0);
            $creado = (string)$lead['created_at'];
            $estado = 'omitida';
            $motivo = 'sin_constancia';
            $enviado = null;
            $destEmail = null;

            if ((int)$lead['negocio_notificado'] === 1) {
                $estado = 'enviada';
                $motivo = null;
                $destEmail = $cremId > 0 ? resolverEmailDestinoNegocio($lead) : null;
                $enviado = $lead['negocio_notificado_at'] ?: $creado;
            } elseif ($creado < $corte) {
                $motivo = 'anterior_al_sistema';
            } elseif ($cremId <= 0) {
                $motivo = 'sin_crematorio';
            } else {
                $ev = notifEvaluarEnvioNegocio($pdo, $lead + ['id' => $id, 'negocio_notificado' => 0], null, false);
                if (empty($ev['ok'])) {
                    $motivo = (string)($ev['motivo'] ?: 'sin_constancia');
                    $destEmail = $ev['destino'] ?? null;
                } else {
                    $motivo = 'sin_constancia';
                    $destEmail = $ev['destino'] ?? null;
                }
            }

            $out['motivos'][$motivo ?? 'enviada'] = ($out['motivos'][$motivo ?? 'enviada'] ?? 0) + 1;
            if ($dryRun) {
                $out['negocio']++;
                continue;
            }
            $ok = notifRegistrarResultado($pdo, [
                'evento' => 'lead.negocio',
                'clave' => $clave,
                'canal' => 'email_negocio',
                'destinatario' => notifDestinoLogNegocio($destEmail, $cremId, $id),
                'estado' => $estado,
                'motivo' => $motivo,
                'lead_id' => $id,
                'datos' => ['origen' => 'backfill', 'backfill' => true, 'inferido' => true],
                'creado_en' => $creado,
                'enviado_en' => $enviado,
                'intentos' => 0,
            ]);
            if ($ok) $out['negocio']++;
            else $out['ya']++;
        }

        $entregas = $pdo->query("
            SELECT e.lead_id, e.crematorio_id, e.created_at
            FROM lead_entregas e
            WHERE NOT EXISTS (
                SELECT 1 FROM notificaciones_log n
                WHERE n.clave = CONCAT('lead.entrega:', e.lead_id) AND n.canal = 'entrega'
            )
        ")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($entregas as $e) {
            $out['entregas']++;
            if ($dryRun) continue;
            notifRegistrarResultado($pdo, [
                'evento' => 'lead.entrega',
                'clave' => 'lead.entrega:' . (int)$e['lead_id'],
                'canal' => 'entrega',
                'destinatario' => 'crem:' . (int)$e['crematorio_id'],
                'estado' => 'enviada',
                'lead_id' => (int)$e['lead_id'],
                'datos' => ['origen' => 'backfill', 'backfill' => true, 'inferido' => true],
                'creado_en' => (string)$e['created_at'],
                'enviado_en' => (string)$e['created_at'],
                'intentos' => 0,
            ]);
        }
        return $out;
    }
}
