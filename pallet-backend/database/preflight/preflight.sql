-- ============================================================================
-- preflight.sql — diagnóstico de SÓLO LECTURA previo a `php artisan migrate`
-- ============================================================================
--
-- Propósito
--   Ejecutar ANTES de promover el candidato sobre una base que está en el
--   esquema histórico e9af8ab, para detectar en lectura los datos o el estado
--   de esquema que harían fallar (o dejarían inconsistente) la migración.
--
-- Candidato de referencia de este paquete: e06dda60da5feb01d5d8d719f42587c0aff2e6bd
-- (rama codex/migration-preflight-plan). El inventario de migraciones
-- esperadas está congelado a ese SHA: si el candidato cambia, regenerar el
-- archivo (las listas VALUES de las secciones 2, 3 y 4).
--
-- Parámetros obligatorios (comando completo en GUIA.md §3.4):
--   -v esperado_base=<base>        equivale a current_database()
--   -v esperado_usuario=<rol>      equivale a current_user (rol efectivo)
--   -v esperado_host=<ip>          equivale a host(inet_server_addr())
--                                  (sólo la dirección, sin máscara /32)
--   -v esperado_puerto=<n>         equivale a inet_server_port()::text
--   -v esperado_esquema=<esquema>  esquema donde deben vivir los objetos;
--                                  el script fija search_path a ese esquema
--                                  dentro de la transacción, así ninguna
--                                  referencia sin calificar puede mezclar
--                                  objetos de otro esquema
--   -v esperado_version=<ver>      equivale a current_setting('server_version')
--                                  (formato 'mayor.menor', p.ej. '17.12', '18.7')
--
-- Qué garantiza
--   - Sección 0: comprobación EFECTIVA de identidad contra los parámetros
--     -v. Si falta alguno o alguno difiere, el script se detiene (exit ≠ 0)
--     antes de abrir la transacción y sin consultar ninguna tabla de
--     negocio. Lo que demuestra: que la sesión está conectada exactamente
--     al entorno autorizado (base, rol, endpoint, esquema y versión del
--     motor). NO demuestra nada sobre corrección de los datos.
--   - Todo lo demás corre dentro de UNA transacción READ ONLY REPEATABLE
--     READ con statement_timeout/lock_timeout acotados y search_path
--     fijado al esquema esperado: no escribe filas, esquema ni secuencias.
--   - Sección 2: completitud de esquema e historial — las 11 tablas que
--     las 8 migraciones candidatas consultan o crean sobre (incluye
--     orders, order_tickets y order_ticket_photos), las 31 migraciones
--     históricas registradas, sin registros duplicados ni migraciones
--     desconocidas. Si algo falta, el resultado es NO_EVALUABLE (exit ≠ 0):
--     los chequeos de datos no se ejecutan y no hay conclusión favorable.
--   - No selecciona clientes, tickets, tokens ni payloads: sólo IDs,
--     conteos y EAN de los grupos duplicados (necesarios para el diagnóstico).
--   - No contiene INSERT/UPDATE/DELETE, DDL, migrate, seed, reset, jobs
--     ni llamadas a storage.
--
-- Uso (ver GUIA.md para el procedimiento completo y autorizaciones):
--   psql -X -v ON_ERROR_STOP=1 -v esperado_base=... -f preflight.sql
--
-- Interpretación (tres resultados distinguibles por exit code y marcas)
--   - Fallo técnico (conexión, permisos, error SQL): exit ≠ 0 y la salida
--     contiene el ERROR de psql/servidor. La evidencia es el log completo.
--   - Detenido / NO_EVALUABLE (identidad no verificada, o esquema e
--     historial incompletos): exit ≠ 0, la salida contiene 'DETENIDO' o
--     'NO EVALUABLE' y un ERROR 'preflight: ...' deliberado. Ningún
--     chequeo de datos llegó a ejecutarse.
--   - Diagnóstico completo: exit 0. La sección 6 emite TRES resultados
--     separados — resultado_datos (sección 5, B01–B11), resultado_esquema
--     (sección 4, estados de migración; parcial_o_inconsistente incluye
--     triggers esperados inactivos) y resultado_global (el peor de
--     ambos) — cada uno LIMPIO o HALLAZGOS. El global nunca es LIMPIO si
--     hay migraciones parciales/inconsistentes o datos en infracción.
--     Ningún resultado autoriza migrar: es sólo el insumo del
--     diagnóstico previo a la ventana.
-- ============================================================================

\set ON_ERROR_STOP on

\echo ''
\echo '==================== 0. IDENTIDAD ===================='
\echo '-- Identidad real del destino (antes de cualquier chequeo):'
SELECT current_database()                 AS base,
       current_user                       AS usuario,
       session_user                       AS sesion,
       host(inet_server_addr())           AS host,
       inet_server_port()                 AS puerto,
       current_setting('server_version')  AS version_postgres,
       current_schemas(false)             AS search_path_sesion,
       now()                              AS verificado_en;

-- Parámetros obligatorios del entorno autorizado. Si falta cualquiera, la
-- identidad no es verificable y el diagnóstico se detiene antes de negocio.
\set pf_params_ok 'true'
\if :{?esperado_base}
\else
  \set pf_params_ok 'false'
  \echo 'FALTA parámetro obligatorio: -v esperado_base=<base autorizada>'
\endif
\if :{?esperado_usuario}
\else
  \set pf_params_ok 'false'
  \echo 'FALTA parámetro obligatorio: -v esperado_usuario=<rol autorizado>'
\endif
\if :{?esperado_host}
\else
  \set pf_params_ok 'false'
  \echo 'FALTA parámetro obligatorio: -v esperado_host=<ip del servidor>'
\endif
\if :{?esperado_puerto}
\else
  \set pf_params_ok 'false'
  \echo 'FALTA parámetro obligatorio: -v esperado_puerto=<puerto>'
\endif
\if :{?esperado_esquema}
\else
  \set pf_params_ok 'false'
  \echo 'FALTA parámetro obligatorio: -v esperado_esquema=<esquema de objetos>'
\endif
\if :{?esperado_version}
\else
  \set pf_params_ok 'false'
  \echo 'FALTA parámetro obligatorio: -v esperado_version=<mayor.menor>'
\endif

\if :pf_params_ok
-- Comparación efectiva: cada campo esperado (-v) contra el valor real.
-- Todas las comparaciones son de texto: un parámetro mal formado produce
-- 'FALLA' (detención), nunca un error de casteo.
SELECT
  (current_database() = :'esperado_base')                          AS base_ok,
  (current_user       = :'esperado_usuario')                       AS usuario_ok,
  (COALESCE(host(inet_server_addr()), '') = :'esperado_host')         AS host_ok,
  (COALESCE(inet_server_port()::text, '') = :'esperado_puerto')    AS puerto_ok,
  EXISTS (SELECT 1 FROM pg_namespace n
          WHERE n.nspname = :'esperado_esquema')                    AS esquema_ok,
  (current_setting('server_version') = :'esperado_version')        AS version_ok,
  (current_database() = :'esperado_base')
    AND (current_user = :'esperado_usuario')
    AND (COALESCE(host(inet_server_addr()), '') = :'esperado_host')
    AND (COALESCE(inet_server_port()::text, '') = :'esperado_puerto')
    AND EXISTS (SELECT 1 FROM pg_namespace n WHERE n.nspname = :'esperado_esquema')
    AND (current_setting('server_version') = :'esperado_version')
    AS identidad_ok
\gset

\echo ''
\echo '-- Identidad esperada (-v) vs. observada:'
SELECT * FROM (VALUES
  ('base',     :'esperado_base',    current_database()::text,                             CASE WHEN :'base_ok'::boolean     THEN 'ok'   ELSE 'FALLA' END),
  ('usuario',  :'esperado_usuario', current_user::text,                                   CASE WHEN :'usuario_ok'::boolean  THEN 'ok'   ELSE 'FALLA' END),
  ('host',     :'esperado_host',    COALESCE(host(inet_server_addr()), '<sin direccion>'), CASE WHEN :'host_ok'::boolean      THEN 'ok'   ELSE 'FALLA' END),
  ('puerto',   :'esperado_puerto',  COALESCE(inet_server_port()::text, '<sin puerto>'),   CASE WHEN :'puerto_ok'::boolean   THEN 'ok'   ELSE 'FALLA' END),
  ('esquema',  :'esperado_esquema', '(debe existir en pg_namespace)',                     CASE WHEN :'esquema_ok'::boolean  THEN 'ok'   ELSE 'FALLA' END),
  ('version',  :'esperado_version', current_setting('server_version'),                    CASE WHEN :'version_ok'::boolean  THEN 'ok'   ELSE 'FALLA' END)
) AS c(campo, esperado, observado, coincide)
ORDER BY campo;
\else
  \set identidad_ok 'false'
\endif

\if :identidad_ok
  \echo ''
  \echo 'Identidad verificada: la sesión coincide con el entorno autorizado.'
\else
  \echo ''
  \echo 'DETENIDO: la identidad no es verificable o difiere del entorno'
  \echo 'autorizado (-v esperado_*). No se abrió la transacción ni se'
  \echo 'consultó ninguna tabla de negocio. Revisar parámetros y entorno.'
  DO $$ BEGIN
    RAISE EXCEPTION 'preflight: identidad no verificada o distinta del entorno autorizado';
  END $$;
\endif

\echo ''
\echo '==================== 1. TRANSACCIÓN READ ONLY ========='
START TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY;
SET LOCAL statement_timeout = '60s';
SET LOCAL lock_timeout      = '5s';
-- Esquema de resolución fijado: todos los nombres sin calificar de las
-- secciones siguientes viven en :'esperado_esquema'. Evita que un
-- search_path de sesión pueda mezclar tablas/índices de otros esquemas.
SET LOCAL search_path = :"esperado_esquema";
SELECT current_setting('transaction_read_only') AS solo_lectura,
       current_setting('transaction_isolation')  AS aislamiento,
       current_setting('statement_timeout')      AS timeout,
       current_schema()                          AS esquema_fijado,
       current_schemas(false)                    AS schemas_en_busqueda;

\echo ''
\echo '==================== 2. ESQUEMA E HISTORIAL =========='

-- 2a. Tablas que las 8 migraciones candidatas consultan o crean sobre,
--     más `migrations` (necesaria para evaluar el estado). Si falta
--     cualquiera — incluidas orders, order_tickets y order_ticket_photos
--     — la base no es la esperada: NO_EVALUABLE, sin chequeos de datos.
SELECT t.tabla,
       to_regclass(t.tabla) IS NOT NULL AS presente
FROM (VALUES
  ('activity_logs'),
  ('migrations'),
  ('missing_item_requests'),
  ('order_items'),
  ('order_ticket_photos'),
  ('order_tickets'),
  ('orders'),
  ('pallet_base_order_items'),
  ('pallets'),
  ('pending_items'),
  ('users')
) AS t(tabla)
ORDER BY t.tabla;

SELECT to_regclass('migrations') IS NOT NULL AS hay_migrations \gset

\if :hay_migrations
\echo ''
\echo '-- Historial de migraciones: anomalías (0 filas = completo).'
\echo '--   historica_faltante: migración de e9af8ab no registrada.'
\echo '--   duplicada: mismo nombre de migración registrado más de una vez.'
\echo '--   desconocida: registrada fuera del inventario conocido'
\echo '--                 (31 históricas de e9af8ab + 8 del candidato = 39).'
WITH conocidas(migration, historica) AS (VALUES
  ('0001_01_01_000000_create_users_table', true),
  ('0001_01_01_000001_create_cache_table', true),
  ('0001_01_01_000002_create_jobs_table', true),
  ('0002_create_customers_table', true),
  ('0003_create_orders_table', true),
  ('0004_create_pallets_table', true),
  ('0005_create_products_table', true),
  ('0006_create_order_pallet_table', true),
  ('2025_12_16_041435_create_personal_access_tokens_table', true),
  ('2025_12_17_091245_create_order_items_table', true),
  ('2025_12_19_043508_create_pallet_photos_table', true),
  ('2025_12_20_000001_create_pallet_bases_table', true),
  ('2025_12_20_000002_create_pallet_base_photos_table', true),
  ('2025_12_20_000003_create_pallet_base_order_items_table', true),
  ('2025_12_20_060000_create_activity_logs_table', true),
  ('2025_12_20_072509_add_status_note_and_customer_id_to_orders_table', true),
  ('2025_12_20_072953_add_order_id_to_activity_logs_table', true),
  ('2025_12_24_085101_create_photo_annotations_table', true),
  ('2025_12_25_211918_add_order_item_id_to_photo_annotations_table', true),
  ('2025_12_28_060139_create_order_tickets_table', true),
  ('2025_12_28_060143_create_order_ticket_photos_table', true),
  ('2025_12_29_165840_add_quit_to_customers_table', true),
  ('2026_04_20_100000_add_role_active_to_users_table', true),
  ('2026_04_21_000001_add_order_id_index_to_activity_logs', true),
  ('2026_04_23_000001_add_price_fields_to_order_items', true),
  ('2026_04_24_000001_add_image_url_to_products', true),
  ('2026_04_29_153900_create_pending_items_table', true),
  ('2026_04_29_185753_add_ocr_data_to_order_ticket_photos_table', true),
  ('2026_05_04_123233_add_ocr_log_to_order_ticket_photos_table', true),
  ('2026_05_08_182453_add_units_per_bulto_to_products', true),
  ('2026_05_13_000001_create_missing_item_requests_table', true),
  ('2026_10_29_000001_add_order_ean_unique_to_order_items', false),
  ('2026_10_29_000002_add_public_token_to_orders', false),
  ('2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk', false),
  ('2026_10_30_000002_add_row_integrity_constraints', false),
  ('2026_10_30_000003_create_pending_file_deletions_table', false),
  ('2026_10_30_000004_add_aggregate_allocation_guard', false),
  ('2026_10_30_000005_add_created_by_foreign_to_pallets', false),
  ('2026_10_31_000001_add_claim_lease_to_pending_file_deletions', false)
),
agg AS (
  SELECT migration, COUNT(*) AS veces, array_agg(batch ORDER BY id) AS batches
  FROM migrations
  GROUP BY migration
),
hallazgos AS (
  SELECT 'historica_faltante' AS tipo, k.migration AS migration,
         'esperada en e9af8ab, no registrada' AS detalle
  FROM conocidas k
  WHERE k.historica
    AND NOT EXISTS (SELECT 1 FROM agg a WHERE a.migration = k.migration)
  UNION ALL
  SELECT 'duplicada', a.migration,
         'veces=' || a.veces || ' batches=' || a.batches::text
  FROM agg a
  WHERE a.veces > 1
  UNION ALL
  SELECT 'desconocida', a.migration,
         'veces=' || a.veces || ' batches=' || a.batches::text
  FROM agg a
  LEFT JOIN conocidas k ON k.migration = a.migration
  WHERE k.migration IS NULL
)
SELECT tipo, migration, detalle FROM hallazgos ORDER BY tipo, migration;

-- Misma evaluación, en forma de bandera para la compuerta de evaluabilidad.
WITH conocidas(migration, historica) AS (VALUES
  ('0001_01_01_000000_create_users_table', true),
  ('0001_01_01_000001_create_cache_table', true),
  ('0001_01_01_000002_create_jobs_table', true),
  ('0002_create_customers_table', true),
  ('0003_create_orders_table', true),
  ('0004_create_pallets_table', true),
  ('0005_create_products_table', true),
  ('0006_create_order_pallet_table', true),
  ('2025_12_16_041435_create_personal_access_tokens_table', true),
  ('2025_12_17_091245_create_order_items_table', true),
  ('2025_12_19_043508_create_pallet_photos_table', true),
  ('2025_12_20_000001_create_pallet_bases_table', true),
  ('2025_12_20_000002_create_pallet_base_photos_table', true),
  ('2025_12_20_000003_create_pallet_base_order_items_table', true),
  ('2025_12_20_060000_create_activity_logs_table', true),
  ('2025_12_20_072509_add_status_note_and_customer_id_to_orders_table', true),
  ('2025_12_20_072953_add_order_id_to_activity_logs_table', true),
  ('2025_12_24_085101_create_photo_annotations_table', true),
  ('2025_12_25_211918_add_order_item_id_to_photo_annotations_table', true),
  ('2025_12_28_060139_create_order_tickets_table', true),
  ('2025_12_28_060143_create_order_ticket_photos_table', true),
  ('2025_12_29_165840_add_quit_to_customers_table', true),
  ('2026_04_20_100000_add_role_active_to_users_table', true),
  ('2026_04_21_000001_add_order_id_index_to_activity_logs', true),
  ('2026_04_23_000001_add_price_fields_to_order_items', true),
  ('2026_04_24_000001_add_image_url_to_products', true),
  ('2026_04_29_153900_create_pending_items_table', true),
  ('2026_04_29_185753_add_ocr_data_to_order_ticket_photos_table', true),
  ('2026_05_04_123233_add_ocr_log_to_order_ticket_photos_table', true),
  ('2026_05_08_182453_add_units_per_bulto_to_products', true),
  ('2026_05_13_000001_create_missing_item_requests_table', true),
  ('2026_10_29_000001_add_order_ean_unique_to_order_items', false),
  ('2026_10_29_000002_add_public_token_to_orders', false),
  ('2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk', false),
  ('2026_10_30_000002_add_row_integrity_constraints', false),
  ('2026_10_30_000003_create_pending_file_deletions_table', false),
  ('2026_10_30_000004_add_aggregate_allocation_guard', false),
  ('2026_10_30_000005_add_created_by_foreign_to_pallets', false),
  ('2026_10_31_000001_add_claim_lease_to_pending_file_deletions', false)
),
agg AS (
  SELECT migration, COUNT(*) AS veces
  FROM migrations
  GROUP BY migration
)
SELECT CASE WHEN
  NOT EXISTS (
    SELECT 1 FROM conocidas k
    WHERE k.historica
      AND NOT EXISTS (SELECT 1 FROM agg a WHERE a.migration = k.migration)
  )
  AND NOT EXISTS (SELECT 1 FROM agg a WHERE a.veces > 1)
  AND NOT EXISTS (
    SELECT 1 FROM agg a
    LEFT JOIN conocidas k ON k.migration = a.migration
    WHERE k.migration IS NULL
  )
THEN 'true' ELSE 'false' END AS historial_ok
\gset
\else
  \echo ''
  \echo 'AVISO: la tabla migrations no existe; el historial no es verificable.'
  \set historial_ok 'false'
\endif

-- Compuerta de evaluabilidad: las 11 tablas base + historial completo.
-- "Sin migraciones desconocidas" NO equivale a historial completo: las 31
-- históricas deben estar registradas, sin duplicados ni ausencias.
SELECT (COUNT(*) FILTER (WHERE to_regclass(tabla) IS NULL) = 0)
       AND :'historial_ok'::boolean AS esquema_ok
FROM (VALUES
  ('activity_logs'),
  ('migrations'),
  ('missing_item_requests'),
  ('order_items'),
  ('order_ticket_photos'),
  ('order_tickets'),
  ('orders'),
  ('pallet_base_order_items'),
  ('pallets'),
  ('pending_items'),
  ('users')
) AS t(tabla)
\gset

\if :esquema_ok
  \echo ''
  \echo 'Esquema base e historial verificados; continúan los chequeos.'
\else
  \echo ''
  \echo 'NO EVALUABLE: esquema base incompleto o historial de migraciones'
  \echo 'inconsistente (detalle arriba). Los chequeos de datos no se'
  \echo 'ejecutaron y no hay conclusión favorable posible.'
  DO $$ BEGIN
    RAISE EXCEPTION 'preflight: esquema base o historial de migraciones incompleto; diagnostico no evaluable';
  END $$;
\endif

\echo ''
\echo '==================== 3. ESTADO DE MIGRACIONES =========='
SELECT COUNT(*)   AS migraciones_registradas,
       MAX(batch) AS ultimo_batch,
       (SELECT migration FROM migrations ORDER BY batch DESC, migration DESC LIMIT 1)
                    AS ultima_migracion
FROM migrations;

-- Volúmenes de contexto (sólo conteos, sin filas).
SELECT 'order_items'           AS tabla, COUNT(*) AS filas FROM order_items
UNION ALL SELECT 'pallet_base_order_items', COUNT(*) FROM pallet_base_order_items
UNION ALL SELECT 'activity_logs',           COUNT(*) FROM activity_logs
UNION ALL SELECT 'pallets',                 COUNT(*) FROM pallets
UNION ALL SELECT 'pending_items',           COUNT(*) FROM pending_items
UNION ALL SELECT 'missing_item_requests',   COUNT(*) FROM missing_item_requests
ORDER BY tabla;

-- Las 8 migraciones nuevas del candidato: ¿registradas y en qué batch?
-- (La existencia de migraciones desconocidas ya se verificó en §2 como
-- parte de la compuerta de evaluabilidad.)
WITH cand(migration) AS (VALUES
  ('2026_10_29_000001_add_order_ean_unique_to_order_items'),
  ('2026_10_29_000002_add_public_token_to_orders'),
  ('2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('2026_10_30_000002_add_row_integrity_constraints'),
  ('2026_10_30_000003_create_pending_file_deletions_table'),
  ('2026_10_30_000004_add_aggregate_allocation_guard'),
  ('2026_10_30_000005_add_created_by_foreign_to_pallets'),
  ('2026_10_31_000001_add_claim_lease_to_pending_file_deletions')
)
SELECT c.migration,
       m.batch AS batch_registrado,
       (m.migration IS NOT NULL) AS registrada
FROM cand c
LEFT JOIN migrations m ON m.migration = c.migration
ORDER BY c.migration;

\echo ''
\echo '==================== 4. ESTADO DE OBJETOS ESPERADOS ====='
-- Cada objeto que las 8 migraciones crearían, con su existencia real en el
-- catálogo. Se compara contra el registro en `migrations` para detectar
-- estados parciales: objetos presentes sin registro (migrate fallaría con
-- "already exists") u objetos ausentes con registro (deriva: migrate la
-- saltaría creyéndola aplicada). Una fila por objeto; el estado de su
-- migración se repite en cada una.
--
-- LIMITACIÓN documentada: `existe`/`activo` son comprobaciones NOMINALES
-- de catálogo. Que un objeto exista (o un trigger esté habilitado) no
-- demuestra igualdad completa de su definición: columnas de índices,
-- expresiones de constraints/funciones, acciones ON DELETE, estado
-- convalidated de CHECKs, etc. quedan fuera del alcance del diagnóstico.
WITH expected(tipo, objeto, tabla, migracion) AS (VALUES
  ('indice',     'order_items_order_id_ean_unique',                NULL,                     '2026_10_29_000001_add_order_ean_unique_to_order_items'),
  ('columna',    'public_token',                                   'orders',                 '2026_10_29_000002_add_public_token_to_orders'),
  ('indice',     'orders_public_token_unique',                     NULL,                     '2026_10_29_000002_add_public_token_to_orders'),
  ('indice',     'orders_customer_id_index',                       NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'order_tickets_order_id_index',                   NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'order_ticket_photos_ticket_id_index',            NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'pending_items_order_id_index',                   NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'pending_items_order_item_id_index',              NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'pending_items_resolved_by_index',                NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'pending_items_created_by_index',                 NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'missing_item_requests_order_item_id_index',      NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'missing_item_requests_reviewed_by_index',        NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('constraint', 'activity_logs_pallet_id_foreign',                'activity_logs',          '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('constraint', 'order_items_qty_positive_check',                 'order_items',            '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'order_items_done_qty_range_check',               'order_items',            '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'pallet_base_order_items_qty_positive_check',      'pallet_base_order_items','2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'pending_items_qty_missing_positive_check',       'pending_items',          '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'pending_items_status_check',                     'pending_items',          '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'missing_item_requests_qty_missing_positive_check','missing_item_requests', '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'missing_item_requests_status_check',             'missing_item_requests',  '2026_10_30_000002_add_row_integrity_constraints'),
  ('tabla',      'pending_file_deletions',                         NULL,                     '2026_10_30_000003_create_pending_file_deletions_table'),
  ('indice',     'pending_file_deletions_disk_path_unique',        NULL,                     '2026_10_30_000003_create_pending_file_deletions_table'),
  ('indice',     'pending_file_deletions_completed_at_available_at_index', NULL,             '2026_10_30_000003_create_pending_file_deletions_table'),
  ('funcion',    'pallet_guard_assigned_not_exceeding_ordered',     NULL,                     '2026_10_30_000004_add_aggregate_allocation_guard'),
  ('funcion',    'pallet_guard_order_qty_not_below_assigned',      NULL,                     '2026_10_30_000004_add_aggregate_allocation_guard'),
  ('trigger',    'trg_pboi_assigned_le_ordered',                   'pallet_base_order_items','2026_10_30_000004_add_aggregate_allocation_guard'),
  ('trigger',    'trg_order_items_qty_ge_assigned',                'order_items',            '2026_10_30_000004_add_aggregate_allocation_guard'),
  ('indice',     'pallets_created_by_index',                       NULL,                     '2026_10_30_000005_add_created_by_foreign_to_pallets'),
  ('constraint', 'pallets_created_by_foreign',                     'pallets',                '2026_10_30_000005_add_created_by_foreign_to_pallets'),
  ('columna',    'claim_token',                                    'pending_file_deletions','2026_10_31_000001_add_claim_lease_to_pending_file_deletions'),
  ('columna',    'claimed_until',                                  'pending_file_deletions','2026_10_31_000001_add_claim_lease_to_pending_file_deletions')
),
con_estado AS (
  SELECT e.migracion, e.tipo, e.objeto, e.tabla,
         EXISTS (SELECT 1 FROM migrations m WHERE m.migration = e.migracion) AS registrada,
         CASE e.tipo
           WHEN 'tabla' THEN to_regclass(e.objeto) IS NOT NULL
           WHEN 'columna' THEN EXISTS (
             SELECT 1 FROM information_schema.columns c
             WHERE c.table_schema = ANY (current_schemas(false))
               AND c.table_name   = e.tabla
               AND c.column_name  = e.objeto)
           WHEN 'indice' THEN EXISTS (
             SELECT 1 FROM pg_indexes i
             WHERE i.schemaname = ANY (current_schemas(false))
               AND i.indexname  = e.objeto)
           WHEN 'constraint' THEN EXISTS (
             SELECT 1 FROM pg_constraint co
             JOIN pg_class t      ON t.oid = co.conrelid
             JOIN pg_namespace n  ON n.oid = t.relnamespace
             WHERE co.conname = e.objeto
               AND n.nspname  = ANY (current_schemas(false))
               AND t.relname  = e.tabla)
           WHEN 'funcion' THEN EXISTS (
             SELECT 1 FROM pg_proc p
             JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE p.proname = e.objeto
               AND n.nspname = ANY (current_schemas(false)))
           WHEN 'trigger' THEN EXISTS (
             SELECT 1 FROM pg_trigger g
             JOIN pg_class t      ON t.oid = g.tgrelid
             JOIN pg_namespace n  ON n.oid = t.relnamespace
             WHERE g.tgname = e.objeto
               AND NOT g.tgisinternal
               AND n.nspname = ANY (current_schemas(false))
               AND t.relname = e.tabla)
         END AS existe,
         -- Sólo para triggers: además de existir, debe estar habilitado
         -- para sesiones normales ('O' origen u 'A' always). 'D' (disabled)
         -- y 'R' (sólo replica) dejan la guarda inactiva en el primario.
         -- NULL en el resto de tipos.
         CASE WHEN e.tipo = 'trigger' THEN EXISTS (
             SELECT 1 FROM pg_trigger g
             JOIN pg_class t      ON t.oid = g.tgrelid
             JOIN pg_namespace n  ON n.oid = t.relnamespace
             WHERE g.tgname = e.objeto
               AND NOT g.tgisinternal
               AND n.nspname = ANY (current_schemas(false))
               AND t.relname = e.tabla
               AND g.tgenabled IN ('O', 'A'))
         END AS activo
  FROM expected e
),
por_migracion AS (
  SELECT migracion,
         COUNT(*)                                          AS objetos_esperados,
         COUNT(*) FILTER (WHERE existe)                    AS objetos_presentes,
         COUNT(*) FILTER (WHERE existe AND COALESCE(activo, true)) AS objetos_activos,
         MAX(CASE WHEN registrada THEN 1 ELSE 0 END)       AS registrada
  FROM con_estado
  GROUP BY migracion
),
estado_migracion AS (
  SELECT migracion, registrada, objetos_esperados, objetos_presentes, objetos_activos,
         CASE
           WHEN registrada = 1 AND objetos_presentes = objetos_esperados
                AND objetos_activos = objetos_esperados
             THEN 'aplicada'
           WHEN registrada = 0 AND objetos_presentes = 0
             THEN 'pendiente'
           ELSE 'parcial_o_inconsistente'
         END AS estado_migracion
  FROM por_migracion
)
SELECT e.migracion,
       m.estado_migracion,
       m.registrada = 1 AS registrada,
       m.objetos_presentes,
       m.objetos_activos,
       m.objetos_esperados,
       e.tipo,
       e.objeto,
       e.tabla,
       e.existe,
       e.activo
FROM con_estado e
JOIN estado_migracion m ON m.migracion = e.migracion
ORDER BY e.migracion, e.tipo, e.objeto;

\echo ''
\echo '-- Resumen por estado de migración (insumo del resultado de'
\echo '-- esquema de la sección 6). MISMA evaluación que el detalle'
\echo '-- anterior: duplicada porque la transacción READ ONLY no admite'
\echo '-- tablas temporales y el comando gset exige una sola fila. Si se'
\echo '-- corrige una, corregir la otra.'
WITH expected(tipo, objeto, tabla, migracion) AS (VALUES
  ('indice',     'order_items_order_id_ean_unique',                NULL,                     '2026_10_29_000001_add_order_ean_unique_to_order_items'),
  ('columna',    'public_token',                                   'orders',                 '2026_10_29_000002_add_public_token_to_orders'),
  ('indice',     'orders_public_token_unique',                     NULL,                     '2026_10_29_000002_add_public_token_to_orders'),
  ('indice',     'orders_customer_id_index',                       NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'order_tickets_order_id_index',                   NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'order_ticket_photos_ticket_id_index',            NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'pending_items_order_id_index',                   NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'pending_items_order_item_id_index',              NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'pending_items_resolved_by_index',                NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'pending_items_created_by_index',                 NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'missing_item_requests_order_item_id_index',      NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('indice',     'missing_item_requests_reviewed_by_index',        NULL,                     '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('constraint', 'activity_logs_pallet_id_foreign',                'activity_logs',          '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('constraint', 'order_items_qty_positive_check',                 'order_items',            '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'order_items_done_qty_range_check',               'order_items',            '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'pallet_base_order_items_qty_positive_check',      'pallet_base_order_items','2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'pending_items_qty_missing_positive_check',       'pending_items',          '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'pending_items_status_check',                     'pending_items',          '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'missing_item_requests_qty_missing_positive_check','missing_item_requests', '2026_10_30_000002_add_row_integrity_constraints'),
  ('constraint', 'missing_item_requests_status_check',             'missing_item_requests',  '2026_10_30_000002_add_row_integrity_constraints'),
  ('tabla',      'pending_file_deletions',                         NULL,                     '2026_10_30_000003_create_pending_file_deletions_table'),
  ('indice',     'pending_file_deletions_disk_path_unique',        NULL,                     '2026_10_30_000003_create_pending_file_deletions_table'),
  ('indice',     'pending_file_deletions_completed_at_available_at_index', NULL,             '2026_10_30_000003_create_pending_file_deletions_table'),
  ('funcion',    'pallet_guard_assigned_not_exceeding_ordered',     NULL,                     '2026_10_30_000004_add_aggregate_allocation_guard'),
  ('funcion',    'pallet_guard_order_qty_not_below_assigned',      NULL,                     '2026_10_30_000004_add_aggregate_allocation_guard'),
  ('trigger',    'trg_pboi_assigned_le_ordered',                   'pallet_base_order_items','2026_10_30_000004_add_aggregate_allocation_guard'),
  ('trigger',    'trg_order_items_qty_ge_assigned',                'order_items',            '2026_10_30_000004_add_aggregate_allocation_guard'),
  ('indice',     'pallets_created_by_index',                       NULL,                     '2026_10_30_000005_add_created_by_foreign_to_pallets'),
  ('constraint', 'pallets_created_by_foreign',                     'pallets',                '2026_10_30_000005_add_created_by_foreign_to_pallets'),
  ('columna',    'claim_token',                                    'pending_file_deletions','2026_10_31_000001_add_claim_lease_to_pending_file_deletions'),
  ('columna',    'claimed_until',                                  'pending_file_deletions','2026_10_31_000001_add_claim_lease_to_pending_file_deletions')
),
con_estado AS (
  SELECT e.migracion, e.tipo, e.objeto, e.tabla,
         EXISTS (SELECT 1 FROM migrations m WHERE m.migration = e.migracion) AS registrada,
         CASE e.tipo
           WHEN 'tabla' THEN to_regclass(e.objeto) IS NOT NULL
           WHEN 'columna' THEN EXISTS (
             SELECT 1 FROM information_schema.columns c
             WHERE c.table_schema = ANY (current_schemas(false))
               AND c.table_name   = e.tabla
               AND c.column_name  = e.objeto)
           WHEN 'indice' THEN EXISTS (
             SELECT 1 FROM pg_indexes i
             WHERE i.schemaname = ANY (current_schemas(false))
               AND i.indexname  = e.objeto)
           WHEN 'constraint' THEN EXISTS (
             SELECT 1 FROM pg_constraint co
             JOIN pg_class t      ON t.oid = co.conrelid
             JOIN pg_namespace n  ON n.oid = t.relnamespace
             WHERE co.conname = e.objeto
               AND n.nspname  = ANY (current_schemas(false))
               AND t.relname  = e.tabla)
           WHEN 'funcion' THEN EXISTS (
             SELECT 1 FROM pg_proc p
             JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE p.proname = e.objeto
               AND n.nspname = ANY (current_schemas(false)))
           WHEN 'trigger' THEN EXISTS (
             SELECT 1 FROM pg_trigger g
             JOIN pg_class t      ON t.oid = g.tgrelid
             JOIN pg_namespace n  ON n.oid = t.relnamespace
             WHERE g.tgname = e.objeto
               AND NOT g.tgisinternal
               AND n.nspname = ANY (current_schemas(false))
               AND t.relname = e.tabla)
         END AS existe,
         CASE WHEN e.tipo = 'trigger' THEN EXISTS (
             SELECT 1 FROM pg_trigger g
             JOIN pg_class t      ON t.oid = g.tgrelid
             JOIN pg_namespace n  ON n.oid = t.relnamespace
             WHERE g.tgname = e.objeto
               AND NOT g.tgisinternal
               AND n.nspname = ANY (current_schemas(false))
               AND t.relname = e.tabla
               AND g.tgenabled IN ('O', 'A'))
         END AS activo
  FROM expected e
),
por_migracion AS (
  SELECT migracion,
         COUNT(*)                                          AS objetos_esperados,
         COUNT(*) FILTER (WHERE existe)                    AS objetos_presentes,
         COUNT(*) FILTER (WHERE existe AND COALESCE(activo, true)) AS objetos_activos,
         MAX(CASE WHEN registrada THEN 1 ELSE 0 END)       AS registrada
  FROM con_estado
  GROUP BY migracion
),
estado_migracion AS (
  SELECT migracion, registrada, objetos_esperados, objetos_presentes, objetos_activos,
         CASE
           WHEN registrada = 1 AND objetos_presentes = objetos_esperados
                AND objetos_activos = objetos_esperados
             THEN 'aplicada'
           WHEN registrada = 0 AND objetos_presentes = 0
             THEN 'pendiente'
           ELSE 'parcial_o_inconsistente'
         END AS estado_migracion
  FROM por_migracion
)
SELECT COUNT(*) AS total,
       COUNT(*) FILTER (WHERE estado_migracion = 'aplicada')                AS aplicadas,
       COUNT(*) FILTER (WHERE estado_migracion = 'pendiente')               AS pendientes,
       COUNT(*) FILTER (WHERE estado_migracion = 'parcial_o_inconsistente') AS parciales,
       COALESCE(string_agg(migracion, ', ' ORDER BY migracion)
                FILTER (WHERE estado_migracion = 'parcial_o_inconsistente'),
                '-') AS parciales_detalle
FROM estado_migracion
\gset pf_esq_

SELECT * FROM (VALUES
  ('aplicada',                :'pf_esq_aplicadas'::int,  '-'),
  ('pendiente',               :'pf_esq_pendientes'::int, '-'),
  ('parcial_o_inconsistente', :'pf_esq_parciales'::int,  :'pf_esq_parciales_detalle')
) AS s(estado_migracion, migraciones, detalle)
ORDER BY CASE estado_migracion
           WHEN 'aplicada' THEN 1 WHEN 'pendiente' THEN 2 ELSE 3 END;

\echo ''
\echo '==================== 5. CHEQUEOS DE DATOS ==============='
\echo '-- ocurrencias = 0 ⇒ la regla no está violada.'
\echo '-- bloquea = t     ⇒ ocurrencias > 0: BLOQUEA la migración'
\echo '--                   indicada (la migración abortaría).'
\echo '-- resultado_datos  ⇒ LIMPIO/HALLAZGOS de ESTE bloque (B01-B11);'
\echo '--                   el resultado global se emite en la sección 6.'
WITH dup_ean AS (
  -- Espejo del preflight de 2026_10_29_000001_add_order_ean_unique_to_order_items
  SELECT order_id, ean, COUNT(*) AS n
  FROM order_items
  GROUP BY order_id, ean
  HAVING COUNT(*) > 1
),
over_alloc AS (
  -- Espejo del preflight de 2026_10_30_000004_add_aggregate_allocation_guard
  SELECT oi.id AS order_item_id, oi.order_id, oi.qty,
         COALESCE(SUM(a.qty), 0)::bigint AS asignado
  FROM order_items oi
  LEFT JOIN pallet_base_order_items a ON a.order_item_id = oi.id
  GROUP BY oi.id, oi.order_id, oi.qty
  HAVING COALESCE(SUM(a.qty), 0) > oi.qty
),
act_huerf AS (
  -- Espejo del preflight de 2026_10_30_000001 (FK activity_logs→pallets)
  SELECT al.pallet_id, COUNT(*) AS filas
  FROM activity_logs al
  WHERE al.pallet_id IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM pallets p WHERE p.id = al.pallet_id)
  GROUP BY al.pallet_id
),
pal_huerf AS (
  -- Espejo del preflight de 2026_10_30_000005 (FK pallets→users)
  SELECT pa.created_by, COUNT(*) AS filas
  FROM pallets pa
  WHERE pa.created_by IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM users u WHERE u.id = pa.created_by)
  GROUP BY pa.created_by
),
v_oi_qty AS (SELECT id FROM order_items WHERE NOT (qty > 0)),
v_oi_done AS (SELECT id FROM order_items WHERE NOT (done_qty >= 0 AND done_qty <= qty)),
v_pboi_qty AS (SELECT id FROM pallet_base_order_items WHERE NOT (qty > 0)),
v_pi_qty AS (SELECT id FROM pending_items WHERE NOT (qty_missing > 0)),
v_pi_st AS (SELECT id FROM pending_items WHERE NOT (status IN ('pending','resolved'))),
v_mir_qty AS (SELECT id FROM missing_item_requests WHERE NOT (qty_missing > 0)),
v_mir_st AS (SELECT id FROM missing_item_requests WHERE NOT (status IN ('pending_review','approved','rejected'))),
resumen AS (
  SELECT 'B01' AS check_id, 'EAN duplicado por pedido → UNIQUE(order_id,ean)' AS regla,
         '2026_10_29_000001_add_order_ean_unique_to_order_items' AS migracion,
         (SELECT COUNT(*) FROM dup_ean) AS ocurrencias,
         (SELECT COALESCE(string_agg(txt, '; ' ORDER BY txt), '-') FROM (
            SELECT format('pedido %s ean %s (×%s)', order_id, ean, n) AS txt
            FROM dup_ean ORDER BY order_id, ean LIMIT 10) s) AS muestra
  UNION ALL
  SELECT 'B02', 'Asignado agregado > qty pedida → guarda D-020',
         '2026_10_30_000004_add_aggregate_allocation_guard',
         (SELECT COUNT(*) FROM over_alloc),
         (SELECT COALESCE(string_agg(txt, '; ' ORDER BY txt), '-') FROM (
            SELECT format('item %s (pedido %s) qty %s asignado %s',
                          order_item_id, order_id, qty, asignado) AS txt
            FROM over_alloc ORDER BY order_item_id LIMIT 10) s)
  UNION ALL
  SELECT 'B03', 'activity_logs.pallet_id sin pallet → FK nullOnDelete',
         '2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk',
         (SELECT COALESCE(SUM(filas), 0) FROM act_huerf),
         (SELECT COALESCE(string_agg(format('pallet_id %s (%s filas)', pallet_id, filas), '; ' ORDER BY pallet_id), '-')
            FROM (SELECT * FROM act_huerf ORDER BY pallet_id LIMIT 10) s)
  UNION ALL
  SELECT 'B04', 'pallets.created_by sin usuario → FK nullOnDelete',
         '2026_10_30_000005_add_created_by_foreign_to_pallets',
         (SELECT COALESCE(SUM(filas), 0) FROM pal_huerf),
         (SELECT COALESCE(string_agg(format('created_by %s (%s pallets)', created_by, filas), '; ' ORDER BY created_by), '-')
            FROM (SELECT * FROM pal_huerf ORDER BY created_by LIMIT 10) s)
  UNION ALL
  SELECT 'B05', 'CHECK order_items.qty > 0',
         '2026_10_30_000002_add_row_integrity_constraints',
         (SELECT COUNT(*) FROM v_oi_qty),
         (SELECT COALESCE(string_agg(id::text, ', ' ORDER BY id), '-')
            FROM (SELECT id FROM v_oi_qty ORDER BY id LIMIT 10) s)
  UNION ALL
  SELECT 'B06', 'CHECK order_items.done_qty entre 0 y qty',
         '2026_10_30_000002_add_row_integrity_constraints',
         (SELECT COUNT(*) FROM v_oi_done),
         (SELECT COALESCE(string_agg(id::text, ', ' ORDER BY id), '-')
            FROM (SELECT id FROM v_oi_done ORDER BY id LIMIT 10) s)
  UNION ALL
  SELECT 'B07', 'CHECK pallet_base_order_items.qty > 0',
         '2026_10_30_000002_add_row_integrity_constraints',
         (SELECT COUNT(*) FROM v_pboi_qty),
         (SELECT COALESCE(string_agg(id::text, ', ' ORDER BY id), '-')
            FROM (SELECT id FROM v_pboi_qty ORDER BY id LIMIT 10) s)
  UNION ALL
  SELECT 'B08', 'CHECK pending_items.qty_missing > 0',
         '2026_10_30_000002_add_row_integrity_constraints',
         (SELECT COUNT(*) FROM v_pi_qty),
         (SELECT COALESCE(string_agg(id::text, ', ' ORDER BY id), '-')
            FROM (SELECT id FROM v_pi_qty ORDER BY id LIMIT 10) s)
  UNION ALL
  SELECT 'B09', 'CHECK pending_items.status IN (pending, resolved)',
         '2026_10_30_000002_add_row_integrity_constraints',
         (SELECT COUNT(*) FROM v_pi_st),
         (SELECT COALESCE(string_agg(id::text, ', ' ORDER BY id), '-')
            FROM (SELECT id FROM v_pi_st ORDER BY id LIMIT 10) s)
  UNION ALL
  SELECT 'B10', 'CHECK missing_item_requests.qty_missing > 0',
         '2026_10_30_000002_add_row_integrity_constraints',
         (SELECT COUNT(*) FROM v_mir_qty),
         (SELECT COALESCE(string_agg(id::text, ', ' ORDER BY id), '-')
            FROM (SELECT id FROM v_mir_qty ORDER BY id LIMIT 10) s)
  UNION ALL
  SELECT 'B11', 'CHECK missing_item_requests.status IN (pending_review, approved, rejected)',
         '2026_10_30_000002_add_row_integrity_constraints',
         (SELECT COUNT(*) FROM v_mir_st),
         (SELECT COALESCE(string_agg(id::text, ', ' ORDER BY id), '-')
            FROM (SELECT id FROM v_mir_st ORDER BY id LIMIT 10) s)
)
SELECT check_id, regla, migracion, ocurrencias, muestra,
       (ocurrencias > 0) AS bloquea,
       CASE WHEN MAX(CASE WHEN ocurrencias > 0 THEN 1 ELSE 0 END) OVER () = 1
            THEN 'HALLAZGOS' ELSE 'LIMPIO' END AS resultado_datos
FROM resumen
ORDER BY check_id;

\echo ''
\echo '-- Resumen de datos (insumo del resultado de datos de la'
\echo '-- sección 6). MISMA evaluación que el detalle anterior;'
\echo '-- duplicada por la misma razón que en la sección 4.'
WITH dup_ean AS (
  SELECT order_id, ean, COUNT(*) AS n
  FROM order_items
  GROUP BY order_id, ean
  HAVING COUNT(*) > 1
),
over_alloc AS (
  SELECT oi.id AS order_item_id
  FROM order_items oi
  LEFT JOIN pallet_base_order_items a ON a.order_item_id = oi.id
  GROUP BY oi.id, oi.qty
  HAVING COALESCE(SUM(a.qty), 0) > oi.qty
),
act_huerf AS (
  SELECT al.pallet_id, COUNT(*) AS filas
  FROM activity_logs al
  WHERE al.pallet_id IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM pallets p WHERE p.id = al.pallet_id)
  GROUP BY al.pallet_id
),
pal_huerf AS (
  SELECT pa.created_by, COUNT(*) AS filas
  FROM pallets pa
  WHERE pa.created_by IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM users u WHERE u.id = pa.created_by)
  GROUP BY pa.created_by
),
v_oi_qty AS (SELECT id FROM order_items WHERE NOT (qty > 0)),
v_oi_done AS (SELECT id FROM order_items WHERE NOT (done_qty >= 0 AND done_qty <= qty)),
v_pboi_qty AS (SELECT id FROM pallet_base_order_items WHERE NOT (qty > 0)),
v_pi_qty AS (SELECT id FROM pending_items WHERE NOT (qty_missing > 0)),
v_pi_st AS (SELECT id FROM pending_items WHERE NOT (status IN ('pending','resolved'))),
v_mir_qty AS (SELECT id FROM missing_item_requests WHERE NOT (qty_missing > 0)),
v_mir_st AS (SELECT id FROM missing_item_requests WHERE NOT (status IN ('pending_review','approved','rejected'))),
ocurr AS (
  SELECT 'B01' AS check_id, (SELECT COUNT(*) FROM dup_ean) AS n
  UNION ALL SELECT 'B02', (SELECT COUNT(*) FROM over_alloc)
  UNION ALL SELECT 'B03', (SELECT COALESCE(SUM(filas), 0) FROM act_huerf)
  UNION ALL SELECT 'B04', (SELECT COALESCE(SUM(filas), 0) FROM pal_huerf)
  UNION ALL SELECT 'B05', (SELECT COUNT(*) FROM v_oi_qty)
  UNION ALL SELECT 'B06', (SELECT COUNT(*) FROM v_oi_done)
  UNION ALL SELECT 'B07', (SELECT COUNT(*) FROM v_pboi_qty)
  UNION ALL SELECT 'B08', (SELECT COUNT(*) FROM v_pi_qty)
  UNION ALL SELECT 'B09', (SELECT COUNT(*) FROM v_pi_st)
  UNION ALL SELECT 'B10', (SELECT COUNT(*) FROM v_mir_qty)
  UNION ALL SELECT 'B11', (SELECT COUNT(*) FROM v_mir_st)
)
SELECT COUNT(*) FILTER (WHERE n > 0) AS hallazgos,
       COUNT(*) AS total_checks,
       COALESCE(string_agg(check_id, ', ' ORDER BY check_id)
                FILTER (WHERE n > 0), 'ninguno') AS hallazgos_lista
FROM ocurr
\gset pf_dat_

\echo ''
\echo '==================== 6. RESULTADO GLOBAL ==============='
\echo '-- Resultado de datos  : sección 5 (B01-B11).'
\echo '-- Resultado de esquema: sección 4 (estados de migración;'
\echo '--   parcial_o_inconsistente incluye triggers inactivos).'
\echo '-- Resultado global    : el peor de ambos. NUNCA es LIMPIO'
\echo '--   si hay migraciones parciales/inconsistentes o datos'
\echo '--   en infracción. Ningún resultado autoriza migrar.'
SELECT * FROM (VALUES
  ('datos',
   CASE WHEN :'pf_dat_hallazgos'::bigint > 0 THEN 'HALLAZGOS' ELSE 'LIMPIO' END,
   format('%s de %s checks con ocurrencias>0 (%s)',
          :'pf_dat_hallazgos', :'pf_dat_total_checks', :'pf_dat_hallazgos_lista')),
  ('esquema',
   CASE WHEN :'pf_esq_parciales'::bigint > 0 THEN 'HALLAZGOS' ELSE 'LIMPIO' END,
   format('%s migracion(es): %s aplicada(s), %s pendiente(s), %s parcial_o_inconsistente(s)%s',
          :'pf_esq_total', :'pf_esq_aplicadas', :'pf_esq_pendientes',
          :'pf_esq_parciales',
          CASE WHEN :'pf_esq_parciales'::bigint > 0
               THEN ' -> ' || :'pf_esq_parciales_detalle' ELSE '' END)),
  ('global',
   CASE WHEN :'pf_dat_hallazgos'::bigint > 0 OR :'pf_esq_parciales'::bigint > 0
        THEN 'HALLAZGOS' ELSE 'LIMPIO' END,
   'peor resultado entre datos y esquema; no autoriza migrar')
) AS r(ambito, resultado, detalle)
ORDER BY CASE ambito WHEN 'datos' THEN 1 WHEN 'esquema' THEN 2 ELSE 3 END;

\echo ''
\echo '==================== FIN (sólo lectura) =============='
COMMIT;
