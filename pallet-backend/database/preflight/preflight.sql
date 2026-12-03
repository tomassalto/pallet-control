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
-- archivo (las listas VALUES de las secciones 2 y 3).
--
-- Qué garantiza
--   - Toda la salida se produce dentro de UNA transacción READ ONLY
--     REPEATABLE READ: no escribe filas, esquema ni secuencias.
--   - statement_timeout y lock_timeout acotados.
--   - No selecciona clientes, tickets, tokens ni payloads: sólo IDs,
--     conteos y EAN de los grupos duplicados (necesarios para el diagnóstico).
--   - No contiene INSERT/UPDATE/DELETE, DDL, migrate, seed, reset, jobs
--     ni llamadas a storage.
--
-- Uso (ver GUIA.md para el procedimiento completo y autorizaciones):
--   psql "host=... port=... dbname=... user=..." -v ON_ERROR_STOP=1 -f preflight.sql
--
-- Interpretación
--   - Sección 5 (datos): `ocurrencias` = 0 significa que la regla no está
--     violada. Todo `ocurrencias` > 0 bloquea la migración correspondiente
--     (la migración abortaría con RuntimeException).
--   - Sección 4 (estado de migraciones/objetos): `estado_migracion` =
--     'pendiente' o 'aplicada' es consistente; 'parcial_o_inconsistente'
--     exige revisión manual antes de migrar (la migración fallaría o
--     quedaría a medias). El estado se repite por cada objeto de la misma
--     migración; `existe` marca el objeto puntual.
--   - Sección 2: si alguna tabla base falta, la base no es la esperada:
--     detenerse y no interpretar el resto.
-- ============================================================================

\set ON_ERROR_STOP on

\echo ''
\echo '==================== 0. IDENTIDAD ===================='
SELECT current_database()      AS base,
       current_user            AS usuario,
       inet_server_addr()      AS host,
       inet_server_port()      AS puerto,
       current_schema()        AS esquema_activo,
       version()               AS version_servidor,
       now()                   AS verificado_en;

\echo ''
\echo '==================== 1. TRANSACCIÓN READ ONLY ========='
START TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY;
SET LOCAL statement_timeout = '60s';
SET LOCAL lock_timeout      = '5s';
SELECT current_setting('transaction_read_only')  AS solo_lectura,
       current_setting('transaction_isolation')   AS aislamiento,
       current_setting('statement_timeout')       AS timeout;

\echo ''
\echo '==================== 2. TABLAS BASE ESPERADAS ========='
-- Tablas que el diagnóstico consulta directamente. Si alguna falta, la base
-- no corresponde al esquema histórico esperado: el resto del informe no es
-- interpretable y debe detenerse la revisión.
SELECT t.tabla,
       to_regclass(t.tabla) IS NOT NULL AS presente
FROM (VALUES
  ('order_items'),
  ('pallet_base_order_items'),
  ('activity_logs'),
  ('pallets'),
  ('users'),
  ('pending_items'),
  ('missing_item_requests'),
  ('migrations')
) AS t(tabla)
ORDER BY t.tabla;

-- Sólo si las 8 tablas existen tiene sentido consultar negocio y estado.
SELECT CASE WHEN COUNT(*) FILTER (WHERE to_regclass(t.tabla) IS NULL) = 0
            THEN 'true' ELSE 'false' END AS esquema_ok
FROM (VALUES
  ('order_items'),
  ('pallet_base_order_items'),
  ('activity_logs'),
  ('pallets'),
  ('users'),
  ('pending_items'),
  ('missing_item_requests'),
  ('migrations')
) AS t(tabla) \gset

\if :esquema_ok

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

-- Migraciones registradas que no pertenecen al esquema conocido
-- (31 históricas de e9af8ab + 8 del candidato = 39): deriva de esquema.
WITH known(migration) AS (VALUES
  ('0001_01_01_000000_create_users_table'),
  ('0001_01_01_000001_create_cache_table'),
  ('0001_01_01_000002_create_jobs_table'),
  ('0002_create_customers_table'),
  ('0003_create_orders_table'),
  ('0004_create_pallets_table'),
  ('0005_create_products_table'),
  ('0006_create_order_pallet_table'),
  ('2025_12_16_041435_create_personal_access_tokens_table'),
  ('2025_12_17_091245_create_order_items_table'),
  ('2025_12_19_043508_create_pallet_photos_table'),
  ('2025_12_20_000001_create_pallet_bases_table'),
  ('2025_12_20_000002_create_pallet_base_photos_table'),
  ('2025_12_20_000003_create_pallet_base_order_items_table'),
  ('2025_12_20_060000_create_activity_logs_table'),
  ('2025_12_20_072509_add_status_note_and_customer_id_to_orders_table'),
  ('2025_12_20_072953_add_order_id_to_activity_logs_table'),
  ('2025_12_24_085101_create_photo_annotations_table'),
  ('2025_12_25_211918_add_order_item_id_to_photo_annotations_table'),
  ('2025_12_28_060139_create_order_tickets_table'),
  ('2025_12_28_060143_create_order_ticket_photos_table'),
  ('2025_12_29_165840_add_quit_to_customers_table'),
  ('2026_04_20_100000_add_role_active_to_users_table'),
  ('2026_04_21_000001_add_order_id_index_to_activity_logs'),
  ('2026_04_23_000001_add_price_fields_to_order_items'),
  ('2026_04_24_000001_add_image_url_to_products'),
  ('2026_04_29_153900_create_pending_items_table'),
  ('2026_04_29_185753_add_ocr_data_to_order_ticket_photos_table'),
  ('2026_05_04_123233_add_ocr_log_to_order_ticket_photos_table'),
  ('2026_05_08_182453_add_units_per_bulto_to_products'),
  ('2026_05_13_000001_create_missing_item_requests_table'),
  ('2026_10_29_000001_add_order_ean_unique_to_order_items'),
  ('2026_10_29_000002_add_public_token_to_orders'),
  ('2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk'),
  ('2026_10_30_000002_add_row_integrity_constraints'),
  ('2026_10_30_000003_create_pending_file_deletions_table'),
  ('2026_10_30_000004_add_aggregate_allocation_guard'),
  ('2026_10_30_000005_add_created_by_foreign_to_pallets'),
  ('2026_10_31_000001_add_claim_lease_to_pending_file_deletions')
)
SELECT m.migration, m.batch AS batch_registrado
FROM migrations m
LEFT JOIN known k ON k.migration = m.migration
WHERE k.migration IS NULL
ORDER BY m.migration;
-- (resultado vacío = sin migraciones desconocidas)

\echo ''
\echo '==================== 4. ESTADO DE OBJETOS ESPERADOS ====='
-- Cada objeto que las 8 migraciones crearían, con su existencia real en el
-- catálogo. Se compara contra el registro en `migrations` para detectar
-- estados parciales: objetos presentes sin registro (migrate fallaría con
-- "already exists") u objetos ausentes con registro (deriva: migrate la
-- saltaría creyéndola aplicada). Una fila por objeto; el estado de su
-- migración se repite en cada una.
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
         END AS existe
  FROM expected e
),
por_migracion AS (
  SELECT migracion,
         COUNT(*)                       AS objetos_esperados,
         COUNT(*) FILTER (WHERE existe) AS objetos_presentes,
         MAX(CASE WHEN registrada THEN 1 ELSE 0 END) AS registrada
  FROM con_estado
  GROUP BY migracion
),
estado_migracion AS (
  SELECT migracion, registrada, objetos_esperados, objetos_presentes,
         CASE
           WHEN registrada = 1 AND objetos_presentes = objetos_esperados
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
       m.objetos_esperados,
       e.tipo,
       e.objeto,
       e.tabla,
       e.existe
FROM con_estado e
JOIN estado_migracion m ON m.migracion = e.migracion
ORDER BY e.migracion, e.tipo, e.objeto;

\echo ''
\echo '==================== 5. CHEQUEOS DE DATOS ==============='
\echo '-- ocurrencias = 0 ⇒ la regla no está violada.'
\echo '-- ocurrencias > 0 ⇒ BLOQUEA la migración indicada (abortaría).'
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
SELECT check_id, regla, migracion, ocurrencias, muestra, true AS bloquea
FROM resumen
ORDER BY check_id;

\else
\echo ''
\echo 'ESQUEMA BASE INCOMPLETO: faltan tablas que el diagnóstico necesita.'
\echo 'La base no corresponde al historial esperado (e9af8ab). Detenerse:'
\echo 'verificar identidad en la sección 0 y no interpretar el resto.'
\endif

\echo ''
\echo '==================== FIN (sólo lectura) =============='
COMMIT;
