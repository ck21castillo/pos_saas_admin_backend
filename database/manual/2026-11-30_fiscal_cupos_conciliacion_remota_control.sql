-- Ejecutar DESPUES de las migraciones fiscales 2026-11-25 y solo en
-- bersano_control, como propietario de esquema. No toca tenants ni Laravel.
--
-- Separa el compromiso local de los efectos que Laravel ya conoce para evitar
-- descontar una emision dos veces cuando se actualiza data.cupos_disponibles.

BEGIN;

ALTER TABLE admin.fiscal_laravel_sincronizacion
    ADD COLUMN IF NOT EXISTS estado_conciliacion varchar(30) NOT NULL DEFAULT 'VIGENTE',
    ADD COLUMN IF NOT EXISTS motivo_conciliacion varchar(120) NULL;

ALTER TABLE admin.fiscal_laravel_sincronizacion
    DROP CONSTRAINT IF EXISTS fiscal_laravel_sync_conciliacion_chk;
ALTER TABLE admin.fiscal_laravel_sincronizacion
    ADD CONSTRAINT fiscal_laravel_sync_conciliacion_chk
    CHECK (estado_conciliacion IN ('VIGENTE', 'REQUIERE_CONCILIACION'));

CREATE TABLE IF NOT EXISTS admin.fiscal_cupo_evento_remoto (
    id_evento_remoto bigserial PRIMARY KEY,
    id_reserva bigint NULL REFERENCES admin.fiscal_cupo_reserva(id_reserva) ON DELETE RESTRICT,
    id_movimiento bigint NULL REFERENCES admin.fiscal_cupo_movimiento(id_movimiento) ON DELETE RESTRICT,
    id_empresa bigint NOT NULL REFERENCES pos_saas.empresa(id_empresa) ON DELETE RESTRICT,
    id_asignacion bigint NOT NULL REFERENCES admin.fiscal_cupo_asignacion(id_asignacion) ON DELETE RESTRICT,
    tipo varchar(40) NOT NULL,
    efecto_cupos integer NOT NULL DEFAULT 0,
    id_referencia_remota varchar(160) NULL,
    clave_idempotencia varchar(160) NOT NULL,
    estado_conciliacion varchar(20) NOT NULL DEFAULT 'PENDIENTE',
    id_sincronizacion_conciliada bigint NULL REFERENCES admin.fiscal_laravel_sincronizacion(id_sincronizacion) ON DELETE SET NULL,
    metadata_segura jsonb NOT NULL DEFAULT '{}'::jsonb,
    ocurrido_at timestamptz NOT NULL DEFAULT now(),
    conciliado_at timestamptz NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT fiscal_cupo_evento_remoto_tipo_chk CHECK (tipo IN (
        'ENVIO_REMOTO_INICIADO',
        'RESERVA_REMOTA_CONFIRMADA',
        'LIBERACION_REMOTA_CONFIRMADA',
        'CONSUMO_LEGACY'
    )),
    CONSTRAINT fiscal_cupo_evento_remoto_efecto_chk CHECK (efecto_cupos IN (-1, 0, 1)),
    CONSTRAINT fiscal_cupo_evento_remoto_estado_chk CHECK (estado_conciliacion IN ('PENDIENTE', 'CONCILIADO', 'RESUELTO')),
    CONSTRAINT fiscal_cupo_evento_remoto_origen_chk CHECK (
        (id_reserva IS NOT NULL AND id_movimiento IS NULL)
        OR (id_reserva IS NULL AND id_movimiento IS NOT NULL)
    ),
    CONSTRAINT fiscal_cupo_evento_remoto_idempotencia_uk UNIQUE (clave_idempotencia)
);

CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_evento_remoto_pendiente
    ON admin.fiscal_cupo_evento_remoto (estado_conciliacion, ocurrido_at, id_evento_remoto);
CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_evento_remoto_reserva
    ON admin.fiscal_cupo_evento_remoto (id_reserva, tipo, ocurrido_at DESC)
    WHERE id_reserva IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_fiscal_cupo_evento_remoto_empresa
    ON admin.fiscal_cupo_evento_remoto (id_empresa, ocurrido_at DESC);

-- El historial previo de consumos se representa como efecto remoto pendiente
-- solo si ocurrio despues del ultimo snapshot exitoso. No cambia asignaciones,
-- movimientos ni reservas existentes; agrega evidencia reconciliable.
INSERT INTO admin.fiscal_cupo_evento_remoto (
    id_reserva, id_movimiento, id_empresa, id_asignacion, tipo, efecto_cupos,
    clave_idempotencia, estado_conciliacion, id_sincronizacion_conciliada,
    metadata_segura, ocurrido_at, conciliado_at, created_at
)
SELECT
    NULL,
    m.id_movimiento,
    a.id_empresa,
    m.id_asignacion,
    'CONSUMO_LEGACY',
    -1,
    'CONSUMO_LEGACY:' || m.id_movimiento,
    CASE WHEN s.consultado_at IS NOT NULL AND m.created_at <= s.consultado_at THEN 'CONCILIADO' ELSE 'PENDIENTE' END,
    CASE WHEN s.consultado_at IS NOT NULL AND m.created_at <= s.consultado_at THEN s.id_sincronizacion ELSE NULL END,
    jsonb_build_object('origen', 'MIGRACION_COMPATIBILIDAD'),
    m.created_at,
    CASE WHEN s.consultado_at IS NOT NULL AND m.created_at <= s.consultado_at THEN s.consultado_at ELSE NULL END,
    now()
FROM admin.fiscal_cupo_movimiento m
JOIN admin.fiscal_cupo_asignacion a ON a.id_asignacion = m.id_asignacion
LEFT JOIN LATERAL (
    SELECT id_sincronizacion, consultado_at
    FROM admin.fiscal_laravel_sincronizacion
    WHERE estado = 'EXITOSA'
    ORDER BY consultado_at DESC, id_sincronizacion DESC
    LIMIT 1
) s ON true
WHERE m.tipo = 'CONSUMO'
  AND NOT EXISTS (
      SELECT 1
      FROM admin.fiscal_cupo_evento_remoto e
      WHERE e.id_movimiento = m.id_movimiento
  );

GRANT SELECT, INSERT, UPDATE ON TABLE admin.fiscal_cupo_evento_remoto TO bersano_admin_ejecucion;
GRANT USAGE, SELECT ON SEQUENCE admin.fiscal_cupo_evento_remoto_id_evento_remoto_seq TO bersano_admin_ejecucion;

COMMIT;
