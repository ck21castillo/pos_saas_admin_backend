# Bolsa fiscal Laravel y cupos internos

## Fuente de verdad y límites

Laravel es la fuente externa y oficial. Bersano Control consulta solamente
`GET /api/v1/tienda/compras` con el token `tienda:leer` y usa exclusivamente
`data.cupos_disponibles` como saldo externo. Nunca compra, modifica paquetes,
ni calcula el saldo sumando páginas.

Control asigna cupos por empresa y período. La asignación no activa
facturación, ni altera planes, suscripciones, módulos, permisos, capacidades o
tenants.

## Modelo de capacidad conciliable

La bolsa se calcula sin descontar dos veces una reserva que Laravel ya conoce:

- `saldo_laravel_base`: último `data.cupos_disponibles` confirmado.
- `delta_remoto_pendiente`: efecto remoto conocido desde ese snapshot.
- `saldo_laravel_virtual`: base más el delta pendiente.
- `compromiso_local_no_reflejado`: saldo disponible de asignaciones más
  reservas creadas localmente que Laravel aún no acepta.
- `disponible_para_asignar`: saldo virtual menos compromiso local.

Una reserva local no cambia Laravel. Al ser aceptada por Laravel crea un evento
remoto `-1`; cuando una lectura posterior refleja ese saldo el evento queda
conciliado. DIAN acepta el documento y consume el cupo de la asignación, pero
no descuenta otra vez la bolsa. Una liberación confirmada por Laravel crea un
evento `+1` hasta el siguiente snapshot.

Ejemplo: base 1.077, empresa con 300 cupos, cinco reservas remotas aceptadas:
hay 295 cupos disponibles para la empresa, delta remoto `-5`, saldo virtual
1.072 y `1.072 - 295 = 777` cupos globales asignables. Al sincronizar Laravel
con saldo 1.072, la bolsa continúa en 777, sin doble descuento.

Si Laravel falla, existe un envío remoto incierto, o el nuevo saldo no coincide
con los efectos remotos conocidos, la bolsa queda
`REQUIERE_CONCILIACION`/`DESACTUALIZADO` y `disponible_para_asignar` es `null`.
No se permite asignar hasta tener una lectura reconciliada.

La sincronización reclama primero un lease durable en Control, cierra esa
transacción, consulta Laravel y luego persiste el snapshot verificando el mismo
token. El lease se libera en `finally`. Por tanto nunca hay una transacción
PostgreSQL abierta durante HTTP y POS recibe
`FISCAL_CUPOS_CONCILIACION_EN_CURSO` si intenta iniciar `remoto/enviado`
mientras se está leyendo Laravel. Un lease vencido puede recuperarse y queda
identificado con un motivo seguro.

## Estados de reserva

El ciclo conservado en Control es:

```text
RESERVADA local
  -> envío remoto iniciado (incierto hasta respuesta)
  -> reserva remota confirmada
  -> DIAN aceptó / CONSUMIDA

RESERVADA local o remota
  -> liberación remota confirmada, si Laravel ya la había aceptado
  -> LIBERADA
```

Las rutas internas son solo servidor-a-servidor y requieren
`X-Bersano-Internal-Key`:

- `POST /internal/fiscal-cupos/reservas`
- `POST /internal/fiscal-cupos/reservas/{id}/remoto/enviado`
- `POST /internal/fiscal-cupos/reservas/{id}/remoto/no-aceptado`
- `POST /internal/fiscal-cupos/reservas/{id}/remoto/aceptado`
- `POST /internal/fiscal-cupos/reservas/{id}/dian/aceptado`
- `POST /internal/fiscal-cupos/reservas/{id}/remoto/liberado`
- `GET /internal/empresas/{idEmpresa}/fiscal-cupos/resumen`

Cada callback exige una llave de idempotencia. Una liberación local no puede
cerrar una reserva que Laravel ya aceptó: antes debe existir la confirmación de
liberación remota.

`/remoto/no-aceptado` solo se usa cuando Laravel rechazó definitivamente antes
de crear un documento o devolver una referencia remota. Recibe
`clave_idempotencia` y opcionalmente `motivo_seguro`; resuelve el evento
`ENVIO_REMOTO_INICIADO` con efecto externo cero y agrega el movimiento inmutable
`ENVIO_REMOTO_NO_ACEPTADO`. No consume, libera ni altera la asignación. Un
timeout, caída de red o respuesta no verificable no usa esta ruta: permanece
pendiente para reintento idempotente o conciliación posterior.

Mientras POS migra al contrato completo, `/consumir` conserva compatibilidad:
si no existe `RESERVA_REMOTA_CONFIRMADA`, crea en la misma transacción un único
evento `CONSUMO_LEGACY` con efecto `-1`. El próximo snapshot lo concilia. Si
la reserva remota ya fue confirmada, ese evento legado no se crea.

| Ruta | Cuándo la usa POS | Campos mínimos | Resultado |
| --- | --- | --- | --- |
| `POST /reservas` | Antes de cualquier envío fiscal | empresa, documento, llave, origen | Reserva local; reduce saldo de la empresa. |
| `POST .../remoto/enviado` | Justo antes de llamar Laravel | `clave_idempotencia` | Puede devolver `FISCAL_CUPOS_CONCILIACION_EN_CURSO`; en ese caso POS no llama Laravel y reintenta. |
| `POST .../remoto/no-aceptado` | Laravel rechazó antes de crear documento | llave, `motivo_seguro` opcional | Cierra solo el intento remoto; luego puede usarse `/liberar` legado. |
| `POST .../remoto/aceptado` | Laravel confirma reserva/emisión | llave, `id_referencia_remota` | Delta remoto `-1`, pendiente de snapshot. |
| `POST .../dian/aceptado` | DIAN acepta el documento | opcional metadata segura | Consume asignación; exige reserva remota previa. |
| `POST .../remoto/liberado` | Laravel confirma liberación final | llave, referencia remota, clasificación y motivo | Delta `+1` y liberación local atómica. |
| `POST .../consumir` | POS legado, temporal | cuerpo actual | Crea un único `CONSUMO_LEGACY` si no hubo confirmación remota. |
| `POST .../liberar` | POS legado, temporal | clasificación final y motivo | Solo si Laravel nunca aceptó la reserva. |

## Vencimiento

El vencimiento libera únicamente `cantidad_disponible`. Las reservas activas
se conservan y la asignación queda `VENCIDA_CON_RESERVAS` cuando corresponde.
La operación es idempotente y no altera documentos históricos.

```text
php bin/expire_fiscal_cupo_assignments.php --dry-run
php bin/expire_fiscal_cupo_assignments.php --apply --limit=100
```

## Despliegue

Aplicar una sola vez, en orden y solamente en `bersano_control`:

1. `database/manual/2026-11-25_fiscal_laravel_cupos_control.sql`
2. `database/manual/2026-11-25_fiscal_cupos_reservas_control.sql`
3. `database/manual/2026-11-30_fiscal_cupos_conciliacion_remota_control.sql`
4. `database/manual/2026-11-30_fiscal_cupos_conciliacion_lease_control.sql`
5. `database/manual/2026-12-02_fiscal_cupos_envio_remoto_no_aceptado_control.sql`

Luego desplegar runtime y configurar solo en procesos backend:

```ini
FISCAL_LARAVEL_BASE_URL=https://...
FISCAL_LARAVEL_API_TOKEN=token-con-tienda-leer
FISCAL_LARAVEL_TIMEOUT_SECONDS=20
FISCAL_CUPOS_INTERNAL_SECRET=secreto-largo-servidor-a-servidor
```

Verificar la bolsa sin escribir y después persistir el snapshot:

```text
php bin/sync_fiscal_laravel_cupos.php --dry-run
php bin/sync_fiscal_laravel_cupos.php --apply
```

No conectar todavía estas rutas desde `pos_saas` hasta implementar allí el
cliente servidor-a-servidor y el ciclo real de emisión DIAN.
