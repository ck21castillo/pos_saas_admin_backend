<?php

declare(strict_types=1);

function expectFiscalLease(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
$migration = (string)file_get_contents($root . '/database/manual/2026-11-30_fiscal_cupos_conciliacion_lease_control.sql');
$lease = (string)file_get_contents($root . '/src/Service/FiscalCupoConciliationLeaseService.php');
$coordinator = (string)file_get_contents($root . '/src/Service/FiscalCupoReconciliationCoordinator.php');
$sync = (string)file_get_contents($root . '/src/Service/FiscalCupoSyncService.php');
$reservation = (string)file_get_contents($root . '/src/Service/FiscalCupoReservationService.php');
$cli = (string)file_get_contents($root . '/bin/sync_fiscal_laravel_cupos.php');
$controller = (string)file_get_contents($root . '/src/Controller/AdminFiscalCupoController.php');

foreach ([
    'admin.fiscal_cupo_conciliacion_lease',
    "'GLOBAL'",
    "('LIBRE', 'EN_CURSO')",
    'token_operacion',
    'vence_at',
] as $required) {
    expectFiscalLease(str_contains($migration, $required), 'MIGRACION_LEASE_INCOMPLETA_' . $required);
}

expectFiscalLease(
    str_contains($lease, 'FISCAL_CUPOS_CONCILIACION_EN_CURSO')
    && str_contains($lease, 'FISCAL_CUPOS_ENVIO_REMOTO_INCIERTO')
    && str_contains($lease, 'assertRemoteStartAllowed')
    && str_contains($lease, 'FOR UPDATE'),
    'LEASE_DEBE_SER_DURABLE_Y_EXCLUSIVO'
);
expectFiscalLease(
    str_contains($coordinator, '$this->lease->claim')
    && str_contains($coordinator, '$client->fetchPurchases()')
    && str_contains($coordinator, '$this->sync->apply')
    && str_contains($coordinator, 'finally'),
    'ORQUESTADOR_DEBE_RECLAMAR_ANTES_DE_HTTP_Y_LIBERAR_SIEMPRE'
);
expectFiscalLease(
    str_contains($sync, 'assertHeld')
    && str_contains($sync, 'string $leaseToken')
    && str_contains($reservation, 'assertRemoteStartAllowed'),
    'SNAPSHOT_Y_ENVIO_REMOTO_DEBEN_RESPETAR_EL_LEASE'
);
expectFiscalLease(
    str_contains($reservation, 'recordLegacyConsumptionEffect')
    && str_contains($reservation, 'CONSUMO_LEGACY:RESERVA:')
    && str_contains($reservation, 'ON CONFLICT (clave_idempotencia) DO NOTHING'),
    'CONSUMO_LEGACY_DEBE_SER_IDEMPOTENTE'
);
expectFiscalLease(
    str_contains($reservation, 'public function dianAccepted')
    && str_contains($reservation, "'CONSUMIDA', \$body, \$technicalActor, true, false"),
    'DIAN_ACEPTADO_DEBE_EXIGIR_RESERVA_REMOTA_CONFIRMADA'
);
expectFiscalLease(
    str_contains($cli, 'FiscalCupoReconciliationCoordinator')
    && str_contains($controller, 'FiscalCupoReconciliationCoordinator')
    && str_contains($cli, 'dry-run never writes a lease'),
    'CLI_Y_ENDPOINT_DEBEN_USAR_ORQUESTADOR_EN_APPLY'
);

echo "Lease de conciliacion fiscal: OK\n";
