<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

function expectFiscalReservationContract(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
$migration = (string)file_get_contents($root . '/database/manual/2026-11-25_fiscal_cupos_reservas_control.sql');
$reservation = (string)file_get_contents($root . '/src/Service/FiscalCupoReservationService.php');
$expiration = (string)file_get_contents($root . '/src/Service/FiscalCupoExpirationService.php');
$controller = (string)file_get_contents($root . '/src/Controller/InternalFiscalCupoController.php');
$routes = (string)file_get_contents($root . '/public/index.php');
$capacity = (string)file_get_contents($root . '/src/Service/FiscalCupoCapacityService.php');
$reconciliation = (string)file_get_contents($root . '/database/manual/2026-11-30_fiscal_cupos_conciliacion_remota_control.sql');

foreach ([
    'admin.fiscal_cupo_reserva',
    'fiscal_cupo_reserva_documento_uk',
    'fiscal_cupo_reserva_idempotencia_uk',
    "('RESERVADA', 'CONSUMIDA', 'LIBERADA')",
    "('FACTURA', 'NOTA_CREDITO', 'NOTA_DEBITO')",
    'fiscal_cupo_reserva_empresa_coherente',
    'cantidad_vencida',
    'cantidad_liberada',
    'VENCIDA_CON_RESERVAS',
] as $required) {
    expectFiscalReservationContract(str_contains($migration, $required), 'MIGRACION_RESERVAS_INCOMPLETA_' . $required);
}

expectFiscalReservationContract(
    str_contains($reservation, 'pg_advisory_xact_lock')
    && str_contains($reservation, 'FOR UPDATE')
    && str_contains($reservation, 'ORDER BY periodo_hasta ASC, created_at ASC, id_asignacion ASC')
    && str_contains($reservation, 'FISCAL_CUPO_RESERVA_CONFLICTO')
    && str_contains($reservation, 'FISCAL_CUPO_TRANSICION_INVALIDA'),
    'RESERVA_DEBE_SER_SERIALIZADA_IDEMPOTENTE_Y_DETERMINISTA'
);
expectFiscalReservationContract(
    str_contains($reservation, "'RECHAZO_FINAL', 'NO_EMITIDA_FINAL'")
    && str_contains($reservation, 'FISCAL_CUPO_LIBERACION_NO_PERMITIDA')
    && str_contains($reservation, "target === 'CONSUMIDA'")
    && !str_contains($reservation, 'FiscalLaravelTiendaClient'),
    'LIBERACION_DEBE_EXIGIR_FALLO_FINAL_Y_NO_LLAMAR_LARAVEL'
);
expectFiscalReservationContract(
    str_contains($expiration, 'FISCAL_CUPO_VENCIMIENTO')
    && str_contains($expiration, 'VENCIDA_CON_RESERVAS')
    && str_contains($expiration, 'cantidad_vencida = cantidad_vencida + :expired')
    && str_contains($expiration, 'SIN_CAMBIOS'),
    'VENCIMIENTO_DEBE_SER_IDEMPOTENTE_Y_CONSERVAR_RESERVAS'
);
expectFiscalReservationContract(
    str_contains($capacity, 'cantidad_disponible')
    && str_contains($capacity, 'RESERVA_REMOTA_CONFIRMADA')
    && str_contains($capacity, 'VENCIDA_CON_RESERVAS'),
    'CAPACIDAD_DEBE_SEPARAR_RESERVAS_LOCALES_Y_REMOTAS'
);
expectFiscalReservationContract(
    str_contains($routes, "'/internal/fiscal-cupos/reservas'")
    && str_contains($routes, '/internal/empresas/(\\d+)/fiscal-cupos/resumen')
    && str_contains($controller, 'FiscalCupoInternalAuth')
    && str_contains($controller, 'FISCAL_CUPOS_INTERNAL_UNAUTHORIZED'),
    'RUTAS_INTERNAS_DE_CUPOS_FISCALES_FALTANTES'
);
expectFiscalReservationContract(
    !str_contains($reservation, 'AdminTenantSyncService')
    && !str_contains($reservation, 'empresa_modulo')
    && !str_contains($reservation, 'empresa_permiso')
    && !str_contains($reservation, 'empresa_capacidad'),
    'RESERVAS_NO_DEBEN_ALTERAR_TENANTS_NI_ENTITLEMENTS'
);
expectFiscalReservationContract(
    str_contains($reservation, 'cantidad_consumida = cantidad_consumida + 1')
    && str_contains($reservation, 'if ($state === $target)')
    && str_contains($reservation, 'lockGlobalCapacity')
    && str_contains($reservation, 'remoteReservationAccepted')
    && str_contains($reservation, 'remoteReleaseConfirmed')
    && str_contains($reservation, "id_empresa = :empresa"),
    'CONSUMO_DEBE_SER_IDEMPOTENTE_AISLADO_Y_NO_DUPLICAR_EFECTO_REMOTO'
);
expectFiscalReservationContract(
    str_contains($reconciliation, 'ENVIO_REMOTO_INICIADO')
    && str_contains($reconciliation, 'RESERVA_REMOTA_CONFIRMADA')
    && str_contains($reconciliation, 'LIBERACION_REMOTA_CONFIRMADA')
    && str_contains($reconciliation, 'CONSUMO_LEGACY'),
    'EVENTOS_REMOTOS_DEBEN_SER_AUDITABLES_Y_RECONCILIABLES'
);

echo "Contrato reservas de cupos fiscales: OK\n";
