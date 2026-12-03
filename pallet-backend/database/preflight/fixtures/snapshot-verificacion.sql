-- Verificación de sólo lectura para preflight.sql.
-- Ejecutar ANTES y DESPUÉS de preflight.sql sobre la misma base y comparar
-- ambas salidas: deben ser idénticas (filas, catálogo y secuencias intactos).
SELECT 'order_items'           AS objeto, COUNT(*)::text AS valor FROM order_items
UNION ALL SELECT 'pallet_base_order_items', COUNT(*)::text FROM pallet_base_order_items
UNION ALL SELECT 'activity_logs',           COUNT(*)::text FROM activity_logs
UNION ALL SELECT 'pallets',                 COUNT(*)::text FROM pallets
UNION ALL SELECT 'users',                   COUNT(*)::text FROM users
UNION ALL SELECT 'pending_items',           COUNT(*)::text FROM pending_items
UNION ALL SELECT 'missing_item_requests',   COUNT(*)::text FROM missing_item_requests
UNION ALL SELECT 'migrations',              COUNT(*)::text FROM migrations
UNION ALL SELECT 'indices_en_esquema',      COUNT(*)::text FROM pg_indexes WHERE schemaname = ANY (current_schemas(false))
UNION ALL SELECT 'constraints_en_esquema',  COUNT(*)::text FROM pg_constraint co JOIN pg_class t ON t.oid = co.conrelid JOIN pg_namespace n ON n.oid = t.relnamespace WHERE n.nspname = ANY (current_schemas(false))
UNION ALL SELECT 'triggers_en_esquema',     COUNT(*)::text FROM pg_trigger g JOIN pg_class t ON t.oid = g.tgrelid JOIN pg_namespace n ON n.oid = t.relnamespace WHERE NOT g.tgisinternal AND n.nspname = ANY (current_schemas(false))
UNION ALL SELECT 'funciones_en_esquema',    COUNT(*)::text FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = ANY (current_schemas(false)) AND p.prokind = 'f'
ORDER BY objeto;

SELECT sequencename, last_value::text
FROM pg_sequences
WHERE schemaname = ANY (current_schemas(false))
ORDER BY sequencename;
