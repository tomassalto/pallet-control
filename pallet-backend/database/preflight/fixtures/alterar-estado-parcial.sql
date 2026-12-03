-- Estado parcial/inconsistente de migraciones para probar preflight.sql.
-- Ejecutar DESPUÉS de `php artisan migrate` completo con el worktree
-- candidato 9a1dbd9 sobre una base con fixture-valido.sql.
-- Simula deriva real: objetos borrados con registro vivo y objetos vivos
-- sin registro. Resultado esperado en la sección 4 de preflight.sql:
--   - 2026_10_29_* y 2026_10_30_000001/000002: 'aplicada'
--   - 2026_10_30_000003 (pending_file_deletions): 'parcial_o_inconsistente'
--     (registro vivo, tabla e índices eliminados; arrastra a 2026_10_31)
--   - 2026_10_30_000004 (guarda agregada): 'pendiente'
--     (registro y objetos eliminados coherentemente)
--   - 2026_10_30_000005 (created_by): 'parcial_o_inconsistente'
--     (índice y FK vivos, registro eliminado)
--   - 2026_10_31_000001 (claim lease): 'parcial_o_inconsistente'
--     (registro vivo, columnas eliminadas con la tabla)
BEGIN;
DROP TABLE pending_file_deletions;
DELETE FROM migrations
 WHERE migration = '2026_10_30_000005_add_created_by_foreign_to_pallets';
DELETE FROM migrations
 WHERE migration = '2026_10_30_000004_add_aggregate_allocation_guard';
DROP TRIGGER trg_pboi_assigned_le_ordered ON pallet_base_order_items;
DROP TRIGGER trg_order_items_qty_ge_assigned ON order_items;
DROP FUNCTION pallet_guard_assigned_not_exceeding_ordered();
DROP FUNCTION pallet_guard_order_qty_not_below_assigned();
COMMIT;
