-- Fixture válido para preflight.sql — datos 100% ficticios.
-- Ejecutar DESPUÉS de `php artisan migrate` con el worktree del esquema
-- histórico e9af8ab. Resultado esperado: los 11 chequeos B01-B11 en 0 y las
-- 8 migraciones candidatas en estado 'pendiente'.
BEGIN;
INSERT INTO users (id, name, email, email_verified_at, password, remember_token, created_at, updated_at, role, is_active, whatsapp_jid) VALUES
(1, 'Usuario Fixture Valido', 'fixture-valido@example.test', NULL, 'hash-no-usado-en-ensayo', NULL, '2026-01-10 10:00:00', '2026-01-10 10:00:00', 'admin', true, NULL);
INSERT INTO customers (id, name, created_at, updated_at, quit) VALUES
(1, 'Cliente Fixture Valido', '2026-01-10 10:01:00', '2026-01-10 10:01:00', NULL);
INSERT INTO orders (id, code, created_at, updated_at, customer_id, status, note) VALUES
(1, 'PED-VAL-001', '2026-01-10 10:02:00', '2026-01-10 10:02:00', 1, 'open', 'Pedido fixture valido');
INSERT INTO order_items (id, order_id, ean, ean_last4, description, qty, status, done_qty, created_at, updated_at, price, desc_medio_pago, is_controlled) VALUES
(1, 1, '7791234567898', '7898', 'Producto controlado repartido', 10, 'pending', 3, '2026-01-10 10:04:00', '2026-01-10 10:04:00', 1250.50, NULL, true),
(2, 1, '7790001112224', '2224', 'Producto complementario', 4, 'pending', 0, '2026-01-10 10:05:00', '2026-01-10 10:05:00', 300.00, 10.00, false);
INSERT INTO pallets (id, code, status, note, created_by, created_at, updated_at) VALUES
(1, 'PAL-VAL-001', 'open', 'Pallet fixture valido', 1, '2026-01-10 10:06:00', '2026-01-10 10:06:00');
INSERT INTO order_pallet (id, order_id, pallet_id, created_at, updated_at) VALUES
(1, 1, 1, '2026-01-10 10:08:00', '2026-01-10 10:08:00');
INSERT INTO pallet_bases (id, pallet_id, name, note, created_at, updated_at) VALUES
(1, 1, 'Base VAL1', 'Base uno del pallet valido', '2026-01-10 10:10:00', '2026-01-10 10:10:00'),
(2, 1, 'Base VAL2', 'Base dos del pallet valido', '2026-01-10 10:11:00', '2026-01-10 10:11:00');
INSERT INTO pallet_base_order_items (id, base_id, order_item_id, qty, created_at, updated_at) VALUES
(1, 1, 1, 4, '2026-01-10 10:12:00', '2026-01-10 10:12:00'),
(2, 2, 1, 6, '2026-01-10 10:13:00', '2026-01-10 10:13:00'),
(3, 1, 2, 4, '2026-01-10 10:14:00', '2026-01-10 10:14:00');
INSERT INTO activity_logs (user_id, action, entity_type, entity_id, pallet_id, description, old_values, new_values, created_at, updated_at, order_id) VALUES
(1, 'fixture_seed', 'order', 1, 1, 'Alta ficticia del pedido valido', NULL, '{"fuente":"fixture-valido"}'::json, '2026-01-10 10:15:00', '2026-01-10 10:15:00', 1),
(1, 'fixture_seed', 'order', 1, NULL, 'Log sin pallet asociado', NULL, '{"fuente":"fixture-valido"}'::json, '2026-01-10 10:16:00', '2026-01-10 10:16:00', 1);
INSERT INTO pending_items (id, order_id, order_item_id, qty_missing, note, status, resolved_at, resolved_by, created_by, created_at, updated_at) VALUES
(1, 1, 2, 1, 'Faltante parcial ficticio', 'pending', NULL, NULL, 1, '2026-01-10 10:17:00', '2026-01-10 10:17:00'),
(2, 1, 2, 2, 'Faltante ya resuelto ficticio', 'resolved', '2026-01-11 09:00:00', 1, 1, '2026-01-10 10:18:00', '2026-01-11 09:00:00');
INSERT INTO missing_item_requests (id, order_id, order_item_id, qty_missing, requester_name, note, status, reviewed_at, reviewed_by, created_at, updated_at) VALUES
(1, 1, 2, 1, 'Solicitante Fixture', 'Pedido de reposicion ficticio', 'pending_review', NULL, NULL, '2026-01-10 10:19:00', '2026-01-10 10:19:00'),
(2, 1, 1, 1, 'Solicitante Fixture', 'Solicitud aprobada ficticia', 'approved', '2026-01-11 09:30:00', 1, '2026-01-10 10:20:00', '2026-01-11 09:30:00');
SELECT setval('users_id_seq', 100), setval('customers_id_seq', 100), setval('orders_id_seq', 100), setval('order_items_id_seq', 100), setval('pallets_id_seq', 100), setval('order_pallet_id_seq', 100), setval('pallet_bases_id_seq', 100), setval('pallet_base_order_items_id_seq', 100), setval('activity_logs_id_seq', 100), setval('pending_items_id_seq', 100), setval('missing_item_requests_id_seq', 100);
COMMIT;
