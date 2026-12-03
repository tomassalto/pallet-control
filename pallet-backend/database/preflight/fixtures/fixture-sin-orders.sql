-- Simula la ausencia de la tabla `orders`, requerida por las migraciones
-- candidatas 2026_10_29_000002 (public_token) y 2026_10_30_000001
-- (orders_customer_id_index).
-- Ejecutar DESPUÉS de `php artisan migrate` con el worktree del esquema
-- histórico e9af8ab y DESPUÉS de un fixture de datos (p.ej. fixture-valido).
-- Se renombra en vez de borrar para no cascada de FKs: el efecto sobre el
-- diagnóstico es el mismo (to_regclass('orders') = NULL) y el fixture es
-- reversible con `ALTER TABLE orders_oculto_preflight RENAME TO orders`.
-- Resultado esperado en preflight.sql: sección 2 muestra orders
-- presente = f y el diagnóstico termina NO_EVALUABLE (exit != 0).
BEGIN;
ALTER TABLE orders RENAME TO orders_oculto_preflight;
COMMIT;
