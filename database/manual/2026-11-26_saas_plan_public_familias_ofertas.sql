-- Ejecutar una vez en bersano_control, despues de las migraciones de ficha
-- publica de planes. Es contenido editorial: no crea cupos fiscales ni altera
-- suscripciones, tenants, permisos, modulos ni capacidades.

BEGIN;

CREATE TABLE IF NOT EXISTS admin.saas_plan_familia_publica (
    id_familia_publica bigserial PRIMARY KEY,
    codigo varchar(64) NOT NULL UNIQUE,
    nombre varchar(120) NOT NULL,
    descripcion varchar(360) NULL,
    orden integer NOT NULL DEFAULT 100,
    activa boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT saas_plan_familia_publica_codigo_chk CHECK (codigo ~ '^[A-Z0-9_]+$'),
    CONSTRAINT saas_plan_familia_publica_nombre_chk CHECK (btrim(nombre) <> ''),
    CONSTRAINT saas_plan_familia_publica_orden_chk CHECK (orden >= 0)
);

CREATE INDEX IF NOT EXISTS idx_saas_plan_familia_publica_visible
    ON admin.saas_plan_familia_publica (activa, orden, codigo);

ALTER TABLE admin.saas_plan
    ADD COLUMN IF NOT EXISTS id_familia_publica bigint NULL
    REFERENCES admin.saas_plan_familia_publica(id_familia_publica) ON DELETE SET NULL;

CREATE INDEX IF NOT EXISTS idx_saas_plan_familia_publica
    ON admin.saas_plan (id_familia_publica, activo, visible_publico, orden);

CREATE TABLE IF NOT EXISTS admin.saas_plan_oferta_publica (
    id_plan bigint NOT NULL REFERENCES admin.saas_plan(id_plan) ON DELETE CASCADE,
    ciclo varchar(10) NOT NULL,
    emisiones_facturacion_electronica integer NULL,
    beneficio_emisiones_titulo varchar(120) NULL,
    beneficio_emisiones_descripcion varchar(280) NULL,
    beneficio_emisiones_icono varchar(64) NULL,
    activa_publicamente boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (id_plan, ciclo),
    CONSTRAINT saas_plan_oferta_publica_ciclo_chk CHECK (ciclo IN ('MENSUAL', 'ANUAL')),
    CONSTRAINT saas_plan_oferta_publica_emisiones_chk CHECK (
        emisiones_facturacion_electronica IS NULL
        OR emisiones_facturacion_electronica >= 0
    ),
    CONSTRAINT saas_plan_oferta_publica_beneficio_titulo_chk CHECK (
        beneficio_emisiones_titulo IS NULL
        OR btrim(beneficio_emisiones_titulo) <> ''
    )
);

-- Tambien permite ejecutar esta migracion sobre una instalacion que hubiera
-- creado inicialmente la tabla de ofertas sin la metadata editorial.
ALTER TABLE admin.saas_plan_oferta_publica
    ADD COLUMN IF NOT EXISTS beneficio_emisiones_titulo varchar(120) NULL,
    ADD COLUMN IF NOT EXISTS beneficio_emisiones_descripcion varchar(280) NULL,
    ADD COLUMN IF NOT EXISTS beneficio_emisiones_icono varchar(64) NULL;

CREATE INDEX IF NOT EXISTS idx_saas_plan_oferta_publica_ciclo
    ON admin.saas_plan_oferta_publica (ciclo, activa_publicamente, id_plan);

-- No se insertan familias ni emisiones por defecto. Los planes historicos
-- conservan su salida publica mediante la familia de respaldo calculada por
-- backend, y las emisiones permanecen NULL hasta edicion administrativa.

GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE
    admin.saas_plan_familia_publica,
    admin.saas_plan_oferta_publica
TO bersano_admin_ejecucion;
GRANT USAGE, SELECT ON SEQUENCE
    admin.saas_plan_familia_publica_id_familia_publica_seq
TO bersano_admin_ejecucion;

COMMIT;
