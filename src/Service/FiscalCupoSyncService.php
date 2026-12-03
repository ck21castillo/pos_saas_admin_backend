<?php

declare(strict_types=1);

namespace PosAdmin\Service;

use PDO;

/** Persiste exclusivamente el espejo de Laravel; nunca asigna ni consume cuotas. */
final class FiscalCupoSyncService
{
    private const ADVISORY_LOCK_NAMESPACE = 74251;
    private const ADVISORY_LOCK_BAG = 1;

    public function __construct(
        private readonly FiscalCupoCapacityService $capacity = new FiscalCupoCapacityService(),
        private readonly FiscalCupoConciliationLeaseService $lease = new FiscalCupoConciliationLeaseService(),
    )
    {
    }

    /**
     * @param array{cupos_disponibles:int,compras:list<array<string,mixed>>,pages:int,response_hash:string,observado_en?:string} $snapshot
     * @return array<string,mixed>
     */
    public function apply(PDO $pdo, array $snapshot, string $leaseToken, int $actorId = 0, string $actorEmail = ''): array
    {
        $this->capacity->assertStorage($pdo);
        $startedTransaction = !$pdo->inTransaction();
        if ($startedTransaction) $pdo->beginTransaction();
        try {
            $this->lease->assertHeld($pdo, $leaseToken);
            $this->lock($pdo);
            $hash = (string)$snapshot['response_hash'];
            $observedAt = $this->observedAt($snapshot);
            $previous = $this->capacity->latestSuccessfulSync($pdo, true);
            $reconciliation = $this->reconciliationForSnapshot($pdo, $previous, (int)$snapshot['cupos_disponibles'], $observedAt);
            // Every external read is an anchor. The previous fingerprint only
            // identified equal payloads and could not safely represent time.
            $fingerprint = 'EXITOSA:' . hash('sha256', $hash . '|' . $observedAt);
            $summary = [
                'pages' => (int)$snapshot['pages'],
                'compras' => count($snapshot['compras']),
                'cupos_disponibles' => (int)$snapshot['cupos_disponibles'],
                'saldo_anterior' => $previous['cupos_disponibles'] ?? null,
                'delta_remoto_esperado' => $reconciliation['expected_delta'],
                'estado_conciliacion' => $reconciliation['estado'],
            ];
            $idSync = $this->insertSuccess(
                $pdo,
                $fingerprint,
                $hash,
                (int)$snapshot['cupos_disponibles'],
                $summary,
                $observedAt,
                $reconciliation['estado'],
                $reconciliation['motivo'],
            );
            if ($reconciliation['estado'] === 'VIGENTE') {
                $this->markRemoteEffectsReconciled($pdo, $idSync, $observedAt);
            }

            $changedPackages = 0;
            foreach ($snapshot['compras'] as $purchase) {
                $changedPackages += $this->upsertPurchase($pdo, $purchase, $idSync);
            }
            $changed = $previous === null
                || (int)$previous['cupos_disponibles'] !== (int)$snapshot['cupos_disponibles']
                || $changedPackages > 0
                || $reconciliation['estado'] !== 'VIGENTE';
            if ($changed) {
                $this->audit($pdo, $actorId, $actorEmail, 'FISCAL_LARAVEL_CUPOS_SYNC', 'fiscal_laravel_sincronizacion', $idSync, null, [
                    'cupos_disponibles' => (int)$snapshot['cupos_disponibles'],
                    'compras_recibidas' => count($snapshot['compras']),
                    'compras_actualizadas' => $changedPackages,
                    'response_hash' => $hash,
                    'estado_conciliacion' => $reconciliation['estado'],
                ]);
            }
            if ($startedTransaction) $pdo->commit();

            return [
                'id_sincronizacion' => $idSync,
                'estado' => $changed ? 'ACTUALIZADO' : 'SIN_CAMBIOS',
                'cupos_disponibles' => (int)$snapshot['cupos_disponibles'],
                'compras_recibidas' => count($snapshot['compras']),
                'compras_actualizadas' => $changedPackages,
                'estado_conciliacion' => $reconciliation['estado'],
            ];
        } catch (\Throwable $e) {
            if ($startedTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Compara una lectura externa con el ultimo espejo exitoso sin escribir.
     *
     * @param array{cupos_disponibles:int,compras:list<array<string,mixed>>,pages:int,response_hash:string,observado_en?:string} $snapshot
     * @return array<string,mixed>
     */
    public function preview(PDO $pdo, array $snapshot): array
    {
        $this->capacity->assertStorage($pdo);
        $latest = $this->capacity->latestSuccessfulSync($pdo);
        $same = $latest !== null && hash_equals((string)$latest['response_hash'], (string)$snapshot['response_hash']);
        return [
            'estado' => $same ? 'SIN_CAMBIOS' : 'CAMBIOS_DETECTADOS',
            'cupos_disponibles' => (int)$snapshot['cupos_disponibles'],
            'compras_recibidas' => count($snapshot['compras']),
            'pages' => (int)$snapshot['pages'],
            'response_hash' => (string)$snapshot['response_hash'],
            'ultimo_saldo_confirmado' => $latest === null ? null : (int)$latest['cupos_disponibles'],
        ];
    }

    /** @return array<string,mixed> */
    public function recordFailure(PDO $pdo, FiscalLaravelClientException $error, int $actorId = 0, string $actorEmail = ''): array
    {
        $this->capacity->assertStorage($pdo);
        $startedTransaction = !$pdo->inTransaction();
        if ($startedTransaction) $pdo->beginTransaction();
        try {
            $this->lock($pdo);
            $safeCode = $error->safeCode();
            $fingerprint = 'ERROR:' . $safeCode;
            $existing = $this->syncByFingerprint($pdo, $fingerprint);
            if ($existing === null) {
                $st = $pdo->prepare('
                    INSERT INTO admin.fiscal_laravel_sincronizacion
                        (fingerprint, estado, cupos_disponibles, resumen, error_code, consultado_at, created_at, updated_at)
                    VALUES
                        (:fingerprint, \'ERROR\', NULL, :summary::jsonb, :error_code, now(), now(), now())
                    RETURNING id_sincronizacion
                ');
                $st->execute([
                    ':fingerprint' => $fingerprint,
                    ':summary' => json_encode(['origen' => 'FISCAL_LARAVEL', 'seguro' => true], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    ':error_code' => $safeCode,
                ]);
                $idSync = (int)$st->fetchColumn();
                $this->audit($pdo, $actorId, $actorEmail, 'FISCAL_LARAVEL_CUPOS_SYNC_ERROR', 'fiscal_laravel_sincronizacion', $idSync, null, ['error_code' => $safeCode]);
            } else {
                $idSync = (int)$existing['id_sincronizacion'];
                $st = $pdo->prepare('UPDATE admin.fiscal_laravel_sincronizacion SET consultado_at = now(), updated_at = now() WHERE id_sincronizacion = :id');
                $st->execute([':id' => $idSync]);
            }
            if ($startedTransaction) $pdo->commit();
            return ['id_sincronizacion' => $idSync, 'estado' => 'ERROR', 'error_code' => $safeCode];
        } catch (\Throwable $e) {
            if ($startedTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** @return list<array<string,mixed>> */
    public function packages(PDO $pdo, int $limit = 100, int $offset = 0): array
    {
        $this->capacity->assertStorage($pdo);
        $st = $pdo->prepare('
            SELECT id_compra_externa, id_compra_laravel, codigo_paquete, nombre_paquete, origen, estado,
                   cantidad_total, cantidad_usada, cantidad_disponible, fecha_compra, fecha_activacion,
                   fecha_vencimiento, id_ultima_sincronizacion, first_seen_at, last_seen_at, updated_at
            FROM admin.fiscal_laravel_compra
            ORDER BY fecha_vencimiento NULLS LAST, id_compra_externa DESC
            LIMIT :limit OFFSET :offset
        ');
        $st->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $st->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function lock(PDO $pdo): void
    {
        $st = $pdo->prepare('SELECT pg_advisory_xact_lock(:namespace, :bag)');
        $st->execute([':namespace' => self::ADVISORY_LOCK_NAMESPACE, ':bag' => self::ADVISORY_LOCK_BAG]);
    }

    /** @return array<string,mixed>|null */
    private function syncByFingerprint(PDO $pdo, string $fingerprint): ?array
    {
        $st = $pdo->prepare('SELECT id_sincronizacion FROM admin.fiscal_laravel_sincronizacion WHERE fingerprint = :fingerprint FOR UPDATE');
        $st->execute([':fingerprint' => $fingerprint]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $summary */
    private function insertSuccess(PDO $pdo, string $fingerprint, string $hash, int $balance, array $summary, string $observedAt, string $reconciliationState, ?string $reconciliationReason): int
    {
        $st = $pdo->prepare('
            INSERT INTO admin.fiscal_laravel_sincronizacion
                (fingerprint, estado, cupos_disponibles, response_hash, resumen, estado_conciliacion, motivo_conciliacion, consultado_at, created_at, updated_at)
            VALUES
                (:fingerprint, \'EXITOSA\', :balance, :hash, :summary::jsonb, :reconciliation_state, :reconciliation_reason, :observed_at::timestamptz, now(), now())
            RETURNING id_sincronizacion
        ');
        $st->execute([
            ':fingerprint' => $fingerprint,
            ':balance' => $balance,
            ':hash' => $hash,
            ':summary' => json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':reconciliation_state' => $reconciliationState,
            ':reconciliation_reason' => $reconciliationReason,
            ':observed_at' => $observedAt,
        ]);
        return (int)$st->fetchColumn();
    }

    /**
     * A read started after a confirmed remote change must include it. Anything
     * else is ambiguous (another system changed Laravel or a callback arrived
     * while the read was in flight), so the safe answer is to block assignment.
     *
     * @param array<string,mixed>|null $previous
     * @return array{estado:string,motivo:?string,expected_delta:int}
     */
    private function reconciliationForSnapshot(PDO $pdo, ?array $previous, int $balance, string $observedAt): array
    {
        $pending = $this->pendingEffectsAt($pdo, $observedAt);
        if ($pending['uncertain'] > 0) {
            return ['estado' => 'REQUIERE_CONCILIACION', 'motivo' => 'OPERACION_REMOTA_INCIERTA', 'expected_delta' => $pending['delta']];
        }
        if ($previous === null) {
            return ['estado' => 'VIGENTE', 'motivo' => null, 'expected_delta' => $pending['delta']];
        }
        if ((string)($previous['estado_conciliacion'] ?? 'VIGENTE') !== 'VIGENTE') {
            return ['estado' => 'REQUIERE_CONCILIACION', 'motivo' => 'BASE_ANTERIOR_NO_CONCILIADA', 'expected_delta' => $pending['delta']];
        }
        $expected = (int)$previous['cupos_disponibles'] + $pending['delta'];
        if ($balance !== $expected) {
            return ['estado' => 'REQUIERE_CONCILIACION', 'motivo' => 'DIFERENCIA_EXTERNA_SIN_EXPLICAR', 'expected_delta' => $pending['delta']];
        }
        return ['estado' => 'VIGENTE', 'motivo' => null, 'expected_delta' => $pending['delta']];
    }

    /** @return array{delta:int,uncertain:int} */
    private function pendingEffectsAt(PDO $pdo, string $observedAt): array
    {
        $st = $pdo->prepare('
            SELECT
                COALESCE(SUM(efecto_cupos), 0) AS delta,
                COUNT(*) FILTER (WHERE tipo = \'ENVIO_REMOTO_INICIADO\') AS uncertain
            FROM admin.fiscal_cupo_evento_remoto
            WHERE estado_conciliacion = \'PENDIENTE\'
              AND ocurrido_at <= :observed_at::timestamptz
        ');
        $st->execute([':observed_at' => $observedAt]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['delta' => (int)($row['delta'] ?? 0), 'uncertain' => (int)($row['uncertain'] ?? 0)];
    }

    private function markRemoteEffectsReconciled(PDO $pdo, int $idSync, string $observedAt): void
    {
        $st = $pdo->prepare('
            UPDATE admin.fiscal_cupo_evento_remoto
            SET estado_conciliacion = \'CONCILIADO\',
                id_sincronizacion_conciliada = :sync,
                conciliado_at = now()
            WHERE estado_conciliacion = \'PENDIENTE\'
              AND efecto_cupos <> 0
              AND ocurrido_at <= :observed_at::timestamptz
        ');
        $st->execute([':sync' => $idSync, ':observed_at' => $observedAt]);
    }

    /** @param array<string,mixed> $snapshot */
    private function observedAt(array $snapshot): string
    {
        $value = trim((string)($snapshot['observado_en'] ?? ''));
        if ($value === '') return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.uP');
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.uP');
        } catch (\Throwable) {
            throw new \InvalidArgumentException('FISCAL_LARAVEL_OBSERVADO_EN_INVALIDO');
        }
    }

    /** @param array<string,mixed> $purchase */
    private function upsertPurchase(PDO $pdo, array $purchase, int $idSync): int
    {
        $audit = [
            'id_compra_laravel' => (string)$purchase['id_compra_laravel'],
            'codigo_paquete' => $purchase['codigo_paquete'],
            'nombre_paquete' => $purchase['nombre_paquete'],
            'estado' => $purchase['estado'],
            'cantidad_total' => $purchase['cantidad_total'],
            'cantidad_usada' => $purchase['cantidad_usada'],
            'cantidad_disponible' => $purchase['cantidad_disponible'],
            'fecha_compra' => $purchase['fecha_compra'],
            'fecha_activacion' => $purchase['fecha_activacion'],
            'fecha_vencimiento' => $purchase['fecha_vencimiento'],
        ];
        $st = $pdo->prepare('
            INSERT INTO admin.fiscal_laravel_compra (
                id_compra_laravel, codigo_paquete, nombre_paquete, origen, estado,
                cantidad_total, cantidad_usada, cantidad_disponible,
                fecha_compra, fecha_activacion, fecha_vencimiento, datos_auditoria,
                id_ultima_sincronizacion, first_seen_at, last_seen_at, created_at, updated_at
            ) VALUES (
                :external_id, :code, :name, \'LARAVEL_TIENDA\', :state,
                :total, :used, :available,
                :purchased_at, :active_at, :expires_at, :audit::jsonb,
                :sync, now(), now(), now(), now()
            )
            ON CONFLICT (id_compra_laravel) DO UPDATE
            SET codigo_paquete = EXCLUDED.codigo_paquete,
                nombre_paquete = EXCLUDED.nombre_paquete,
                estado = EXCLUDED.estado,
                cantidad_total = EXCLUDED.cantidad_total,
                cantidad_usada = EXCLUDED.cantidad_usada,
                cantidad_disponible = EXCLUDED.cantidad_disponible,
                fecha_compra = EXCLUDED.fecha_compra,
                fecha_activacion = EXCLUDED.fecha_activacion,
                fecha_vencimiento = EXCLUDED.fecha_vencimiento,
                datos_auditoria = EXCLUDED.datos_auditoria,
                id_ultima_sincronizacion = EXCLUDED.id_ultima_sincronizacion,
                last_seen_at = now(),
                updated_at = now()
            WHERE (
                admin.fiscal_laravel_compra.codigo_paquete,
                admin.fiscal_laravel_compra.nombre_paquete,
                admin.fiscal_laravel_compra.estado,
                admin.fiscal_laravel_compra.cantidad_total,
                admin.fiscal_laravel_compra.cantidad_usada,
                admin.fiscal_laravel_compra.cantidad_disponible,
                admin.fiscal_laravel_compra.fecha_compra,
                admin.fiscal_laravel_compra.fecha_activacion,
                admin.fiscal_laravel_compra.fecha_vencimiento,
                admin.fiscal_laravel_compra.datos_auditoria,
                admin.fiscal_laravel_compra.id_ultima_sincronizacion
            ) IS DISTINCT FROM (
                EXCLUDED.codigo_paquete,
                EXCLUDED.nombre_paquete,
                EXCLUDED.estado,
                EXCLUDED.cantidad_total,
                EXCLUDED.cantidad_usada,
                EXCLUDED.cantidad_disponible,
                EXCLUDED.fecha_compra,
                EXCLUDED.fecha_activacion,
                EXCLUDED.fecha_vencimiento,
                EXCLUDED.datos_auditoria,
                EXCLUDED.id_ultima_sincronizacion
            )
        ');
        $st->execute([
            ':external_id' => $purchase['id_compra_laravel'],
            ':code' => $purchase['codigo_paquete'],
            ':name' => $purchase['nombre_paquete'],
            ':state' => $purchase['estado'],
            ':total' => $purchase['cantidad_total'],
            ':used' => $purchase['cantidad_usada'],
            ':available' => $purchase['cantidad_disponible'],
            ':purchased_at' => $purchase['fecha_compra'],
            ':active_at' => $purchase['fecha_activacion'],
            ':expires_at' => $purchase['fecha_vencimiento'],
            ':audit' => json_encode($audit, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':sync' => $idSync,
        ]);
        return $st->rowCount();
    }

    private function audit(PDO $pdo, int $actorId, string $actorEmail, string $action, string $targetType, int $targetId, mixed $before, mixed $after): void
    {
        $st = $pdo->prepare('SELECT to_regclass(\'admin.audit_log\') IS NOT NULL');
        $st->execute();
        if (!in_array(strtolower((string)$st->fetchColumn()), ['1', 't', 'true'], true)) return;
        $audit = $pdo->prepare('
            INSERT INTO admin.audit_log (actor_id, actor_email, action, target_type, target_id, before, after, ip, user_agent)
            VALUES (:actor, :email, :action, :target_type, :target_id, :before::jsonb, :after::jsonb, :ip, :ua)
        ');
        $audit->execute([
            ':actor' => $actorId > 0 ? $actorId : null,
            ':email' => $actorEmail !== '' ? $actorEmail : null,
            ':action' => $action,
            ':target_type' => $targetType,
            ':target_id' => $targetId,
            ':before' => json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':after' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':ua' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ]);
    }
}
