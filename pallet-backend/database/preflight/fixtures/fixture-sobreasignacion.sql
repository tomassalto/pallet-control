-- Fixture sobreasignación 11/10 para preflight.sql — datos 100% ficticios.
-- Ejecutar DESPUÉS de `php artisan migrate` con el worktree del esquema
-- histórico e9af8ab (donde la guarda agregada D-020 no existe).
-- Resultado esperado: B02 > 0 (bloquea 2026_10_30_000004); el resto en 0.
BEGIN;
INSERT INTO users (id, name, email, email_verified_at, password, remember_token, created_at, updated_at, role, is_active, whatsapp_jid) VALUES
(1, 'Usuario Fixture Over', 'fixture-over@example.test', NULL, 'hash-no-usado-en-ensayo', NULL, '2026-01-10 10:00:00', '2026-01-10 10:00:00', 'admin', true, NULL);
INSERT INTO customers (id, name, created_at, updated_at, quit) VALUES
(1, 'Cliente Fixture Over', '2026-01-10 10:01:00', '2026-01-10 10:01:00', NULL);
INSERT INTO orders (id, code, created_at, updated_at, customer_id, status, note) VALUES
(1, 'PED-OVR-001', '2026-01-10 10:02:00', '2026-01-10 10:02:00', 1, 'open', 'Pedido sobreasignado ficticio');
INSERT INTO order_items (id, order_id, ean, ean_last4, description, qty, status, done_qty, created_at, updated_at, price, desc_medio_pago, is_controlled) VALUES
(1, 1, '7796660002223', '2223', 'Item pedido 10 unidades', 10, 'pending', 0, '2026-01-10 10:04:00', '2026-01-10 10:04:00', 100.00, NULL, false),
(2, 1, '7796660003334', '3334', 'Item con asignacion exacta', 5, 'pending', 0, '2026-01-10 10:05:00', '2026-01-10 10:05:00', 100.00, NULL, false);
INSERT INTO pallets (id, code, status, note, created_by, created_at, updated_at) VALUES
(1, 'PAL-OVR-001', 'open', 'Pallet del fixture over', 1, '2026-01-10 10:06:00', '2026-01-10 10:06:00');
INSERT INTO pallet_bases (id, pallet_id, name, note, created_at, updated_at) VALUES
(1, 1, 'Base OVR1', 'Base uno sobreasignada', '2026-01-10 10:10:00', '2026-01-10 10:10:00'),
(2, 1, 'Base OVR2', 'Base dos sobreasignada', '2026-01-10 10:11:00', '2026-01-10 10:11:00');
INSERT INTO pallet_base_order_items (id, base_id, order_item_id, qty, created_at, updated_at) VALUES
(1, 1, 1, 6, '2026-01-10 10:12:00', '2026-01-10 10:12:00'),
(2, 2, 1, 5, '2026-01-10 10:13:00', '2026-01-10 10:13:00'),
(3, 1, 2, 5, '2026-01-10 10:14:00', '2026-01-10 10:14:00');
SELECT setval('users_id_seq', 100), setval('customers_id_seq', 100), setval('orders_id_seq', 100), setval('order_items_id_seq', 100), setval('pallets_id_seq', 100), setval('pallet_bases_id_seq', 100), setval('pallet_base_order_items_id_seq', 100);
COMMIT;
