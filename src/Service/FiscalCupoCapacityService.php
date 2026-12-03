<?php

declare(strict_types=1);

namespace PosAdmin\Service;

use PDO;

/**
 * Calcula la bolsa global sin descontar dos veces operaciones ya reflejadas por
 * Laravel. El saldo remoto es un ancla; los eventos remotos posteriores se
 * proyectan hasta que una lectura posterior los concilia explícitamente.
 */
final class FiscalCupoCapacityService
{
    public const ACTIVE_ASSIGNMENT_STATE = 'ACTIVA';

    /** @return array<string,mixed> */
    public function summary(PDO $pdo): array
    {
        $this->assertStorage($pdo);
        $latestSuccess = $this->latestSuccessfulSync($pdo);
        $latestAttempt = $this->latestAttempt($pdo);
        $base = $latestSuccess === null ? null : (int)$latestSuccess['cupos_disponibles'];
        $remoteDelta = $this->pendingRemoteDelta($pdo);
        $localCommitment = $this->localCommitment($pdo);
        $reasons = $this->outdatedReasons($pdo, $latestSuccess, $latestAttempt);
        $blocked = $reasons !== [];
        $virtual = self::virtualExternalBalance($base, $remoteDelta);
        $available = self::availableForAssignment($virtual, $localCommitment, $blocked);

        return [
            // Compatibility field retained for the current admin frontend.
            'saldo_externo_laravel' => $base,
            'saldo_laravel_base' => $base,
            'delta_remoto_pendiente' => $remoteDelta,
            'saldo_laravel_virtual' => $virtual,
            'compromiso_local_no_reflejado' => $localCommitment,
            'comprometido_internamente' => $localCommitment,
            'disponible_para_asignar' => $available,
            'estado_externo' => self::externalState($base, $blocked),
            'estado_conciliacion' => $blocked ? 'REQUIERE_CONCILIACION' : 'VIGENTE',
            'ultima_sincronizacion_exitosa' => $latestSuccess,
            'ultima_consulta' => $latestAttempt,
            'alerta_conciliacion' => $blocked || ($available !== null && $available < 0),
            'motivos_desactualizacion' => $reasons,
        ];
    }

    public static function availableToAssign(int $externalBalance, int $committed): int
    {
        return $externalBalance - $committed;
    }

    public static function virtualExternalBalance(?int $base, int $pendingRemoteDelta): ?int
    {
        return $base === null ? null : $base + $pendingRemoteDelta;
    }

    public static function calculateLocalCommitment(int $assignmentAvailable, int $localReservations): int
    {
        return max(0, $assignmentAvailable) + max(0, $localReservations);
    }

    public static function availableForAssignment(?int $externalBalance, int $committed, bool $blocked): ?int
    {
        if ($externalBalance === null || $blocked) return null;
        return self::availableToAssign($externalBalance, $committed);
    }

    public static function externalState(?int $externalBalance, bool $blocked): string
    {
        if ($externalBalance === null) return 'SIN_SALDO_VERIFICADO';
        return $blocked ? 'DESACTUALIZADO' : 'VIGENTE';
    }

    /** @param array<string,mixed>|null $latestSuccess */
    public function isExternalBalanceOutdated(PDO $pdo, ?array $latestSuccess = null, ?array $latestAttempt = null): bool
    {
        $latestSuccess ??= $this->latestSuccessfulSync($pdo);
        $latestAttempt ??= $this->latestAttempt($pdo);
        return $this->outdatedReasons($pdo, $latestSuccess, $latestAttempt) !== [];
    }

    /** @return array<string,mixed>|null */
    public function latestSuccessfulSync(PDO $pdo, bool $forUpdate = false): ?array
    {
        $sql = '
            SELECT id_sincronizacion, cupos_disponibles, response_hash, resumen,
                   estado_conciliacion, motivo_conciliacion, consultado_at, created_at, updated_at
            FROM admin.fiscal_laravel_sincronizacion
            WHERE estado = \'EXITOSA\'
            ORDER BY consultado_at DESC, id_sincronizacion DESC
            LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '');
        $row = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->normalizeSync($row) : null;
    }

    /**
     * Only local promises not yet represented by Laravel are commitments:
     * available assignment balance plus reservations that never reached Laravel.
     */
    public function localCommitment(PDO $pdo): int
    {
        $available = (int)$pdo->query('
            SELECT COALESCE(SUM(cantidad_disponible), 0)
            FROM admin.fiscal_cupo_asignacion
            WHERE estado IN (\'ACTIVA\', \'AGOTADA\', \'VENCIDA_CON_RESERVAS\')
              AND (periodo_hasta >= CURRENT_DATE OR cantidad_reservada > 0)
        ')->fetchColumn();
        $localReservations = (int)$pdo->query('
            SELECT COUNT(*)
            FROM admin.fiscal_cupo_reserva r
            WHERE r.estado = \'RESERVADA\'
              AND NOT EXISTS (
                  SELECT 1
                  FROM admin.fiscal_cupo_evento_remoto e
                  WHERE e.id_reserva = r.id_reserva
                    AND e.tipo = \'RESERVA_REMOTA_CONFIRMADA\'
              )
        ')->fetchColumn();
        return self::calculateLocalCommitment($available, $localReservations);
    }

    /** @return array{delta:int,incertidumbres:int} */
    public function pendingRemoteEffect(PDO $pdo): array
    {
        $row = $pdo->query('
            SELECT
                COALESCE(SUM(efecto_cupos) FILTER (WHERE estado_conciliacion = \'PENDIENTE\'), 0) AS delta,
                COUNT(*) FILTER (WHERE tipo = \'ENVIO_REMOTO_INICIADO\' AND estado_conciliacion = \'PENDIENTE\') AS incertidumbres
            FROM admin.fiscal_cupo_evento_remoto
        ')->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['delta' => (int)($row['delta'] ?? 0), 'incertidumbres' => (int)($row['incertidumbres'] ?? 0)];
    }

    public function pendingRemoteDelta(PDO $pdo): int
    {
        return $this->pendingRemoteEffect($pdo)['delta'];
    }

    public function assertStorage(PDO $pdo): void
    {
        foreach ([
            'admin.fiscal_laravel_sincronizacion',
            'admin.fiscal_laravel_compra',
            'admin.fiscal_cupo_asignacion',
            'admin.fiscal_cupo_asignacion_respaldo',
            'admin.fiscal_cupo_movimiento',
            'admin.fiscal_cupo_reserva',
            'admin.fiscal_cupo_evento_remoto',
        ] as $table) {
            $st = $pdo->prepare('SELECT to_regclass(:table_name) IS NOT NULL');
            $st->execute([':table_name' => $table]);
            if (!$this->toBool($st->fetchColumn())) {
                throw new \RuntimeException('FISCAL_CUPOS_SCHEMA_MISSING');
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function latestAttempt(PDO $pdo): ?array
    {
        $row = $pdo->query('
            SELECT id_sincronizacion, estado, cupos_disponibles, error_code,
                   estado_conciliacion, motivo_conciliacion, consultado_at, created_at, updated_at
            FROM admin.fiscal_laravel_sincronizacion
            ORDER BY consultado_at DESC, id_sincronizacion DESC
            LIMIT 1
        ')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return null;
        return [
            'id_sincronizacion' => (int)$row['id_sincronizacion'],
            'estado' => (string)$row['estado'],
            'cupos_disponibles' => $row['cupos_disponibles'] === null ? null : (int)$row['cupos_disponibles'],
            'error_code' => $row['error_code'] === null ? null : (string)$row['error_code'],
            'estado_conciliacion' => $row['estado_conciliacion'] ?? null,
            'motivo_conciliacion' => $row['motivo_conciliacion'] ?? null,
            'consultado_at' => $row['consultado_at'] ?? null,
        ];
    }

    /** @param array<string,mixed>|null $latestSuccess @param array<string,mixed>|null $latestAttempt @return list<string> */
    private function outdatedReasons(PDO $pdo, ?array $latestSuccess, ?array $latestAttempt): array
    {
        $reasons = [];
        if ($latestSuccess === null) $reasons[] = 'SIN_SALDO_VERIFICADO';
        if ($latestAttempt !== null && (string)$latestAttempt['estado'] === 'ERROR') {
            $reasons[] = 'ULTIMA_SINCRONIZACION_FALLO';
        }
        if ($latestSuccess !== null && (string)($latestSuccess['estado_conciliacion'] ?? 'VIGENTE') !== 'VIGENTE') {
            $reasons[] = 'DIFERENCIA_EXTERNA_SIN_EXPLICAR';
        }
        if ($this->pendingRemoteEffect($pdo)['incertidumbres'] > 0) {
            $reasons[] = 'OPERACION_REMOTA_INCIERTA';
        }
        return array_values(array_unique($reasons));
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalizeSync(array $row): array
    {
        return [
            'id_sincronizacion' => (int)$row['id_sincronizacion'],
            'cupos_disponibles' => (int)$row['cupos_disponibles'],
            'response_hash' => (string)($row['response_hash'] ?? ''),
            'resumen' => is_string($row['resumen'] ?? null) ? json_decode((string)$row['resumen'], true) : ($row['resumen'] ?? []),
            'estado_conciliacion' => (string)($row['estado_conciliacion'] ?? 'VIGENTE'),
            'motivo_conciliacion' => $row['motivo_conciliacion'] ?? null,
            'consultado_at' => $row['consultado_at'] ?? null,
        ];
    }

    private function toBool(mixed $value): bool
    {
        return in_array(strtolower(trim((string)$value)), ['1', 't', 'true', 'yes', 'on'], true);
    }
}
