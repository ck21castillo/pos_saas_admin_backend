<?php

declare(strict_types=1);

namespace PosAdmin\Service;

use PDO;

/** Vence el saldo no usado sin cancelar reservas pendientes de DIAN. */
final class FiscalCupoExpirationService
{
    private const LOCK_NAMESPACE = 74251;
    private const LOCK_BAG = 2;
    private const GLOBAL_CAPACITY_LOCK_BAG = 1;

    public function __construct(private readonly FiscalCupoCapacityService $capacity = new FiscalCupoCapacityService())
    {
    }

    /** @return list<array<string,mixed>> */
    public function candidates(PDO $pdo, int $limit = 100): array
    {
        $this->assertStorage($pdo);
        $st = $pdo->prepare('
            SELECT a.id_asignacion, a.id_empresa, a.periodo_hasta, a.cantidad_disponible,
                   a.cantidad_reservada, a.estado,
                   COUNT(r.id_reserva) FILTER (WHERE r.estado = \'RESERVADA\') AS reservas_activas
            FROM admin.fiscal_cupo_asignacion a
            LEFT JOIN admin.fiscal_cupo_reserva r ON r.id_asignacion_fiscal = a.id_asignacion
            WHERE a.estado IN (\'ACTIVA\', \'AGOTADA\')
              AND a.periodo_hasta < CURRENT_DATE
            GROUP BY a.id_asignacion
            ORDER BY a.periodo_hasta ASC, a.id_asignacion ASC
            LIMIT :limit
        ');
        $st->bindValue(':limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        $st->execute();
        return array_map(static fn (array $row): array => [
            'id_asignacion' => (int)$row['id_asignacion'],
            'id_empresa' => (int)$row['id_empresa'],
            'periodo_hasta' => (string)$row['periodo_hasta'],
            'cantidad_a_vencer' => (int)$row['cantidad_disponible'],
            'reservas_activas' => (int)$row['reservas_activas'],
            'estado' => (string)$row['estado'],
        ], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return array<string,mixed> */
    public function expire(PDO $pdo, int $idAssignment, string $technicalActor = 'system:fiscal-expiration'): array
    {
        $this->assertStorage($pdo);
        $pdo->beginTransaction();
        try {
            $this->lock($pdo);
            $this->lockGlobalCapacity($pdo);
            $assignment = $this->assignmentForUpdate($pdo, $idAssignment);
            if ($assignment === null) throw new \RuntimeException('FISCAL_CUPO_ASIGNACION_NO_ENCONTRADA');
            if (!in_array((string)$assignment['estado'], ['ACTIVA', 'AGOTADA'], true) || !$this->isExpired($assignment)) {
                $pdo->commit();
                return ['id_asignacion' => $idAssignment, 'estado' => 'SIN_CAMBIOS'];
            }
            $reserved = $this->activeReservations($pdo, $idAssignment);
            $expiring = (int)$assignment['cantidad_disponible'];
            $state = $reserved > 0 ? 'VENCIDA_CON_RESERVAS' : 'VENCIDA';
            $st = $pdo->prepare('
                UPDATE admin.fiscal_cupo_asignacion
                SET cantidad_vencida = cantidad_vencida + :expired,
                    cantidad_disponible = 0,
                    estado = :state,
                    updated_at = now()
                WHERE id_asignacion = :assignment
            ');
            $st->execute([':expired' => $expiring, ':state' => $state, ':assignment' => $idAssignment]);
            if ($expiring > 0) {
                $this->movement($pdo, $idAssignment, $expiring, 0, $technicalActor);
            }
            $this->rebalanceBackings($pdo, $idAssignment, $reserved);
            $this->audit($pdo, $idAssignment, (int)$assignment['id_empresa'], $expiring, $reserved, $technicalActor);
            $pdo->commit();
            return [
                'id_asignacion' => $idAssignment,
                'id_empresa' => (int)$assignment['id_empresa'],
                'estado' => $state,
                'cantidad_vencida' => $expiring,
                'reservas_activas' => $reserved,
                'advertencia' => $reserved > 0 ? 'FISCAL_CUPO_VENCIDA_CON_RESERVAS_ACTIVAS' : null,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function lock(PDO $pdo): void
    {
        $st = $pdo->prepare('SELECT pg_advisory_xact_lock(:namespace, :bag)');
        $st->execute([':namespace' => self::LOCK_NAMESPACE, ':bag' => self::LOCK_BAG]);
    }

    private function lockGlobalCapacity(PDO $pdo): void
    {
        $st = $pdo->prepare('SELECT pg_advisory_xact_lock(:namespace, :bag)');
        $st->execute([':namespace' => self::LOCK_NAMESPACE, ':bag' => self::GLOBAL_CAPACITY_LOCK_BAG]);
    }

    private function assertStorage(PDO $pdo): void
    {
        $this->capacity->assertStorage($pdo);
        $st = $pdo->prepare('SELECT to_regclass(:table_name) IS NOT NULL');
        $st->execute([':table_name' => 'admin.fiscal_cupo_reserva']);
        if (!in_array(strtolower((string)$st->fetchColumn()), ['1', 't', 'true'], true)) throw new \RuntimeException('FISCAL_CUPOS_RESERVAS_SCHEMA_MISSING');
    }

    /** @return array<string,mixed>|null */
    private function assignmentForUpdate(PDO $pdo, int $idAssignment): ?array
    {
        $st = $pdo->prepare('SELECT *, periodo_hasta < CURRENT_DATE AS vencida FROM admin.fiscal_cupo_asignacion WHERE id_asignacion = :assignment FOR UPDATE');
        $st->execute([':assignment' => $idAssignment]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function activeReservations(PDO $pdo, int $idAssignment): int
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM admin.fiscal_cupo_reserva WHERE id_asignacion_fiscal = :assignment AND estado = \'RESERVADA\'');
        $st->execute([':assignment' => $idAssignment]);
        return (int)$st->fetchColumn();
    }

    /** @param array<string,mixed> $assignment */
    private function isExpired(array $assignment): bool
    {
        return in_array(strtolower((string)($assignment['vencida'] ?? '')), ['1', 't', 'true'], true);
    }

    private function movement(PDO $pdo, int $idAssignment, int $quantity, int $balance, string $actor): void
    {
        $st = $pdo->prepare('
            INSERT INTO admin.fiscal_cupo_movimiento
                (id_asignacion, tipo, cantidad, saldo_posterior, motivo, actor_id, actor_tipo, actor_tecnico, idempotency_key, created_at)
            VALUES (:assignment, \'VENCIMIENTO\', :quantity, :balance, \'Vencimiento de saldo no utilizado\', NULL, \'INTERNO\', :actor, :key, now())
            ON CONFLICT (idempotency_key) WHERE idempotency_key IS NOT NULL DO NOTHING
        ');
        $st->execute([':assignment' => $idAssignment, ':quantity' => $quantity, ':balance' => $balance, ':actor' => $actor, ':key' => 'VENCIMIENTO:' . $idAssignment]);
    }

    private function rebalanceBackings(PDO $pdo, int $idAssignment, int $keep): void
    {
        $st = $pdo->prepare('SELECT id_compra_externa, cantidad_respaldada FROM admin.fiscal_cupo_asignacion_respaldo WHERE id_asignacion = :assignment ORDER BY id_compra_externa FOR UPDATE');
        $st->execute([':assignment' => $idAssignment]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $backing) {
            $retained = min($keep, (int)$backing['cantidad_respaldada']);
            $keep -= $retained;
            $up = $pdo->prepare('UPDATE admin.fiscal_cupo_asignacion_respaldo SET cantidad_liberada = cantidad_respaldada - :retained WHERE id_asignacion = :assignment AND id_compra_externa = :purchase');
            $up->execute([':retained' => $retained, ':assignment' => $idAssignment, ':purchase' => (int)$backing['id_compra_externa']]);
        }
    }

    private function audit(PDO $pdo, int $idAssignment, int $idEmpresa, int $quantity, int $reserved, string $actor): void
    {
        $st = $pdo->prepare('
            INSERT INTO admin.audit_log (actor_id, actor_email, action, target_type, target_id, before, after, ip, user_agent)
            VALUES (NULL, :actor, \'FISCAL_CUPO_VENCIMIENTO\', \'fiscal_cupo_asignacion\', :assignment, NULL, :after::jsonb, NULL, NULL)
        ');
        $st->execute([
            ':actor' => $actor,
            ':assignment' => $idAssignment,
            ':after' => json_encode(['id_empresa' => $idEmpresa, 'cantidad_vencida' => $quantity, 'reservas_activas' => $reserved], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }
}
