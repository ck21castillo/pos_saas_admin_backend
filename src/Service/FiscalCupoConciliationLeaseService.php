<?php

declare(strict_types=1);

namespace PosAdmin\Service;

use PDO;

/** Durable, short-transaction lease around an external Laravel snapshot read. */
final class FiscalCupoConciliationLeaseService
{
    private const LEASE_KEY = 'GLOBAL';

    public function claim(PDO $pdo, string $reason = 'SINCRONIZACION_LARAVEL', int $seconds = 90): string
    {
        $this->assertStorage($pdo);
        $started = !$pdo->inTransaction();
        if ($started) $pdo->beginTransaction();
        try {
            $row = $this->rowForUpdate($pdo);
            $active = (string)$row['estado'] === 'EN_CURSO' && $this->toBool($row['vigente'] ?? false);
            if ($active) throw new \RuntimeException('FISCAL_CUPOS_CONCILIACION_EN_CURSO');
            if ($this->hasUncertainRemoteSend($pdo)) throw new \RuntimeException('FISCAL_CUPOS_ENVIO_REMOTO_INCIERTO');

            $token = bin2hex(random_bytes(32));
            $recovered = (string)$row['estado'] === 'EN_CURSO';
            $update = $pdo->prepare('
                UPDATE admin.fiscal_cupo_conciliacion_lease
                SET estado = \'EN_CURSO\', token_operacion = :token, iniciado_at = now(),
                    vence_at = now() + (:seconds || \' seconds\')::interval,
                    actualizado_at = now(), motivo_seguro = :reason
                WHERE clave = :key
            ');
            $update->execute([
                ':token' => $token,
                ':seconds' => max(30, min(300, $seconds)),
                ':reason' => $recovered ? 'LEASE_RECUPERADO:' . $reason : $reason,
                ':key' => self::LEASE_KEY,
            ]);
            if ($recovered) {
                $this->auditRecovery($pdo, (string)($row['token_operacion'] ?? ''));
            }
            if ($started) $pdo->commit();
            return $token;
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function assertHeld(PDO $pdo, string $token): void
    {
        $this->assertStorage($pdo);
        $row = $this->rowForUpdate($pdo);
        if (
            (string)$row['estado'] !== 'EN_CURSO'
            || !hash_equals((string)($row['token_operacion'] ?? ''), $token)
            || !$this->toBool($row['vigente'] ?? false)
        ) {
            throw new \RuntimeException('FISCAL_CUPOS_CONCILIACION_LEASE_INVALIDO');
        }
    }

    public function assertRemoteStartAllowed(PDO $pdo): void
    {
        $this->assertStorage($pdo);
        $row = $this->rowForUpdate($pdo);
        if ((string)$row['estado'] === 'EN_CURSO' && $this->toBool($row['vigente'] ?? false)) {
            throw new \RuntimeException('FISCAL_CUPOS_CONCILIACION_EN_CURSO');
        }
    }

    public function release(PDO $pdo, string $token): void
    {
        $this->assertStorage($pdo);
        $started = !$pdo->inTransaction();
        if ($started) $pdo->beginTransaction();
        try {
            $row = $this->rowForUpdate($pdo);
            if ((string)$row['estado'] === 'EN_CURSO' && hash_equals((string)($row['token_operacion'] ?? ''), $token)) {
                $st = $pdo->prepare('
                    UPDATE admin.fiscal_cupo_conciliacion_lease
                    SET estado = \'LIBRE\', token_operacion = NULL, iniciado_at = NULL,
                        vence_at = NULL, actualizado_at = now(), motivo_seguro = NULL
                    WHERE clave = :key
                ');
                $st->execute([':key' => self::LEASE_KEY]);
            }
            if ($started) $pdo->commit();
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function assertStorage(PDO $pdo): void
    {
        $st = $pdo->prepare('SELECT to_regclass(:table_name) IS NOT NULL');
        $st->execute([':table_name' => 'admin.fiscal_cupo_conciliacion_lease']);
        if (!in_array(strtolower((string)$st->fetchColumn()), ['1', 't', 'true'], true)) {
            throw new \RuntimeException('FISCAL_CUPOS_CONCILIACION_SCHEMA_MISSING');
        }
    }

    /** @return array<string,mixed> */
    private function rowForUpdate(PDO $pdo): array
    {
        $st = $pdo->prepare('SELECT *, vence_at > now() AS vigente FROM admin.fiscal_cupo_conciliacion_lease WHERE clave = :key FOR UPDATE');
        $st->execute([':key' => self::LEASE_KEY]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) throw new \RuntimeException('FISCAL_CUPOS_CONCILIACION_SCHEMA_MISSING');
        return $row;
    }

    private function hasUncertainRemoteSend(PDO $pdo): bool
    {
        $st = $pdo->query("SELECT 1 FROM admin.fiscal_cupo_evento_remoto WHERE tipo = 'ENVIO_REMOTO_INICIADO' AND estado_conciliacion = 'PENDIENTE' LIMIT 1");
        return (bool)$st->fetchColumn();
    }

    private function auditRecovery(PDO $pdo, string $previousToken): void
    {
        $exists = $pdo->query("SELECT to_regclass('admin.audit_log') IS NOT NULL")->fetchColumn();
        if (!$this->toBool($exists)) return;
        $st = $pdo->prepare('
            INSERT INTO admin.audit_log (actor_id, actor_email, action, target_type, target_id, before, after, ip, user_agent)
            VALUES (NULL, \'system:fiscal-lease\', \'FISCAL_CUPO_LEASE_RECUPERADO\', \'fiscal_cupo_conciliacion_lease\', NULL, :before::jsonb, :after::jsonb, NULL, NULL)
        ');
        $st->execute([
            ':before' => json_encode(['token_anterior_presente' => $previousToken !== ''], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':after' => json_encode(['clave' => self::LEASE_KEY], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    private function toBool(mixed $value): bool
    {
        return in_array(strtolower(trim((string)$value)), ['1', 't', 'true', 'yes', 'on'], true);
    }
}
