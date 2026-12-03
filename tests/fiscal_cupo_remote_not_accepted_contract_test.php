<?php

declare(strict_types=1);

function expectFiscalRemoteNotAccepted(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
$migration = (string)file_get_contents($root . '/database/manual/2026-12-02_fiscal_cupos_envio_remoto_no_aceptado_control.sql');
$service = (string)file_get_contents($root . '/src/Service/FiscalCupoReservationService.php');
$controller = (string)file_get_contents($root . '/src/Controller/InternalFiscalCupoController.php');
$routes = (string)file_get_contents($root . '/public/index.php');
$docs = (string)file_get_contents($root . '/docs/fiscal-cupos-laravel.md');

expectFiscalRemoteNotAccepted(
    str_contains($migration, 'ENVIO_REMOTO_NO_ACEPTADO')
    && str_contains($migration, 'fiscal_cupo_evento_remoto_tipo_chk')
    && str_contains($migration, 'fiscal_cupo_movimiento_tipo_chk'),
    'MIGRACION_DEBE_PERMITIR_EVENTO_Y_MOVIMIENTO_INMUTABLE'
);
expectFiscalRemoteNotAccepted(
    str_contains($service, 'public function remoteNotAccepted')
    && str_contains($service, 'pendingRemoteSend')
    && str_contains($service, 'FISCAL_CUPO_ENVIO_REMOTO_YA_ACEPTADO')
    && str_contains($service, 'FISCAL_CUPO_ENVIO_REMOTO_NO_ENCONTRADO')
    && str_contains($service, "\\'ENVIO_REMOTO_NO_ACEPTADO\\', 0"),
    'CIERRE_DEBE_EXIGIR_ENVIO_PENDIENTE_SIN_ACEPTACION_REMOTA'
);
expectFiscalRemoteNotAccepted(
    str_contains($service, "SET estado_conciliacion = \\'RESUELTO\\'")
    && str_contains($service, "\\'ENVIO_REMOTO_NO_ACEPTADO\\'")
    && str_contains($service, "'ENVIO_REMOTO_NO_ACEPTADO:' . \$idReservation"),
    'CIERRE_DEBE_RESOLVER_ENVIO_Y_SER_IDEMPOTENTE'
);
expectFiscalRemoteNotAccepted(
    str_contains($service, 'FISCAL_CUPO_MOTIVO_SEGURO_INVALIDO')
    && str_contains($service, "'SQLSTATE'") === false
    && !str_contains($service, 'FiscalLaravelTiendaClient'),
    'CIERRE_NO_DEBE_FILTRAR_DETALLES_TECNICOS_NI_LLAMAR_LARAVEL'
);
expectFiscalRemoteNotAccepted(
    str_contains($routes, '/remoto/no-aceptado')
    && str_contains($controller, 'remoteNotAccepted')
    && str_contains($docs, '/remoto/no-aceptado'),
    'RUTA_Y_CONTRATO_DEBEN_DOCUMENTARSE'
);
expectFiscalRemoteNotAccepted(
    !str_contains($service, 'AdminTenantSyncService')
    && !str_contains($service, 'empresa_modulo')
    && !str_contains($service, 'empresa_permiso'),
    'CIERRE_NO_DEBE_TOCAR_TENANTS_NI_ENTITLEMENTS'
);

echo "Cierre remoto no aceptado de cupos fiscales: OK\n";
