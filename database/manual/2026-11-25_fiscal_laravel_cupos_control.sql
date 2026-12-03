-- Ejecutar una sola vez en bersano_control, con el propietario del esquema.
--
-- Fase 1: Laravel es la fuente externa de cupos; Bersano Control conserva un
-- espejo auditable y reparte asignaciones internas. No crea objetos tenant,
-- no modifica suscripciones, ni materializa modulos, permisos o capacidades.

BEGIN;

CREATE TABLE IF NOT EXISTS admin.fiscal_laravel_sincronizacion (
    id_sincronizacion bigserial PRIMARY KEY,
    fingerprint varchar(80) NOT NULL UNIQUE,
    estado varchar(20) NOT NULL,
    cupos_disponibles integer NULL,
    response_hash varchar(64) NULL,
    resumen jsonb NOT NULL DEFAULT '{}'::jsonb,
    error_code varchar(80) NULL,
    consultado_at timestamptz NOT NULL DEFAULT now(),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT fiscal_laravel_sync_estado_chk
        CHECK (estado IN ('EXITOSA', 'ERROR')),
    CONSTRAINT fiscal_laravel_sync_cupos_chk
        CHECK (cupos_disponibles IS NULL OR cupos_disponibles >= 0)
);

CREATE INDEX IF NOT EXISTS idx_fiscal_laravel_sync_estado_consultado
    ON admin.fiscal_laravel_sincronizacion (estado, consultado_at DESC, id_sincronizacion DESC);

CREATE TABLE IF NOT EXISTS admin.fiscal_laravel_compra (
    id_compra_externa bigserial PRIMARY KEY,
    id_compra_laravel varchar(120) NOT NULL UNIQUE,
    codigo_paquete varchar(120) NULL,
    nombre_paquete varchar(255) NULL,
    origen varchar(40) NOT NULL DEFAULT 'LARAVEL_TIENDA',
    estado varchar(60) NOT NULL,
    cantidad_total integer NOT NULL,
    cantidad_usada integer NOT NULL DEFAULT 0,
    cantidad_disponible integer NOT NULL DEFAULT 0,
    fecha_compra date NULL,
    fecha_activacion date NULL,
    fecha_vencimiento date NULL,
    datos_auditoria jsonb NOT NULL DEFAULT '{}'::jsonb,
    id_ultima_sincronizacion bigint NULL REFERENCES admin.fiscal_laravel_sincronizacion(id_sincronizacion) ON DELETE SET NULL,
    first_seen_at timestamptz NOT NULL DEFAULT now(),
    last_seen_at timestamptz NOT NULL DEFAULT now(),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT fiscal_laravel_compra_cantidades_chk CHECK (
        cantidad_total >= 0
        AND cantidad_usada >= 0
        AND cantidad_disponible >= 0
    )
);

CREATE INDEX IF NOT EXISTS idx_fiscal_laravel_compra_vigencia
    ON admin.fiscal_laravel_compra (estado, fecha_vencimiento, cantidad_disponible DESC);

CREATE TABLE IF NOT EXISTS admin.fiscal_cupo_asignacion (
    id_asignacion bigserial PRIMARY KEY,
    id_empresa bigint NOT NULL REFERENCES pos_saas.empresa(id_empresa) ON DELETE RESTRICT,
    id_suscripcion_snapshot bigint NULL REFERENCES admin.saas_suscripcion(id_suscripcion) ON DELETE SET NULL,
    id_plan_snapshot bigint NULL REFERENCES admin.saas_plan(id_plan) ON DELETE SET NULL,
    plan_codigo_snapshot varchar(80) NULL,
    ciclo varchar(10) NOT NULL,
    periodo_desde date NOT NULL,
    periodo_hasta date NOT NULL,
    cantidad_asignada integer NOT NULL,
    cantidad_reservada integer NOT NULL DEFAULT 0,
    cantidad_consumida integer NOT NULL DEFAULT 0,
    cantidad_disponible integer NOT NULL,
    estado varchar(20) NOT NULL DEFAULT 'ACTIVA',
    id_sincronizacion_respaldo bigint NOT NULL REFERENCES admin.fiscal_laravel_sincronizacion(id_sincronizacion) ON DELETE RESTRICT,
    referencia_externa varchar(120) NULL,
    idempotency_key varchar(120) NULL,
    motivo text NOT NULL,
    actor_id bigint NOT NULL REFERENCES admin.superadmin_user(id_superadmin) ON DELETE RESTRICT,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT fiscal_cupo_asignacion_ciclo_chk CHECK (ciclo IN ('MENSUAL', 'ANUAL')),
    CONSTRAINT fiscal_cupo_asignacion_estado_chk CHECK (estado IN ('ACTIVA', 'AGOTADA', 'VENCIDA', 'ANULADA')),
    CONSTRAINT fiscal_cupo_asignacion_periodo_chk CHECK (periodo_hasta >= periodo_desde),
    CONSTRAINT fiscal_cupo_asignacion_cantidades_chk CHECK (
        cantidad_asignada > 0
        AND cantidad_reservada >= 0
        AND cantidad_consumida >= 0
        AND cantidad_disponible >= 0
        AND cantidad_disponible = cantidad_asignada - cantidad_reservada - cantidad_consumida
    ),
    CONSTRAINT fiscal_cupo_asignacion_motivo_chk CHECK (length(trim(motivo)) >= 10)
);

CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_asignacion_empresa_periodo
    ON admin.fiscal_cupo_asignacion (id_empresa, estado, ciclo, periodo_desde, periodo_hasta DESC);
CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_asignacion_compromiso
    ON admin.fiscal_cupo_asignacion (estado, periodo_hasta, cantidad_disponible DESC);
CREATE UNIQUE INDEX IF NOT EXISTS uq_fiscal_cupo_asignacion_idempotency
    ON admin.fiscal_cupo_asignacion (idempotency_key)
    WHERE idempotency_key IS NOT NULL;

CREATE TABLE IF NOT EXISTS admin.fiscal_cupo_asignacion_respaldo (
    id_asignacion bigint NOT NULL REFERENCES admin.fiscal_cupo_asignacion(id_asignacion) ON DELETE CASCADE,
    id_compra_externa bigint NOT NULL REFERENCES admin.fiscal_laravel_compra(id_compra_externa) ON DELETE RESTRICT,
    cantidad_respaldada integer NOT NULL,
    vigencia_hasta date NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (id_asignacion, id_compra_externa),
    CONSTRAINT fiscal_cupo_respaldo_cantidad_chk CHECK (cantidad_respaldada > 0)
);

CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_respaldo_compra
    ON admin.fiscal_cupo_asignacion_respaldo (id_compra_externa, id_asignacion);

CREATE TABLE IF NOT EXISTS admin.fiscal_cupo_movimiento (
    id_movimiento bigserial PRIMARY KEY,
    id_asignacion bigint NOT NULL REFERENCES admin.fiscal_cupo_asignacion(id_asignacion) ON DELETE RESTRICT,
    tipo varchar(20) NOT NULL,
    cantidad integer NOT NULL,
    saldo_posterior integer NOT NULL,
    motivo text NOT NULL,
    actor_id bigint NULL REFERENCES admin.superadmin_user(id_superadmin) ON DELETE SET NULL,
    id_documento_fiscal varchar(120) NULL,
    idempotency_key varchar(120) NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT fiscal_cupo_movimiento_tipo_chk CHECK (tipo IN ('ASIGNACION', 'AJUSTE', 'RESERVA', 'CONSUMO', 'LIBERACION', 'VENCIMIENTO')),
    CONSTRAINT fiscal_cupo_movimiento_cantidad_chk CHECK (cantidad > 0),
    CONSTRAINT fiscal_cupo_movimiento_saldo_chk CHECK (saldo_posterior >= 0),
    CONSTRAINT fiscal_cupo_movimiento_motivo_chk CHECK (length(trim(motivo)) >= 3)
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_fiscal_cupo_movimiento_idempotency
    ON admin.fiscal_cupo_movimiento (idempotency_key)
    WHERE idempotency_key IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_movimiento_asignacion_created
    ON admin.fiscal_cupo_movimiento (id_asignacion, created_at DESC, id_movimiento DESC);

CREATE OR REPLACE FUNCTION admin.fiscal_cupo_movimiento_inmutable()
RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'FISCAL_CUPO_MOVIMIENTO_INMUTABLE';
END;
$$;

DROP TRIGGER IF EXISTS trg_fiscal_cupo_movimiento_inmutable ON admin.fiscal_cupo_movimiento;
CREATE TRIGGER trg_fiscal_cupo_movimiento_inmutable
BEFORE UPDATE OR DELETE ON admin.fiscal_cupo_movimiento
FOR EACH ROW EXECUTE FUNCTION admin.fiscal_cupo_movimiento_inmutable();

GRANT SELECT, INSERT, UPDATE ON TABLE
    admin.fiscal_laravel_sincronizacion,
    admin.fiscal_laravel_compra,
    admin.fiscal_cupo_asignacion,
    admin.fiscal_cupo_asignacion_respaldo,
    admin.fiscal_cupo_movimiento
TO bersano_admin_ejecucion;
GRANT USAGE, SELECT ON SEQUENCE
    admin.fiscal_laravel_sincronizacion_id_sincronizacion_seq,
    admin.fiscal_laravel_compra_id_compra_externa_seq,
    admin.fiscal_cupo_asignacion_id_asignacion_seq,
    admin.fiscal_cupo_movimiento_id_movimiento_seq
TO bersano_admin_ejecucion;

COMMIT;
