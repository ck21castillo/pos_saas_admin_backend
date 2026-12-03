<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PosAdmin\Service\FiscalCupoCapacityService;

function expectFiscalContract(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
$migration = (string)file_get_contents($root . '/database/manual/2026-11-25_fiscal_laravel_cupos_control.sql');
$reconciliationMigration = (string)file_get_contents($root . '/database/manual/2026-11-30_fiscal_cupos_conciliacion_remota_control.sql');
$client = (string)file_get_contents($root . '/src/Service/FiscalLaravelTiendaClient.php');
$sync = (string)file_get_contents($root . '/src/Service/FiscalCupoSyncService.php');
$assignment = (string)file_get_contents($root . '/src/Service/FiscalCupoAssignmentService.php');
$capacity = (string)file_get_contents($root . '/src/Service/FiscalCupoCapacityService.php');
$reservation = (string)file_get_contents($root . '/src/Service/FiscalCupoReservationService.php');
$controller = (string)file_get_contents($root . '/src/Controller/AdminFiscalCupoController.php');
$internalController = (string)file_get_contents($root . '/src/Controller/InternalFiscalCupoController.php');
$routes = (string)file_get_contents($root . '/public/index.php');

foreach ([
    'admin.fiscal_laravel_sincronizacion',
    'admin.fiscal_laravel_compra',
    'admin.fiscal_cupo_asignacion',
    'admin.fiscal_cupo_asignacion_respaldo',
    'admin.fiscal_cupo_movimiento',
    'FISCAL_CUPO_MOVIMIENTO_INMUTABLE',
    'uq_fiscal_cupo_asignacion_idempotency',
] as $required) {
    expectFiscalContract(str_contains($migration, $required), 'MIGRACION_FISCAL_INCOMPLETA_' . $required);
}
foreach ([
    'admin.fiscal_cupo_evento_remoto',
    'RESERVA_REMOTA_CONFIRMADA',
    'LIBERACION_REMOTA_CONFIRMADA',
    'CONSUMO_LEGACY',
    'ENVIO_REMOTO_INICIADO',
    'estado_conciliacion',
    'id_sincronizacion_conciliada',
] as $required) {
    expectFiscalContract(str_contains($reconciliationMigration, $required), 'MIGRACION_CONCILIACION_INCOMPLETA_' . $required);
}

expectFiscalContract(
    str_contains($client, "private const ENDPOINT = '/api/v1/tienda/compras'")
    && str_contains($client, "'Authorization: Bearer ' . \$this->token")
    && !str_contains($client, 'CURLOPT_POST'),
    'CLIENTE_DEBE_SER_SOLO_LECTURA_CON_BEARER'
);
expectFiscalContract(
    str_contains($client, "data['cupos_disponibles']")
    && str_contains($client, 'purchasePage')
    && str_contains($client, 'MAX_PAGES'),
    'CLIENTE_DEBE_USAR_SALDO_OFICIAL_Y_PAGINACION'
);
expectFiscalContract(
    str_contains($sync, 'reconciliationForSnapshot')
    && str_contains($sync, 'markRemoteEffectsReconciled')
    && str_contains($sync, 'DIFERENCIA_EXTERNA_SIN_EXPLICAR')
    && str_contains($sync, 'pg_advisory_xact_lock'),
    'SINCRONIZACION_DEBE_CONCILIAR_EFECTOS_REMOTOS_BAJO_BLOQUEO'
);
expectFiscalContract(
    str_contains($assignment, 'pg_advisory_xact_lock')
    && str_contains($assignment, 'FOR UPDATE')
    && str_contains($assignment, 'FISCAL_CUPO_CAPACIDAD_INSUFICIENTE')
    && str_contains($assignment, 'FISCAL_CUPO_SALDO_DESACTUALIZADO'),
    'ASIGNACION_DEBE_BLOQUEAR_CONCURRENCIA_Y_VALIDAR_CAPACIDAD'
);
expectFiscalContract(
    str_contains($reservation, 'remoteSendStarted')
    && str_contains($reservation, 'remoteReservationAccepted')
    && str_contains($reservation, 'remoteReleaseConfirmed')
    && str_contains($reservation, 'FISCAL_CUPO_RESERVA_REMOTA_REQUERIDA')
    && str_contains($reservation, 'FISCAL_CUPO_LIBERACION_REMOTA_REQUERIDA'),
    'RESERVAS_DEBEN_SEPARAR_ESTADO_LOCAL_Y_CONFIRMACION_REMOTA'
);
expectFiscalContract(
    str_contains($routes, '/remoto/enviado')
    && str_contains($routes, '/remoto/aceptado')
    && str_contains($routes, '/remoto/liberado')
    && str_contains($routes, '/dian/aceptado')
    && str_contains($internalController, 'dianAccepted'),
    'CONTRATO_INTERNO_DEBE_REPORTAR_CICLO_REMOTO_Y_DIAN'
);

// 1-4. La bolsa 1.077 / empresa 2 con 300 asignados conserva 777 en todos
// los estados conocidos: consumo remoto pendiente, snapshot actualizado y
// reserva local aun no enviada a Laravel.
expectFiscalContract(
    FiscalCupoCapacityService::availableToAssign(1077, 300) === 777
    && FiscalCupoCapacityService::virtualExternalBalance(1077, -5) === 1072
    && FiscalCupoCapacityService::calculateLocalCommitment(295, 0) === 295
    && FiscalCupoCapacityService::availableForAssignment(1072, 295, false) === 777
    && FiscalCupoCapacityService::availableForAssignment(1072, 295, true) === null
    && FiscalCupoCapacityService::calculateLocalCommitment(299, 1) === 300
    && FiscalCupoCapacityService::availableForAssignment(1077, 300, false) === 777,
    'BOLSA_DEBE_MANTENER_777_SIN_DOBLE_DESCUENTO'
);
// 5-8. Solo la reserva confirmada mueve el delta remoto. La aceptación DIAN
// final no resta una segunda vez; una liberación confirmada compensa el delta.
expectFiscalContract(
    FiscalCupoCapacityService::virtualExternalBalance(1077, -1) === 1076
    && FiscalCupoCapacityService::availableForAssignment(1076, 299, false) === 777
    && FiscalCupoCapacityService::virtualExternalBalance(1076, 1) === 1077
    && FiscalCupoCapacityService::availableForAssignment(1077, 300, false) === 777
    && FiscalCupoCapacityService::availableForAssignment(1077, 0, false) === 1077,
    'RESERVAS_REMOTAS_LIBERACIONES_Y_VENCIMIENTOS_DEBEN_SER_CONSISTENTES'
);
expectFiscalContract(
    str_contains($capacity, 'compromiso_local_no_reflejado')
    && str_contains($capacity, 'delta_remoto_pendiente')
    && str_contains($capacity, 'OPERACION_REMOTA_INCIERTA')
    && !str_contains($capacity, 'consumedAfter'),
    'CAPACIDAD_NO_DEBE_RESTAR_CONSUMOS_CIEGAMENTE'
);
expectFiscalContract(
    str_contains($routes, "'/admin/fiscal/cupos/resumen'")
    && str_contains($routes, "'/admin/fiscal/cupos/sincronizaciones'")
    && str_contains($routes, 'requireAdmin();')
    && str_contains($controller, 'FiscalLaravelClientException')
    && !str_contains($controller, 'FISCAL_LARAVEL_API_TOKEN'),
    'API_FISCAL_DEBE_SER_INTERNA_Y_NO_FILTRAR_TOKEN'
);
expectFiscalContract(
    !str_contains($assignment, 'AdminTenantSyncService')
    && !str_contains($assignment, 'empresa_modulo')
    && !str_contains($assignment, 'empresa_permiso')
    && !str_contains($assignment, 'empresa_capacidad'),
    'ASIGNACION_FISCAL_NO_DEBE_ALTERAR_TENANTS_NI_ENTITLEMENTS'
);

echo "Contrato cupos fiscales Laravel: OK\n";
