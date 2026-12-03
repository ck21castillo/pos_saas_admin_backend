-- Ejecutar DESPUES de 2026-11-30_fiscal_cupos_conciliacion_remota_control.sql
-- y solo en bersano_control. Coordina la lectura Laravel con los inicios de
-- emision remota; no crea ni modifica datos tenant.

BEGIN;

CREATE TABLE IF NOT EXISTS admin.fiscal_cupo_conciliacion_lease (
    clave varchar(40) PRIMARY KEY,
    estado varchar(20) NOT NULL DEFAULT 'LIBRE',
    token_operacion varchar(96) NULL,
    iniciado_at timestamptz NULL,
    vence_at timestamptz NULL,
    actualizado_at timestamptz NOT NULL DEFAULT now(),
    motivo_seguro varchar(120) NULL,
    CONSTRAINT fiscal_cupo_conciliacion_lease_clave_chk CHECK (clave = 'GLOBAL'),
    CONSTRAINT fiscal_cupo_conciliacion_lease_estado_chk CHECK (estado IN ('LIBRE', 'EN_CURSO')),
    CONSTRAINT fiscal_cupo_conciliacion_lease_vigencia_chk CHECK (
        (estado = 'LIBRE' AND token_operacion IS NULL AND vence_at IS NULL)
        OR (estado = 'EN_CURSO' AND token_operacion IS NOT NULL AND iniciado_at IS NOT NULL AND vence_at IS NOT NULL)
    )
);

INSERT INTO admin.fiscal_cupo_conciliacion_lease (clave, estado, token_operacion, iniciado_at, vence_at, actualizado_at, motivo_seguro)
VALUES ('GLOBAL', 'LIBRE', NULL, NULL, NULL, now(), NULL)
ON CONFLICT (clave) DO NOTHING;

GRANT SELECT, INSERT, UPDATE ON TABLE admin.fiscal_cupo_conciliacion_lease TO bersano_admin_ejecucion;

COMMIT;
