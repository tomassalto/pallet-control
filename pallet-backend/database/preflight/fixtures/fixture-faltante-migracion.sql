-- Simula una migración histórica esperada (de e9af8ab) no registrada.
-- Ejecutar DESPUÉS de `php artisan migrate` con el worktree del esquema
-- histórico e9af8ab y DESPUÉS de un fixture de datos (p.ej. fixture-valido).
-- La tabla orders sigue existiendo: sólo falta su fila en `migrations`.
-- Resultado esperado en preflight.sql: sección 2 informa
-- 'historica_faltante' y el diagnóstico termina NO_EVALUABLE (exit != 0)
-- sin ejecutar los chequeos de datos B01-B11.
BEGIN;
DELETE FROM migrations
 WHERE migration = '0003_create_orders_table';
COMMIT;
