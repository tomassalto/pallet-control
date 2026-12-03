-- Fixture de violaciones múltiples para preflight.sql — datos 100% ficticios.
-- Ejecutar DESPUÉS de `php artisan migrate` con el worktree del esquema
-- histórico e9af8ab (sin los CHECK nuevos ni las FK nuevas).
-- Una fila por regla violada para demostrar detección independiente.
-- Resultado esperado: B03-B11 > 0 según la regla; B01 y B02 en 0.
BEGIN;
INSERT INTO users (id, name, email, email_verified_at, password, remember_token, created_at, updated_at, role, is_active, whatsapp_jid) VALUES
(1, 'Usuario Fixture Viol', 'fixture-viol@example.test', NULL, 'hash-no-usado-en-ensayo', NULL, '2026-01-10 10:00:00', '2026-01-10 10:00:00', 'admin', true, NULL);
INSERT INTO customers (id, name, created_at, updated_at, quit) VALUES
(1, 'Cliente Fixture Viol', '2026-01-10 10:01:00', '2026-01-10 10:01:00', NULL);
INSERT INTO orders (id, code, created_at, updated_at, customer_id, status, note) VALUES
(1, 'PED-VIO-001', '2026-01-10 10:02:00', '2026-01-10 10:02:00', 1, 'open', 'Pedido con violaciones ficticias');
INSERT INTO order_items (id, order_id, ean, ean_last4, description, qty, status, done_qty, created_at, updated_at, price, desc_medio_pago, is_controlled) VALUES
(1, 1, '7797770004445', '4445', 'Item qty cero: viola CHECK qty>0', 0, 'pending', 0, '2026-01-10 10:04:00', '2026-01-10 10:04:00', 100.00, NULL, false),
(2, 1, '7797770005556', '5556', 'Item done_qty>qty: viola CHECK rango', 5, 'pending', 7, '2026-01-10 10:05:00', '2026-01-10 10:05:00', 100.00, NULL, false),
(3, 1, '7797770006667', '6667', 'Item sano de control', 10, 'pending', 0, '2026-01-10 10:06:00', '2026-01-10 10:06:00', 100.00, NULL, false);
INSERT INTO pallets (id, code, status, note, created_by, created_at, updated_at) VALUES
(1, 'PAL-VIO-001', 'open', 'Pallet sano', 1, '2026-01-10 10:07:00', '2026-01-10 10:07:00'),
(2, 'PAL-VIO-002', 'open', 'Pallet con created_by huerfano', 999, '2026-01-10 10:08:00', '2026-01-10 10:08:00');
INSERT INTO pallet_bases (id, pallet_id, name, note, created_at, updated_at) VALUES
(1, 1, 'Base VIO1', 'Base del pallet sano', '2026-01-10 10:10:00', '2026-01-10 10:10:00');
INSERT INTO pallet_base_order_items (id, base_id, order_item_id, qty, created_at, updated_at) VALUES
(1, 1, 3, 0, '2026-01-10 10:12:00', '2026-01-10 10:12:00');
INSERT INTO activity_logs (user_id, action, entity_type, entity_id, pallet_id, description, old_values, new_values, created_at, updated_at, order_id) VALUES
(1, 'fixture_seed', 'order', 1, 999, 'Log con pallet_id huerfano', NULL, '{"fuente":"fixture-violaciones"}'::json, '2026-01-10 10:15:00', '2026-01-10 10:15:00', 1);
INSERT INTO pending_items (id, order_id, order_item_id, qty_missing, note, status, resolved_at, resolved_by, created_by, created_at, updated_at) VALUES
(1, 1, 3, 0, 'qty_missing cero: viola CHECK', 'pending', NULL, NULL, 1, '2026-01-10 10:17:00', '2026-01-10 10:17:00'),
(2, 1, 3, 1, 'estado invalido: viola CHECK', 'weird', NULL, NULL, 1, '2026-01-10 10:18:00', '2026-01-10 10:18:00');
INSERT INTO missing_item_requests (id, order_id, order_item_id, qty_missing, requester_name, note, status, reviewed_at, reviewed_by, created_at, updated_at) VALUES
(1, 1, 3, 0, 'Solicitante Fixture', 'qty_missing cero: viola CHECK', 'pending_review', NULL, NULL, '2026-01-10 10:19:00', '2026-01-10 10:19:00'),
(2, 1, 3, 1, 'Solicitante Fixture', 'estado invalido: viola CHECK', 'bogus', NULL, NULL, '2026-01-10 10:20:00', '2026-01-10 10:20:00');
SELECT setval('users_id_seq', 100), setval('customers_id_seq', 100), setval('orders_id_seq', 100), setval('order_items_id_seq', 100), setval('pallets_id_seq', 100), setval('pallet_bases_id_seq', 100), setval('pallet_base_order_items_id_seq', 100), setval('activity_logs_id_seq', 100), setval('pending_items_id_seq', 100), setval('missing_item_requests_id_seq', 100);
COMMIT;
