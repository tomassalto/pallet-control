-- Simula la ausencia de la tabla `order_tickets`, requerida por la
-- migración candidata 2026_10_30_000001 (order_tickets_order_id_index).
-- Ejecutar DESPUÉS de `php artisan migrate` con el worktree del esquema
-- histórico e9af8ab y DESPUÉS de un fixture de datos (p.ej. fixture-valido).
-- Mismo criterio que fixture-sin-orders.sql: se renombra para no cascada
-- de FKs; reversible con
-- `ALTER TABLE order_tickets_oculto_preflight RENAME TO order_tickets`.
-- Resultado esperado en preflight.sql: sección 2 muestra
-- order_tickets presente = f y el diagnóstico termina NO_EVALUABLE
-- (exit != 0). Demuestra que la completitud cubre TODAS las tablas que
-- las migraciones candidatas tocan, no sólo las consultadas por B01-B11.
BEGIN;
ALTER TABLE order_tickets RENAME TO order_tickets_oculto_preflight;
COMMIT;
