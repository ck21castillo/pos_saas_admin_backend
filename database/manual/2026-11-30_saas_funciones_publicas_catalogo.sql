-- Ejecutar una vez en bersano_control, despues de las migraciones de ficha
-- publica y familias/ofertas. No aplica en tenants ni altera suscripciones,
-- cupos, modulos, permisos o capacidades efectivas.
--
-- Convierte los beneficios editoriales ya existentes en un catalogo reutilizable
-- y los vincula sin sobrescribir el texto particular de cada plan.

BEGIN;

CREATE TABLE IF NOT EXISTS admin.saas_funcion_publica (
    id_funcion_publica bigserial PRIMARY KEY,
    codigo varchar(96) NOT NULL UNIQUE,
    titulo varchar(120) NOT NULL,
    descripcion varchar(280) NULL,
    icono varchar(64) NOT NULL DEFAULT 'check_circle',
    codigo_capacidad text NULL
        REFERENCES pos_saas.capacidad(codigo_capacidad) ON DELETE SET NULL,
    orden integer NOT NULL DEFAULT 100,
    activa boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT saas_funcion_publica_codigo_chk CHECK (codigo ~ '^[A-Z0-9_]+$'),
    CONSTRAINT saas_funcion_publica_titulo_chk CHECK (btrim(titulo) <> ''),
    CONSTRAINT saas_funcion_publica_orden_chk CHECK (orden >= 0)
);

CREATE INDEX IF NOT EXISTS idx_saas_funcion_publica_activa_orden
    ON admin.saas_funcion_publica (activa, orden, codigo);

ALTER TABLE admin.saas_plan_beneficio
    ADD COLUMN IF NOT EXISTS id_funcion_publica bigint NULL
    REFERENCES admin.saas_funcion_publica(id_funcion_publica) ON DELETE SET NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_saas_plan_beneficio_funcion_publica
    ON admin.saas_plan_beneficio (id_plan, id_funcion_publica)
    WHERE id_funcion_publica IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_saas_plan_beneficio_funcion_publica
    ON admin.saas_plan_beneficio (id_funcion_publica)
    WHERE id_funcion_publica IS NOT NULL;

-- Inicializa el catalogo a partir de las funciones editoriales ya existentes.
-- Se toma una definicion base por titulo, sin reemplazar copias particulares
-- que algun plan ya tenga editadas. Los codigos se generan de forma estable y
-- solo se insertan si aun no existen.
WITH fuente AS (
    SELECT DISTINCT ON (lower(btrim(b.titulo)))
        b.id_beneficio,
        btrim(b.titulo) AS titulo,
        b.descripcion,
        b.icono,
        b.codigo_capacidad,
        b.orden
    FROM admin.saas_plan_beneficio b
    WHERE btrim(b.titulo) <> ''
    ORDER BY lower(btrim(b.titulo)),
             (b.codigo_capacidad IS NULL),
             b.orden,
             b.id_beneficio
), base AS (
    SELECT
        fuente.*,
        'FUNC_' || COALESCE(
            NULLIF(
                trim(BOTH '_' FROM regexp_replace(
                    upper(translate(titulo,
                        'áéíóúüñÁÉÍÓÚÜÑ',
                        'aeiouunAEIOUUN'
                    )),
                    '[^A-Z0-9]+', '_', 'g'
                )),
                ''
            ),
            'BENEFICIO_' || id_beneficio::text
        ) AS codigo_base
    FROM fuente
), numerada AS (
    SELECT
        base.*,
        row_number() OVER (PARTITION BY codigo_base ORDER BY lower(titulo), id_beneficio) AS repeticion
    FROM base
), catalogo AS (
    SELECT
        CASE
            WHEN repeticion = 1 THEN left(codigo_base, 96)
            ELSE left(codigo_base, 88) || '_' || repeticion::text
        END AS codigo,
        titulo,
        descripcion,
        COALESCE(NULLIF(icono, ''), 'check_circle') AS icono,
        codigo_capacidad,
        GREATEST(0, orden) AS orden
    FROM numerada
)
INSERT INTO admin.saas_funcion_publica
    (codigo, titulo, descripcion, icono, codigo_capacidad, orden, activa)
SELECT codigo, titulo, descripcion, icono, codigo_capacidad, orden, true
FROM catalogo
ON CONFLICT (codigo) DO NOTHING;

-- Enlaza beneficios existentes por titulo. Esto conserva incluido, orden,
-- descripcion e icono propios de cada plan; el catalogo solo actua como
-- plantilla para futuras importaciones.
WITH candidata AS (
    SELECT DISTINCT ON (b.id_plan, f.id_funcion_publica)
        b.id_beneficio,
        f.id_funcion_publica
    FROM admin.saas_plan_beneficio b
    JOIN admin.saas_funcion_publica f
      ON lower(btrim(b.titulo)) = lower(btrim(f.titulo))
    WHERE b.id_funcion_publica IS NULL
    ORDER BY b.id_plan, f.id_funcion_publica, b.orden, b.id_beneficio
)
UPDATE admin.saas_plan_beneficio b
SET id_funcion_publica = candidata.id_funcion_publica,
    updated_at = now()
FROM candidata
WHERE b.id_beneficio = candidata.id_beneficio;

GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE
    admin.saas_funcion_publica
TO bersano_admin_ejecucion;
GRANT USAGE, SELECT ON SEQUENCE
    admin.saas_funcion_publica_id_funcion_publica_seq
TO bersano_admin_ejecucion;

COMMIT;

ANALYZE admin.saas_funcion_publica;
ANALYZE admin.saas_plan_beneficio;
