<?php

declare(strict_types=1);

namespace PosAdmin\Service;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class AdminSaasService
{
    private const ESTADOS = ['PRUEBA', 'ACTIVA', 'POR_VENCER', 'VENCIDA', 'SUSPENDIDA'];
    private const CICLOS = ['MENSUAL', 'ANUAL'];
    private const PUBLIC_OFFER_CYCLES = ['MENSUAL', 'ANUAL'];
    private const FALLBACK_PUBLIC_FAMILY = [
        'codigo' => 'OTROS',
        'nombre' => 'Otros planes',
        'descripcion' => null,
        'orden' => 999999,
        'activa' => true,
        'respaldo' => true,
    ];
    private const CORE_BASE_PERMISSION_CODES = [
        'TESORERIA__VER',
        'TESORERIA__CONFIGURAR',
        'TESORERIA__TRASLADAR',
        'TESORERIA__AJUSTAR',
    ];

    /** @return list<string> */
    public static function coreBasePermissionCodes(): array
    {
        return self::CORE_BASE_PERMISSION_CODES;
    }

    public static function isCoreBasePermission(string $code): bool
    {
        return in_array(strtoupper(trim($code)), self::CORE_BASE_PERMISSION_CODES, true);
    }

    public function listPlans(PDO $pdo, bool $onlyActive = false): array
    {
        $where = $onlyActive ? 'WHERE p.activo = true' : '';
        $rows = $pdo->query("
            SELECT
                p.id_plan, p.codigo, p.nombre, p.descripcion,
                p.precio_mensual, p.precio_anual,
                p.usuarios_incluidos, p.precio_usuario_extra_mensual, p.precio_usuario_extra_anual,
                p.whatsapp_incluido, p.precio_whatsapp_mensual, p.precio_whatsapp_anual,
                p.visible_publico, p.activo, p.orden, p.id_familia_publica,
                p.landing_titulo, p.landing_resumen, p.landing_icono,
                p.landing_destacado, p.landing_etiqueta, p.landing_cta_texto,
                p.created_at, p.updated_at,
                f.codigo AS familia_publica_codigo,
                f.nombre AS familia_publica_nombre,
                f.descripcion AS familia_publica_descripcion,
                f.orden AS familia_publica_orden,
                f.activa AS familia_publica_activa
            FROM admin.saas_plan p
            LEFT JOIN admin.saas_plan_familia_publica f ON f.id_familia_publica = p.id_familia_publica
            {$where}
            ORDER BY p.orden ASC, p.id_plan ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map([$this, 'normalizePlan'], $rows);
    }

    public function upsertPlan(PDO $pdo, array $body, ?int $idPlan = null): array
    {
        $codigo = $this->cleanCode($body['codigo'] ?? '');
        $nombre = $this->cleanText($body['nombre'] ?? '');
        if ($codigo === '' || $nombre === '') {
            throw new \InvalidArgumentException('PLAN_CODIGO_NOMBRE_REQUERIDOS');
        }

        $familyProvided = array_key_exists('familia_publica_codigo', $body);
        $familyId = $familyProvided
            ? $this->publicFamilyIdByCode($pdo, $body['familia_publica_codigo'] ?? null)
            : null;
        $params = [
            ':codigo' => $codigo,
            ':nombre' => $nombre,
            ':descripcion' => $this->nullableText($body['descripcion'] ?? null),
            ':precio_mensual' => $this->money($body['precio_mensual'] ?? 0),
            ':precio_anual' => $this->money($body['precio_anual'] ?? 0),
            ':usuarios_incluidos' => max(1, (int)($body['usuarios_incluidos'] ?? 1)),
            ':precio_usuario_extra_mensual' => $this->money($body['precio_usuario_extra_mensual'] ?? 0),
            ':precio_usuario_extra_anual' => $this->money($body['precio_usuario_extra_anual'] ?? 0),
            ':whatsapp_incluido' => $this->boolParam($body['whatsapp_incluido'] ?? false),
            ':precio_whatsapp_mensual' => $this->money($body['precio_whatsapp_mensual'] ?? 0),
            ':precio_whatsapp_anual' => $this->money($body['precio_whatsapp_anual'] ?? 0),
            ':visible_publico' => $this->boolParam($body['visible_publico'] ?? true),
            ':activo' => $this->boolParam($body['activo'] ?? true),
            ':orden' => max(0, (int)($body['orden'] ?? 100)),
            ':familia_publica_id' => $familyId,
        ];

        if ($idPlan !== null) {
            $params[':id_plan'] = $idPlan;
            $params[':familia_publica_provided'] = $familyProvided ? 'true' : 'false';
            $st = $pdo->prepare('
                UPDATE admin.saas_plan
                SET codigo = :codigo,
                    nombre = :nombre,
                    descripcion = :descripcion,
                    precio_mensual = :precio_mensual,
                    precio_anual = :precio_anual,
                    usuarios_incluidos = :usuarios_incluidos,
                    precio_usuario_extra_mensual = :precio_usuario_extra_mensual,
                    precio_usuario_extra_anual = :precio_usuario_extra_anual,
                    whatsapp_incluido = CAST(:whatsapp_incluido AS boolean),
                    precio_whatsapp_mensual = :precio_whatsapp_mensual,
                    precio_whatsapp_anual = :precio_whatsapp_anual,
                    visible_publico = CAST(:visible_publico AS boolean),
                    activo = CAST(:activo AS boolean),
                    orden = :orden,
                    id_familia_publica = CASE
                        WHEN CAST(:familia_publica_provided AS boolean) THEN :familia_publica_id
                        ELSE id_familia_publica
                    END,
                    updated_at = now()
                WHERE id_plan = :id_plan
                RETURNING *
            ');
            $st->execute($params);
        } else {
            $st = $pdo->prepare('
                INSERT INTO admin.saas_plan (
                    codigo, nombre, descripcion,
                    precio_mensual, precio_anual,
                    usuarios_incluidos, precio_usuario_extra_mensual, precio_usuario_extra_anual,
                    whatsapp_incluido, precio_whatsapp_mensual, precio_whatsapp_anual,
                    visible_publico, activo, orden, id_familia_publica
                )
                VALUES (
                    :codigo, :nombre, :descripcion,
                    :precio_mensual, :precio_anual,
                    :usuarios_incluidos, :precio_usuario_extra_mensual, :precio_usuario_extra_anual,
                    CAST(:whatsapp_incluido AS boolean), :precio_whatsapp_mensual, :precio_whatsapp_anual,
                    CAST(:visible_publico AS boolean), CAST(:activo AS boolean), :orden, :familia_publica_id
                )
                ON CONFLICT (codigo) DO UPDATE SET
                    nombre = EXCLUDED.nombre,
                    descripcion = EXCLUDED.descripcion,
                    precio_mensual = EXCLUDED.precio_mensual,
                    precio_anual = EXCLUDED.precio_anual,
                    usuarios_incluidos = EXCLUDED.usuarios_incluidos,
                    precio_usuario_extra_mensual = EXCLUDED.precio_usuario_extra_mensual,
                    precio_usuario_extra_anual = EXCLUDED.precio_usuario_extra_anual,
                    whatsapp_incluido = EXCLUDED.whatsapp_incluido,
                    precio_whatsapp_mensual = EXCLUDED.precio_whatsapp_mensual,
                    precio_whatsapp_anual = EXCLUDED.precio_whatsapp_anual,
                    visible_publico = EXCLUDED.visible_publico,
                    activo = EXCLUDED.activo,
                    orden = EXCLUDED.orden,
                    id_familia_publica = EXCLUDED.id_familia_publica,
                    updated_at = now()
                RETURNING *
            ');
            $st->execute($params);
        }

        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \RuntimeException('PLAN_NO_ENCONTRADO');
        }

        $this->ensureCoreBasePermissions($pdo, (int)$row['id_plan']);

        return $this->getPlan($pdo, (int)$row['id_plan']);
    }

    /** @return list<array<string,mixed>> */
    public function listPublicFamilies(PDO $pdo, bool $onlyActive = false): array
    {
        $where = $onlyActive ? 'WHERE activa = true' : '';
        $rows = $pdo->query("\n            SELECT id_familia_publica, codigo, nombre, descripcion, orden, activa, created_at, updated_at\n            FROM admin.saas_plan_familia_publica\n            {$where}\n            ORDER BY orden ASC, codigo ASC\n        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map([$this, 'normalizePublicFamily'], $rows);
    }

    /** @return array<string,mixed> */
    public function upsertPublicFamily(PDO $pdo, array $body, ?int $idFamily = null): array
    {
        $code = $this->cleanCode($body['codigo'] ?? '');
        $name = $this->nullableLimitedText($body['nombre'] ?? null, 120);
        if ($code === '' || $name === null) {
            throw new \InvalidArgumentException('FAMILIA_PUBLICA_CODIGO_NOMBRE_REQUERIDOS');
        }
        if (strlen($code) > 64) {
            throw new \InvalidArgumentException('FAMILIA_PUBLICA_CODIGO_INVALIDO');
        }
        $params = [
            ':codigo' => $code,
            ':nombre' => $name,
            ':descripcion' => $this->nullableLimitedText($body['descripcion'] ?? null, 360),
            ':orden' => max(0, (int)($body['orden'] ?? 100)),
            ':activa' => $this->boolParam($body['activa'] ?? true),
        ];
        if ($idFamily === null) {
            $st = $pdo->prepare('
                INSERT INTO admin.saas_plan_familia_publica (codigo, nombre, descripcion, orden, activa)
                VALUES (:codigo, :nombre, :descripcion, :orden, CAST(:activa AS boolean))
                RETURNING *
            ');
        } else {
            $params[':id'] = $idFamily;
            $st = $pdo->prepare('
                UPDATE admin.saas_plan_familia_publica
                SET codigo = :codigo, nombre = :nombre, descripcion = :descripcion,
                    orden = :orden, activa = CAST(:activa AS boolean), updated_at = now()
                WHERE id_familia_publica = :id
                RETURNING *
            ');
        }
        try {
            $st->execute($params);
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === '23505') {
                throw new \InvalidArgumentException('FAMILIA_PUBLICA_CODIGO_DUPLICADO');
            }
            throw $e;
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \RuntimeException('FAMILIA_PUBLICA_NO_ENCONTRADA');
        }
        return $this->normalizePublicFamily($row);
    }

    /** @return array<string, mixed> */
    public function getPlanPublicProfile(PDO $pdo, int $idPlan): array
    {
        $plan = $this->getPlan($pdo, $idPlan);
        $benefits = $pdo->prepare('
            SELECT
                b.id_beneficio,
                b.id_funcion_publica,
                f.codigo AS codigo_funcion_publica,
                b.codigo_capacidad,
                b.titulo,
                b.descripcion,
                b.icono,
                b.incluido,
                b.orden
            FROM admin.saas_plan_beneficio b
            LEFT JOIN admin.saas_funcion_publica f ON f.id_funcion_publica = b.id_funcion_publica
            WHERE b.id_plan = :plan
            ORDER BY b.orden ASC, b.id_beneficio ASC
        ');
        $benefits->execute([':plan' => $idPlan]);

        return [
            'plan' => $plan,
            'beneficios' => array_map(function (array $row): array {
                $row['id_beneficio'] = (int)$row['id_beneficio'];
                $row['id_funcion_publica'] = $row['id_funcion_publica'] === null ? null : (int)$row['id_funcion_publica'];
                $row['incluido'] = $this->bool($row['incluido'] ?? true);
                $row['orden'] = (int)$row['orden'];
                return $row;
            }, $benefits->fetchAll(PDO::FETCH_ASSOC) ?: []),
            'ofertas_por_ciclo' => $this->publicOffers($pdo, $plan),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function listAvailablePublicFeatures(PDO $pdo, int $idPlan): array
    {
        $this->getPlan($pdo, $idPlan);
        $st = $pdo->prepare('
            SELECT
                f.id_funcion_publica,
                f.codigo,
                f.titulo,
                f.descripcion,
                f.icono,
                f.codigo_capacidad,
                f.orden,
                f.activa,
                (b.id_beneficio IS NOT NULL) AS importada
            FROM admin.saas_funcion_publica f
            LEFT JOIN admin.saas_plan_beneficio b
                ON b.id_plan = :plan
               AND b.id_funcion_publica = f.id_funcion_publica
            WHERE f.activa = true
            ORDER BY f.orden ASC, f.titulo ASC, f.id_funcion_publica ASC
        ');
        $st->execute([':plan' => $idPlan]);

        return array_map([$this, 'normalizePublicFeature'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return array<string,mixed> */
    public function importPlanPublicFeatures(PDO $pdo, int $idPlan, array $body, int $actorId, string $actorEmail): array
    {
        $featureIds = $this->normalizePublicFeatureIds($body['ids_funcion_publica'] ?? null);
        $before = $this->getPlanPublicProfile($pdo, $idPlan);
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }

        try {
            $placeholders = [];
            $params = [':plan' => $idPlan];
            foreach ($featureIds as $index => $featureId) {
                $key = ':feature_' . $index;
                $placeholders[] = $key;
                $params[$key] = $featureId;
            }
            $catalog = $pdo->prepare('
                SELECT
                    f.id_funcion_publica,
                    f.codigo_capacidad,
                    f.titulo,
                    f.descripcion,
                    f.icono
                FROM admin.saas_funcion_publica f
                WHERE f.activa = true
                  AND f.id_funcion_publica IN (' . implode(', ', $placeholders) . ')
                  AND NOT EXISTS (
                      SELECT 1
                      FROM admin.saas_plan_beneficio b
                      WHERE b.id_plan = :plan
                        AND b.id_funcion_publica = f.id_funcion_publica
                  )
                ORDER BY f.orden ASC, f.titulo ASC, f.id_funcion_publica ASC
            ');
            $catalog->execute($params);
            $features = $catalog->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $known = $pdo->prepare('
                SELECT count(*)
                FROM admin.saas_funcion_publica
                WHERE activa = true
                  AND id_funcion_publica IN (' . implode(', ', $placeholders) . ')
            ');
            $known->execute(array_filter($params, static fn (string $key): bool => $key !== ':plan', ARRAY_FILTER_USE_KEY));
            if ((int)$known->fetchColumn() !== count($featureIds)) {
                throw new \InvalidArgumentException('FUNCION_PUBLICA_NO_ENCONTRADA_O_INACTIVA');
            }

            $maxOrder = $pdo->prepare('SELECT COALESCE(MAX(orden), 0) FROM admin.saas_plan_beneficio WHERE id_plan = :plan');
            $maxOrder->execute([':plan' => $idPlan]);
            $nextOrder = (int)$maxOrder->fetchColumn();
            $insert = $pdo->prepare('
                INSERT INTO admin.saas_plan_beneficio
                    (id_plan, id_funcion_publica, codigo_capacidad, titulo, descripcion, icono, incluido, orden)
                VALUES
                    (:plan, :feature, :capacidad, :titulo, :descripcion, :icono, true, :orden)
                ON CONFLICT (id_plan, id_funcion_publica)
                    WHERE id_funcion_publica IS NOT NULL
                DO NOTHING
            ');
            $imported = 0;
            foreach ($features as $feature) {
                $nextOrder += 10;
                $insert->execute([
                    ':plan' => $idPlan,
                    ':feature' => (int)$feature['id_funcion_publica'],
                    ':capacidad' => $feature['codigo_capacidad'],
                    ':titulo' => $feature['titulo'],
                    ':descripcion' => $feature['descripcion'],
                    ':icono' => $feature['icono'],
                    ':orden' => $nextOrder,
                ]);
                $imported += $insert->rowCount();
            }

            $after = $this->getPlanPublicProfile($pdo, $idPlan);
            if ($imported > 0) {
                $this->audit($pdo, $actorId, $actorEmail, 'SAAS_PLAN_PUBLIC_FEATURES_IMPORT', 'saas_plan', $idPlan, $before, $after);
            }
            if ($started) {
                $pdo->commit();
            }
            return array_merge($after, ['importadas' => $imported]);
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function savePlanPublicProfile(PDO $pdo, int $idPlan, array $body, int $actorId, string $actorEmail): array
    {
        $before = $this->getPlanPublicProfile($pdo, $idPlan);
        $title = $this->nullableLimitedText($body['landing_titulo'] ?? null, 120);
        $summary = $this->nullableLimitedText($body['landing_resumen'] ?? null, 360);
        $icon = $this->landingIcon($body['landing_icono'] ?? null);
        $label = $this->nullableLimitedText($body['landing_etiqueta'] ?? null, 80);
        $cta = $this->nullableLimitedText($body['landing_cta_texto'] ?? null, 80) ?? 'Solicitar invitacion';
        $highlighted = $this->boolParam($body['landing_destacado'] ?? false);
        $benefits = $this->normalizePublicBenefits($body['beneficios'] ?? []);
        $familyProvided = array_key_exists('familia_publica_codigo', $body);
        $familyId = $familyProvided
            ? $this->publicFamilyIdByCode($pdo, $body['familia_publica_codigo'] ?? null)
            : null;
        $offersProvided = array_key_exists('ofertas_por_ciclo', $body);
        $offers = $offersProvided ? $this->normalizePublicOffers($body['ofertas_por_ciclo']) : [];
        if ($offersProvided) {
            $this->assertOffersDoNotPromiseUnavailableFiscalNotes($pdo, $idPlan, $offers);
        }

        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }

        try {
            $this->assertPublicBenefitFeatureReferences($pdo, $benefits);
            $update = $pdo->prepare('
                UPDATE admin.saas_plan
                SET landing_titulo = :title,
                    landing_resumen = :summary,
                    landing_icono = :icon,
                    landing_destacado = CAST(:highlighted AS boolean),
                    landing_etiqueta = :label,
                    landing_cta_texto = :cta,
                    id_familia_publica = CASE
                        WHEN CAST(:family_provided AS boolean) THEN :family_id
                        ELSE id_familia_publica
                    END,
                    updated_at = now()
                WHERE id_plan = :plan
            ');
            $update->execute([
                ':plan' => $idPlan,
                ':title' => $title,
                ':summary' => $summary,
                ':icon' => $icon,
                ':highlighted' => $highlighted ? 'true' : 'false',
                ':label' => $label,
                ':cta' => $cta,
                ':family_provided' => $familyProvided ? 'true' : 'false',
                ':family_id' => $familyId,
            ]);

            $pdo->prepare('DELETE FROM admin.saas_plan_beneficio WHERE id_plan = :plan')->execute([':plan' => $idPlan]);
            $insert = $pdo->prepare('
                INSERT INTO admin.saas_plan_beneficio
                    (id_plan, id_funcion_publica, codigo_capacidad, titulo, descripcion, icono, incluido, orden)
                VALUES
                    (:plan, :funcion, :capacidad, :titulo, :descripcion, :icono, CAST(:incluido AS boolean), :orden)
            ');
            foreach ($benefits as $benefit) {
                $insert->execute([
                    ':plan' => $idPlan,
                    ':funcion' => $benefit['id_funcion_publica'],
                    ':capacidad' => $benefit['codigo_capacidad'],
                    ':titulo' => $benefit['titulo'],
                    ':descripcion' => $benefit['descripcion'],
                    ':icono' => $benefit['icono'],
                    ':incluido' => $benefit['incluido'] ? 'true' : 'false',
                    ':orden' => $benefit['orden'],
                ]);
            }

            if ($offersProvided) {
                $offerInsert = $pdo->prepare('
                    INSERT INTO admin.saas_plan_oferta_publica
                        (id_plan, ciclo, emisiones_facturacion_electronica,
                         beneficio_emisiones_titulo, beneficio_emisiones_descripcion, beneficio_emisiones_icono,
                         activa_publicamente, created_at, updated_at)
                    VALUES
                        (:plan, :ciclo, :emisiones, :beneficio_titulo, :beneficio_descripcion, :beneficio_icono,
                         CAST(:activa AS boolean), now(), now())
                    ON CONFLICT (id_plan, ciclo) DO UPDATE
                    SET emisiones_facturacion_electronica = EXCLUDED.emisiones_facturacion_electronica,
                        beneficio_emisiones_titulo = EXCLUDED.beneficio_emisiones_titulo,
                        beneficio_emisiones_descripcion = EXCLUDED.beneficio_emisiones_descripcion,
                        beneficio_emisiones_icono = EXCLUDED.beneficio_emisiones_icono,
                        activa_publicamente = EXCLUDED.activa_publicamente,
                        updated_at = now()
                ');
                foreach ($offers as $offer) {
                    $offerInsert->execute([
                        ':plan' => $idPlan,
                        ':ciclo' => $offer['ciclo'],
                        ':emisiones' => $offer['emisiones_facturacion_electronica'],
                        ':beneficio_titulo' => $offer['beneficio_emisiones']['titulo'],
                        ':beneficio_descripcion' => $offer['beneficio_emisiones']['descripcion'],
                        ':beneficio_icono' => $offer['beneficio_emisiones']['icono'],
                        ':activa' => $offer['activa_publicamente'] ? 'true' : 'false',
                    ]);
                }
            }

            $after = $this->getPlanPublicProfile($pdo, $idPlan);
            $this->audit($pdo, $actorId, $actorEmail, 'SAAS_PLAN_PUBLIC_PROFILE_SAVE', 'saas_plan', $idPlan, $before, $after);
            if ($started) {
                $pdo->commit();
            }
            return $after;
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function listPaymentChannels(PDO $pdo, bool $onlyActive = false): array
    {
        $where = $onlyActive ? 'WHERE activo = true' : '';
        $rows = $pdo->query("
            SELECT
                id_canal_pago AS id_canal,
                codigo,
                nombre,
                instrucciones AS descripcion,
                tipo,
                entidad,
                titular,
                numero_cuenta,
                activo,
                orden,
                created_at,
                updated_at
            FROM admin.saas_canal_pago
            {$where}
            ORDER BY orden ASC, id_canal_pago ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map([$this, 'normalizePaymentChannel'], $rows);
    }

    public function upsertPaymentChannel(PDO $pdo, array $body, ?int $idCanal = null): array
    {
        $codigo = $this->cleanCode($body['codigo'] ?? '');
        $nombre = $this->cleanText($body['nombre'] ?? '');
        if ($codigo === '' || $nombre === '') {
            throw new \InvalidArgumentException('CANAL_CODIGO_NOMBRE_REQUERIDOS');
        }
        $tipo = $this->paymentChannelType($body['tipo'] ?? $codigo);

        $params = [
            ':codigo' => $codigo,
            ':nombre' => $nombre,
            ':tipo' => $tipo,
            ':descripcion' => $this->nullableText($body['descripcion'] ?? null),
            ':visible_publico' => $this->boolParam($body['visible_publico'] ?? true),
            ':activo' => $this->boolParam($body['activo'] ?? true),
            ':orden' => max(0, (int)($body['orden'] ?? 100)),
        ];

        if ($idCanal !== null) {
            $params[':id_canal'] = $idCanal;
            $st = $pdo->prepare('
                UPDATE admin.saas_canal_pago
                SET codigo = :codigo,
                    nombre = :nombre,
                    tipo = :tipo,
                    instrucciones = :descripcion,
                    activo = CAST(:activo AS boolean),
                    orden = :orden,
                    updated_at = now()
                WHERE id_canal_pago = :id_canal
                RETURNING
                    id_canal_pago AS id_canal,
                    codigo,
                    nombre,
                    instrucciones AS descripcion,
                    tipo,
                    entidad,
                    titular,
                    numero_cuenta,
                    activo,
                    orden,
                    created_at,
                    updated_at
            ');
            $st->execute($params);
        } else {
            $st = $pdo->prepare('
                INSERT INTO admin.saas_canal_pago (codigo, nombre, tipo, instrucciones, activo, orden)
                VALUES (:codigo, :nombre, :tipo, :descripcion, CAST(:activo AS boolean), :orden)
                ON CONFLICT (codigo) DO UPDATE SET
                    nombre = EXCLUDED.nombre,
                    tipo = EXCLUDED.tipo,
                    instrucciones = EXCLUDED.instrucciones,
                    activo = EXCLUDED.activo,
                    orden = EXCLUDED.orden,
                    updated_at = now()
                RETURNING
                    id_canal_pago AS id_canal,
                    codigo,
                    nombre,
                    instrucciones AS descripcion,
                    tipo,
                    entidad,
                    titular,
                    numero_cuenta,
                    activo,
                    orden,
                    created_at,
                    updated_at
            ');
            $st->execute($params);
        }

        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \RuntimeException('CANAL_NO_ENCONTRADO');
        }

        return $this->normalizePaymentChannel($row);
    }

    public function getCompanySubscription(PDO $pdo, int $idEmpresa): array
    {
        $empresa = $this->getCompany($pdo, $idEmpresa);
        $subscription = $this->getSubscription($pdo, $idEmpresa);
        $payments = $this->getRecentPayments($pdo, $idEmpresa);

        return [
            'empresa' => $empresa,
            'suscripcion' => $subscription,
            'pagos_recientes' => $payments,
            'planes' => $this->listPlans($pdo, true),
            'canales_pago' => $this->listPaymentChannels($pdo, true),
            'capacidades_efectivas' => (new SaasCapabilityService())->companyCapabilities($pdo, $idEmpresa),
        ];
    }

    public function saveCompanySubscription(PDO $pdo, int $idEmpresa, array $body, int $actorId = 0, string $actorEmail = ''): array
    {
        $this->getCompany($pdo, $idEmpresa);
        $before = $this->getSubscription($pdo, $idEmpresa);

        $idPlan = (int)($body['id_plan'] ?? 0);
        $plan = $this->getPlan($pdo, $idPlan);

        $estado = strtoupper(trim((string)($body['estado'] ?? ($before['estado'] ?? 'ACTIVA'))));
        if (!in_array($estado, self::ESTADOS, true)) {
            throw new \InvalidArgumentException('ESTADO_SUSCRIPCION_INVALIDO');
        }
        $clearSuspension = array_key_exists('clear_suspension', $body)
            ? $this->bool($body['clear_suspension'])
            : in_array($estado, ['ACTIVA', 'PRUEBA'], true);

        $ciclo = strtoupper(trim((string)($body['ciclo'] ?? ($before['ciclo'] ?? 'MENSUAL'))));
        if (!in_array($ciclo, self::CICLOS, true)) {
            throw new \InvalidArgumentException('CICLO_SUSCRIPCION_INVALIDO');
        }

        $usuariosIncluidos = max(1, (int)($body['usuarios_incluidos'] ?? $plan['usuarios_incluidos']));
        $usuariosExtra = max(0, (int)($body['usuarios_extra'] ?? ($before['usuarios_extra'] ?? 0)));
        $whatsappActivo = $this->bool($body['whatsapp_activo'] ?? ($before['whatsapp_activo'] ?? $plan['whatsapp_incluido']));
        $descuento = $this->money($body['descuento_periodo'] ?? ($before['descuento_periodo'] ?? 0));
        $totals = $this->subscriptionTotals($plan, $ciclo, $usuariosExtra, $whatsappActivo, $descuento);

        $params = [
            ':id_empresa' => $idEmpresa,
            ':id_plan' => $idPlan,
            ':estado' => $estado,
            ':ciclo' => $ciclo,
            ':periodo_inicio' => $this->dateOrNull($body['periodo_inicio'] ?? ($before['periodo_inicio'] ?? null)),
            ':periodo_fin' => $this->dateOrNull($body['periodo_fin'] ?? ($before['periodo_fin'] ?? null)),
            ':proximo_pago_fecha' => $this->dateOrNull($body['proximo_pago_fecha'] ?? ($before['proximo_pago_fecha'] ?? null)),
            ':gracia_hasta' => $this->dateOrNull($body['gracia_hasta'] ?? ($before['gracia_hasta'] ?? null)),
            ':prueba_inicio' => $this->dateOrNull($body['prueba_inicio'] ?? ($before['prueba_inicio'] ?? null)),
            ':prueba_fin' => $this->dateOrNull($body['prueba_fin'] ?? ($before['prueba_fin'] ?? null)),
            ':usuarios_incluidos' => $usuariosIncluidos,
            ':usuarios_extra' => $usuariosExtra,
            ':whatsapp_activo' => $this->boolParam($whatsappActivo),
            ':valor_plan' => $totals['valor_plan'],
            ':valor_usuario_extra' => $totals['valor_usuario_extra'],
            ':valor_whatsapp' => $totals['valor_whatsapp'],
            ':descuento_periodo' => $descuento,
            ':total_periodo' => $totals['total_periodo'],
            ':notas' => $this->nullableText($body['notas'] ?? ($before['notas'] ?? null)),
            ':clear_suspension' => $this->boolParam($clearSuspension),
        ];

        $st = $pdo->prepare('
            INSERT INTO admin.saas_suscripcion (
                id_empresa, id_plan, estado, ciclo,
                periodo_inicio, periodo_fin, proximo_pago_fecha, gracia_hasta,
                prueba_inicio, prueba_fin,
                usuarios_incluidos, usuarios_extra, whatsapp_activo,
                valor_plan, valor_usuario_extra, valor_whatsapp, descuento, total_periodo,
                notas
            )
            VALUES (
                :id_empresa, :id_plan, :estado, :ciclo,
                :periodo_inicio, :periodo_fin, :proximo_pago_fecha, :gracia_hasta,
                :prueba_inicio, :prueba_fin,
                :usuarios_incluidos, :usuarios_extra, CAST(:whatsapp_activo AS boolean),
                :valor_plan, :valor_usuario_extra, :valor_whatsapp, :descuento_periodo, :total_periodo,
                :notas
            )
            ON CONFLICT (id_empresa) DO UPDATE SET
                id_plan = EXCLUDED.id_plan,
                estado = EXCLUDED.estado,
                ciclo = EXCLUDED.ciclo,
                periodo_inicio = EXCLUDED.periodo_inicio,
                periodo_fin = EXCLUDED.periodo_fin,
                proximo_pago_fecha = EXCLUDED.proximo_pago_fecha,
                gracia_hasta = EXCLUDED.gracia_hasta,
                prueba_inicio = EXCLUDED.prueba_inicio,
                prueba_fin = EXCLUDED.prueba_fin,
                usuarios_incluidos = EXCLUDED.usuarios_incluidos,
                usuarios_extra = EXCLUDED.usuarios_extra,
                whatsapp_activo = EXCLUDED.whatsapp_activo,
                valor_plan = EXCLUDED.valor_plan,
                valor_usuario_extra = EXCLUDED.valor_usuario_extra,
                valor_whatsapp = EXCLUDED.valor_whatsapp,
                descuento = EXCLUDED.descuento,
                total_periodo = EXCLUDED.total_periodo,
                notas = EXCLUDED.notas,
                suspendida_at = CASE WHEN CAST(:clear_suspension AS boolean) THEN NULL ELSE saas_suscripcion.suspendida_at END,
                suspendida_por = CASE WHEN CAST(:clear_suspension AS boolean) THEN NULL ELSE saas_suscripcion.suspendida_por END,
                suspendida_motivo = CASE WHEN CAST(:clear_suspension AS boolean) THEN NULL ELSE saas_suscripcion.suspendida_motivo END,
                updated_at = now()
        ');
        $st->execute($params);

        $materialized = (new CompanyEntitlementService())->materializePlan($pdo, $idEmpresa, $idPlan);
        $after = $this->getSubscription($pdo, $idEmpresa);
        $complementos = [];
        $complementService = new CommercialComplementService();
        if ($complementService->hasStorage($pdo)) {
            $complementos = $complementService->companyActivations($pdo, $idEmpresa);
        }
        $this->audit(
            $pdo,
            $actorId,
            $actorEmail,
            'SAAS_SUSCRIPCION_SAVE',
            'empresa',
            $idEmpresa,
            $before,
            [
                'suscripcion' => $after,
                'entitlements_materializados' => $materialized,
                'complementos_incompatibles' => array_values(array_filter(
                    $complementos,
                    static fn (array $item): bool => ($item['estado'] ?? '') === 'ACTIVO' && empty($item['compatible'])
                )),
            ]
        );

        return array_merge($after ?? [], [
            'entitlements_materializados' => $materialized,
            'complementos' => $complementos,
            'complementos_incompatibles' => array_values(array_filter(
                $complementos,
                static fn (array $item): bool => ($item['estado'] ?? '') === 'ACTIVO' && empty($item['compatible'])
            )),
        ]);
    }

    public function registerPayment(PDO $pdo, int $idEmpresa, array $body, int $actorId = 0, string $actorEmail = ''): array
    {
        $this->getCompany($pdo, $idEmpresa);
        $before = $this->getSubscription($pdo, $idEmpresa);
        $idPlan = (int)($body['id_plan'] ?? ($before['id_plan'] ?? 0));
        $plan = $this->getPlan($pdo, $idPlan);

        $ciclo = strtoupper(trim((string)($body['ciclo'] ?? ($before['ciclo'] ?? 'MENSUAL'))));
        if (!in_array($ciclo, self::CICLOS, true)) {
            throw new \InvalidArgumentException('CICLO_SUSCRIPCION_INVALIDO');
        }

        $fechaPago = $this->dateOrToday($body['fecha_pago'] ?? null);
        $periodoInicio = $this->dateOrToday($body['periodo_inicio'] ?? $fechaPago);
        $periodoFin = $this->dateOrNull($body['periodo_fin'] ?? null)
            ?: $this->periodEnd($periodoInicio, $ciclo);
        $proximoPagoFecha = $this->nextPaymentDate($periodoFin);
        $graciaHasta = $this->graceUntil($proximoPagoFecha, $ciclo, $pdo);

        $usuariosExtra = max(0, (int)($body['usuarios_extra'] ?? ($before['usuarios_extra'] ?? 0)));
        $usuariosIncluidos = max(1, (int)($body['usuarios_incluidos'] ?? ($before['usuarios_incluidos'] ?? $plan['usuarios_incluidos'])));
        $whatsappActivo = $this->bool($body['whatsapp_activo'] ?? ($before['whatsapp_activo'] ?? $plan['whatsapp_incluido']));
        $descuento = $this->money($body['descuento_periodo'] ?? 0);
        $totals = $this->subscriptionTotals($plan, $ciclo, $usuariosExtra, $whatsappActivo, $descuento);
        $valorPagado = $this->money($body['valor_pagado'] ?? $totals['total_periodo']);

        if ($valorPagado <= 0) {
            throw new \InvalidArgumentException('VALOR_PAGADO_INVALIDO');
        }

        $referencia = $this->nullableText($body['referencia'] ?? null);
        $observaciones = $this->nullableText($body['observaciones'] ?? null);
        $canal = $this->cleanCode($body['canal_pago'] ?? 'TRANSFERENCIA');
        $canalInfo = $this->resolvePaymentChannel($pdo, $canal);
        $subtotalPago = round($totals['valor_plan'] + $totals['valor_usuario_extra'] + $totals['valor_whatsapp'], 2);

        $insert = $pdo->prepare('
            INSERT INTO admin.saas_pago (
                id_empresa, id_suscripcion, id_plan, ciclo, periodo_inicio, periodo_fin,
                fecha_pago, metodo_pago, id_canal_pago, referencia,
                usuarios_extra, whatsapp_activo, subtotal, descuento, impuesto, total,
                estado, notas, registrado_por
            )
            VALUES (
                :id_empresa, :id_suscripcion, :id_plan, :ciclo, :periodo_inicio, :periodo_fin,
                :fecha_pago, :metodo_pago, :id_canal_pago, :referencia,
                :usuarios_extra, CAST(:whatsapp_activo AS boolean), :subtotal, :descuento, 0, :total,
                :estado_pago, :notas, :registrado_por
            )
            RETURNING
                *,
                total AS valor_pagado,
                metodo_pago AS canal_pago,
                notas AS observaciones
        ');
        $insert->execute([
            ':id_empresa' => $idEmpresa,
            ':id_suscripcion' => $before['id_suscripcion'] ?? null,
            ':id_plan' => $idPlan,
            ':ciclo' => $ciclo,
            ':periodo_inicio' => $periodoInicio,
            ':periodo_fin' => $periodoFin,
            ':fecha_pago' => $fechaPago,
            ':metodo_pago' => $canalInfo['metodo_pago'],
            ':id_canal_pago' => $canalInfo['id_canal_pago'],
            ':referencia' => $referencia,
            ':usuarios_extra' => $usuariosExtra,
            ':whatsapp_activo' => $this->boolParam($whatsappActivo),
            ':subtotal' => $subtotalPago,
            ':descuento' => $descuento,
            ':total' => $valorPagado,
            ':estado_pago' => 'RECIBIDO',
            ':notas' => $observaciones,
            ':registrado_por' => $actorId ?: null,
        ]);
        $payment = $insert->fetch(PDO::FETCH_ASSOC);

        $this->saveCompanySubscription($pdo, $idEmpresa, [
            'id_plan' => $idPlan,
            'estado' => 'ACTIVA',
            'ciclo' => $ciclo,
            'periodo_inicio' => $periodoInicio,
            'periodo_fin' => $periodoFin,
            'proximo_pago_fecha' => $proximoPagoFecha,
            'gracia_hasta' => $graciaHasta,
            'usuarios_incluidos' => $usuariosIncluidos,
            'usuarios_extra' => $usuariosExtra,
            'whatsapp_activo' => $whatsappActivo,
            'descuento_periodo' => $descuento,
            'clear_suspension' => true,
            'notas' => $body['notas'] ?? ($before['notas'] ?? null),
        ], $actorId, $actorEmail);

        $this->setCompanyActive($pdo, $idEmpresa, true);
        $after = $this->getSubscription($pdo, $idEmpresa);
        $this->audit($pdo, $actorId, $actorEmail, 'SAAS_PAGO_REGISTRADO', 'empresa', $idEmpresa, $before, [
            'suscripcion' => $after,
            'pago' => $payment,
        ]);

        return [
            'suscripcion' => $after,
            'pago' => $this->normalizePayment((array)$payment),
        ];
    }

    public function suspendCompany(PDO $pdo, int $idEmpresa, string $motivo, int $actorId = 0, string $actorEmail = ''): array
    {
        $this->getCompany($pdo, $idEmpresa);
        $before = $this->getSubscription($pdo, $idEmpresa);

        $this->ensureSubscriptionExists($pdo, $idEmpresa);
        $st = $pdo->prepare("
            UPDATE admin.saas_suscripcion
            SET estado = 'SUSPENDIDA',
                suspendida_at = now(),
                suspendida_por = :actor_id,
                suspendida_motivo = :motivo,
                updated_at = now()
            WHERE id_empresa = :id_empresa
        ");
        $st->execute([
            ':id_empresa' => $idEmpresa,
            ':actor_id' => $actorId ?: null,
            ':motivo' => $this->nullableText($motivo) ?: 'Suspension manual desde panel administrativo',
        ]);

        $this->setCompanyActive($pdo, $idEmpresa, false);
        $after = $this->getSubscription($pdo, $idEmpresa);
        $this->audit($pdo, $actorId, $actorEmail, 'SAAS_EMPRESA_SUSPENDIDA', 'empresa', $idEmpresa, $before, $after);

        return $after;
    }

    public function reactivateCompany(PDO $pdo, int $idEmpresa, int $actorId = 0, string $actorEmail = ''): array
    {
        $this->getCompany($pdo, $idEmpresa);
        $before = $this->getSubscription($pdo, $idEmpresa);

        $this->ensureSubscriptionExists($pdo, $idEmpresa);
        $st = $pdo->prepare("
            UPDATE admin.saas_suscripcion
            SET estado = CASE
                    WHEN proximo_pago_fecha IS NOT NULL AND proximo_pago_fecha < CURRENT_DATE THEN 'VENCIDA'
                    ELSE 'ACTIVA'
                END,
                suspendida_at = NULL,
                suspendida_por = NULL,
                suspendida_motivo = NULL,
                updated_at = now()
            WHERE id_empresa = :id_empresa
        ");
        $st->execute([':id_empresa' => $idEmpresa]);

        $this->setCompanyActive($pdo, $idEmpresa, true);
        $after = $this->getSubscription($pdo, $idEmpresa);
        $this->audit($pdo, $actorId, $actorEmail, 'SAAS_EMPRESA_REACTIVADA', 'empresa', $idEmpresa, $before, $after);

        return $after;
    }

    public function extendTrial(PDO $pdo, int $idEmpresa, array $body, int $actorId = 0, string $actorEmail = ''): array
    {
        $this->getCompany($pdo, $idEmpresa);
        $before = $this->getSubscription($pdo, $idEmpresa);
        $this->ensureSubscriptionExists($pdo, $idEmpresa);

        $days = max(1, min(90, (int)($body['dias'] ?? 2)));
        $from = $this->dateOrToday($body['desde'] ?? null);
        $until = (new DateTimeImmutable($from))->add(new DateInterval('P' . $days . 'D'))->format('Y-m-d');

        $st = $pdo->prepare("
            UPDATE admin.saas_suscripcion
            SET estado = 'PRUEBA',
                prueba_inicio = :desde,
                prueba_fin = :hasta,
                proximo_pago_fecha = :hasta,
                gracia_hasta = NULL,
                suspendida_at = NULL,
                suspendida_por = NULL,
                suspendida_motivo = NULL,
                updated_at = now()
            WHERE id_empresa = :id_empresa
        ");
        $st->execute([
            ':id_empresa' => $idEmpresa,
            ':desde' => $from,
            ':hasta' => $until,
        ]);

        $this->setCompanyActive($pdo, $idEmpresa, true);
        $after = $this->getSubscription($pdo, $idEmpresa);
        $this->audit($pdo, $actorId, $actorEmail, 'SAAS_PRUEBA_EXTENDIDA', 'empresa', $idEmpresa, $before, $after);

        return $after;
    }

    private function getCompany(PDO $pdo, int $idEmpresa): array
    {
        $st = $pdo->prepare('
            SELECT
                e.id_empresa, e.nombre, e.codigo, e.nit, e.estado,
                e.tipo_negocio, e.created_at, e.updated_at,
                t.db_name, t.db_user, t.estado AS tenant_estado
            FROM pos_saas.empresa e
            LEFT JOIN admin.tenant_database t ON t.id_empresa = e.id_empresa
            WHERE e.id_empresa = :id
            LIMIT 1
        ');
        $st->execute([':id' => $idEmpresa]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \RuntimeException('EMPRESA_NO_ENCONTRADA');
        }
        return $row;
    }

    private function getSubscription(PDO $pdo, int $idEmpresa): ?array
    {
        $st = $pdo->prepare('
            SELECT
                v.*,
                s.id_plan,
                s.prueba_inicio, s.prueba_fin, s.periodo_inicio, s.periodo_fin,
                s.gracia_hasta, s.usuarios_incluidos, s.usuarios_extra,
                s.whatsapp_activo, s.valor_plan, s.valor_usuario_extra,
                s.valor_whatsapp, s.descuento AS descuento_periodo, s.total_periodo,
                s.suspendida_at AS suspendida_en, s.suspendida_motivo, s.notas
            FROM admin.v_saas_empresa_estado v
            LEFT JOIN admin.saas_suscripcion s ON s.id_empresa = v.id_empresa
            WHERE v.id_empresa = :id
            LIMIT 1
        ');
        $st->execute([':id' => $idEmpresa]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->normalizeSubscription($row) : null;
    }

    private function getRecentPayments(PDO $pdo, int $idEmpresa): array
    {
        $st = $pdo->prepare('
            SELECT
                p.*,
                p.total AS valor_pagado,
                COALESCE(c.codigo, p.metodo_pago) AS canal_pago,
                p.notas AS observaciones,
                pl.codigo AS plan_codigo,
                pl.nombre AS plan_nombre
            FROM admin.saas_pago p
            LEFT JOIN admin.saas_plan pl ON pl.id_plan = p.id_plan
            LEFT JOIN admin.saas_canal_pago c ON c.id_canal_pago = p.id_canal_pago
            WHERE p.id_empresa = :id
            ORDER BY p.fecha_pago DESC, p.id_pago DESC
            LIMIT 20
        ');
        $st->execute([':id' => $idEmpresa]);
        return array_map([$this, 'normalizePayment'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    private function getPlan(PDO $pdo, int $idPlan): array
    {
        if ($idPlan <= 0) {
            throw new \InvalidArgumentException('PLAN_REQUERIDO');
        }

        $st = $pdo->prepare('
            SELECT p.*,
                   f.codigo AS familia_publica_codigo,
                   f.nombre AS familia_publica_nombre,
                   f.descripcion AS familia_publica_descripcion,
                   f.orden AS familia_publica_orden,
                   f.activa AS familia_publica_activa
            FROM admin.saas_plan p
            LEFT JOIN admin.saas_plan_familia_publica f ON f.id_familia_publica = p.id_familia_publica
            WHERE p.id_plan = :id
            LIMIT 1
        ');
        $st->execute([':id' => $idPlan]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \RuntimeException('PLAN_NO_ENCONTRADO');
        }

        return $this->normalizePlan($row);
    }

    private function ensureSubscriptionExists(PDO $pdo, int $idEmpresa): void
    {
        $st = $pdo->prepare('SELECT 1 FROM admin.saas_suscripcion WHERE id_empresa = :id LIMIT 1');
        $st->execute([':id' => $idEmpresa]);
        if (!$st->fetchColumn()) {
            throw new \RuntimeException('SUSCRIPCION_NO_ENCONTRADA');
        }
    }

    private function setCompanyActive(PDO $pdo, int $idEmpresa, bool $active): void
    {
        $estado = $active ? 1 : 0;
        $st = $pdo->prepare('
            UPDATE pos_saas.empresa
            SET estado = :estado, updated_at = now()
            WHERE id_empresa = :id
        ');
        $st->execute([':estado' => $estado, ':id' => $idEmpresa]);

        if ($this->tableExists($pdo, 'admin.tenant_database')) {
            $tenantEstado = $active ? 'ACTIVE' : 'SUSPENDED';
            $tenant = $pdo->prepare('
                UPDATE admin.tenant_database
                SET estado = :estado, updated_at = now()
                WHERE id_empresa = :id
            ');
            $tenant->execute([':estado' => $tenantEstado, ':id' => $idEmpresa]);
        }
    }

    private function subscriptionTotals(array $plan, string $ciclo, int $usuariosExtra, bool $whatsappActivo, float $descuento): array
    {
        $isAnnual = $ciclo === 'ANUAL';
        $valorPlan = (float)$plan[$isAnnual ? 'precio_anual' : 'precio_mensual'];
        $valorUsuarioExtra = $usuariosExtra * (float)$plan[$isAnnual ? 'precio_usuario_extra_anual' : 'precio_usuario_extra_mensual'];
        $valorWhatsapp = 0.0;
        if ($whatsappActivo && !$this->bool($plan['whatsapp_incluido'] ?? false)) {
            $valorWhatsapp = (float)$plan[$isAnnual ? 'precio_whatsapp_anual' : 'precio_whatsapp_mensual'];
        }

        return [
            'valor_plan' => round($valorPlan, 2),
            'valor_usuario_extra' => round($valorUsuarioExtra, 2),
            'valor_whatsapp' => round($valorWhatsapp, 2),
            'total_periodo' => round(max(0, $valorPlan + $valorUsuarioExtra + $valorWhatsapp - $descuento), 2),
        ];
    }

    private function periodEnd(string $periodoInicio, string $ciclo): string
    {
        $start = new DateTimeImmutable($periodoInicio);
        $end = $ciclo === 'ANUAL'
            ? $start->add(new DateInterval('P1Y'))->sub(new DateInterval('P1D'))
            : $start->add(new DateInterval('P1M'))->sub(new DateInterval('P1D'));

        return $end->format('Y-m-d');
    }

    private function nextPaymentDate(string $periodoFin): string
    {
        return (new DateTimeImmutable($periodoFin))
            ->add(new DateInterval('P1D'))
            ->format('Y-m-d');
    }

    private function graceUntil(string $periodoFin, string $ciclo, PDO $pdo): string
    {
        $key = $ciclo === 'ANUAL' ? 'GRACIA_ANUAL_DIAS' : 'GRACIA_MENSUAL_DIAS';
        $days = $this->configInt($pdo, $key, $ciclo === 'ANUAL' ? 10 : 7);
        return (new DateTimeImmutable($periodoFin))
            ->add(new DateInterval('P' . max(0, $days) . 'D'))
            ->format('Y-m-d');
    }

    private function configInt(PDO $pdo, string $clave, int $default): int
    {
        $st = $pdo->prepare('SELECT valor FROM admin.saas_configuracion WHERE clave = :clave LIMIT 1');
        $st->execute([':clave' => $clave]);
        $value = $st->fetchColumn();
        return $value === false ? $default : (int)$value;
    }

    private function audit(PDO $pdo, int $actorId, string $actorEmail, string $action, string $targetType, int $targetId, mixed $before, mixed $after): void
    {
        if (!$this->tableExists($pdo, 'admin.audit_log')) {
            return;
        }

        $st = $pdo->prepare('
            INSERT INTO admin.audit_log (
                actor_id, actor_email, action, target_type, target_id, before, after, ip, user_agent
            )
            VALUES (
                :actor_id, :actor_email, :action, :target_type, :target_id,
                :before::jsonb, :after::jsonb, :ip, :user_agent
            )
        ');
        $st->execute([
            ':actor_id' => $actorId ?: null,
            ':actor_email' => $actorEmail ?: null,
            ':action' => $action,
            ':target_type' => $targetType,
            ':target_id' => $targetId,
            ':before' => json_encode($before, JSON_UNESCAPED_UNICODE),
            ':after' => json_encode($after, JSON_UNESCAPED_UNICODE),
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ]);
    }

    private function ensureCoreBasePermissions(PDO $pdo, int $idPlan): void
    {
        if ($idPlan <= 0 || !$this->tableExists($pdo, 'admin.saas_plan_permiso')) {
            return;
        }

        $params = [':plan' => $idPlan];
        $codePlaceholders = [];
        foreach (self::CORE_BASE_PERMISSION_CODES as $index => $code) {
            $key = ':code' . $index;
            $codePlaceholders[] = $key;
            $params[$key] = $code;
        }

        $stmt = $pdo->prepare('
            INSERT INTO admin.saas_plan_permiso (id_plan, id_permiso, enabled, created_at, updated_at)
            SELECT :plan, p.id_permiso, true, now(), now()
            FROM pos_saas.permiso p
            WHERE p.codigo IN (' . implode(', ', $codePlaceholders) . ')
            ON CONFLICT (id_plan, id_permiso) DO UPDATE
            SET enabled = true,
                updated_at = now()
        ');
        $stmt->execute($params);
    }

    private function tableExists(PDO $pdo, string $qualifiedName): bool
    {
        $st = $pdo->prepare('SELECT to_regclass(:name) IS NOT NULL');
        $st->execute([':name' => $qualifiedName]);
        return (bool)$st->fetchColumn();
    }

    private function normalizePlan(array $row): array
    {
        foreach ([
            'precio_mensual', 'precio_anual',
            'precio_usuario_extra_mensual', 'precio_usuario_extra_anual',
            'precio_whatsapp_mensual', 'precio_whatsapp_anual',
        ] as $key) {
            $row[$key] = (float)($row[$key] ?? 0);
        }
        $row['id_plan'] = (int)$row['id_plan'];
        $row['usuarios_incluidos'] = (int)$row['usuarios_incluidos'];
        $row['orden'] = (int)$row['orden'];
        $row['whatsapp_incluido'] = $this->bool($row['whatsapp_incluido'] ?? false);
        $row['visible_publico'] = $this->bool($row['visible_publico'] ?? true);
        $row['activo'] = $this->bool($row['activo'] ?? false);
        $row['landing_destacado'] = $this->bool($row['landing_destacado'] ?? false);
        $row['familia_publica'] = $this->publicFamilyFromPlanRow($row);
        return $row;
    }

    /** @return array<string,mixed> */
    private function publicFamilyFromPlanRow(array $row): array
    {
        if (($row['familia_publica_codigo'] ?? null) === null || trim((string)$row['familia_publica_codigo']) === '') {
            return self::FALLBACK_PUBLIC_FAMILY;
        }
        return [
            'codigo' => (string)$row['familia_publica_codigo'],
            'nombre' => (string)($row['familia_publica_nombre'] ?? $row['familia_publica_codigo']),
            'descripcion' => $row['familia_publica_descripcion'] === null ? null : (string)$row['familia_publica_descripcion'],
            'orden' => (int)($row['familia_publica_orden'] ?? 999999),
            'activa' => $this->bool($row['familia_publica_activa'] ?? false),
            'respaldo' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function normalizePublicFamily(array $row): array
    {
        return [
            'id_familia_publica' => (int)$row['id_familia_publica'],
            'codigo' => (string)$row['codigo'],
            'nombre' => (string)$row['nombre'],
            'descripcion' => $row['descripcion'] === null ? null : (string)$row['descripcion'],
            'orden' => (int)$row['orden'],
            'activa' => $this->bool($row['activa'] ?? false),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    private function publicFamilyIdByCode(PDO $pdo, mixed $value): ?int
    {
        $code = $this->cleanCode($value ?? '');
        if ($code === '') return null;
        $st = $pdo->prepare('SELECT id_familia_publica FROM admin.saas_plan_familia_publica WHERE codigo = :codigo LIMIT 1');
        $st->execute([':codigo' => $code]);
        $id = $st->fetchColumn();
        if ($id === false) {
            throw new \InvalidArgumentException('FAMILIA_PUBLICA_NO_ENCONTRADA');
        }
        return (int)$id;
    }

    /** @param array<string,mixed> $plan @return array{MENSUAL:array<string,mixed>,ANUAL:array<string,mixed>} */
    private function publicOffers(PDO $pdo, array $plan): array
    {
        $st = $pdo->prepare('
            SELECT ciclo, emisiones_facturacion_electronica,
                   beneficio_emisiones_titulo, beneficio_emisiones_descripcion, beneficio_emisiones_icono,
                   activa_publicamente
            FROM admin.saas_plan_oferta_publica
            WHERE id_plan = :plan
        ');
        $st->execute([':plan' => (int)$plan['id_plan']]);
        $stored = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $stored[(string)$row['ciclo']] = $row;
        }
        $offers = [];
        foreach (self::PUBLIC_OFFER_CYCLES as $cycle) {
            $prices = self::publicOfferPrices(
                (float)$plan['precio_mensual'],
                (float)$plan['precio_anual'],
                $cycle
            );
            $row = $stored[$cycle] ?? [];
            $offers[$cycle] = [
                'ciclo' => $cycle,
                'precio_cobrado' => $prices['precio_cobrado'],
                'precio_equivalente_mensual' => $prices['precio_equivalente_mensual'],
                'emisiones_facturacion_electronica' => array_key_exists('emisiones_facturacion_electronica', $row) && $row['emisiones_facturacion_electronica'] !== null
                    ? (int)$row['emisiones_facturacion_electronica']
                    : null,
                'beneficio_emisiones' => [
                    'titulo' => $row['beneficio_emisiones_titulo'] ?? null,
                    'descripcion' => $row['beneficio_emisiones_descripcion'] ?? null,
                    'icono' => $row['beneficio_emisiones_icono'] ?? null,
                ],
                'activa_publicamente' => array_key_exists('activa_publicamente', $row)
                    ? $this->bool($row['activa_publicamente'])
                    : true,
            ];
        }
        return $offers;
    }

    /** @return array{precio_cobrado:float,precio_equivalente_mensual:float} */
    public static function publicOfferPrices(float $monthlyPrice, float $annualPrice, string $cycle): array
    {
        if (!in_array($cycle, self::PUBLIC_OFFER_CYCLES, true)) {
            throw new \InvalidArgumentException('OFERTA_PUBLICA_CICLO_INVALIDO');
        }
        $charged = $cycle === 'ANUAL' ? $annualPrice : $monthlyPrice;
        return [
            'precio_cobrado' => round($charged, 2),
            'precio_equivalente_mensual' => round($cycle === 'ANUAL' ? $charged / 12 : $charged, 2),
        ];
    }

    private function normalizePaymentChannel(array $row): array
    {
        if (!array_key_exists('id_canal', $row) && array_key_exists('id_canal_pago', $row)) {
            $row['id_canal'] = $row['id_canal_pago'];
        }
        if (!array_key_exists('descripcion', $row) && array_key_exists('instrucciones', $row)) {
            $row['descripcion'] = $row['instrucciones'];
        }
        $row['id_canal'] = (int)$row['id_canal'];
        $row['orden'] = (int)$row['orden'];
        $row['activo'] = $this->bool($row['activo'] ?? false);
        return $row;
    }

    private function normalizeSubscription(array $row): array
    {
        foreach ([
            'id_empresa', 'id_suscripcion', 'id_plan', 'usuarios_incluidos',
            'usuarios_extra', 'dias_para_vencer', 'dias_para_pago', 'dias_gracia_restantes',
            'empresa_estado',
        ] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int)$row[$key];
            }
        }
        foreach ([
            'valor_plan', 'valor_usuario_extra', 'valor_whatsapp',
            'descuento_periodo', 'total_periodo', 'ultimo_pago_total',
        ] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (float)$row[$key];
            }
        }
        foreach (['whatsapp_activo', 'whatsapp_incluido', 'en_gracia'] as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = $this->bool($row[$key] ?? false);
            }
        }
        return $row;
    }

    private function normalizePayment(array $row): array
    {
        foreach (['id_pago', 'id_empresa', 'id_suscripcion', 'id_plan', 'id_canal_pago', 'registrado_por'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int)$row[$key];
            }
        }
        if (!array_key_exists('valor_pagado', $row) && array_key_exists('total', $row)) {
            $row['valor_pagado'] = $row['total'];
        }
        if (!array_key_exists('canal_pago', $row) && array_key_exists('metodo_pago', $row)) {
            $row['canal_pago'] = $row['metodo_pago'];
        }
        if (!array_key_exists('observaciones', $row) && array_key_exists('notas', $row)) {
            $row['observaciones'] = $row['notas'];
        }
        if (array_key_exists('valor_pagado', $row)) {
            $row['valor_pagado'] = (float)$row['valor_pagado'];
        }
        foreach (['subtotal', 'descuento', 'impuesto', 'total'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (float)$row[$key];
            }
        }
        return $row;
    }

    private function resolvePaymentChannel(PDO $pdo, string $codigo): array
    {
        $codigo = $this->cleanCode($codigo) ?: 'TRANSFERENCIA';
        $st = $pdo->prepare('
            SELECT id_canal_pago, codigo, tipo
            FROM admin.saas_canal_pago
            WHERE codigo = :codigo
            LIMIT 1
        ');
        $st->execute([':codigo' => $codigo]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            return [
                'id_canal_pago' => (int)$row['id_canal_pago'],
                'metodo_pago' => $this->paymentMethodFromChannel((string)$row['codigo'], (string)$row['tipo']),
            ];
        }

        return [
            'id_canal_pago' => null,
            'metodo_pago' => $this->paymentMethodFromChannel($codigo, $codigo),
        ];
    }

    private function paymentMethodFromChannel(string $codigo, string $tipo = ''): string
    {
        $codigo = $this->cleanCode($codigo);
        $allowed = ['EFECTIVO', 'TRANSFERENCIA', 'TARJETA', 'NEQUI', 'DAVIPLATA', 'PSE', 'OTRO'];
        if (in_array($codigo, $allowed, true)) {
            return $codigo;
        }

        $tipo = $this->paymentChannelType($tipo ?: $codigo);
        if ($tipo === 'BANCO') {
            return 'TRANSFERENCIA';
        }

        return in_array($tipo, $allowed, true) ? $tipo : 'OTRO';
    }

    private function paymentChannelType(mixed $value): string
    {
        $type = $this->cleanCode($value);
        if ($type === 'TRANSFERENCIA') {
            return 'BANCO';
        }

        $allowed = ['EFECTIVO', 'BANCO', 'NEQUI', 'DAVIPLATA', 'PSE', 'TARJETA', 'OTRO'];
        return in_array($type, $allowed, true) ? $type : 'OTRO';
    }

    private function cleanCode(mixed $value): string
    {
        $code = strtoupper(trim((string)$value));
        return preg_replace('/[^A-Z0-9_]/', '', $code) ?? '';
    }

    private function cleanText(mixed $value): string
    {
        return trim((string)$value);
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string)($value ?? ''));
        return $text === '' ? null : $text;
    }

    private function nullableLimitedText(mixed $value, int $maxLength): ?string
    {
        $text = $this->nullableText($value);
        if ($text !== null && mb_strlen($text) > $maxLength) {
            throw new \InvalidArgumentException('TEXTO_PUBLICO_DEMASIADO_LARGO');
        }
        return $text;
    }

    private function landingIcon(mixed $value): string
    {
        $icon = trim((string)($value ?? ''));
        if ($icon === '') {
            return 'storefront';
        }
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $icon)) {
            throw new \InvalidArgumentException('ICONO_PUBLICO_INVALIDO');
        }
        return $icon;
    }

    /** @return list<array{ciclo:string,emisiones_facturacion_electronica:?int,beneficio_emisiones:array{titulo:?string,descripcion:?string,icono:?string},activa_publicamente:bool}> */
    private function normalizePublicOffers(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException('OFERTAS_PUBLICAS_INVALIDAS');
        }
        $offers = [];
        foreach (self::PUBLIC_OFFER_CYCLES as $cycle) {
            $raw = $value[$cycle] ?? null;
            if (!is_array($raw)) {
                throw new \InvalidArgumentException('OFERTA_PUBLICA_CICLO_REQUERIDA');
            }
            $emissions = $raw['emisiones_facturacion_electronica'] ?? null;
            if ($emissions === '' || $emissions === null) {
                $emissions = null;
            } else {
                $emissions = filter_var($emissions, FILTER_VALIDATE_INT);
                if ($emissions === false || (int)$emissions < 0) {
                    throw new \InvalidArgumentException('OFERTA_PUBLICA_EMISIONES_INVALIDAS');
                }
                $emissions = (int)$emissions;
            }
            $benefit = $raw['beneficio_emisiones'] ?? null;
            if ($benefit !== null && !is_array($benefit)) {
                throw new \InvalidArgumentException('OFERTA_PUBLICA_BENEFICIO_INVALIDO');
            }
            $benefit ??= [];
            $title = $this->nullableLimitedText($benefit['titulo'] ?? null, 120);
            $description = $this->nullableLimitedText($benefit['descripcion'] ?? null, 280);
            $iconRaw = $this->nullableText($benefit['icono'] ?? null);
            $offers[] = [
                'ciclo' => $cycle,
                'emisiones_facturacion_electronica' => $emissions,
                'beneficio_emisiones' => [
                    'titulo' => $title,
                    'descripcion' => $description,
                    'icono' => $iconRaw === null ? null : $this->landingIcon($iconRaw),
                ],
                'activa_publicamente' => $this->bool($raw['activa_publicamente'] ?? true),
            ];
        }
        return $offers;
    }

    /** @param list<array{ciclo:string,emisiones_facturacion_electronica:?int,beneficio_emisiones:array{titulo:?string,descripcion:?string,icono:?string},activa_publicamente:bool}> $offers */
    private function assertOffersDoNotPromiseUnavailableFiscalNotes(PDO $pdo, int $idPlan, array $offers): void
    {
        $copy = '';
        foreach ($offers as $offer) {
            $copy .= ' ' . (string)$offer['beneficio_emisiones']['titulo'];
            $copy .= ' ' . (string)$offer['beneficio_emisiones']['descripcion'];
        }
        if (!$this->mentionsFiscalNotes($copy)) return;

        $st = $pdo->prepare('
            SELECT EXISTS (
                SELECT 1
                FROM admin.saas_plan_capacidad
                WHERE id_plan = :plan
                  AND codigo_capacidad = :code
                  AND incluida = true
            )
        ');
        $st->execute([':plan' => $idPlan, ':code' => 'NOTAS_FISCALES']);
        if (!$this->bool($st->fetchColumn())) {
            throw new \InvalidArgumentException('OFERTA_PUBLICA_NOTAS_FISCALES_NO_INCLUIDAS');
        }
    }

    private function mentionsFiscalNotes(string $copy): bool
    {
        $normalized = mb_strtolower(strtr($copy, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u',
        ]));
        foreach (['nota fiscal', 'notas fiscales', 'nota credito', 'notas credito', 'nota debito', 'notas debito'] as $term) {
            if (str_contains($normalized, $term)) return true;
        }
        return false;
    }

    /** @return list<array{id_funcion_publica:?int,codigo_capacidad:?string,titulo:string,descripcion:?string,icono:string,incluido:bool,orden:int}> */
    private function normalizePublicBenefits(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException('BENEFICIOS_PUBLICOS_INVALIDOS');
        }
        if (count($value) > 24) {
            throw new \InvalidArgumentException('DEMASIADOS_BENEFICIOS_PUBLICOS');
        }

        $benefits = [];
        $featureIds = [];
        foreach ($value as $index => $raw) {
            if (!is_array($raw)) {
                throw new \InvalidArgumentException('BENEFICIO_PUBLICO_INVALIDO');
            }
            $title = $this->nullableLimitedText($raw['titulo'] ?? null, 120);
            if ($title === null) {
                throw new \InvalidArgumentException('BENEFICIO_PUBLICO_TITULO_REQUERIDO');
            }
            $code = $this->nullableText($raw['codigo_capacidad'] ?? null);
            if ($code !== null) {
                $code = $this->cleanCode($code);
                if ($code === '') {
                    throw new \InvalidArgumentException('BENEFICIO_CAPACIDAD_INVALIDA');
                }
            }
            $featureId = $raw['id_funcion_publica'] ?? null;
            if ($featureId !== null && (!is_numeric($featureId) || (int)$featureId <= 0)) {
                throw new \InvalidArgumentException('BENEFICIO_PUBLICO_FUNCION_INVALIDA');
            }
            $featureId = $featureId === null ? null : (int)$featureId;
            if ($featureId !== null && isset($featureIds[$featureId])) {
                throw new \InvalidArgumentException('BENEFICIO_PUBLICO_FUNCION_DUPLICADA');
            }
            if ($featureId !== null) {
                $featureIds[$featureId] = true;
            }
            $benefits[] = [
                'id_funcion_publica' => $featureId,
                'codigo_capacidad' => $code,
                'titulo' => $title,
                'descripcion' => $this->nullableLimitedText($raw['descripcion'] ?? null, 280),
                'icono' => $this->landingIcon($raw['icono'] ?? null),
                'incluido' => $this->bool($raw['incluido'] ?? true),
                'orden' => max(0, (int)($raw['orden'] ?? ($index + 1) * 10)),
            ];
        }
        return $benefits;
    }

    /** @return list<int> */
    private function normalizePublicFeatureIds(mixed $value): array
    {
        if (!is_array($value) || $value === [] || count($value) > 24) {
            throw new \InvalidArgumentException('FUNCIONES_PUBLICAS_INVALIDAS');
        }
        $ids = [];
        foreach ($value as $raw) {
            if (!is_numeric($raw) || (int)$raw <= 0) {
                throw new \InvalidArgumentException('FUNCION_PUBLICA_INVALIDA');
            }
            $ids[(int)$raw] = true;
        }
        return array_keys($ids);
    }

    /** @param list<array{id_funcion_publica:?int}> $benefits */
    private function assertPublicBenefitFeatureReferences(PDO $pdo, array $benefits): void
    {
        $featureIds = array_values(array_unique(array_filter(array_map(
            static fn (array $benefit): ?int => $benefit['id_funcion_publica'],
            $benefits
        ), static fn (?int $id): bool => $id !== null)));
        if ($featureIds === []) {
            return;
        }
        $placeholders = [];
        $params = [];
        foreach ($featureIds as $index => $featureId) {
            $key = ':feature_' . $index;
            $placeholders[] = $key;
            $params[$key] = $featureId;
        }
        $st = $pdo->prepare('
            SELECT count(*)
            FROM admin.saas_funcion_publica
            WHERE id_funcion_publica IN (' . implode(', ', $placeholders) . ')
        ');
        $st->execute($params);
        if ((int)$st->fetchColumn() !== count($featureIds)) {
            throw new \InvalidArgumentException('BENEFICIO_PUBLICO_FUNCION_NO_ENCONTRADA');
        }
    }

    /** @return array<string,mixed> */
    private function normalizePublicFeature(array $row): array
    {
        return [
            'id_funcion_publica' => (int)$row['id_funcion_publica'],
            'codigo' => (string)$row['codigo'],
            'titulo' => (string)$row['titulo'],
            'descripcion' => $row['descripcion'] === null ? null : (string)$row['descripcion'],
            'icono' => (string)$row['icono'],
            'codigo_capacidad' => $row['codigo_capacidad'] === null ? null : (string)$row['codigo_capacidad'],
            'orden' => (int)$row['orden'],
            'activa' => $this->bool($row['activa'] ?? false),
            'importada' => $this->bool($row['importada'] ?? false),
        ];
    }

    private function money(mixed $value): float
    {
        if (is_string($value)) {
            $value = trim(str_replace(['$', ' '], '', $value));
            if (str_contains($value, ',') && str_contains($value, '.')) {
                $value = str_replace('.', '', $value);
                $value = str_replace(',', '.', $value);
            } elseif (str_contains($value, ',')) {
                $value = str_replace(',', '.', $value);
            }
        }
        $number = (float)$value;
        if (!is_finite($number)) {
            return 0.0;
        }
        return round($number, 2);
    }

    private function dateOrNull(mixed $value): ?string
    {
        $text = trim((string)($value ?? ''));
        if ($text === '') {
            return null;
        }
        return (new DateTimeImmutable($text))->format('Y-m-d');
    }

    private function dateOrToday(mixed $value): string
    {
        return $this->dateOrNull($value)
            ?: (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d');
    }

    private function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        $text = strtolower(trim((string)$value));
        return in_array($text, ['1', 't', 'true', 'yes', 'si', 'on'], true);
    }

    private function boolParam(mixed $value): string
    {
        return $this->bool($value) ? 'true' : 'false';
    }
}


