-- Ejecutar DESPUES de 2026-11-25_fiscal_laravel_cupos_control.sql y solo en
-- bersano_control. Fase 2: reserva, consumo, liberacion y vencimiento.
-- No crea tablas tenant ni altera planes, suscripciones, modulos o permisos.

BEGIN;

ALTER TABLE admin.fiscal_cupo_asignacion
    ADD COLUMN IF NOT EXISTS cantidad_vencida integer NOT NULL DEFAULT 0;

ALTER TABLE admin.fiscal_cupo_asignacion
    DROP CONSTRAINT IF EXISTS fiscal_cupo_asignacion_estado_chk;
ALTER TABLE admin.fiscal_cupo_asignacion
    ADD CONSTRAINT fiscal_cupo_asignacion_estado_chk
    CHECK (estado IN ('ACTIVA', 'AGOTADA', 'VENCIDA', 'VENCIDA_CON_RESERVAS', 'ANULADA'));

ALTER TABLE admin.fiscal_cupo_asignacion
    DROP CONSTRAINT IF EXISTS fiscal_cupo_asignacion_cantidades_chk;
ALTER TABLE admin.fiscal_cupo_asignacion
    ADD CONSTRAINT fiscal_cupo_asignacion_cantidades_chk CHECK (
        cantidad_asignada > 0
        AND cantidad_reservada >= 0
        AND cantidad_consumida >= 0
        AND cantidad_vencida >= 0
        AND cantidad_disponible >= 0
        AND cantidad_disponible = cantidad_asignada - cantidad_reservada - cantidad_consumida - cantidad_vencida
    );

ALTER TABLE admin.fiscal_cupo_asignacion_respaldo
    ADD COLUMN IF NOT EXISTS cantidad_liberada integer NOT NULL DEFAULT 0;
ALTER TABLE admin.fiscal_cupo_asignacion_respaldo
    DROP CONSTRAINT IF EXISTS fiscal_cupo_respaldo_liberada_chk;
ALTER TABLE admin.fiscal_cupo_asignacion_respaldo
    ADD CONSTRAINT fiscal_cupo_respaldo_liberada_chk
    CHECK (cantidad_liberada >= 0 AND cantidad_liberada <= cantidad_respaldada);

ALTER TABLE admin.fiscal_cupo_movimiento
    ADD COLUMN IF NOT EXISTS actor_tipo varchar(20) NOT NULL DEFAULT 'SUPERADMIN',
    ADD COLUMN IF NOT EXISTS actor_tecnico varchar(80) NULL;
ALTER TABLE admin.fiscal_cupo_movimiento
    DROP CONSTRAINT IF EXISTS fiscal_cupo_movimiento_actor_chk;
ALTER TABLE admin.fiscal_cupo_movimiento
    ADD CONSTRAINT fiscal_cupo_movimiento_actor_chk CHECK (
        (actor_tipo = 'SUPERADMIN' AND actor_id IS NOT NULL AND actor_tecnico IS NULL)
        OR (actor_tipo = 'INTERNO' AND actor_id IS NULL AND actor_tecnico IS NOT NULL)
    );

CREATE TABLE IF NOT EXISTS admin.fiscal_cupo_reserva (
    id_reserva bigserial PRIMARY KEY,
    id_empresa bigint NOT NULL REFERENCES pos_saas.empresa(id_empresa) ON DELETE RESTRICT,
    id_asignacion_fiscal bigint NOT NULL REFERENCES admin.fiscal_cupo_asignacion(id_asignacion) ON DELETE RESTRICT,
    tipo_documento varchar(20) NOT NULL,
    id_documento_tenant varchar(120) NOT NULL,
    clave_idempotencia varchar(120) NOT NULL,
    origen varchar(20) NOT NULL,
    estado varchar(20) NOT NULL DEFAULT 'RESERVADA',
    fecha_documento timestamptz NULL,
    motivo_liberacion text NULL,
    actor_tecnico varchar(80) NOT NULL,
    metadata_segura jsonb NOT NULL DEFAULT '{}'::jsonb,
    fecha_reserva timestamptz NOT NULL DEFAULT now(),
    fecha_consumo timestamptz NULL,
    fecha_liberacion timestamptz NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT fiscal_cupo_reserva_tipo_chk CHECK (tipo_documento IN ('FACTURA', 'NOTA_CREDITO', 'NOTA_DEBITO')),
    CONSTRAINT fiscal_cupo_reserva_origen_chk CHECK (origen IN ('POS', 'SOPORTE')),
    CONSTRAINT fiscal_cupo_reserva_estado_chk CHECK (estado IN ('RESERVADA', 'CONSUMIDA', 'LIBERADA')),
    CONSTRAINT fiscal_cupo_reserva_documento_uk UNIQUE (id_empresa, tipo_documento, id_documento_tenant),
    CONSTRAINT fiscal_cupo_reserva_idempotencia_uk UNIQUE (id_empresa, clave_idempotencia)
);

CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_reserva_asignacion_estado
    ON admin.fiscal_cupo_reserva (id_asignacion_fiscal, estado, fecha_reserva ASC);
CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_reserva_empresa_estado
    ON admin.fiscal_cupo_reserva (id_empresa, estado, fecha_reserva DESC);

CREATE OR REPLACE FUNCTION admin.fiscal_cupo_reserva_empresa_coherente()
RETURNS trigger
LANGUAGE plpgsql
AS $$
DECLARE
    empresa_asignacion bigint;
BEGIN
    SELECT id_empresa INTO empresa_asignacion
    FROM admin.fiscal_cupo_asignacion
    WHERE id_asignacion = NEW.id_asignacion_fiscal;

    IF empresa_asignacion IS NULL OR empresa_asignacion <> NEW.id_empresa THEN
        RAISE EXCEPTION 'FISCAL_CUPO_RESERVA_EMPRESA_ASIGNACION_INVALIDA';
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_fiscal_cupo_reserva_empresa_coherente ON admin.fiscal_cupo_reserva;
CREATE TRIGGER trg_fiscal_cupo_reserva_empresa_coherente
BEFORE INSERT OR UPDATE OF id_empresa, id_asignacion_fiscal ON admin.fiscal_cupo_reserva
FOR EACH ROW EXECUTE FUNCTION admin.fiscal_cupo_reserva_empresa_coherente();

GRANT SELECT, INSERT, UPDATE ON TABLE admin.fiscal_cupo_reserva TO bersano_admin_ejecucion;
GRANT USAGE, SELECT ON SEQUENCE admin.fiscal_cupo_reserva_id_reserva_seq TO bersano_admin_ejecucion;

COMMIT;
