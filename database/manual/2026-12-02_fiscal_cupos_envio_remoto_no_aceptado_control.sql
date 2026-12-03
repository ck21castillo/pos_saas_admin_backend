-- Ejecutar DESPUES de las migraciones fiscales 2026-11-30 y solo en
-- bersano_control. Registra un rechazo definitivo antes de que Laravel cree
-- un documento remoto. No toca tenants, Laravel ni saldos de asignaciones.

BEGIN;

ALTER TABLE admin.fiscal_cupo_evento_remoto
    DROP CONSTRAINT IF EXISTS fiscal_cupo_evento_remoto_tipo_chk;
ALTER TABLE admin.fiscal_cupo_evento_remoto
    ADD CONSTRAINT fiscal_cupo_evento_remoto_tipo_chk CHECK (tipo IN (
        'ENVIO_REMOTO_INICIADO',
        'ENVIO_REMOTO_NO_ACEPTADO',
        'RESERVA_REMOTA_CONFIRMADA',
        'LIBERACION_REMOTA_CONFIRMADA',
        'CONSUMO_LEGACY'
    ));

ALTER TABLE admin.fiscal_cupo_movimiento
    DROP CONSTRAINT IF EXISTS fiscal_cupo_movimiento_tipo_chk;
ALTER TABLE admin.fiscal_cupo_movimiento
    ADD CONSTRAINT fiscal_cupo_movimiento_tipo_chk CHECK (tipo IN (
        'ASIGNACION', 'AJUSTE', 'RESERVA', 'CONSUMO', 'LIBERACION',
        'VENCIMIENTO', 'ENVIO_REMOTO_NO_ACEPTADO'
    ));

COMMIT;
