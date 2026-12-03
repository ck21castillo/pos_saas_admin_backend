<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PosAdmin\Service\FiscalCupoCapacityService;

function expectFiscalReconciliation(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

/** @return array{virtual:?int,local:int,available:?int} */
function fiscalProjection(?int $base, int $remoteDelta, int $assignmentAvailable, int $localReservations, bool $blocked = false): array
{
    $virtual = FiscalCupoCapacityService::virtualExternalBalance($base, $remoteDelta);
    $local = FiscalCupoCapacityService::calculateLocalCommitment($assignmentAvailable, $localReservations);
    return ['virtual' => $virtual, 'local' => $local, 'available' => FiscalCupoCapacityService::availableForAssignment($virtual, $local, $blocked)];
}

// Empresa 2: 300 asignados desde 1.077 deja 777 para asignar.
$initial = fiscalProjection(1077, 0, 300, 0);
expectFiscalReconciliation($initial === ['virtual' => 1077, 'local' => 300, 'available' => 777], 'ASIGNACION_INICIAL_INCORRECTA');

// Cinco consumos ya aceptados remotamente: no hay doble descuento.
$fiveRemote = fiscalProjection(1077, -5, 295, 0);
expectFiscalReconciliation($fiveRemote === ['virtual' => 1072, 'local' => 295, 'available' => 777], 'CONSUMO_REMOTO_DEBE_CONSERVAR_777');

// El siguiente snapshot ya contiene esos cinco consumos: el delta desaparece.
$reconciled = fiscalProjection(1072, 0, 295, 0);
expectFiscalReconciliation($reconciled === ['virtual' => 1072, 'local' => 295, 'available' => 777], 'SNAPSHOT_CONCILIADO_NO_DEBE_RESTAR_DOS_VECES');

// Una reserva local aún no enviada no cambia la bolsa ni la sobreasigna.
$localReservation = fiscalProjection(1077, 0, 299, 1);
expectFiscalReconciliation($localReservation === ['virtual' => 1077, 'local' => 300, 'available' => 777], 'RESERVA_LOCAL_DEBE_MANTENER_COMPROMISO');

// La reserva remota remplaza el compromiso local por el delta remoto.
$remoteReservation = fiscalProjection(1077, -1, 299, 0);
expectFiscalReconciliation($remoteReservation === ['virtual' => 1076, 'local' => 299, 'available' => 777], 'RESERVA_REMOTA_DEBE_REEMPLAZAR_COMPROMISO_LOCAL');

// La liberación remota compensa exactamente una reserva ya reconocida.
$release = fiscalProjection(1076, 1, 300, 0);
expectFiscalReconciliation($release === ['virtual' => 1077, 'local' => 300, 'available' => 777], 'LIBERACION_REMOTA_DEBE_COMPENSAR_DELTA');

// Al vencer 200 cupos no usados, esos 200 regresan a la bolsa global.
$expiration = fiscalProjection(1077, 0, 100, 0);
expectFiscalReconciliation($expiration === ['virtual' => 1077, 'local' => 100, 'available' => 977], 'VENCIMIENTO_DEBE_LIBERAR_SOLO_SALDO_NO_USADO');

// Un estado incierto o una diferencia por conciliar nunca publica disponibilidad.
$blocked = fiscalProjection(1077, -1, 299, 0, true);
expectFiscalReconciliation($blocked['available'] === null, 'CONCILIACION_DEBE_BLOQUEAR_ASIGNACIONES');

echo "Conciliacion de cupos fiscales: OK\n";
