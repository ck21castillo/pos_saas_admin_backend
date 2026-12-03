<?php

declare(strict_types=1);

namespace PosAdmin\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/** Administra asignaciones manuales; POS aun no reserva ni consume esta bolsa. */
final class FiscalCupoAssignmentService
{
    private const ADVISORY_LOCK_NAMESPACE = 74251;
    private const ADVISORY_LOCK_BAG = 1;
    private const ACTIVE_SUBSCRIPTION_STATES = ['PRUEBA', 'ACTIVA', 'POR_VENCER'];

    public function __construct(private readonly FiscalCupoCapacityService $capacity = new FiscalCupoCapacityService())
    {
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function create(PDO $pdo, int $idEmpresa, array $body, int $actorId, string $actorEmail): array
    {
        $this->capacity->assertStorage($pdo);
        if ($actorId <= 0) throw new \RuntimeException('ACTOR_ADMIN_REQUERIDO');
        $input = $this->validateInput($body);

        $pdo->beginTransaction();
        try {
            $this->lockCapacity($pdo);
            $this->assertActiveCompany($pdo, $idEmpresa);
            $existing = $input['idempotency_key'] === null ? null : $this->assignmentByIdempotencyKey($pdo, $input['idempotency_key']);
            if ($existing !== null) {
                if ((int)$existing['id_empresa'] !== $idEmpresa) {
                    throw new InvalidArgumentException('FISCAL_CUPO_IDEMPOTENCY_KEY_REUTILIZADA');
                }
                $pdo->commit();
                return $this->assignment($pdo, (int)$existing['id_asignacion']);
            }

            $subscription = $this->activeSubscription($pdo, $idEmpresa);
            $lastSync = $this->capacity->latestSuccessfulSync($pdo, true);
            if ($lastSync === null) throw new \RuntimeException('FISCAL_CUPO_SALDO_NO_VERIFICADO');
            if ($this->capacity->isExternalBalanceOutdated($pdo, $lastSync)) {
                throw new \RuntimeException('FISCAL_CUPO_SALDO_DESACTUALIZADO');
            }

            $capacity = $this->capacity->summary($pdo);
            $available = $capacity['disponible_para_asignar'];
            if ($available === null) throw new \RuntimeException('FISCAL_CUPO_SALDO_DESACTUALIZADO');
            if ($available < $input['cantidad']) {
                throw new \RuntimeException('FISCAL_CUPO_CAPACIDAD_INSUFICIENTE');
            }
            $this->assertNoOverlap($pdo, $idEmpresa, $input['ciclo'], $input['periodo_desde'], $input['periodo_hasta']);
            $backings = $this->selectBackings($pdo, $input['cantidad'], $input['periodo_hasta']);

            $st = $pdo->prepare('
                INSERT INTO admin.fiscal_cupo_asignacion (
                    id_empresa, id_suscripcion_snapshot, id_plan_snapshot, plan_codigo_snapshot,
                    ciclo, periodo_desde, periodo_hasta,
                    cantidad_asignada, cantidad_reservada, cantidad_consumida, cantidad_disponible,
                    estado, id_sincronizacion_respaldo, referencia_externa, idempotency_key,
                    motivo, actor_id, created_at, updated_at
                ) VALUES (
                    :empresa, :subscription, :plan, :plan_code,
                    :cycle, :from, :until,
                    :quantity, 0, 0, :quantity,
                    \'ACTIVA\', :sync, :reference, :idempotency_key,
                    :reason, :actor, now(), now()
                )
                RETURNING id_asignacion
            ');
            $st->execute([
                ':empresa' => $idEmpresa,
                ':subscription' => (int)$subscription['id_suscripcion'],
                ':plan' => (int)$subscription['id_plan'],
                ':plan_code' => (string)$subscription['plan_codigo'],
                ':cycle' => $input['ciclo'],
                ':from' => $input['periodo_desde'],
                ':until' => $input['periodo_hasta'],
                ':quantity' => $input['cantidad'],
                ':sync' => (int)$lastSync['id_sincronizacion'],
                ':reference' => $input['referencia_externa'],
                ':idempotency_key' => $input['idempotency_key'],
                ':reason' => $input['motivo'],
                ':actor' => $actorId,
            ]);
            $idAssignment = (int)$st->fetchColumn();
            foreach ($backings as $backing) {
                $insertBacking = $pdo->prepare('
                    INSERT INTO admin.fiscal_cupo_asignacion_respaldo
                        (id_asignacion, id_compra_externa, cantidad_respaldada, vigencia_hasta, created_at)
                    VALUES (:assignment, :purchase, :quantity, :expires_at, now())
                ');
                $insertBacking->execute([
                    ':assignment' => $idAssignment,
                    ':purchase' => $backing['id_compra_externa'],
                    ':quantity' => $backing['cantidad_respaldada'],
                    ':expires_at' => $backing['vigencia_hasta'],
                ]);
            }
            $this->insertMovement($pdo, $idAssignment, 'ASIGNACION', $input['cantidad'], $input['cantidad'], $input['motivo'], $actorId, $input['idempotency_key'] === null ? null : 'ASIGNACION:' . $input['idempotency_key']);
            $this->audit($pdo, $actorId, $actorEmail, 'FISCAL_CUPO_ASIGNACION_CREATE', $idEmpresa, null, [
                'id_asignacion' => $idAssignment,
                'cantidad_asignada' => $input['cantidad'],
                'ciclo' => $input['ciclo'],
                'periodo_desde' => $input['periodo_desde'],
                'periodo_hasta' => $input['periodo_hasta'],
                'id_sincronizacion_respaldo' => (int)$lastSync['id_sincronizacion'],
            ]);
            $pdo->commit();
            return $this->assignment($pdo, $idAssignment);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** @return list<array<string,mixed>> */
    public function companyAssignments(PDO $pdo, int $idEmpresa, int $limit = 100, int $offset = 0): array
    {
        $this->capacity->assertStorage($pdo);
        $st = $pdo->prepare('
            SELECT a.*, sa.email AS actor_email
            FROM admin.fiscal_cupo_asignacion a
            JOIN pos_saas.empresa e ON e.id_empresa = a.id_empresa
            LEFT JOIN admin.superadmin_user sa ON sa.id_superadmin = a.actor_id
            WHERE a.id_empresa = :empresa
            ORDER BY a.periodo_desde DESC, a.id_asignacion DESC
            LIMIT :limit OFFSET :offset
        ');
        $st->bindValue(':empresa', $idEmpresa, PDO::PARAM_INT);
        $st->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $st->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $st->execute();
        return array_map([$this, 'normalizeAssignment'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return list<array<string,mixed>> */
    public function movements(PDO $pdo, int $idAssignment): array
    {
        $this->capacity->assertStorage($pdo);
        $st = $pdo->prepare('
            SELECT m.*, sa.email AS actor_email
            FROM admin.fiscal_cupo_movimiento m
            LEFT JOIN admin.superadmin_user sa ON sa.id_superadmin = m.actor_id
            WHERE m.id_asignacion = :assignment
            ORDER BY m.created_at ASC, m.id_movimiento ASC
        ');
        $st->execute([':assignment' => $idAssignment]);
        return array_map(static fn (array $row): array => [
            'id_movimiento' => (int)$row['id_movimiento'],
            'id_asignacion' => (int)$row['id_asignacion'],
            'tipo' => (string)$row['tipo'],
            'cantidad' => (int)$row['cantidad'],
            'saldo_posterior' => (int)$row['saldo_posterior'],
            'motivo' => (string)$row['motivo'],
            'actor' => ['id_superadmin' => $row['actor_id'] === null ? null : (int)$row['actor_id'], 'email' => $row['actor_email'] ?? null],
            'id_documento_fiscal' => $row['id_documento_fiscal'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return array<string,mixed> */
    private function assignment(PDO $pdo, int $idAssignment): array
    {
        $st = $pdo->prepare('
            SELECT a.*, sa.email AS actor_email
            FROM admin.fiscal_cupo_asignacion a
            LEFT JOIN admin.superadmin_user sa ON sa.id_superadmin = a.actor_id
            WHERE a.id_asignacion = :assignment
        ');
        $st->execute([':assignment' => $idAssignment]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new \RuntimeException('FISCAL_CUPO_ASIGNACION_NO_ENCONTRADA');
        $item = $this->normalizeAssignment($row);
        $backing = $pdo->prepare('
            SELECT r.id_compra_externa, r.cantidad_respaldada, r.vigencia_hasta,
                   c.id_compra_laravel, c.codigo_paquete, c.nombre_paquete
            FROM admin.fiscal_cupo_asignacion_respaldo r
            JOIN admin.fiscal_laravel_compra c ON c.id_compra_externa = r.id_compra_externa
            WHERE r.id_asignacion = :assignment
            ORDER BY r.id_compra_externa
        ');
        $backing->execute([':assignment' => $idAssignment]);
        $item['respaldos'] = $backing->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return $item;
    }

    /** @param array<string,mixed> $body @return array{cantidad:int,ciclo:string,periodo_desde:string,periodo_hasta:string,motivo:string,referencia_externa:?string,idempotency_key:?string} */
    private function validateInput(array $body): array
    {
        $quantity = filter_var($body['cantidad_asignada'] ?? null, FILTER_VALIDATE_INT);
        if ($quantity === false || (int)$quantity <= 0) throw new InvalidArgumentException('FISCAL_CUPO_CANTIDAD_POSITIVA_REQUERIDA');
        $cycle = strtoupper(trim((string)($body['ciclo'] ?? '')));
        if (!in_array($cycle, ['MENSUAL', 'ANUAL'], true)) throw new InvalidArgumentException('FISCAL_CUPO_CICLO_INVALIDO');
        $from = $this->date((string)($body['periodo_desde'] ?? ''), 'FISCAL_CUPO_PERIODO_DESDE_INVALIDO');
        $until = $this->date((string)($body['periodo_hasta'] ?? ''), 'FISCAL_CUPO_PERIODO_HASTA_INVALIDO');
        if ($until < $from) throw new InvalidArgumentException('FISCAL_CUPO_PERIODO_INVALIDO');
        $reason = trim((string)($body['motivo'] ?? ''));
        if (mb_strlen($reason) < 10) throw new InvalidArgumentException('FISCAL_CUPO_MOTIVO_MINIMO_10');
        $reference = $this->optionalText($body['referencia_externa'] ?? null, 120);
        $idempotency = $this->optionalText($body['idempotency_key'] ?? null, 120);
        return [
            'cantidad' => (int)$quantity,
            'ciclo' => $cycle,
            'periodo_desde' => $from,
            'periodo_hasta' => $until,
            'motivo' => $reason,
            'referencia_externa' => $reference,
            'idempotency_key' => $idempotency,
        ];
    }

    private function lockCapacity(PDO $pdo): void
    {
        $st = $pdo->prepare('SELECT pg_advisory_xact_lock(:namespace, :bag)');
        $st->execute([':namespace' => self::ADVISORY_LOCK_NAMESPACE, ':bag' => self::ADVISORY_LOCK_BAG]);
    }

    private function assertActiveCompany(PDO $pdo, int $idEmpresa): void
    {
        $st = $pdo->prepare('SELECT id_empresa FROM pos_saas.empresa WHERE id_empresa = :empresa AND estado = 1 FOR UPDATE');
        $st->execute([':empresa' => $idEmpresa]);
        if (!$st->fetchColumn()) throw new \RuntimeException('FISCAL_CUPO_EMPRESA_NO_ACTIVA');
    }

    /** @return array<string,mixed> */
    private function activeSubscription(PDO $pdo, int $idEmpresa): array
    {
        $states = [];
        $params = [':empresa' => $idEmpresa];
        foreach (self::ACTIVE_SUBSCRIPTION_STATES as $index => $state) {
            $key = ':state_' . $index;
            $states[] = $key;
            $params[$key] = $state;
        }
        $st = $pdo->prepare('
            SELECT s.id_suscripcion, s.id_plan, p.codigo AS plan_codigo
            FROM admin.saas_suscripcion s
            JOIN admin.saas_plan p ON p.id_plan = s.id_plan
            WHERE s.id_empresa = :empresa AND s.estado IN (' . implode(',', $states) . ')
            ORDER BY s.updated_at DESC, s.id_suscripcion DESC
            LIMIT 1
            FOR UPDATE
        ');
        $st->execute($params);
        $subscription = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($subscription)) throw new \RuntimeException('FISCAL_CUPO_SUSCRIPCION_NO_ACTIVA');
        return $subscription;
    }

    private function assertNoOverlap(PDO $pdo, int $idEmpresa, string $cycle, string $from, string $until): void
    {
        $st = $pdo->prepare('
            SELECT id_asignacion
            FROM admin.fiscal_cupo_asignacion
            WHERE id_empresa = :empresa
              AND ciclo = :cycle
              AND estado = \'ACTIVA\'
              AND daterange(periodo_desde, periodo_hasta, \'[]\') && daterange(:from::date, :until::date, \'[]\')
            FOR UPDATE
        ');
        $st->execute([':empresa' => $idEmpresa, ':cycle' => $cycle, ':from' => $from, ':until' => $until]);
        if ($st->fetchColumn()) throw new \RuntimeException('FISCAL_CUPO_PERIODO_SOLAPADO');
    }

    /** @return list<array{id_compra_externa:int,cantidad_respaldada:int,vigencia_hasta:?string}> */
    private function selectBackings(PDO $pdo, int $quantity, string $periodUntil): array
    {
        $st = $pdo->prepare('
            SELECT id_compra_externa, cantidad_disponible, fecha_vencimiento
            FROM admin.fiscal_laravel_compra
            WHERE cantidad_disponible > 0
              AND UPPER(estado) NOT IN (\'PENDIENTE\', \'VENCIDA\', \'VENCIDO\', \'AGOTADA\', \'AGOTADO\', \'CANCELADA\', \'CANCELADO\')
              AND (fecha_vencimiento IS NULL OR fecha_vencimiento >= :until)
            ORDER BY fecha_vencimiento NULLS LAST, id_compra_externa ASC
            FOR UPDATE
        ');
        $st->execute([':until' => $periodUntil]);
        $remaining = $quantity;
        $backings = [];
        $committedByPurchase = $pdo->prepare('
            SELECT COALESCE(SUM(r.cantidad_respaldada - r.cantidad_liberada), 0)
            FROM admin.fiscal_cupo_asignacion_respaldo r
            JOIN admin.fiscal_cupo_asignacion a ON a.id_asignacion = r.id_asignacion
            WHERE r.id_compra_externa = :purchase
              AND a.estado IN (\'ACTIVA\', \'AGOTADA\', \'VENCIDA_CON_RESERVAS\')
              AND (a.periodo_hasta >= CURRENT_DATE OR a.cantidad_reservada > 0)
        ');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $purchase) {
            $committedByPurchase->execute([':purchase' => (int)$purchase['id_compra_externa']]);
            $uncommitted = max(0, (int)$purchase['cantidad_disponible'] - (int)$committedByPurchase->fetchColumn());
            if ($uncommitted === 0) continue;
            $allocated = min($remaining, $uncommitted);
            $backings[] = [
                'id_compra_externa' => (int)$purchase['id_compra_externa'],
                'cantidad_respaldada' => $allocated,
                'vigencia_hasta' => $purchase['fecha_vencimiento'] === null ? null : (string)$purchase['fecha_vencimiento'],
            ];
            $remaining -= $allocated;
            if ($remaining === 0) break;
        }
        if ($remaining > 0) throw new \RuntimeException('FISCAL_CUPO_VIGENCIA_EXTERNA_INSUFICIENTE');
        return $backings;
    }

    private function insertMovement(PDO $pdo, int $idAssignment, string $type, int $quantity, int $balance, string $reason, int $actorId, ?string $idempotencyKey): void
    {
        $st = $pdo->prepare('
            INSERT INTO admin.fiscal_cupo_movimiento
                (id_asignacion, tipo, cantidad, saldo_posterior, motivo, actor_id, idempotency_key, created_at)
            VALUES (:assignment, :type, :quantity, :balance, :reason, :actor, :idempotency_key, now())
        ');
        $st->execute([
            ':assignment' => $idAssignment,
            ':type' => $type,
            ':quantity' => $quantity,
            ':balance' => $balance,
            ':reason' => $reason,
            ':actor' => $actorId,
            ':idempotency_key' => $idempotencyKey,
        ]);
    }

    /** @return array<string,mixed>|null */
    private function assignmentByIdempotencyKey(PDO $pdo, string $key): ?array
    {
        $st = $pdo->prepare('SELECT id_asignacion, id_empresa FROM admin.fiscal_cupo_asignacion WHERE idempotency_key = :key FOR UPDATE');
        $st->execute([':key' => $key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalizeAssignment(array $row): array
    {
        return [
            'id_asignacion' => (int)$row['id_asignacion'],
            'id_empresa' => (int)$row['id_empresa'],
            'suscripcion' => ['id_suscripcion' => $row['id_suscripcion_snapshot'] === null ? null : (int)$row['id_suscripcion_snapshot'], 'id_plan' => $row['id_plan_snapshot'] === null ? null : (int)$row['id_plan_snapshot'], 'codigo_plan' => $row['plan_codigo_snapshot'] ?? null],
            'ciclo' => (string)$row['ciclo'],
            'periodo_desde' => (string)$row['periodo_desde'],
            'periodo_hasta' => (string)$row['periodo_hasta'],
            'cantidad_asignada' => (int)$row['cantidad_asignada'],
            'cantidad_reservada' => (int)$row['cantidad_reservada'],
            'cantidad_consumida' => (int)$row['cantidad_consumida'],
            'cantidad_disponible' => (int)$row['cantidad_disponible'],
            'estado' => (string)$row['estado'],
            'id_sincronizacion_respaldo' => (int)$row['id_sincronizacion_respaldo'],
            'referencia_externa' => $row['referencia_externa'] ?? null,
            'motivo' => (string)$row['motivo'],
            'actor' => ['id_superadmin' => (int)$row['actor_id'], 'email' => $row['actor_email'] ?? null],
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    private function date(string $value, string $error): string
    {
        try {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($date === false || $date->format('Y-m-d') !== $value) throw new \RuntimeException();
            return $value;
        } catch (\Throwable) {
            throw new InvalidArgumentException($error);
        }
    }

    private function optionalText(mixed $value, int $maxLength): ?string
    {
        if ($value === null) return null;
        $text = trim((string)$value);
        if ($text === '') return null;
        if (mb_strlen($text) > $maxLength) throw new InvalidArgumentException('FISCAL_CUPO_TEXTO_DEMASIADO_LARGO');
        return $text;
    }

    private function audit(PDO $pdo, int $actorId, string $actorEmail, string $action, int $idEmpresa, mixed $before, mixed $after): void
    {
        $audit = $pdo->prepare('
            INSERT INTO admin.audit_log (actor_id, actor_email, action, target_type, target_id, before, after, ip, user_agent)
            VALUES (:actor, :email, :action, \'empresa\', :empresa, :before::jsonb, :after::jsonb, :ip, :ua)
        ');
        $audit->execute([
            ':actor' => $actorId,
            ':email' => $actorEmail,
            ':action' => $action,
            ':empresa' => $idEmpresa,
            ':before' => json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':after' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':ua' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ]);
    }
}
