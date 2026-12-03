<?php

declare(strict_types=1);

namespace PosAdmin\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/** Autoridad central de transiciones de una emision fiscal. */
final class FiscalCupoReservationService
{
    private const LOCK_NAMESPACE = 74251;
    private const LOCK_BAG = 2;
    private const GLOBAL_CAPACITY_LOCK_BAG = 1;

    public function __construct(
        private readonly FiscalCupoCapacityService $capacity = new FiscalCupoCapacityService(),
        private readonly FiscalCupoConciliationLeaseService $lease = new FiscalCupoConciliationLeaseService(),
    )
    {
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function reserve(PDO $pdo, array $body, string $technicalActor = 'pos_saas'): array
    {
        $this->assertStorage($pdo);
        $input = $this->reserveInput($body);
        $pdo->beginTransaction();
        try {
            $this->lock($pdo);
            $this->lockGlobalCapacity($pdo);
            $byKey = $this->reservationByKey($pdo, $input['id_empresa'], $input['clave_idempotencia']);
            if ($byKey !== null) {
                $this->assertCompatibleReservation($byKey, $input);
                $pdo->commit();
                return $this->reservationPayload($byKey);
            }
            $byDocument = $this->reservationByDocument($pdo, $input['id_empresa'], $input['tipo_documento'], $input['id_documento_tenant']);
            if ($byDocument !== null) {
                throw new \RuntimeException('FISCAL_CUPO_RESERVA_CONFLICTO');
            }

            $assignment = $this->selectAssignable($pdo, $input['id_empresa']);
            if ($assignment === null) {
                $this->throwNoAssignable($pdo, $input['id_empresa']);
            }
            $update = $pdo->prepare('
                UPDATE admin.fiscal_cupo_asignacion
                SET cantidad_reservada = cantidad_reservada + 1,
                    cantidad_disponible = cantidad_disponible - 1,
                    estado = CASE WHEN cantidad_disponible = 1 THEN \'AGOTADA\' ELSE estado END,
                    updated_at = now()
                WHERE id_asignacion = :assignment
                  AND estado = \'ACTIVA\'
                  AND cantidad_disponible > 0
                RETURNING cantidad_disponible
            ');
            $update->execute([':assignment' => (int)$assignment['id_asignacion']]);
            $balance = $update->fetchColumn();
            if ($balance === false) throw new \RuntimeException('FISCAL_CUPO_AGOTADO');

            $insert = $pdo->prepare('
                INSERT INTO admin.fiscal_cupo_reserva (
                    id_empresa, id_asignacion_fiscal, tipo_documento, id_documento_tenant,
                    clave_idempotencia, origen, estado, fecha_documento, actor_tecnico,
                    metadata_segura, fecha_reserva, created_at, updated_at
                ) VALUES (
                    :empresa, :assignment, :document_type, :document_id,
                    :key, :origin, \'RESERVADA\', :document_date, :actor,
                    :metadata::jsonb, now(), now(), now()
                ) RETURNING id_reserva
            ');
            $insert->execute([
                ':empresa' => $input['id_empresa'],
                ':assignment' => (int)$assignment['id_asignacion'],
                ':document_type' => $input['tipo_documento'],
                ':document_id' => $input['id_documento_tenant'],
                ':key' => $input['clave_idempotencia'],
                ':origin' => $input['origen'],
                ':document_date' => $input['fecha_documento'],
                ':actor' => $technicalActor,
                ':metadata' => json_encode(['origen' => $input['origen']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            $idReservation = (int)$insert->fetchColumn();
            $this->movement($pdo, (int)$assignment['id_asignacion'], 'RESERVA', 1, (int)$balance, 'Reserva fiscal interna', null, $technicalActor, $input['tipo_documento'] . ':' . $input['id_documento_tenant'], 'RESERVA:' . $input['clave_idempotencia']);
            $row = $this->reservationById($pdo, $idReservation);
            $this->audit($pdo, 'FISCAL_CUPO_RESERVA', $idReservation, $input['id_empresa'], $input, $technicalActor);
            $pdo->commit();
            return $this->reservationPayload($row);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function consume(PDO $pdo, int $idReservation, array $body = [], string $technicalActor = 'pos_saas'): array
    {
        return $this->transition($pdo, $idReservation, 'CONSUMIDA', $body, $technicalActor, false, false);
    }

    /** Final callback for the new POS flow: Laravel reservation must exist. */
    public function dianAccepted(PDO $pdo, int $idReservation, array $body = [], string $technicalActor = 'pos_saas'): array
    {
        return $this->transition($pdo, $idReservation, 'CONSUMIDA', $body, $technicalActor, true, false);
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function release(PDO $pdo, int $idReservation, array $body, string $technicalActor = 'pos_saas'): array
    {
        $this->assertFinalRelease($body);
        return $this->transition($pdo, $idReservation, 'LIBERADA', $body, $technicalActor, false, false);
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function remoteSendStarted(PDO $pdo, int $idReservation, array $body, string $technicalActor = 'pos_saas'): array
    {
        return $this->recordRemoteEvent($pdo, $idReservation, 'ENVIO_REMOTO_INICIADO', 0, $body, $technicalActor);
    }

    /**
     * Laravel rejected definitively before creating a remote document. This is
     * intentionally distinct from timeout/network uncertainty, which remains
     * pending and must never be closed automatically.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function remoteNotAccepted(PDO $pdo, int $idReservation, array $body, string $technicalActor = 'pos_saas'): array
    {
        $input = $this->remoteNotAcceptedInput($body);
        $pdo->beginTransaction();
        try {
            $this->lock($pdo);
            $this->lockGlobalCapacity($pdo);
            $reservation = $this->reservationById($pdo, $idReservation);
            if ($reservation === null) throw new \RuntimeException('FISCAL_CUPO_RESERVA_NO_ENCONTRADA');

            $byKey = $this->remoteEventByKey($pdo, $input['clave_idempotencia']);
            if ($byKey !== null) {
                if ((int)($byKey['id_reserva'] ?? 0) !== $idReservation || (string)$byKey['tipo'] !== 'ENVIO_REMOTO_NO_ACEPTADO') {
                    throw new \RuntimeException('FISCAL_CUPO_EVENTO_REMOTO_CONFLICTO');
                }
                $pdo->commit();
                return $this->reservationPayload($reservation);
            }
            if ((string)$reservation['estado'] !== 'RESERVADA') throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');
            if ($this->hasRemoteEvent($pdo, $idReservation, 'RESERVA_REMOTA_CONFIRMADA')) {
                throw new \RuntimeException('FISCAL_CUPO_ENVIO_REMOTO_YA_ACEPTADO');
            }
            $pendingSend = $this->pendingRemoteSend($pdo, $idReservation);
            if ($pendingSend === null) {
                if ($this->hasRemoteEvent($pdo, $idReservation, 'ENVIO_REMOTO_NO_ACEPTADO')) {
                    throw new \RuntimeException('FISCAL_CUPO_ENVIO_REMOTO_NO_ACEPTADO_CONFLICTO');
                }
                throw new \RuntimeException('FISCAL_CUPO_ENVIO_REMOTO_NO_ENCONTRADO');
            }

            $event = $pdo->prepare('
                INSERT INTO admin.fiscal_cupo_evento_remoto (
                    id_reserva, id_movimiento, id_empresa, id_asignacion, tipo, efecto_cupos,
                    id_referencia_remota, clave_idempotencia, estado_conciliacion,
                    metadata_segura, ocurrido_at, conciliado_at, created_at
                ) VALUES (
                    :reservation, NULL, :company, :assignment, \'ENVIO_REMOTO_NO_ACEPTADO\', 0,
                    NULL, :key, \'RESUELTO\', :metadata::jsonb, now(), now(), now()
                )
            ');
            $event->execute([
                ':reservation' => $idReservation,
                ':company' => (int)$reservation['id_empresa'],
                ':assignment' => (int)$reservation['id_asignacion_fiscal'],
                ':key' => $input['clave_idempotencia'],
                ':metadata' => json_encode(['motivo_seguro' => $input['motivo_seguro'], 'actor' => $technicalActor], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            $resolve = $pdo->prepare('
                UPDATE admin.fiscal_cupo_evento_remoto
                SET estado_conciliacion = \'RESUELTO\', conciliado_at = now()
                WHERE id_evento_remoto = :event
                  AND estado_conciliacion = \'PENDIENTE\'
            ');
            $resolve->execute([':event' => (int)$pendingSend['id_evento_remoto']]);

            $assignment = $this->assignmentForUpdate($pdo, (int)$reservation['id_asignacion_fiscal']);
            if ($assignment === null) throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');
            $this->movement(
                $pdo,
                (int)$assignment['id_asignacion'],
                'ENVIO_REMOTO_NO_ACEPTADO',
                1,
                (int)$assignment['cantidad_disponible'],
                $input['motivo_seguro'] ?? 'Laravel no aceptó la emisión antes de crear documento remoto',
                null,
                $technicalActor,
                (string)$reservation['tipo_documento'] . ':' . (string)$reservation['id_documento_tenant'],
                'ENVIO_REMOTO_NO_ACEPTADO:' . $idReservation . ':' . $input['clave_idempotencia'],
            );
            $this->audit($pdo, 'FISCAL_CUPO_ENVIO_REMOTO_NO_ACEPTADO', $idReservation, (int)$reservation['id_empresa'], ['id_reserva' => $idReservation], $technicalActor);
            $pdo->commit();
            return $this->reservationPayload($reservation);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function remoteReservationAccepted(PDO $pdo, int $idReservation, array $body, string $technicalActor = 'pos_saas'): array
    {
        return $this->recordRemoteEvent($pdo, $idReservation, 'RESERVA_REMOTA_CONFIRMADA', -1, $body, $technicalActor);
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function remoteReleaseConfirmed(PDO $pdo, int $idReservation, array $body, string $technicalActor = 'pos_saas'): array
    {
        $this->assertFinalRelease($body);
        return $this->recordRemoteEvent($pdo, $idReservation, 'LIBERACION_REMOTA_CONFIRMADA', 1, $body, $technicalActor);
    }

    /** @return array<string,mixed> */
    public function companySummary(PDO $pdo, int $idEmpresa): array
    {
        $this->assertStorage($pdo);
        $st = $pdo->prepare('
            SELECT
                COALESCE(SUM(cantidad_asignada) FILTER (WHERE estado IN (\'ACTIVA\', \'AGOTADA\') AND periodo_hasta >= CURRENT_DATE), 0) AS asignados,
                COALESCE(SUM(cantidad_reservada) FILTER (WHERE estado IN (\'ACTIVA\', \'AGOTADA\', \'VENCIDA_CON_RESERVAS\')), 0) AS reservados,
                COALESCE(SUM(cantidad_consumida), 0) AS consumidos,
                COALESCE(SUM(cantidad_disponible) FILTER (WHERE estado = \'ACTIVA\' AND periodo_hasta >= CURRENT_DATE), 0) AS disponibles
            FROM admin.fiscal_cupo_asignacion
            WHERE id_empresa = :empresa
        ');
        $st->execute([':empresa' => $idEmpresa]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'id_empresa' => $idEmpresa,
            'asignados' => (int)($row['asignados'] ?? 0),
            'reservados' => (int)($row['reservados'] ?? 0),
            'consumidos' => (int)($row['consumidos'] ?? 0),
            'disponibles' => (int)($row['disponibles'] ?? 0),
        ];
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    private function recordRemoteEvent(PDO $pdo, int $idReservation, string $type, int $effect, array $body, string $technicalActor): array
    {
        $input = $this->remoteEventInput($body, $type);
        $pdo->beginTransaction();
        try {
            $this->lock($pdo);
            // Keep the lock order compatible with snapshot persistence:
            // lease row first, then global capacity advisory lock.
            if ($type === 'ENVIO_REMOTO_INICIADO') {
                $this->lease->assertRemoteStartAllowed($pdo);
            }
            $this->lockGlobalCapacity($pdo);
            $reservation = $this->reservationById($pdo, $idReservation);
            if ($reservation === null) throw new \RuntimeException('FISCAL_CUPO_RESERVA_NO_ENCONTRADA');
            if ((string)$reservation['estado'] !== 'RESERVADA') throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');

            $existing = $this->remoteEventByKey($pdo, $input['clave_idempotencia']);
            if ($existing !== null) {
                if ((int)$existing['id_reserva'] !== $idReservation || (string)$existing['tipo'] !== $type) {
                    throw new \RuntimeException('FISCAL_CUPO_EVENTO_REMOTO_CONFLICTO');
                }
                $pdo->commit();
                return $this->reservationPayload($reservation);
            }
            if ($type === 'RESERVA_REMOTA_CONFIRMADA' && $this->hasRemoteEvent($pdo, $idReservation, $type)) {
                throw new \RuntimeException('FISCAL_CUPO_EVENTO_REMOTO_CONFLICTO');
            }
            if ($type === 'LIBERACION_REMOTA_CONFIRMADA' && !$this->hasRemoteEvent($pdo, $idReservation, 'RESERVA_REMOTA_CONFIRMADA')) {
                throw new \RuntimeException('FISCAL_CUPO_RESERVA_REMOTA_REQUERIDA');
            }

            $insert = $pdo->prepare('
                INSERT INTO admin.fiscal_cupo_evento_remoto (
                    id_reserva, id_movimiento, id_empresa, id_asignacion, tipo, efecto_cupos,
                    id_referencia_remota, clave_idempotencia, estado_conciliacion,
                    metadata_segura, ocurrido_at, created_at
                ) VALUES (
                    :reservation, NULL, :company, :assignment, :type, :effect,
                    :remote_reference, :key, :state,
                    :metadata::jsonb, now(), now()
                )
            ');
            $insert->execute([
                ':reservation' => $idReservation,
                ':company' => (int)$reservation['id_empresa'],
                ':assignment' => (int)$reservation['id_asignacion_fiscal'],
                ':type' => $type,
                ':effect' => $effect,
                ':remote_reference' => $input['id_referencia_remota'],
                ':key' => $input['clave_idempotencia'],
                ':state' => $type === 'ENVIO_REMOTO_INICIADO' ? 'PENDIENTE' : 'PENDIENTE',
                ':metadata' => json_encode(['actor' => $technicalActor], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            if ($type !== 'ENVIO_REMOTO_INICIADO') {
                $resolved = $pdo->prepare('
                    UPDATE admin.fiscal_cupo_evento_remoto
                    SET estado_conciliacion = \'RESUELTO\', conciliado_at = now()
                    WHERE id_reserva = :reservation
                      AND tipo = \'ENVIO_REMOTO_INICIADO\'
                      AND estado_conciliacion = \'PENDIENTE\'
                ');
                $resolved->execute([':reservation' => $idReservation]);
            }
            if ($type === 'LIBERACION_REMOTA_CONFIRMADA') {
                $assignment = $this->assignmentForUpdate($pdo, (int)$reservation['id_asignacion_fiscal']);
                if ($assignment === null) throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');
                $this->releaseReserved($pdo, $assignment, $idReservation, $body, $technicalActor, $reservation, $this->isExpired($assignment));
            }
            $this->audit($pdo, 'FISCAL_CUPO_' . $type, $idReservation, (int)$reservation['id_empresa'], ['id_reserva' => $idReservation, 'tipo' => $type], $technicalActor);
            $pdo->commit();
            return $this->reservationPayload($reservation);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function transition(PDO $pdo, int $idReservation, string $target, array $body, string $technicalActor, bool $requiresRemoteReservation, bool $remoteReleaseConfirmed): array
    {
        $this->assertStorage($pdo);
        $pdo->beginTransaction();
        try {
            $this->lock($pdo);
            $reservation = $this->reservationById($pdo, $idReservation);
            if ($reservation === null) throw new \RuntimeException('FISCAL_CUPO_RESERVA_NO_ENCONTRADA');
            $state = (string)$reservation['estado'];
            if ($state === $target) {
                $pdo->commit();
                return $this->reservationPayload($reservation);
            }
            if ($state !== 'RESERVADA') throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');

            $hasRemoteReservation = $this->hasRemoteEvent($pdo, $idReservation, 'RESERVA_REMOTA_CONFIRMADA');
            if ($requiresRemoteReservation && !$hasRemoteReservation) {
                throw new \RuntimeException('FISCAL_CUPO_RESERVA_REMOTA_REQUERIDA');
            }
            if ($target === 'LIBERADA' && !$remoteReleaseConfirmed && $hasRemoteReservation) {
                throw new \RuntimeException('FISCAL_CUPO_LIBERACION_REMOTA_REQUERIDA');
            }

            // CONSUMO entra al libro global usado para calcular la bolsa;
            // comparte bloqueo con asignaciones y persistencia del snapshot.
            $this->lockGlobalCapacity($pdo);

            $assignment = $this->assignmentForUpdate($pdo, (int)$reservation['id_asignacion_fiscal']);
            if ($assignment === null) throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');
            $expired = $this->isExpired($assignment);
            if ($target === 'CONSUMIDA') {
                if (!$hasRemoteReservation) {
                    $this->recordLegacyConsumptionEffect($pdo, $reservation, $technicalActor);
                }
                $this->consumeReserved($pdo, (int)$assignment['id_asignacion'], $idReservation, $technicalActor, $reservation);
            } else {
                $this->releaseReserved($pdo, $assignment, $idReservation, $body, $technicalActor, $reservation, $expired);
            }
            $row = $this->reservationById($pdo, $idReservation);
            $this->audit($pdo, 'FISCAL_CUPO_' . $target, $idReservation, (int)$reservation['id_empresa'], ['id_reserva' => $idReservation, 'estado' => $target], $technicalActor);
            $pdo->commit();
            return $this->reservationPayload($row);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** @param array<string,mixed> $reservation */
    private function consumeReserved(PDO $pdo, int $idAssignment, int $idReservation, string $technicalActor, array $reservation): void
    {
        $assignment = $this->assignmentForUpdate($pdo, $idAssignment);
        if ($assignment === null) throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');
        $expired = $this->isExpired($assignment);
        $remainingReservations = max(0, (int)$assignment['cantidad_reservada'] - 1);
        $state = $expired ? ($remainingReservations > 0 ? 'VENCIDA_CON_RESERVAS' : 'VENCIDA') : (string)$assignment['estado'];
        $updateAssignment = $pdo->prepare('
            UPDATE admin.fiscal_cupo_asignacion
            SET cantidad_reservada = cantidad_reservada - 1,
                cantidad_consumida = cantidad_consumida + 1,
                estado = :state,
                updated_at = now()
            WHERE id_asignacion = :assignment AND cantidad_reservada > 0
            RETURNING cantidad_disponible
        ');
        $updateAssignment->execute([':assignment' => $idAssignment, ':state' => $state]);
        $balance = $updateAssignment->fetchColumn();
        if ($balance === false) throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');
        $st = $pdo->prepare('UPDATE admin.fiscal_cupo_reserva SET estado = \'CONSUMIDA\', fecha_consumo = now(), updated_at = now() WHERE id_reserva = :reservation');
        $st->execute([':reservation' => $idReservation]);
        $this->movement($pdo, $idAssignment, 'CONSUMO', 1, (int)$balance, 'Documento fiscal aceptado', null, $technicalActor, (string)$reservation['tipo_documento'] . ':' . (string)$reservation['id_documento_tenant'], 'CONSUMO:' . $idReservation);
        $this->finalizeExpiredBackingIfPossible($pdo, $idAssignment);
    }

    /** @param array<string,mixed> $assignment @param array<string,mixed> $body @param array<string,mixed> $reservation */
    private function releaseReserved(PDO $pdo, array $assignment, int $idReservation, array $body, string $technicalActor, array $reservation, bool $expired): void
    {
        $reason = trim((string)($body['motivo_liberacion'] ?? ''));
        $remainingReservations = max(0, (int)$assignment['cantidad_reservada'] - 1);
        if ($expired) {
            $state = $remainingReservations > 0 ? 'VENCIDA_CON_RESERVAS' : 'VENCIDA';
            $update = $pdo->prepare('
                UPDATE admin.fiscal_cupo_asignacion
                SET cantidad_reservada = cantidad_reservada - 1,
                    cantidad_vencida = cantidad_vencida + 1,
                    estado = :state,
                    updated_at = now()
                WHERE id_asignacion = :assignment AND cantidad_reservada > 0
                RETURNING cantidad_disponible
            ');
            $update->execute([':assignment' => (int)$assignment['id_asignacion'], ':state' => $state]);
        } else {
            $update = $pdo->prepare('
                UPDATE admin.fiscal_cupo_asignacion
                SET cantidad_reservada = cantidad_reservada - 1,
                    cantidad_disponible = cantidad_disponible + 1,
                    estado = \'ACTIVA\',
                    updated_at = now()
                WHERE id_asignacion = :assignment AND cantidad_reservada > 0
                RETURNING cantidad_disponible
            ');
            $update->execute([':assignment' => (int)$assignment['id_asignacion']]);
        }
        $balance = $update->fetchColumn();
        if ($balance === false) throw new \RuntimeException('FISCAL_CUPO_TRANSICION_INVALIDA');
        $st = $pdo->prepare('
            UPDATE admin.fiscal_cupo_reserva
            SET estado = \'LIBERADA\', motivo_liberacion = :reason, fecha_liberacion = now(), updated_at = now()
            WHERE id_reserva = :reservation
        ');
        $st->execute([':reservation' => $idReservation, ':reason' => $reason]);
        $this->movement($pdo, (int)$assignment['id_asignacion'], 'LIBERACION', 1, (int)$balance, $reason, null, $technicalActor, (string)$reservation['tipo_documento'] . ':' . (string)$reservation['id_documento_tenant'], 'LIBERACION:' . $idReservation);
        $this->finalizeExpiredBackingIfPossible($pdo, (int)$assignment['id_asignacion']);
    }

    /** @param array<string,mixed> $reservation */
    private function recordLegacyConsumptionEffect(PDO $pdo, array $reservation, string $technicalActor): void
    {
        $idReservation = (int)$reservation['id_reserva'];
        $st = $pdo->prepare('
            INSERT INTO admin.fiscal_cupo_evento_remoto (
                id_reserva, id_movimiento, id_empresa, id_asignacion, tipo, efecto_cupos,
                clave_idempotencia, estado_conciliacion, metadata_segura, ocurrido_at, created_at
            ) VALUES (
                :reservation, NULL, :company, :assignment, \'CONSUMO_LEGACY\', -1,
                :key, \'PENDIENTE\', :metadata::jsonb, now(), now()
            )
            ON CONFLICT (clave_idempotencia) DO NOTHING
        ');
        $st->execute([
            ':reservation' => $idReservation,
            ':company' => (int)$reservation['id_empresa'],
            ':assignment' => (int)$reservation['id_asignacion_fiscal'],
            ':key' => 'CONSUMO_LEGACY:RESERVA:' . $idReservation,
            ':metadata' => json_encode(['origen' => 'COMPATIBILIDAD_POS', 'actor' => $technicalActor], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return array<string,mixed>|null */
    private function selectAssignable(PDO $pdo, int $idEmpresa): ?array
    {
        $st = $pdo->prepare('
            SELECT *
            FROM admin.fiscal_cupo_asignacion
            WHERE id_empresa = :empresa
              AND estado = \'ACTIVA\'
              AND periodo_desde <= CURRENT_DATE
              AND periodo_hasta >= CURRENT_DATE
              AND cantidad_disponible > 0
            ORDER BY periodo_hasta ASC, created_at ASC, id_asignacion ASC
            LIMIT 1
            FOR UPDATE
        ');
        $st->execute([':empresa' => $idEmpresa]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function throwNoAssignable(PDO $pdo, int $idEmpresa): never
    {
        $st = $pdo->prepare('SELECT 1 FROM admin.fiscal_cupo_asignacion WHERE id_empresa = :empresa AND periodo_hasta < CURRENT_DATE LIMIT 1');
        $st->execute([':empresa' => $idEmpresa]);
        if ($st->fetchColumn()) throw new \RuntimeException('FISCAL_CUPO_ASIGNACION_VENCIDA');
        $st = $pdo->prepare('SELECT 1 FROM admin.fiscal_cupo_asignacion WHERE id_empresa = :empresa AND estado IN (\'ACTIVA\', \'AGOTADA\') LIMIT 1');
        $st->execute([':empresa' => $idEmpresa]);
        if ($st->fetchColumn()) throw new \RuntimeException('FISCAL_CUPO_AGOTADO');
        throw new \RuntimeException('FISCAL_CUPO_SIN_ASIGNACION_VIGENTE');
    }

    /** @param array<string,mixed> $body */
    private function assertFinalRelease(array $body): void
    {
        $classification = strtoupper(trim((string)($body['clasificacion_final'] ?? '')));
        if (!in_array($classification, ['RECHAZO_FINAL', 'NO_EMITIDA_FINAL'], true)) {
            throw new InvalidArgumentException('FISCAL_CUPO_LIBERACION_NO_PERMITIDA');
        }
        $reason = trim((string)($body['motivo_liberacion'] ?? ''));
        if (mb_strlen($reason) < 10) throw new InvalidArgumentException('FISCAL_CUPO_MOTIVO_LIBERACION_MINIMO_10');
    }

    /** @param array<string,mixed> $body @return array{id_empresa:int,tipo_documento:string,id_documento_tenant:string,clave_idempotencia:string,fecha_documento:?string,origen:string} */
    private function reserveInput(array $body): array
    {
        $idEmpresa = filter_var($body['id_empresa'] ?? null, FILTER_VALIDATE_INT);
        if ($idEmpresa === false || (int)$idEmpresa <= 0) throw new InvalidArgumentException('FISCAL_CUPO_EMPRESA_INVALIDA');
        $type = strtoupper(trim((string)($body['tipo_documento'] ?? '')));
        if (!in_array($type, ['FACTURA', 'NOTA_CREDITO', 'NOTA_DEBITO'], true)) throw new InvalidArgumentException('FISCAL_CUPO_TIPO_DOCUMENTO_INVALIDO');
        $document = $this->requiredText($body['id_documento_tenant'] ?? null, 120, 'FISCAL_CUPO_DOCUMENTO_REQUERIDO');
        $key = $this->requiredText($body['clave_idempotencia'] ?? null, 120, 'FISCAL_CUPO_CLAVE_IDEMPOTENCIA_REQUERIDA');
        $origin = strtoupper(trim((string)($body['origen'] ?? 'POS')));
        if (!in_array($origin, ['POS', 'SOPORTE'], true)) throw new InvalidArgumentException('FISCAL_CUPO_ORIGEN_INVALIDO');
        $date = $body['fecha_documento'] ?? null;
        if ($date !== null && trim((string)$date) !== '') {
            try { $date = (new DateTimeImmutable((string)$date))->format(DATE_ATOM); } catch (\Throwable) { throw new InvalidArgumentException('FISCAL_CUPO_FECHA_DOCUMENTO_INVALIDA'); }
        } else $date = null;
        return ['id_empresa' => (int)$idEmpresa, 'tipo_documento' => $type, 'id_documento_tenant' => $document, 'clave_idempotencia' => $key, 'fecha_documento' => $date, 'origen' => $origin];
    }

    /** @return array<string,mixed>|null */
    private function reservationByKey(PDO $pdo, int $idEmpresa, string $key): ?array
    {
        $st = $pdo->prepare('SELECT * FROM admin.fiscal_cupo_reserva WHERE id_empresa = :empresa AND clave_idempotencia = :key FOR UPDATE');
        $st->execute([':empresa' => $idEmpresa, ':key' => $key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function reservationByDocument(PDO $pdo, int $idEmpresa, string $type, string $document): ?array
    {
        $st = $pdo->prepare('SELECT * FROM admin.fiscal_cupo_reserva WHERE id_empresa = :empresa AND tipo_documento = :type AND id_documento_tenant = :document FOR UPDATE');
        $st->execute([':empresa' => $idEmpresa, ':type' => $type, ':document' => $document]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function reservationById(PDO $pdo, int $idReservation): ?array
    {
        $st = $pdo->prepare('SELECT * FROM admin.fiscal_cupo_reserva WHERE id_reserva = :id FOR UPDATE');
        $st->execute([':id' => $idReservation]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function remoteEventByKey(PDO $pdo, string $key): ?array
    {
        $st = $pdo->prepare('SELECT id_reserva, tipo FROM admin.fiscal_cupo_evento_remoto WHERE clave_idempotencia = :key FOR UPDATE');
        $st->execute([':key' => $key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function hasRemoteEvent(PDO $pdo, int $idReservation, string $type): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM admin.fiscal_cupo_evento_remoto WHERE id_reserva = :reservation AND tipo = :type LIMIT 1');
        $st->execute([':reservation' => $idReservation, ':type' => $type]);
        return (bool)$st->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    private function pendingRemoteSend(PDO $pdo, int $idReservation): ?array
    {
        $st = $pdo->prepare('
            SELECT id_evento_remoto
            FROM admin.fiscal_cupo_evento_remoto
            WHERE id_reserva = :reservation
              AND tipo = \'ENVIO_REMOTO_INICIADO\'
              AND estado_conciliacion = \'PENDIENTE\'
            ORDER BY id_evento_remoto DESC
            LIMIT 1
            FOR UPDATE
        ');
        $st->execute([':reservation' => $idReservation]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function assignmentForUpdate(PDO $pdo, int $idAssignment): ?array
    {
        $st = $pdo->prepare('SELECT *, periodo_hasta < CURRENT_DATE AS vencida FROM admin.fiscal_cupo_asignacion WHERE id_asignacion = :id FOR UPDATE');
        $st->execute([':id' => $idAssignment]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $existing @param array<string,mixed> $input */
    private function assertCompatibleReservation(array $existing, array $input): void
    {
        if ((string)$existing['tipo_documento'] !== $input['tipo_documento'] || (string)$existing['id_documento_tenant'] !== $input['id_documento_tenant'] || (string)$existing['origen'] !== $input['origen']) {
            throw new \RuntimeException('FISCAL_CUPO_RESERVA_CONFLICTO');
        }
    }

    /** @param array<string,mixed>|null $row @return array<string,mixed> */
    private function reservationPayload(?array $row): array
    {
        if ($row === null) throw new \RuntimeException('FISCAL_CUPO_RESERVA_NO_ENCONTRADA');
        return [
            'id_reserva' => (int)$row['id_reserva'],
            'estado' => (string)$row['estado'],
            'id_empresa' => (int)$row['id_empresa'],
            'tipo_documento' => (string)$row['tipo_documento'],
            'id_documento_tenant' => (string)$row['id_documento_tenant'],
            'clave_idempotencia' => (string)$row['clave_idempotencia'],
        ];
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

    private function movement(PDO $pdo, int $idAssignment, string $type, int $quantity, int $balance, string $reason, ?int $actorId, string $actorTechnical, string $document, string $key): void
    {
        $st = $pdo->prepare('
            INSERT INTO admin.fiscal_cupo_movimiento
                (id_asignacion, tipo, cantidad, saldo_posterior, motivo, actor_id, actor_tipo, actor_tecnico, id_documento_fiscal, idempotency_key, created_at)
            VALUES (:assignment, :type, :quantity, :balance, :reason, :actor, \'INTERNO\', :technical, :document, :key, now())
            ON CONFLICT (idempotency_key) WHERE idempotency_key IS NOT NULL DO NOTHING
        ');
        $st->execute([':assignment' => $idAssignment, ':type' => $type, ':quantity' => $quantity, ':balance' => $balance, ':reason' => $reason, ':actor' => $actorId, ':technical' => $actorTechnical, ':document' => $document, ':key' => $key]);
    }

    private function finalizeExpiredBackingIfPossible(PDO $pdo, int $idAssignment): void
    {
        $assignment = $this->assignmentForUpdate($pdo, $idAssignment);
        if ($assignment === null || !in_array((string)$assignment['estado'], ['VENCIDA', 'VENCIDA_CON_RESERVAS'], true)) return;
        $this->rebalanceExpiredBackings($pdo, $idAssignment, (int)$assignment['cantidad_reservada']);
    }

    private function rebalanceExpiredBackings(PDO $pdo, int $idAssignment, int $keep): void
    {
        $st = $pdo->prepare('SELECT id_compra_externa, cantidad_respaldada FROM admin.fiscal_cupo_asignacion_respaldo WHERE id_asignacion = :assignment ORDER BY id_compra_externa FOR UPDATE');
        $st->execute([':assignment' => $idAssignment]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $retained = min($keep, (int)$row['cantidad_respaldada']);
            $keep -= $retained;
            $update = $pdo->prepare('UPDATE admin.fiscal_cupo_asignacion_respaldo SET cantidad_liberada = cantidad_respaldada - :retain WHERE id_asignacion = :assignment AND id_compra_externa = :purchase');
            $update->execute([':retain' => $retained, ':assignment' => $idAssignment, ':purchase' => (int)$row['id_compra_externa']]);
        }
    }

    private function requiredText(mixed $value, int $max, string $error): string
    {
        $text = trim((string)$value);
        if ($text === '') throw new InvalidArgumentException($error);
        if (mb_strlen($text) > $max) throw new InvalidArgumentException('FISCAL_CUPO_TEXTO_DEMASIADO_LARGO');
        return $text;
    }

    /** @param array<string,mixed> $body @return array{clave_idempotencia:string,id_referencia_remota:?string} */
    private function remoteEventInput(array $body, string $type): array
    {
        $key = $this->requiredText($body['clave_idempotencia'] ?? null, 160, 'FISCAL_CUPO_CLAVE_IDEMPOTENCIA_REQUERIDA');
        $reference = $this->optionalText($body['id_referencia_remota'] ?? null, 160);
        if (in_array($type, ['RESERVA_REMOTA_CONFIRMADA', 'LIBERACION_REMOTA_CONFIRMADA'], true) && $reference === null) {
            throw new InvalidArgumentException('FISCAL_CUPO_REFERENCIA_REMOTA_REQUERIDA');
        }
        return ['clave_idempotencia' => $key, 'id_referencia_remota' => $reference];
    }

    /** @param array<string,mixed> $body @return array{clave_idempotencia:string,motivo_seguro:?string} */
    private function remoteNotAcceptedInput(array $body): array
    {
        $key = $this->requiredText($body['clave_idempotencia'] ?? null, 160, 'FISCAL_CUPO_CLAVE_IDEMPOTENCIA_REQUERIDA');
        $reason = $this->optionalText($body['motivo_seguro'] ?? null, 280);
        if ($reason !== null && preg_match('/(?:sqlstate|exception|stack|trace|token|password|bearer|https?:\/\/)/i', $reason)) {
            throw new InvalidArgumentException('FISCAL_CUPO_MOTIVO_SEGURO_INVALIDO');
        }
        return ['clave_idempotencia' => $key, 'motivo_seguro' => $reason];
    }

    private function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null) return null;
        $text = trim((string)$value);
        if ($text === '') return null;
        if (mb_strlen($text) > $max) throw new InvalidArgumentException('FISCAL_CUPO_TEXTO_DEMASIADO_LARGO');
        return $text;
    }

    /** @param array<string,mixed> $assignment */
    private function isExpired(array $assignment): bool
    {
        return in_array(strtolower((string)($assignment['vencida'] ?? '')), ['1', 't', 'true'], true);
    }

    private function audit(PDO $pdo, string $action, int $idReservation, int $idEmpresa, array $after, string $actor): void
    {
        $st = $pdo->prepare('
            INSERT INTO admin.audit_log (actor_id, actor_email, action, target_type, target_id, before, after, ip, user_agent)
            VALUES (NULL, :actor, :action, \'fiscal_cupo_reserva\', :target, NULL, :after::jsonb, :ip, :ua)
        ');
        $st->execute([':actor' => $actor, ':action' => $action, ':target' => $idReservation, ':after' => json_encode(array_merge(['id_empresa' => $idEmpresa], $after), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), ':ip' => $_SERVER['REMOTE_ADDR'] ?? null, ':ua' => $_SERVER['HTTP_USER_AGENT'] ?? null]);
    }
}
