-- ============================================================================
-- fixture-trigger-deshabilitado.sql — DESHABILITA un trigger de guarda
-- esperado (sólo laboratorio; requiere las 8 migraciones candidatas ya
-- aplicadas y registradas). Simula un trigger existente pero inactivo
-- ('D' en pg_trigger.tgenabled): la migración
-- 2026_10_30_000004_add_aggregate_allocation_guard debe quedar
-- parcial_o_inconsistente y el resultado global NO limpio.
-- ============================================================================

ALTER TABLE pallet_base_order_items
  DISABLE TRIGGER trg_pboi_assigned_le_ordered;
