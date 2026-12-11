-- Fixture EAN duplicado para preflight.sql — datos 100% ficticios.
-- Ejecutar DESPUÉS de `php artisan migrate` con el worktree del esquema
-- histórico e9af8ab (donde UNIQUE(order_id, ean) todavía no existe).
-- Resultado esperado: B01 > 0 (bloquea 2026_10_29_000001); el resto en 0.
BEGIN;
INSERT INTO users (id, name, email, email_verified_at, password, remember_token, created_at, updated_at, role, is_active, whatsapp_jid) VALUES
(1, 'Usuario Fixture Ean', 'fixture-ean@example.test', NULL, 'hash-no-usado-en-ensayo', NULL, '2026-01-10 10:00:00', '2026-01-10 10:00:00', 'admin', true, NULL);
INSERT INTO customers (id, name, created_at, updated_at, quit) VALUES
(1, 'Cliente Fixture Ean', '2026-01-10 10:01:00', '2026-01-10 10:01:00', NULL);
INSERT INTO orders (id, code, created_at, updated_at, customer_id, status, note) VALUES
(1, 'PED-EAN-001', '2026-01-10 10:02:00', '2026-01-10 10:02:00', 1, 'open', 'Pedido con EAN repetido ficticio'),
(2, 'PED-EAN-002', '2026-01-10 10:03:00', '2026-01-10 10:03:00', 1, 'open', 'Segundo pedido del fixture');
INSERT INTO order_items (id, order_id, ean, ean_last4, description, qty, status, done_qty, created_at, updated_at, price, desc_medio_pago, is_controlled) VALUES
(1, 1, '7795550001112', '1112', 'Primera linea con EAN repetido', 5, 'pending', 0, '2026-01-10 10:04:00', '2026-01-10 10:04:00', 100.00, NULL, false),
(2, 1, '7795550001112', '1112', 'Segunda linea con el mismo EAN', 3, 'pending', 0, '2026-01-10 10:05:00', '2026-01-10 10:05:00', 100.00, NULL, false),
(3, 2, '7795550001112', '1112', 'Mismo EAN en OTRO pedido: no es duplicado', 2, 'pending', 0, '2026-01-10 10:06:00', '2026-01-10 10:06:00', 100.00, NULL, false);
SELECT setval('users_id_seq', 100), setval('customers_id_seq', 100), setval('orders_id_seq', 100), setval('order_items_id_seq', 100);
COMMIT;
