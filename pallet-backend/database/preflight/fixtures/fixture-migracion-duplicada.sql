-- Simula un registro duplicado en `migrations` (misma migración dos veces).
-- Ejecutar DESPUÉS de `php artisan migrate` con el worktree del esquema
-- histórico e9af8ab y DESPUÉS de un fixture de datos (p.ej. fixture-valido).
-- Resultado esperado en preflight.sql: sección 2 informa 'duplicada' y el
-- diagnóstico termina NO_EVALUABLE (exit != 0) sin ejecutar B01-B11.
BEGIN;
INSERT INTO migrations (migration, batch)
SELECT migration, batch
  FROM migrations
 WHERE migration = '0003_create_orders_table';
COMMIT;
