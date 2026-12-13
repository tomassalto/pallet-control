# 🔍 AUDITORÍA — Pallet Control

> **Qué es esto:** foto del estado REAL del proyecto al momento de auditar.
> **Qué NO es:** teoría. La teoría vive en las biblias — acá solo se referencia (`§` = sección).
> **Cuándo se escribe:** Fase 0. Se congela al terminarla. No se edita después salvo para marcar hallazgos como resueltos (`Estado: ✅ resuelto en <commit>`).

**Fecha de auditoría:** 2026-08-05
**Commit auditado:** `9c35cbd` (HEAD al momento de auditar — ver `git log --oneline -1`)

---

## 1. MAPA DEL PROYECTO

**Stack real:**
| Componente | Tecnología | Versión |
|---|---|---|
| Backend | Laravel | ^12.0 (PHP ^8.2, runtime Docker `php:8.4-cli-alpine`) |
| Auth API | Laravel Sanctum | ^4.2 |
| Frontend | React + Vite | React ^19.2, Vite ^7.2 |
| DB producción | PostgreSQL (Neon) | vía `pdo_pgsql` |
| DB local | SQLite | default de `.env.example` |
| Storage prod | Cloudflare R2 (opt-in) / disco local (default) | `league/flysystem-aws-s3-v3` |
| Testing | PHPUnit ^11.5 | prácticamente sin tests reales (ver H-039) |
| Deploy | Docker multi-stage → Render | `nixpacks.toml` presente pero de vigencia ambigua (H-038) |

**Endpoints:** 70+ rutas bajo `/api/v1`, ver `pallet-backend/routes/api.php`. Los de escritura de stock (foco de la Fase 2) son:
`PATCH /pallets/{pallet}/bases/{base}/adjust-item` · `POST /pallets/{pallet}/bases` · `PATCH /pallets/{pallet}/bases/{base}` · `POST /pallets/{pallet}/bases/{base}/migrate` · `POST /orders/{order}/items` · `PATCH /order-items/{item}`.

**Modelos y relaciones:** dominio Order→Customer, Order↔Pallet (N:M vía `order_pallet`), Order→OrderItem, Pallet→PalletBase, PalletBase↔OrderItem (N:M **con datos** — `pallet_base_order_items.qty` — es la tabla real de stock), + fotos/tickets/anotaciones/pending_items/missing_item_requests/activity_logs. Sin concepto de ownership por usuario: es un sistema interno compartido (varios operarios sobre el mismo recurso).

**Tests existentes:** 2 archivos, ambos el ejemplo default de Laravel (`tests/Feature/ExampleTest.php`, `tests/Unit/ExampleTest.php`). Cero cobertura real de auth, ownership, negocio o regresión.

**Deploy actual:** Docker multi-stage (`Dockerfile`) → Render, `supervisord` corre `php artisan serve` + `queue:work`, `docker-entrypoint.sh` migra y cachea config en cada boot. Sin CI.

---

## 2. HALLAZGOS

### 🔴 SEGURIDAD

#### H-001 — IDOR/enumeración en pedido público
```
Severidad:   🔴 crítico
Categoría:   seguridad
Ubicación:   app/Http/Controllers/Api/PublicOrderController.php:18
Referencia:  `SEC-AUTHZ`, `BE-API`
```
**Qué está pasando:** `GET /public/orders/{code}` no requiere auth ni tiene `throttle`, y `code` es un string libre que en la práctica es numérico y secuencial (`attachOrder` usa regex `^\d+$`).
**Por qué importa acá:** cualquiera puede iterar códigos y extraer cliente, items, precios y fotos de pedidos ajenos, sin límite de tasa.
**Resolución R-06:** un token aleatorio separado reemplaza al código comercial en GET y faltantes. El token se oculta por defecto y las rutas aplican límites combinados por IP y recurso según D-006.
**Evidencia:** tests acreditan acceso por token, rechazo del código enumerable, contrato sin token, entrega sólo autenticada, faltantes protegidos, `429` con `Retry-After`, backfill/rollback y presupuesto constante.
**Estado:** ✅ resuelto en R-06, commit `f344770`; Actions run `40933450650` con `ci` y `postgres-concurrency` verdes.

#### H-002 — Webhook de Telegram falla abierto sin secret configurado
```
Severidad:   🟡 medio
Categoría:   seguridad
Ubicación:   app/Http/Controllers/Api/TelegramBotController.php:33-39
Referencia:  `BE-AUTH`, `SEC-IDENTITY`
```
**Qué está pasando:** el chequeo de `X-Telegram-Bot-Api-Secret-Token` solo se ejecuta `if ($secret)` — si la env var no está seteada, cualquiera puede pegarle al webhook.
**Por qué importa acá:** a diferencia de `BotSecretMiddleware` (que sí falla cerrado), acá una env var faltante deja el bot completamente abierto (puede crear bases, subir fotos, mover cache keys).
**Resolución R-07:** configuración ausente devuelve `503` antes de procesar payload y deja log crítico sin secretos; header incorrecto devuelve `401` mediante `hash_equals`.
**Evidencia:** tests cubren secret ausente, incorrecto y correcto; `.env.example` documenta el valor obligatorio.
**Estado:** ✅ resuelto en R-07, commit `9bd77b7`; Actions run `40965649678` verde.

#### H-003 — Desactivar usuario no revoca sus tokens
```
Severidad:   🟡 medio
Categoría:   seguridad
Ubicación:   app/Http/Controllers/Api/UserController.php:48-61
Referencia:  `BE-AUTH`, `SEC-IDENTITY`
```
**Qué está pasando:** `toggle-active` cambia `is_active`, pero `is_active` solo se valida en `login()` — un token Sanctum ya emitido sigue funcionando hasta su expiración natural (14 días).
**Por qué importa acá:** un empleado desvinculado sigue teniendo acceso completo a la API durante semanas.
**Resolución R-07:** desactivar revoca todos los tokens dentro de la transacción y `user.active` rechaza credenciales residuales. Los cambios de rol también renuevan sesión por revocación según D-007.
**Evidencia:** tests cubren múltiples tokens, reuso rechazado, defensa residual, auditoría y rollback total si el log falla.
**Estado:** ✅ resuelto en R-07, commit `9bd77b7`; Actions run `40965649678` verde.

#### H-004 — Rutas de verificación de email rotas
```
Severidad:   ⚪ bajo
Categoría:   calidad
Ubicación:   routes/api.php:53,57 — app/Http/Controllers/Api/AuthController.php
Referencia:  —
```
**Qué está pasando:** `GET /auth/verify/{id}` y `POST /auth/email/resend` apuntan a métodos que no existen en `AuthController` (dan 500 si se invocan). No es explotable — la verificación real está desactivada (auto-verifica en `register()`) — pero es dead code que confunde.
**Estado:** ✅ resuelto como duplicado de H-052 (mismo defecto, re-registrado durante la caracterización bigint del 2026-11-05). Las rutas se retiraron en `hardening/remove-dead-email-verification` (2026-11-28); ver la entrada H-052 para la evidencia completa.

---

### 🔴 INTEGRIDAD DE DATOS

#### H-005 — Race condition en asignación de stock a bases
```
Severidad:   🔴 crítico
Categoría:   integridad de datos
Ubicación:   app/Services/PalletBaseService.php:15-137 (createBase, updateBase/syncBaseItems)
Referencia:  `BE-TX`, `QA-INVARIANT`
```
**Resolución R-02:** `createBase()` y `updateBase()` bloquean los `order_items` en orden determinista, bloquean sus asignaciones y calculan el total global dentro de la misma transacción antes de sincronizar pivots.
**Evidencia:** exceso, límite exacto, asignaciones en otros pallets, ownership, rollback y auditoría se cubren en `PalletBaseStockMovementTest`; `AdjustItemConcurrencyTest` acredita dos creaciones simultáneas sobre PostgreSQL.
**Estado:** ✅ resuelto en R-02, commit `87d6a4b`; Actions run `40919324208` con `ci` y `postgres-concurrency` verdes.

#### H-006 — Sin constraint de DB para "asignado ≤ pedido"
```
Severidad:   🔴 crítico
Categoría:   integridad de datos
Ubicación:   database/migrations/2025_12_20_000003_create_pallet_base_order_items_table.php
Referencia:  `BE-VALID`, `BE-TX`, `DOMINIO.md`
```
**Qué está pasando:** no existe ningún CHECK/trigger que impida `SUM(pallet_base_order_items.qty) > order_items.qty`. Toda la garantía depende de que el código PHP de cada endpoint la calcule bien.
**Por qué importa acá:** un bug futuro, un `tinker`, o el propio `adjustItem` (ver H-006b) puede violar la invariante si sólo existe una comprobación parcial en PHP. `BE-VALID` exige defensas adecuadas a la naturaleza agregada de la regla.
**Resolución transversal:** D-020 agrega triggers en PostgreSQL y SQLite que bloquean el `order_item` y rechazan cualquier asignación o reducción de cantidad que deje la suma por encima de lo pedido. El inventario encontró dos escritores fuera de D-003: el import de pedidos, que ahora bloquea y responde `409` sin escribir, y la desvinculación de pallet, que ahora es transaccional.
**Evidencia:** tests SQLite de guarda directa, límite exacto, preflight, import y desvinculación; tests PostgreSQL de carrera real entre dos conexiones, import contra adjust, recorridos cruzados sin deadlock y migración reversible.
**Estado:** ✅ resuelto en commits `39a45ab`, `24b5eea` y `6b4b48b`; Actions run `41024434735` con los tres jobs verdes.

#### H-006b — `adjustItem` no valida contra el total pedido
```
Severidad:   🔴 crítico
Categoría:   integridad de datos
Ubicación:   app/Http/Controllers/Api/PalletBaseController.php:179-223
Referencia:  `BE-TX`, `QA-INVARIANT`
```
**Resolución R-01:** el endpoint bloquea el `order_item`, suma las asignaciones globales excluyendo la base actual y rechaza con `409` cualquier cantidad superior al disponible. La pertenencia del pedido al pallet se valida dentro de la misma transacción.
**Evidencia:** `PalletBaseStockMovementTest` cubre exceso, asignaciones en otros pallets, límite exacto, repetición, pertenencia y presupuesto constante de queries. `AdjustItemConcurrencyTest` acredita dos procesos contra PostgreSQL mediante el job `postgres-concurrency`.
**Estado:** ✅ resuelto en `dea6631`; CI SQLite/PostgreSQL cerrado en Actions run `40827127268` sobre `78786b1`.

#### H-007 — `migrate` tiene transacción pero lee stock antes de abrirla
```
Severidad:   🔴 crítico
Categoría:   integridad de datos
Ubicación:   app/Http/Controllers/Api/PalletBaseController.php:52-175
Referencia:  `BE-TX`, `QA-INVARIANT`
```
**Resolución R-03:** disponibilidad, origen, destino, asociación de pedido y auditoría se leen/escriben dentro de una transacción. Pallets, bases, items y pivots se bloquean en orden determinista; el segundo retiro concurrente debe reevaluar el stock ya confirmado.
**Evidencia:** `PalletBaseStockMovementTest` cubre 401, pertenencia, stock insuficiente, destinos incoherentes/finalizados, duplicados, acumulación, asociación, rollback de auditoría y presupuesto constante. PostgreSQL acredita dos migraciones simultáneas sobre el mismo origen con resultado `200/409`, origen 4, destino 6 y un solo log.
**Estado:** ✅ resuelto en R-03, commit `28e6cf6`; Actions run `40922987827` con `ci` y `postgres-concurrency` verdes.

#### H-008 — Race check-then-insert al agregar producto a un pedido
```
Severidad:   🔴 crítico
Categoría:   integridad de datos
Ubicación:   app/Http/Controllers/Api/OrderItemController.php:42-65
Referencia:  `BE-TX`, `QA-INVARIANT`
```
**Resolución R-04:** el pedido se bloquea durante la comprobación y el alta; item y auditoría confirman juntos. Una migración reversible agrega `UNIQUE(order_id, ean)` y se niega a continuar si detecta duplicados preexistentes.
**Evidencia:** tests cubren duplicado secuencial, constraint directo, mismo EAN en pedidos distintos, EAN/last4, input inválido, rollback de auditoría y presupuesto constante. PostgreSQL acredita dos altas simultáneas sobre el mismo pedido/EAN con resultado `201/409`, un item y un log.
**Estado:** ✅ resuelto en R-04, commit `82af27c`; Actions run `40929456582` con `ci` y `postgres-concurrency` verdes.

#### H-009 — Cero soft deletes en todo el esquema
```
Severidad:   🟠 alto
Categoría:   integridad de datos
Ubicación:   todas las migraciones (`cascadeOnDelete()` en todos lados)
Referencia:  `BE-DATA`, `DOMINIO.md`
```
**Qué está pasando:** `grep -rn "SoftDeletes|deleted_at"` → 0 resultados en todo el proyecto. Todo borrado es físico y en cascada.
**Por qué importa acá:** borrar un pallet/base puede destruir el registro de qué se asignó dónde; la política de conservación debe decidirse desde `DOMINIO.md` y `BE-DATA`, no asumirse.
**Estado:** 🔲 abierto

#### H-010 — Reducir `qty` de un item no valida contra lo ya asignado
```
Severidad:   🟠 alto
Categoría:   integridad de datos
Ubicación:   app/Http/Controllers/Api/OrderItemController.php:138-194 — app/Http/Requests/UpdateOrderItemRequest.php
Referencia:  `BE-VALID`, `DOMINIO.md`
```
**Qué está pasando:** `PATCH /order-items/{item}` solo valida `qty >= 1`. No chequea cuánto de ese item ya está en `pallet_base_order_items`.
**Por qué importa acá:** un solo request bien formado (sin concurrencia) puede dejar `asignado > pedido` — mismo resultado final que H-005/H-008 por una vía totalmente distinta.
**Resolución R-05:** el item y sus asignaciones se bloquean antes de sumar; una reducción menor que lo ya asignado devuelve `409`. La actualización y su auditoría comparten transacción.
**Evidencia:** límite exacto, conflicto, auth, input inválido, rollback de auditoría y presupuesto constante acreditados. PostgreSQL enfrenta una reducción con una asignación simultánea: sólo una confirma y el estado final conserva `asignado ≤ pedido`.
**Estado:** ✅ resuelto en R-05, commit `85daa84`; Actions run `40931851828` con `ci` y `postgres-concurrency` verdes.

#### H-011 — Escrituras multi-tabla sin transacción
```
Severidad:   🟠 alto
Categoría:   integridad de datos
Ubicación:   PalletController::attachOrder:135-182 · MissingItemRequestController::update:79-124 · OrderController::attachPallet:210-238 · controladores de fotos (PalletPhotoController, PalletBasePhotoController, OrderTicketController)
Referencia:  `BE-TX`, `QA-INVARIANT`
```
**Qué está pasando:** cada uno hace 2-4 escrituras en tablas distintas (crear/actualizar registro + `ActivityLogger::log()` + a veces `Storage`) sin `DB::transaction()`.
**Por qué importa acá:** el más grave es `MissingItemRequestController::update` — si `PendingItem::create()` falla después de marcar la solicitud "approved", la aprobación queda registrada sin su pendiente correspondiente, silenciosamente.
**Resolución parcial:** `MissingItemRequestController::update` delega en un servicio transaccional que bloquea la solicitud, reevalúa `pending_review` y confirma estado, pendiente y auditoría como una unidad. Una segunda revisión devuelve `409`. Tests fuerzan fallos al crear el pendiente y el log; PostgreSQL enfrenta dos aprobaciones simultáneas y acredita `200/409`, un pendiente y un log.

`PalletController::attachOrder` y `OrderController::attachPallet` comparten un servicio que bloquea pallet y pedido en ese orden, inserta pivot y audit log en una transacción y devuelve `409` para una asociación existente. Crear un pedido por código también confirma o revierte junto a la asociación. Telegram se ejecuta después del commit. PostgreSQL cruza ambos endpoints simultáneamente y acredita `201/409`, una fila pivot y un log.

Las subidas de fotos web y del servicio activo de Telegram guardan primero el objeto y luego confirman registro y auditoría dentro de una transacción. Si cualquier escritura falla, un servicio común elimina el objeto; `ImageConverter` ahora también falla explícitamente cuando el driver devuelve `false`. En el alta de tickets por bot, ticket, foto y auditoría se crean dentro de la misma transacción, después de almacenar la imagen.

Los borrados de fotos de pallet, base y ticket, de tickets completos, de pallets y de bases bloquean y releen sus filas, eliminan la entidad, auditan y registran una intención durable por objeto en `pending_file_deletions` dentro de una transacción (D-018). El borrado físico ocurre después del commit mediante un job y un barrido supervisado con backoff, intentos acotados y alerta crítica al agotarse. Tests acreditan que un fallo de auditoría conserva filas y archivos sin intención, que un fallo de storage conserva la intención para reintento y que reprocesar es idempotente.

**Estado:** ✅ resuelto para los flujos auditados: solicitudes faltantes en `eaadf87`, asociaciones pedido/pallet en `a59022b`, subidas de fotos en `ee41860` y borrados de fotos/tickets en `60a0c6c`; Actions run `41013814687` con los tres jobs verdes. `pallet:archive` quedó fuera de este cambio; su orden inseguro se trata en H-048 y el comando ya no borra nada.

#### H-012 — Foreign keys sin índice (Postgres no las indexa solo)
```
Severidad:   🟡 medio
Categoría:   integridad de datos / performance
Ubicación:   orders.customer_id · order_tickets.order_id · order_ticket_photos.ticket_id · pending_items.* (las 4 FKs) · missing_item_requests.order_item_id/reviewed_by
Referencia:  `BE-DATA`, `BE-PERF`
```
**Qué está pasando:** a diferencia de MySQL, Postgres no crea un índice automático al agregar un FK constraint. Estas columnas no tienen `->index()` explícito ni están cubiertas por el prefijo izquierdo de un índice compuesto.
**Por qué importa acá:** joins y cascade-deletes sobre estas tablas van a full scan a medida que crecen — y un cascade-delete lento amplía la ventana de las race conditions de arriba.
**Resolución:** una migración agrega nueve índices explícitos sólo sobre las FK que no estaban cubiertas por el primer campo de otro índice. Tests de esquema comprueban la cobertura por columna en SQLite y PostgreSQL.
**Estado:** ✅ resuelto en commit `da4a7f4`; Actions run `41001431227` con `ci`, `postgres-concurrency` y `container-security` verdes.

#### H-013 — `activity_logs.pallet_id` no es FK real
```
Severidad:   🟡 medio
Categoría:   integridad de datos
Ubicación:   database/migrations/2025_12_20_060000_create_activity_logs_table.php:11
Referencia:  `BE-DATA`
```
**Qué está pasando:** es `unsignedBigInteger` suelto, mientras que `user_id` y `order_id` en la misma tabla sí están `constrained()`.
**Resolución:** la migración aborta antes de modificar el esquema si detecta una referencia huérfana y luego agrega la FK a `pallets` con `nullOnDelete`. El test elimina el pallet y acredita que el log se conserva con `pallet_id = null`.
**Estado:** ✅ resuelto en commit `da4a7f4`; Actions run `41001431227` con `ci`, `postgres-concurrency` y `container-security` verdes.

#### H-014 — `pallets.created_by` es columna muerta
```
Severidad:   ⚪ bajo · Categoría: calidad
Ubicación:   PalletController::store:53 (siempre `null`)
```
**Resolución:** las altas web y el pallet destino de una migración registran al usuario autenticado; una migración con preflight agrega FK `nullOnDelete` e índice. No es autorización ni tenancy (D-021). Los históricos conservan `null`.
**Estado:** ✅ resuelto en commit `7cc6b07`; Actions run `41026830057` con los tres jobs verdes.

#### H-015 — Sin CHECK constraints en general
```
Severidad:   ⚪ bajo · Categoría: integridad de datos
Ubicación:   todo el esquema
```
**Qué está pasando:** `qty > 0`, `done_qty <= qty`, etc. solo se validan en FormRequests (`min:1`), no en DB — bypasseable por cualquier código que no pase por ahí.
**Resolución:** siete reglas protegen cantidad pedida positiva, cantidad completada entre cero y lo pedido, asignaciones positivas, cantidades faltantes positivas y allowlists de estado para pendientes y solicitudes. PostgreSQL usa `CHECK NOT VALID` seguido de `VALIDATE`; SQLite usa triggers equivalentes porque no permite agregar esos checks sobre tablas existentes. La migración hace preflight antes de modificar el esquema y tiene recuperación probada.

El endpoint de actualización de ítems calcula el estado final bajo lock y devuelve `409` si `done_qty > qty`, incluso cuando la inconsistencia surge al reducir `qty`. H-006 permanece abierto: la suma entre múltiples filas no es un `CHECK` por fila.

**Estado:** ✅ resuelto en commit `1020075`; Actions run `41002593369` con `ci`, `postgres-concurrency` y `container-security` verdes.

#### H-016 — Índice duplicado en `activity_logs.order_id`
```
Severidad:   ⚪ bajo · Categoría: calidad
Ubicación:   migrations 2025_12_20_072953 y 2026_04_21_000001
```
**Verificación:** SQLite y PostgreSQL 17 tienen un único índice `activity_logs_order_id_index`; la segunda migración no crea nada por `IF NOT EXISTS`. Su `down()` sí elimina el índice de la primera, y ese riesgo de rollback queda documentado en D-021. Un test fija exactamente un índice que empieza por `order_id` en ambos motores.
**Estado:** ✅ cerrado sin migración: no existe duplicado (commit `7cc6b07`; Actions run `41026830057`).

#### H-017 — `ActivityLogger::log()` no es atómico con el cambio que audita
```
Severidad:   ⚪ bajo · Categoría: integridad de datos
Ubicación:   app/Helpers/ActivityLogger.php
```
**Qué está pasando:** al no correr dentro de la misma transacción que el cambio de negocio (ver H-011), una falla del insert de auditoría después de un commit ya aplicado pierde esa entrada del log silenciosamente.
**Estado:** ✅ resuelto para `adjust-item` en R-01, crear/actualizar bases en R-02, revisión de solicitudes en `eaadf87`, asociación pedido/pallet en `a59022b` y subidas web/Telegram en `ee41860` y borrados de fotos/tickets/pallets/bases según D-018. Tests fuerzan la falla de `activity_logs` y acreditan rollback del estado asociado y compensación del objeto subido.

---

### 🟠 CALIDAD / MANEJO DE ERRORES

#### H-018 — Sin handler global de excepciones
```
Severidad:   🟠 alto · Categoría: calidad
Ubicación:   bootstrap/app.php:21-23 (closure vacío) — no existe app/Exceptions/
Referencia:  `BE-ERR`, `SEC-LOG`
```
**Resolución:** el handler final de Laravel conserva 4xx esperados y normaliza toda excepción API 5xx como `message` genérico + `error_id`, también enviado en `X-Error-Id` y agregado al contexto del log.
**Estado:** ✅ resuelto en contrato global de errores, commit `ce48ca3`; Actions run `40966390873`.

#### H-019 — `$e->getMessage()` devuelto al cliente sin importar `APP_DEBUG`
```
Severidad:   🟠 alto · Categoría: seguridad / calidad
Ubicación:   PalletBasePhotoController.php:64,91-100 · OrderImportController.php:153-158 · BotController.php:39 · OrderTicketController.php:107-118
Referencia:  `BE-ERR`
```
**Qué está pasando:** varios `catch` devuelven el mensaje de excepción crudo (y en un caso, `get_class($e)`) al cliente, de forma incondicional — no depende de `APP_DEBUG=false`.
**Resolución:** los cuatro controladores señalados dejaron de devolver texto o clase de la excepción; los fallos inesperados llegan al handler 5xx. Las respuestas visibles del bot activo de Telegram también usan texto genérico. Un test prueba que el detalle no aparece aun con debug habilitado.
**Estado:** ✅ resuelto en contrato global de errores, commit `ce48ca3`; Actions run `40966390873`.

#### H-020 — 16 controladores validan inline en vez de Form Request
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   ver lista completa en conversación — AuthController, OrderController, PalletController, etc.
Referencia:  `BE-VALID`
```
**Avance:** R-04 introdujo `StoreOrderItemRequest`. Las tres subidas web de fotos comparten ahora un contrato único (D-022): jpeg/png/webp verificados por contenido, 20 MB, mensajes en español y `422` estándar. Se retiró el fallback de base, que según los tests de caracterización nunca producía un alta.
**Avance — pendientes:** `PendingItemController` (index, store y update) usa `IndexPendingItemsRequest`, `StorePendingItemRequest` y `UpdatePendingItemRequest`, con las mismas reglas, en el mismo orden y sin mensajes propios. La autorización sigue en `auth:sanctum`, `user.active` y `has.role` (`authorize()` devuelve `true`). La regla de pertenencia ítem/pedido sigue en el controlador, después de la validación, con su `422` y su cuerpo sin `errors`. 20 tests de caracterización (97 assertions) pasaron sin modificaciones antes y después del refactor: `401` en los cinco endpoints, `403` sin rol aun con cuerpo inválido, `404` de binding antes del `403` y de la validación, `422` con cuerpo exacto y orden de claves de `errors`, pertenencia sin efectos, allowlist de asignación masiva y re-resolución idempotente. No existe ningún `409` en este controlador.

**Avance — solicitudes de faltantes:** `MissingItemRequestController` (index, store público y update/revisión) usa `IndexMissingItemRequestsRequest`, `StoreMissingItemRequestRequest` y `UpdateMissingItemRequestRequest`, con las mismas reglas en el mismo orden y sin mensajes propios. La autorización sigue en `auth:sanctum`, `user.active` y `admin` (`authorize()` devuelve `true`), y el endpoint público conserva su throttle `public-order-write` y la resolución del token antes de la validación: un pedido desconocido responde `404` `{"message":"Pedido no encontrado"}` aunque el payload sea inválido (el Form Request lo garantiza en `prepareForValidation` con `HttpResponseException`, que reproduce el cuerpo exacto). Pertenencia ítem/pedido, techo de cantidad, anti-duplicado `409`, inmutabilidad de pedido `done` y revisión atómica quedan en sus límites previos, sin mover lógica transaccional a los Form Requests. Dos cambios de contrato deliberados: `order_item_id` no numérico pasa de `validation.exists` a `validation.integer` (H-050) y un `status` de index fuera del allowlist pasa de `200` con lista vacía a `422` `validation.in` (antes el filtro se leía sin validar; decisión gobernada en `D-032`). La caracterización fijó primero el contrato previo con 29 tests; tras el refactor, 27 pasan sin modificaciones y 2 se actualizaron deliberadamente para fijar esos dos cambios, más los 4 tests preexistentes de revisión atómica. El conjunto acredita rate limit `429`, rollback completo ante fallo de pendiente o auditoría, orden determinista de claves de `errors` y cero efectos ante entrada inválida.

**Avance — asociación pedido/pallet:** `OrderController::attachPallet` usa `AttachPalletToOrderRequest` con la misma regla `pallet_id` más `bail` (H-050), `authorize()` en `true` (la autorización sigue en `auth:sanctum`, `user.active` y `has.role`) y el controlador consume `validated()`. La caracterización congeló 16 tests (58 assertions): `401` anónimo e inactivo, `403` de `has.role` aun con payload inválido, `404` de binding antes del `403` y de la validación, `422` con cuerpo exacto, cero pivot y cero activity logs ante validación fallida, `201` con `message`/`pallet`/`pallets`, `409` de asociación repetida y de pedido o pallet `done`, campos extra ignorados y Telegram sólo en el éxito. Todos pasaron sin cambios tras el refactor: el contrato observable no cambió (ver H-050).

**Avance — clientes:** `CustomerController::store` usa `StoreCustomerRequest` con las mismas reglas en el mismo orden (`name` → `required|string|max:255`; `quit` → `nullable|string|max:255|unique:customers,quit`), `authorize()` en `true` y el controlador consume `validated()`. La autorización sigue en `auth:sanctum`, `user.active` y `has.role` (POST exige rol), y la validación corre después de todo el middleware como antes. La caracterización congeló 14 tests (73 assertions) que pasaron sin modificaciones antes y después del refactor: `401` anónimo e inactivo con cuerpo inválido, `403` sin rol aun con cuerpo inválido, `422` con cuerpo exacto y orden de claves de `errors` (`name` antes que `quit`), `quit` duplicado → `validation.unique`, `quit` ausente/`null`/`''` → `201` con `quit` null (normalización `ConvertEmptyStringsToNull` conservada), campos extra ignorados por la allowlist, `201` con el modelo serializado y `name`/`quit`/`largo`/`no string` en los límites. La caracterización dejó expuesto un defecto aparte — `name` duplicado pasa la validación (sin regla `unique`) y la constraint `UNIQUE` de la tabla produce `500` genérico; registrado como H-060, sin corregir en este bloque. H-049 sigue abierto: las claves `validation.*` se conservan sin traducir.

**Inventario de origen (2026-11-03), actualizado por avances de familia:** conserva el listado histórico; no constituye un recuento vigente de controladores pendientes:
- Auth: `AuthController::register`, `login`. Usuarios: `UserController::updateRole`.
- Pedidos: `OrderController::updateStatus`, `canFinalizeBatch`; `OrderImportController::import`.
- Pallets: `PalletController::store`, `updateStatus`, `attachOrder`.
- Tickets y OCR: `OrderTicketController::store`. Su `storePhoto`, igual que `PalletBasePhotoController::store`, aplica a propósito las reglas estáticas de un Form Request después de la pertenencia (D-022).
- Anotaciones: `PhotoAnnotationController::store`. Productos: `ProductController::store`, `ProductImageController::bulkUpdate`, `checkExisting`.
- Clientes: `CustomerController::store` — extraído a `StoreCustomerRequest`; integrado mediante PR #18 en `214eedc`, cuatro checks y probe 8/8 del merge, sin deploy.
- Bot legado: `BotController::uploadPhoto` (fuera de alcance).

Filtros de listados leídos sin validar: `OrderController::index`, `PalletController::index`, `CustomerController::index`, `ActivityLogController::index` y `Admin\StorageController`.

**Estado:** 🟡 parcial: subidas de fotos en `e987c13` (Actions run `41028487256`); pendientes en `ac4f871` (Actions run `41186832405`). Clientes quedó integrado mediante PR #18 en `214eedc`; H-020 sigue parcial por el resto del inventario.

#### H-021 — Login inválido devuelve 422 en vez de 401
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   AuthController.php:63-67
```
**Resolución R-07:** usuario inexistente, password incorrecto y cuenta inactiva comparten `401` y el mismo cuerpo genérico.
**Estado:** ✅ resuelto en R-07, commit `9bd77b7`; Actions run `40965649678` verde.

#### H-022 — Reglas de autorización en UserController devuelven 422 en vez de 403
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   UserController.php:38-39,50-56
```
**Resolución R-07:** autoedición de rol, autodesactivación y modificación de una cuenta superadmin sin ese nivel devuelven `403`; un admin tampoco puede degradar a un superadmin.
**Estado:** ✅ resuelto en R-07, commit `9bd77b7`; Actions run `40965649678` verde.

#### H-023 — "Sin stock disponible" devuelve 422 en vez de 409
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   PalletBaseController.php:63,85,186 — PalletBaseService.php:48
Referencia:  `BE-ERR`
```
**Resolución final:** ajustar un ítem en un pallet finalizado devuelve `409` (D-025); los servicios transaccionales ya usaban `409` para disponibilidad y pertenencia.
**Estado:** ✅ resuelto en R-01 a R-03 y en commit `7344135`; Actions run `41036574975` con los tres jobs verdes.

#### H-024 — Formato de respuesta de error no estandarizado
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   todo app/Http/Controllers/Api/
Referencia:  `BE-ERR`, `QA-CONTRACT`
```
**Resolución:** `D-008` fija `message` como campo común, preserva `errors` y datos de conflicto para fallos esperados, y reserva `error_id` correlacionable para 5xx inesperados. El test de contrato acredita tanto el 5xx como la compatibilidad del 422 consumido por frontend.
**Estado:** ✅ resuelto en contrato global de errores, commit `ce48ca3`; Actions run `40966390873`.

#### H-025 — `APP_DEBUG` sin safeguard estructural en el deploy
```
Severidad:   🟡 medio · Categoría: seguridad
Ubicación:   docker-entrypoint.sh, nixpacks.toml — nada fuerza `APP_DEBUG=false`
```
**Resolución:** `deploy-env.sh` fuerza `APP_DEBUG=false` en producción antes de cachear configuración y es usado tanto por Docker como por Nixpacks. CI ejecuta el guard dentro de la imagen con `APP_DEBUG=true` y acredita el resultado `false`.
**Estado:** ✅ resuelto en `7cf1875` + `f01bc14`; Actions run `40967326459`, job `container-security` verde.

#### H-026 — Único uso de `$request->all()`
```
Severidad:   ⚪ bajo · Categoría: calidad
Ubicación:   TelegramBotController.php:41
```
**Estado:** 🔲 abierto

#### H-027 — Inconsistencia 400 vs 422 entre `Order::finalize` y `Pallet::finalize`
```
Severidad:   ⚪ bajo · Categoría: calidad
Ubicación:   OrderController.php:305 vs PalletController.php:224,254
```
**Resolución:** finalizar pedido, finalizar pallet y reabrir pallet expresan el conflicto de estado con `409` y conservan su cuerpo (D-025).
**Estado:** ✅ resuelto en commit `7344135`; Actions run `41036574975` con los tres jobs verdes.

#### H-039 — Prácticamente sin tests
```
Severidad:   🟠 alto · Categoría: calidad
Ubicación:   pallet-backend/tests/ (solo ejemplos default)
Referencia:  `QA-RISK`, `QA-LEVELS`
```
**Por qué importa acá:** es la causa raíz por la que H-005 a H-011 llegaron a producción sin detectarse — no hay red de seguridad que los hubiera atrapado.
**Estado:** ✅ resuelto en `f114458` + `c44cafd` — factories y 41 tests de caracterización propios cubren los seis endpoints de escritura priorizados.

#### H-041 — Larastan/PHPStan no está instalado
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   composer.json (require-dev) — faltaba el análisis requerido por `BE-GATE` y `QA-STATIC`
```
**Estado:** ✅ resuelto en `468b215` — Larastan/PHPStan nivel 5 con baseline de deuda legacy.

#### H-042 — Dependencias con vulnerabilidades conocidas
```
Severidad:   🔴 crítico
Categoría:   seguridad / supply chain
Ubicación:   composer.lock y package-lock.json de frontend/bot
Referencia:  `DO-SUPPLY`, `SEC-SUPPLY`
```
**Qué está pasando:** el audit del 2026-08-24 reportó 38 advisories Composer en 14 paquetes,
18 vulnerabilidades npm en frontend (14 high) y 11 en WhatsApp bot (2 critical, 5 high).
El paquete npm auxiliar del backend no tiene lockfile y por eso no puede auditarse de forma reproducible.
**Estado:** ✅ resuelto para el sistema activo en `54eb1f7`, `a667f1a` y `d2df817`.
Composer, frontend y npm auxiliar del backend quedaron en 0. `whatsapp-bot/` fue
confirmado por el usuario como legado descartado: no se despliega ni participa de los gates.
Su árbol conserva 3 avisos y no debe reactivarse sin una migración y auditoría separadas. Ver D-001.

**Actualización 2026-11-03 (rama `hardening/frontend-supply-chain`, base `e85a32d`):**
los advisories `GHSA-3g3m-2fjr-6pw4` (glob `9.0.0`–`14.0.1` → `14.0.2`) y
`GHSA-g3hv-75wg-m249` (minimatch `<11.0.1` → `11.0.1`), publicados el 2026-10-27,
introdujeron 13 moderados que mantenían rojo `npm audit --audit-level=moderate` en CI.

| Advisory | Severidad | Paquete | Antes | Después | Cadena | Alcance |
|---|---|---|---|---|---|---|
| GHSA-3g3m-2fjr-6pw4 | moderada | glob | 11.1.0 | 14.0.3 (override) | `vite-plugin-pwa → workbox-build → glob` | tooling de build (`generateSW`), no runtime |
| GHSA-g3hv-75wg-m249 | moderada | minimatch | 3.1.5 / 5.1.9 / 10.2.5 | 11.0.4 (override) | `eslint`, `@eslint/config-array`, `@eslint/eslintrc` → `minimatch@3`; `workbox-build → @trickfilm400/rollup-plugin-off-main-thread → ejs → jake → filelist → minimatch@5`; `glob@11 → minimatch@10` | tooling de lint/build, no runtime |
| (transitivo) | moderada | ejs/jake/filelist/@eslint-* | — | resuelto por el override | los paquetes se marcaban sólo por su dependencia en minimatch | tooling |
| GHSA-gcqx-w48m-w2h4 | baja ×4 | deepmerge | 4.3.1 | 4.3.1 (sin cambio) | `vite-plugin-pwa → workbox-build → @rollup/plugin-node-resolve → deepmerge` | build-time; gobernado por `D-004` |

Ambos advisories exigen patrones glob controlados por un atacante; el consumo real es
sobre fuentes propias del repositorio (config ESLint y `globPatterns` del service worker),
por lo que el riesgo es de supply chain del tooling, no de explotación remota.
Remediado con overrides acotados en `D-029`; antes: 2 bajos + 13 moderados, después:
4 bajos, 0 moderados. No se aplicó `npm audit fix --force` (proponía un downgrade mayor
de `vite-plugin-pwa`).

**Actualización 2026-11-04 (rama `security/symfony-advisories-2026-11-04`, base `7ccd2e0`):**
una ola de advisories Symfony publicada el 2026-11-04 dejó `composer audit` en rojo con
8 advisories en 5 paquetes (`DO-SUPPLY`/`SEC-SUPPLY`). Se aplicó la actualización mínima
compatible dentro de cada línea — `7.4.22 → 7.4.23` y `8.1.5`/`8.1.10 → 8.1.11` — sin
cambios en `composer.json`, sin upgrades de major y sin ignores. Fuentes oficiales:
`symfony.com/blog/symfony-7-4-23-released` (2026-11-04) y el changelog `v8.1.10...v8.1.11`
de `symfony/symfony`; los parches están en 5.4.56/6.4.50/7.4.23/8.1.11 según cada rama.

| Advisory | Paquete | Antes | Después | Superficie vulnerable | Alcance en el proyecto |
|---|---|---|---|---|---|
| GHSA-hwfg-qwvh-2wfx | symfony/yaml | 8.1.10 | 8.1.11 | tiempos de parseo exponenciales/cuadráticos; decodificación CSV/YAML en HttpKernel sin `acceptFormat` | `symfony/yaml` sólo llega por `laravel/sail` (`require-dev`, fuera de la imagen `--no-dev`); la app no usa `#[MapRequestPayload]` ni formatos YAML |
| GHSA-wg5q-m2ww-f3c9 | symfony/http-kernel | 7.4.22 | 7.4.23 | fragmentos inline (ESI/HInclude) + headers `Forwarded-*` no confiables en el request principal | Laravel no usa el fragment renderer de Symfony; no hay `_fragment` ni ESI configurado |
| GHSA-xg2q-4rrq-657q | symfony/http-foundation | 7.4.22 | 7.4.23 | el shortcut `private_ranges` de trusted proxies aceptaba IPv4-mapped/6to4/Teredo/NAT64 como proxies | `TrustProxies` de Laravel nunca pasa el shortcut: usa IPs explícitas o `*`→`REMOTE_ADDR`; la app no configura `trustProxies()` |
| CVE-2026-118514 | symfony/http-foundation | 7.4.22 | 7.4.23 | `MethodRequestMatcher` (HEAD bypassea `methods` de access_control) — fix incompleto de CVE-2026-45075 | `symfony/security-http` no está instalado; el matcher es del firewall Symfony, no del router de Laravel |
| GHSA-3h27-hjv7-fqjx | symfony/http-foundation | 7.4.22 | 7.4.23 | path rules frente a PHP bypasseables agregando el path al script name | idem: feature del firewall Symfony Security, sin equivalente en Laravel |
| GHSA-5mx8-mwrp-5693 | symfony/http-foundation | 7.4.22 | 7.4.23 | URLs generadas podían apuntar a un host elegido por el cliente (`Request::getBaseUrl()`) | código alcanzable — todo request Laravel lo ejecuta — pero el host real lo fija el proxy de OnRender; corregido de todas formas |
| GHSA-6prc-h956-hxjq | symfony/filesystem | 8.1.5 | 8.1.11 | cualquier prefijo antes de `://` tratado como raíz, paths podían escapar de su base | llega por `aws/aws-sdk-php` (cliente R2 en producción); las rutas de upload pasan por `league/flysystem` y validación propia, no por `Path::isAbsolute` con input externo |
| CVE-2026-118516 | symfony/routing | 7.4.22 | 7.4.23 | host placeholders en matchers compilados podían matchear el inicio del path, bypasseando control de acceso por path | Laravel usa su propio router; `symfony/routing` es dependencia transitiva declarada por `laravel/framework` pero no despacha requests |

Evaluación de alcanzabilidad: la mayoría de las superficies vulnerables no se alcanzaban
directamente desde el código de la aplicación — los advisories pegan en componentes
Symfony que Laravel no usa para seguridad de requests (firewall, fragments, matchers
compilados), en una dependencia sólo-dev (`yaml`/`sail`) o en paths que no reciben input
externo (`filesystem` vía SDK). La excepción es `GHSA-5mx8-mwrp-5693`:
`Request::getBaseUrl()` sí se ejecuta en cada request Laravel, aunque el host real lo
fija el proxy de OnRender (mitigación de despliegue) y la versión instalada ya incluye
el parche. Se parchó todo igual porque existía versión compatible, como exige
`DO-SUPPLY` (la alcanzabilidad informa prioridad, no excusa el audit rojo).

Comando: `composer update symfony/http-foundation symfony/http-kernel symfony/routing
symfony/filesystem symfony/yaml` → 5 updates, 0 installs, 0 removals, 0 paquetes
ajenos. `composer validate` OK, `composer install` desde lock sin cambios pendientes,
`composer audit` → 0 advisories. Gates: Pint `--test` verde, PHPStan sin errores ni
baseline nuevo, suite SQLite 378 tests/1479 assertions (2 skips preexistentes).
PostgreSQL y container-security quedan acreditados por el job `postgres-concurrency` y
`container-security` de CI (sin servidor local en esta estación).

**Actualización 2026-11-26 (rama `hardening/customer-item-bigint-bindings`, base
`40bd304`):** una segunda ola dejó `composer audit` en rojo con 6 advisories en 4
paquetes: uno publicado el 2026-11-13 contra `laravel/framework` (CVE-2026-128083,
fix en 12.71.0) y cinco publicados el 2026-11-25 contra `symfony/http-kernel`,
`symfony/mailer` y `symfony/routing` 7.4.x (fix en 7.4.24; los parches son
5.4.56/6.4.50/7.4.24/8.1.12 según rama). El lockfile no había cambiado, así que la
base `40bd304` fallaba igual; la corrección se absorbió en esta rama por decisión
del usuario. Se aplicó `composer update` mínimo sin tocar `composer.json`, sin
upgrades de major y sin ignores.

| Advisory | Paquete | Antes | Después | Superficie vulnerable | Alcance en el proyecto |
|---|---|---|---|---|---|
| CVE-2026-128083 / PKSA-yxbx-3c9s-cjt9 (GHSA-63hm-g96r-2m2q) | laravel/framework | v12.70.2 | v12.74.0 | inyección en la salida de tareas de `Concurrency` (baja) | `Concurrency` no se usa en `app/` ni en `routes/`; corregido igual porque existe versión compatible |
| CVE-2026-133743 / PKSA-k1tg-4k6j-w4xf | symfony/http-kernel | v7.4.23 | v7.4.24 | fragmentos inline + headers `Forwarded-*` no confiables cambian URLs de `asset()`/`absolute_url()` (fix incompleto de CVE-2026-123339) | Laravel no usa el fragment renderer ni ESI/HInclude; el host real lo fija el proxy de OnRender |
| CVE-2026-133751 / PKSA-vqxj-j8fm-1q3k | symfony/mailer | v7.4.22 | v7.4.24 | `require_tls` bypasseable por MITM | `MAIL_MAILER=log` por defecto y no hay usos de `Mail::`/`Notification::` en `app/` ni `routes/`; superficie sin uso |
| CVE-2026-133755 / PKSA-9r8k-3vgs-8f3v | symfony/mailer | v7.4.22 | v7.4.24 | respuestas inyectadas por MITM tras STARTTLS | idem: sin transporte SMTP activo ni llamadas a mailer |
| CVE-2026-133746 / PKSA-pbtx-4qgh-mmkh | symfony/routing | v7.4.23 | v7.4.24 | `UrlGenerator` genera URLs a otro host (fix incompleto de CVE-2026-45065) | Laravel usa su propio router/generador; `symfony/routing` es transitivo declarado por `laravel/framework` pero no despacha ni genera requests |
| CVE-2026-133754 / PKSA-2vy6-qchn-f13r | symfony/routing | v7.4.23 | v7.4.24 | `UrlGenerator` deja que placeholders de host manden URLs a otro host | idem: componente no alcanzable desde el dispatch de Laravel |

`symfony/http-foundation` subió a v7.4.24 como transitivo del mismo update
(5 updates, 0 installs, 0 removals). Evaluación de alcanzabilidad: ninguna de las
seis superficies es alcanzable desde el código de la aplicación — el mailer está
sin uso (`log` driver, sin `Mail::`/`Notification::`), `Concurrency` no se usa, y
los componentes Symfony de kernel/routing no despachan requests en Laravel — pero
se parchó todo porque existía versión compatible, como exige `DO-SUPPLY`.

Comando: `composer update` → laravel/framework `v12.70.2 → v12.74.0` (la 12.74.0
sólo tenía 2 días de publicada frente a la 12.73.0 con 9; se evaluó fijar la
12.73.0 pero `composer.json` no admite constraint por versión y el advisory se
resuelve con cualquier ≥12.71.0 — se tomó la resolución natural del update, dentro
del mismo minor 12.x) y `symfony/http-foundation`, `symfony/http-kernel`,
`symfony/mailer`, `symfony/routing` → `v7.4.24`. `composer.json` sin cambios,
`composer audit` → 0 advisories, suite SQLite 476 tests/2938 assertions (2 skips
preexistentes), Pint y PHPStan verdes. PostgreSQL y container-security quedan
acreditados por CI.

**Actualización 2026-12-03 (rama `codex/frontend-dependency-security`, base `3de6e2e`):**
una nueva ola de advisories npm dejó `npm audit --audit-level=moderate` del frontend en rojo
durante el CI del PR documental #1 (run `47174517767` sobre `3de6e2e`): 12 vulnerabilidades
(4 moderadas, 7 altas, 1 crítica). Se aplicó corrección mínima dentro de las líneas
compatibles: overrides `D-029` actualizados a `glob@14.0.7`/`minimatch@11.0.10` y
lockfile actualizado sin `npm audit fix --force`, sin upgrades de major y sin downgrades.
`composer audit` no aplicaba: no hubo cambios backend.

| Advisory | Severidad | Paquete | Antes | Después | Cadena | Alcance |
|---|---|---|---|---|---|---|
| GHSA-ghv9-86vm-4v8m | crítica | cross-spawn | 7.0.6 | 7.1.2 | `eslint@9.39.2 → cross-spawn@^7.0.6` | tooling de lint en Windows (inyección al spawnear batch files); no runtime navegador |
| GHSA-qxr8-q827-836c | moderada | glob | 14.0.3 (override) | 14.0.7 (override) | `vite-plugin-pwa → workbox-build → glob` | tooling de build (`generateSW`); `ignore` sin `braceExpandMax` |
| GHSA-cf2h-pxjq-68xw | alta | minimatch | 11.0.4 (override) | 11.0.10 (override) | `eslint`/`@eslint/*`/`filelist`/`glob → minimatch` | tooling de lint/build; compile time cuadrático con wildcards largos |
| GHSA-c859-jr93-m5j4 | moderada | minimatch | 11.0.4 (override) | 11.0.10 (override) | idem | tooling; `minimatch.escape()` puede no coincidir con el literal |
| GHSA-hqmv-qgp3-jx75 | moderada | minimatch | 11.0.4 (override) | 11.0.10 (override) | idem | tooling; cache global retiene expansiones grandes (memoria) |
| GHSA-2rq8-3rm6-2w8f | alta | react-router | 7.18.2 | 7.18.7 | `react-router-dom@^7.10.1 → react-router` | paquete presente; no alcanzable — DoS por expansión de route-manifest en SSR, modos afectados Framework/RSC con lazy route discovery; la app es SPA declarativa sin SSR |
| GHSA-qhgm-jj2j-75wj | alta | react-router | 7.18.2 | 7.18.7 | idem | paquete presente; no alcanzable — prototype pollution en el deserializador turbo-stream de datos del modo Framework; la app no usa data router, loaders/actions ni single fetch |
| GHSA-x8j4-g9rr-8j87 | alta | react-router | 7.18.2 | 7.18.7 | idem | alcanzable en navegador — el modo Declarative está incluido y la fuente oficial prevé impacto en el browser; `Routes`/`BrowserRouter` ejecutan `matchRoutes` sobre `location.pathname` en cada navegación (DoS acotado a la pestaña de la víctima) |
| GHSA-mjj8-rxh9-q8f5 | moderada | react-router | 7.18.2 | 7.18.7 | idem | paquete presente; no alcanzable — XSS en atributos de meta refresh durante SSR en modos RSC inestables |
| GHSA-7m2v-44vx-v55w | moderada | react-router | 7.18.2 | 7.18.7 | idem | paquete presente; no alcanzable — open redirect en `redirect()` con destino no confiable, modos Data/Framework/RSC; la app no usa `redirect()` ni loaders/actions y los destinos de `Navigate`/`navigate` son rutas estáticas |
| GHSA-8wpx-2pj4-ggvx | moderada | react-router | 7.18.2 | 7.18.7 | idem | paquete presente; no alcanzable — bypass de validación de Origin server-side en Framework/RSC con server actions; la SPA no tiene handlers de servidor |
| GHSA-6jpm-p5cq-9q44 | moderada | terser | 5.46.1 | 5.51.4 | `workbox-build → @rollup/plugin-terser`; `vite` peerOptional | tooling de build; `sourcesContent` de sourcemaps puede filtrar fuente |

Los paquetes marcados sólo por dependencia (`@eslint/config-array`, `@eslint/eslintrc`,
`eslint`, `filelist`, `glob`, `vite-plugin-pwa`, `workbox-build`, `react-router-dom`)
quedaron resueltos por los parches anteriores. `set-cookie-parser` subió `2.7.2 → 2.7.3`
como transitivo de `react-router`; `@isaacs/nonrecursive-glob-match` `1.0.3 → 1.1.0` y
`@eslint/config-array`/`@eslint/eslintrc`/`@eslint/js` acompañaron a `eslint@9.39.5`.
Los advisories Symfony de Composer ya estaban resueltos en actualizaciones anteriores y no
se reabren aquí.

Evaluación de alcanzabilidad por advisory (fuentes oficiales GHSA consultadas el
2026-12-03 y uso real del código): la app es una SPA en modo declarativo —
`BrowserRouter` + `Routes`/`Route`/`Navigate`/`useNavigate` en `src/main.jsx` y
`src/App.jsx`, sin `createBrowserRouter`/`RouterProvider`, sin loaders, actions,
fetchers ni `redirect()`, sin SSR ni handlers de servidor. Cinco de los seis
advisories declaran modos afectados que excluyen ese uso — SSR con lazy route
discovery (`GHSA-2rq8-3rm6-2w8f`), deserializador turbo-stream de datos del modo
Framework (`GHSA-qhgm-jj2j-75wj`), meta refresh en SSR de modos RSC inestables
(`GHSA-mjj8-rxh9-q8f5`), `redirect()` con destino no confiable en modos
Data/Framework/RSC (`GHSA-7m2v-44vx-v55w`) y validación de Origin server-side con
server actions (`GHSA-8wpx-2pj4-ggvx`) — y quedan registrados como presencia del
paquete vulnerable sin exposición demostrada. `GHSA-x8j4-g9rr-8j87` (ReDoS
polinomial en `matchPath`/`matchRoutes` por trailing slashes) sí incluye el modo
Declarative y la fuente oficial prevé impacto en el navegador: el matching corre
en el cliente sobre `location.pathname` en cada navegación, por lo que una URL
especialmente elaborada podría consumir CPU de la pestaña que la abre — DoS
acotado al cliente, sin efecto en el servidor ni en otros usuarios. Se parchó a
7.18.7 en todos los casos porque existía versión compatible dentro de la línea,
como exige `DO-SUPPLY`: la alcanzabilidad informa el riesgo, no excusa el audit
rojo.

Gates desde `npm ci` limpio con Node 22.18.0/npm 10.9.3: `npm ls --all`, `npm run lint`,
`npm test` (59 tests/11 archivos), `npm run build`, `node scripts/verify-sw.mjs` y
`npm audit --audit-level=moderate` verdes; `npm audit --json` reportó 0 vulnerabilidades.
Las instalaciones emitieron warnings `EBADENGINE` preexistentes: paquetes dev del
lockfile corregido (`jsdom@30.1.3`, `undici@8.12.3`, `@asamuzakjp/css-color`,
`@asamuzakjp/dom-selector`, `w3c-xmlserializer`) declaran engines
`>=22.19.0`/`^22.22.2` que Node 22.18.0 no satisface; npm los trató como warning y
los gates pasaron, pero el entorno local no equivale a uno con engines conformes.
La evidencia cruda quedó fuera del repo en
`C:/Users/tomis/pallet-control-frontend-security-evidence/2026-12-03-audit/`.

Evidencia CI: Actions run `47190928088` (evento `pull_request`, PR #2) sobre
`591f2beea5dc026e67d55dcfdfaefe34fb261ef0` terminó en verde con los tres jobs
(`ci`, `postgres-concurrency`, `container-security`); el job `ci` ejecutó con
Node 22.23.5/npm 10.9.9 — versión que sí satisface los engines citados. El verde
acredita el pipeline sobre esa versión de Node, no una ejecución local con engines
conformes.

#### H-043 — Un `401` autenticado no invalidaba el usuario en memoria
```
Severidad:   🟡 medio · Categoría: seguridad (sesión frontend)
Ubicación:   pallet-frontend/src/api/client.js · src/main.jsx · src/auth/AuthContext.jsx
Referencia:  `FE-SESSION`, `FE-STATE`, `FE-DATA`, `SEC-IDENTITY`
Origen:      auditoría posterior sobre `127b828`
```
**Qué estaba pasando:** ante un `401` de una petición con token, el cliente API borraba el token, vaciaba la cache de React Query mediante un callback global registrado en `main.jsx` y navegaba a `/login`, pero `AuthProvider` conservaba `user`. `RequireAuth` podía seguir viendo una sesión válida sin token. La limpieza de logout y la de `401` estaban duplicadas en dos lugares.
**Resolución:** `AuthProvider` es la única autoridad de cierre de sesión: `endSession` borra el token, cancela y vacía las queries y pone `user` en `null`; lo usan logout, el arranque fallido y el `401` autenticado, registrado por el propio provider en el cliente. El cliente sólo invalida si el token sigue siendo el de la petición, por lo que dos `401` concurrentes ejecutan la invalidación una vez y un `401` tardío no cierra una sesión nueva. La navegación queda a cargo de `RequireAuth`. Un `401` de login sin token sigue mostrando el mensaje del backend. Ver revisión de D-024.
**Evidencia:** tests integrados con el `AuthProvider` real: ruta protegida visible, `401` posterior, token y usuario eliminados, cache vacía, contenido protegido ausente y pantalla de login; variante con dos `401` concurrentes sin errores ni reintentos; login con contraseña incorrecta conserva la cache y no muestra "Sesión expirada"; tests del cliente para invalidación única y token reemplazado.
**Estado:** ✅ resuelto en `6e888bf`; Actions run `41101014456` con `ci`, `postgres-concurrency` y `container-security` verdes.

#### H-044 — El import eliminaba ítems ausentes junto con sus asignaciones
```
Severidad:   🟠 alto · Categoría: integridad de datos
Ubicación:   pallet-backend/app/Services/OrderImportService.php
Referencia:  `BE-TX`, `BE-VALID`, `BE-ERR`, `QA-INVARIANT`, `DOMINIO.md`
Origen:      auditoría posterior sobre `127b828`
```
**Qué estaba pasando:** D-020 comparaba la nueva cantidad sólo para los EAN presentes en el archivo. Los ítems ausentes se borraban con `whereNotIn('ean', ...)` y la cascada eliminaba sus filas de `pallet_base_order_items`: una base perdía unidades asignadas sin conflicto ni rastro. El borrado tampoco se limitaba a los ítems bloqueados.
**Resolución:** un ítem bloqueado ausente del archivo con cantidad asignada mayor que cero produce un conflicto `{ean, assigned, requested: 0, reason: "removed"}`; las reducciones llevan `reason: "reduced"`. Todos se informan juntos en el `409` existente y no se escribe nada. Los ítems ausentes sin asignaciones se siguen eliminando, ahora sólo entre los bloqueados por el import. El orden de locks de D-020 no cambió. Un archivo vacío o ininterpretable sigue respondiendo `422` antes del servicio. Ver revisión de D-020.
**Evidencia:** tests SQLite de ausente asignado, varios conflictos juntos (incluida la suma entre dos bases), ausente sin asignación eliminado con `removed = 1`, límite exacto, archivo vacío/ininterpretable y rollback por fallo de auditoría. PostgreSQL enfrenta un import que omite un ítem con una asignación concurrente sobre ese ítem: nunca confirman ambos, no hay `5xx` y la asignación nunca se pierde en silencio.
**Estado:** ✅ resuelto en `03b9c9f`; Actions run `41101014456` con los tres jobs verdes. La política general de conservación sigue en H-009.

#### H-045 — Finalizar y reabrir sin transacción ni lock
```
Severidad:   🟠 alto · Categoría: integridad de datos
Ubicación:   pallet-backend/app/Http/Controllers/Api/PalletController.php (finalize, reopen), OrderController.php (finalize)
Referencia:  `BE-TX`, `BE-VALID`, `BE-ASYNC`, `SEC-LOG`, `QA-INVARIANT`, `DOMINIO.md`
Origen:      riesgo residual de D-025
```
**Qué estaba pasando:** los requisitos se verificaban sobre el modelo de la ruta y el estado se escribía después sin lock ni transacción. Bases, fotos, asignaciones, cantidades o asociaciones podían cambiar entre lectura y escritura. Dos finalizaciones o una finalización y una reapertura podían decidir con datos obsoletos. Un fallo de auditoría dejaba el estado aplicado. Repetir finalizar respondía éxito con un log nuevo. adjust-item comprobaba `done` fuera de su transacción, y eliminar una foto de base bloqueaba la foto antes que el pallet.
**Resolución:** `FinalizationService` bloquea entidad y dependencias en el orden extendido de D-020, re-evalúa estado y requisitos dentro de la transacción, confirma estado y auditoría juntos y deja Telegram después del commit. Las repeticiones responden `409` sin log. adjust-item re-evalúa el estado bajo lock y el borrado de foto de base bloquea primero sus padres. Ver D-026.
**Evidencia:** 20 tests SQLite cubren éxito, `paused`, requisitos faltantes, repetición, reapertura, asignaciones en pallets no asociados, rollback por fallo de auditoría en las tres transiciones, Telegram con la transacción ya confirmada y 10 queries constantes con 2 y 20 bases o ítems. En PostgreSQL, una compuerta de lock fuerza la superposición real con tres iteraciones por escenario: finalizar pallet contra adjust-item y contra eliminar foto, finalizar pedido contra cambio de cantidad, dos finalizaciones de pallet, dos de pedido, y finalizar contra reabrir. Sin `5xx` ni deadlock, un único log exitoso y orden de logs coherente con el estado final. Cinco repeticiones locales estables.
**Estado:** ✅ resuelto en `74586a3`; Actions run `41173522786` con `postgres-concurrency` y `container-security` verdes. En `ci` pasaron todos los gates backend; el job falla por avisos npm nuevos del frontend, ajenos a este cambio (ver `EJECUCION.md`).

#### H-046 — `PATCH` de pallet y pedido escribe `status` sin reglas
```
Severidad:   🟡 medio · Categoría: integridad de datos
Ubicación:   pallet-backend/app/Http/Controllers/Api/PalletController.php::updateStatus, OrderController.php::updateStatus
Referencia:  `BE-VALID`, `BE-TX`, `SEC-LOG`, `DOMINIO.md`
Origen:      inventario de escritores de estado de D-026
```
**Qué está pasando:** `PATCH /pallets/{pallet}` y `PATCH /orders/{order}` aceptan `status` en `open`, `paused` o `done` y lo escriben sin requisitos, lock ni auditoría. Pueden finalizar o reabrir sin pasar por D-026.
**Por qué importa:** existe un segundo camino de transición que omite la autoridad transaccional y no deja evidencia.
**Resolución:** `PATCH` corre en transacción con `FOR UPDATE` sobre la entidad: entidad `done` → `409`, `status` destino `done` → `409` apuntando al endpoint dedicado. `open`↔`paused` se conserva y ahora registra `order_status_changed`/`pallet_status_changed`. Se agregó `POST /orders/{order}/reopen` (reapertura auditada simétrica a pallets). La decisión de dominio D-031 hizo inmutable todo `done` y cubrió además todos los escritores directos e indirectos: bases, fotos, asignaciones, ítems, tickets, OCR, pendientes, faltantes, anotaciones, attach/detach, borrados web/admin/bot. Ver D-031.
**Evidencia:** `FinalizedEntityImmutabilityTest` (≈35 tests SQLite): ambos PATCH rechazan `done` con `409` sin escribir, `paused` sigue funcionando con auditoría, reapertura de pedido con estado+log+Telegram post-commit, rechazo `409` en cada escritor inventariado sin efectos (incluida compensación de archivos en subidas), y restauración de mutabilidad tras reapertura. PostgreSQL suma dos escenarios con compuerta: finalize pallet vs crear base y finalize pedido vs PATCH de estado — sin `5xx`, un solo ganador por turno.
**Estado:** ✅ resuelto (D-031).

#### H-047 — Intenciones de borrado sin retención ni exclusión entre procesos
```
Severidad:   🟡 medio · Categoría: integridad de datos / operación
Ubicación:   pallet-backend/app/Services/StorageCleanupService.php, app/Jobs/DeleteStoredFile.php, comandos storage:*
Referencia:  `BE-TX`, `BE-ASYNC`, `BE-DATA`, `DO-OBS`, `DO-DR`, `SEC-LOG`, `QA-RESILIENCE`, `QA-DATA`
Origen:      trade-off pendiente de D-018
```
**Qué estaba pasando:** las intenciones completadas quedaban indefinidamente en `pending_file_deletions`. El job y el barrido podían procesar la misma intención a la vez y llamar dos veces al storage. Cada fallo guardaba `attempts` desde su copia en memoria, así que dos fallos simultáneos registraban un solo intento y retrasaban el agotamiento y su auditoría.
**Resolución:** un reclamo con lease de 300 s mediante `UPDATE` condicional, sin transacción durante la llamada al storage. La completitud se confirma de forma idempotente, y el incremento de intentos ocurre bajo lock corto y siempre cuenta. Las completadas se retienen 30 días (mínimo 2). `storage:prune-deletions` purga sólo las completadas anteriores al corte, con dry-run y auditoría `file_deletions_pruned` sin rutas. `storage:cleanup-status` informa leases y retención. Ver D-027.
**Evidencia:** 15 tests SQLite con reloj controlado cubren:
- reclamo exclusivo con una sola llamada efectiva, y job ante lease ajeno;
- fallo concurrente con lease vencido que conserva ambos intentos (con el código anterior quedaba 1);
- lease vencido recuperado con aviso, y crash entre delete y persistencia;
- archivo inexistente y agotadas excluidas del job;
- purga de completadas viejas que conserva recientes, pendientes, reintentando, agotadas y en proceso;
- dry-run sin escrituras, auditoría sin rutas incluso con cero filas, y retención mínima;
- métricas antes y después de purgar, la guarda lease/timeout/intervalo, el saneamiento de errores y un job tardío sobre una intención purgada.

En PostgreSQL, dos barridos reales compiten bajo compuerta `FOR UPDATE`, con intención nueva o con lease vencido de un worker muerto, tres iteraciones cada uno: exactamente uno completa y el otro omite.
**Estado:** ✅ resuelto en `249b3d1`; Actions run `41183803393` con `postgres-concurrency` y `container-security` verdes. En `ci` pasaron todos los gates backend; falla sólo el audit npm del frontend, ajeno a este cambio (ver `EJECUCION.md`).

#### H-048 — `pallet:archive` borra evidencia sin orden seguro ni política de retención
```
Severidad:   🟠 alto · Categoría: integridad de datos / pérdida de evidencia
Ubicación:   pallet-backend/app/Console/Commands/ArchiveOldData.php, routes/console.php
Referencia:  `BE-TX`, `BE-DATA`, `BE-ASYNC`, `SEC-FILE`, `SEC-LOG`, `SEC-DATA`, `DO-DR`, `DO-RELEASE`, `QA-RESILIENCE`, `DOMINIO.md`
Origen:      pendiente declarado en D-018 y en la sesión de borrado recuperable
```
**Registro y ejecución:** el comando se autodescubre en `app/Console/Commands` y estaba **programado** en `routes/console.php` (`monthlyOn(1, '03:00')`, `runInBackground`, salida a `storage/logs/archive.log`). Ninguno de los runtimes versionados invoca `schedule:run` ni `schedule:work`: `supervisord.conf` corre `web`, `worker` y `file-cleanup`; `docker-entrypoint.sh` y `nixpacks.toml` no lo llaman, y el `Dockerfile` no instala cron. Un cron externo o configuración de la plataforma (Render) fuera del repositorio no es verificable desde el código. El riesgo era latente: activar el scheduler para cualquier otra tarea lo encendía. Ningún endpoint ni test lo invocaba.

**Qué eliminaba, sin confirmación y en este orden:**
1. `order_ticket_photos.ocr_log := null` para fotos de pedidos `done` con `orders.updated_at` de más de 3 meses. `UPDATE` masivo, sin auditoría.
2. Objetos de storage de todas las fotos de ticket de pedidos `done` con `updated_at` de más de 6 meses, uno por uno, capturando y descartando el error. Recién después, `DELETE` de esas filas, aunque el objeto no se hubiera borrado.
3. `DELETE` de **todo** `activity_logs` con `created_at` de más de 6 meses, sin filtro por acción.

**Grafo afectado:** ninguna tabla referencia `order_ticket_photos` (las anotaciones dependen de `pallet_base_photos`), así que no había cascadas más allá de la propia fila. `order_tickets` quedaba vivo y vacío. `activity_logs` no es referenciado por nadie, pero contiene la auditoría de negocio y operativa: auth, privilegios, finalizaciones, borrados, `file_deletion_exhausted` y `file_deletions_pruned`. `pending_file_deletions` no se usaba.

**Por qué importa:**
- Storage antes que la base, sin transacción ni intención durable: un fallo de DB deja filas apuntando a objetos inexistentes, y un fallo de storage borra la fila igual y deja objetos huérfanos sin rastro. Es exactamente el patrón que D-018 eliminó en los demás borrados.
- Sin auditoría de la corrida ni confirmación, sin preflight, sin lotes, sin recuperación.
- El corte usa `orders.updated_at`, que no es una fecha de finalización: cualquier escritura lo mueve y un pedido reabierto y refinalizado (D-026) reinicia el reloj. No existe columna de finalización.
- Purgar `activity_logs` contradice D-013 y D-027 (el audit log se conserva) y la invariante de `DOMINIO.md` de que toda acción significativa sea auditable. También borraría la única evidencia de los propios borrados.
- "Archive" en el código significa borrado físico; no conserva nada en otro lugar. Las fotos de ticket son evidencia documental (`DOMINIO.md`) y no existe una regla de negocio que autorice descartarlas, ni definición de qué pasa con las copias de backup (`SEC-DATA`, `DO-DR`).
- `ROADMAP.md` lo describe como deseo, sin decisión: no es una política de retención aprobada.

**Contención (D-028):** se retiró la programación de `pallet:archive`. El comando pasó a ser un inventario de sólo lectura con el criterio legado, contado por la base mediante subconsultas: sin `--dry-run` falla con código 1 sin modificar nada; con `--dry-run` informa conteos. Ninguna opción ni variable de entorno habilita el borrado. Los tests acreditan que `pallet:archive` no está programado. Una guarda verifica además que los runtimes versionados conocidos (`supervisord.conf`, `docker-entrypoint.sh`, `nixpacks.toml`, `Dockerfile`) no invocan el scheduler ni el comando. No es una garantía sobre crons externos.

**Estado:** 🟡 contenido en `9279c5e` y `d3658d1`. Actions run `41185684370`: `postgres-concurrency` y `container-security` verdes; en `ci` pasaron todos los gates backend y falló sólo el audit npm del frontend, ajeno a este cambio (ver `EJECUCION.md`). La parte destructiva queda bloqueada por `GAP-RETENTION` (ver `PLAN.md`). Relacionado con H-009.

#### H-049 — Los mensajes de validación se devuelven como claves sin traducir
```
Severidad:   🟢 bajo · Categoría: calidad / contrato
Ubicación:   pallet-backend/.env.example (APP_LOCALE=es, APP_FALLBACK_LOCALE=es); no existe lang/es
Referencia:  `BE-ERR`, `FE-FORM`, `QA-CONTRACT`
Origen:      caracterización de H-020 (pendientes)
```
**Qué está pasando:** con `APP_LOCALE=es` y sin archivos de traducción, los `422` del validador devuelven `message` y `errors` con la clave cruda: `validation.required`, `validation.min.numeric`, `validation.exists (and 1 more error)`. Los tests y CI usan esa misma configuración (`cp .env.example .env`). Sólo los Form Requests con mensajes propios (D-022) muestran texto en español.
**Por qué importa:** el frontend puede mostrar la clave al usuario. Corregirlo cambia el texto de todos los `422`, y los tests de caracterización fijan los valores actuales.
**Estado:** 🔲 abierto. Requiere decidir idioma y texto (publicar `lang/es` o mensajes propios) y revisar qué muestra el frontend.

#### H-050 — Un id no tipado en una regla `exists` o un route binding sobre `bigint` produce `500` en PostgreSQL
```
Severidad:   🟡 medio · Categoría: calidad / contrato de error
Ubicación:   StorePendingItemRequest (`order_id`, `order_item_id`); revisar el resto de reglas `exists` sin `integer` previo
Referencia:  `BE-VALID`, `BE-ERR`, `SEC-INPUT`
Origen:      caracterización de H-020 (pendientes)
```
**Qué estaba pasando:** `exists:orders,id` sin `integer` previo enviaba el valor a la consulta. En SQLite, `order_id: "abc"` devolvía `422` (`validation.exists`). En PostgreSQL 17 la consulta fallaba con `SQLSTATE[22P02]` (sintaxis inválida para `bigint`) y el handler global respondía `500` genérico.

**Mecanismo verificado (2026-11-03):** Laravel 12 no ejecuta `exists` ni `unique` cuando una regla anterior del mismo atributo ya falló (`hasNotFailedPreviousRuleIfPresenceRule`, "to avoid possible database type comparison errors"). El riesgo real queda acotado a dos formas: (a) `exists` sobre `bigint` sin validación de tipo previa — los `500` observados en PostgreSQL venían de las reglas originales de pendientes y de solicitudes de faltantes, que combinaban `required` + `exists` sin `integer` — y (b) route binding implícito con un segmento no numérico sobre `bigint`, confirmado en `/pending-items/{pendingItem}`. Las reglas con `integer` antes de `exists` ya estaban protegidas por esa guarda: en ellas `bail` es convención explícita y defensiva, no la corrección que por sí sola evita el `22P02`.

**Resolución (familia de pendientes):** `order_id` y `order_item_id` de `StorePendingItemRequest` quedaron `['bail', 'required', 'integer', 'exists:...']` — antes eran `['required', 'exists:...']`, sin chequeo de tipo, y por eso producían el `500` real. Lo que impide que el valor inválido llegue a la consulta es `integer` (reforzado por la guarda de Laravel 12); `bail` explicita el cortocircuito y uniforma el patrón de la familia. Cambio de contrato acotado y deliberado: para ids no numéricos el `422` pasa de `validation.exists` a `validation.integer`. El resto del contrato se conserva y está acreditado en ambos motores: enteros inexistentes → `422` `validation.exists`, strings numéricos → `201`, pertenencia ítem/pedido → `422` sin `errors`, precedencia de `401`/`403`/`404`, ausencia de efectos ante validación fallida y orden determinista de claves de `errors` (el de declaración de reglas).
**Resolución (familia de solicitudes de faltantes):** `order_item_id` de `StoreMissingItemRequestRequest` quedó `['bail', 'required', 'integer', 'exists:order_items,id']` — antes era `['required', 'exists:order_items,id']`, ni siquiera `integer`, y por eso producía el `500` real. Igual que en pendientes, `integer` es lo que impide que el valor llegue a `exists` y `bail` explicita el patrón. Mismo cambio de contrato acotado que en pendientes: id no numérico → `422` `validation.integer` en ambos motores (antes `validation.exists` en SQLite y `500` `22P02` en PostgreSQL); entero inexistente → `422` `validation.exists`; string numérico válido → `201`. La evidencia PostgreSQL la da `MissingItemRequestIdValidationTest` en el gate `postgres`.
**Resolución (`OrderController::attachPallet`):** `pallet_id` quedó `['bail', 'required', 'integer', 'exists:pallets,id']` en `AttachPalletToOrderRequest`. Verificación de la caracterización: Laravel 12 ya omite `exists`/`unique` cuando una regla previa del mismo atributo falló (`hasNotFailedPreviousRuleIfPresenceRule`, "to avoid possible database type comparison errors"), así que `'abc'` ya devolvía `422` `validation.integer` en ambos motores — el `500` `22P02` no se materializaba en este endpoint. `bail` hace la garantía explícita y uniforme con la familia, sin depender de ese detalle interno del validador ni del orden futuro de las reglas. Sin cambio de contrato observable; la evidencia PostgreSQL la da `AttachPalletIdValidationTest` en el gate `postgres`.

**Resolución (route binding de pendientes):** `PATCH`/`DELETE /pending-items/{pendingItem}` resolvían el segmento con el binding implícito, que consultaba `id = 'abc'` y producía `500` `22P02` en PostgreSQL (acreditado antes del cambio; SQLite ya devolvía `404`). `PendingItem::resolveRouteBinding` ahora devuelve `null` para cualquier segmento que no sea un entero no negativo dentro del rango bigint (`filter_var` + `min_range: 0`), antes de la comparación; el framework emite el `404` estándar del binding (`ModelNotFoundException`), en el mismo punto de la precedencia vigente (`auth:sanctum` → binding → `user.active` → `has.role` → Form Request). Se descartó `whereNumber()` porque falla en el matching de la ruta, antes de todo middleware, y convertiría el `401` de anónimo/inactivo en `404`. Caracterización: 11 tests SQLite (43 assertions) congelaron precedencia y contrato; la evidencia PostgreSQL previa mostró `500` en PATCH y DELETE para `'abc'`; tras el fix `PendingItemRouteBindingTest` acredita `404` para `'abc'`, `'12abc'`, `'1.5'`, `'-1'` y overflow de bigint, más `404`/`200` sin cambios para ids inexistentes y válidos.

**Inventario restante de la misma falla:** las reglas `exists` sin `bail` (`PhotoAnnotationController`, `AdjustPalletBaseItemRequest`, `MigratePalletBaseRequest`, `StoreOrderRequest`, `StorePalletBaseRequest`) tienen `integer` previo y están cubiertas por la guarda de Laravel 12; su uniformización de `bail` sigue bajo H-020. Los demás bindings implícitos sobre `bigint` quedaron como sospechosos no verificados hasta la auditoría dedicada que sigue.

**Auditoría de bindings bigint (2026-11-05, rama `audit/bigint-route-bindings`, base `734af12`):**
inventario completo de los parámetros dinámicos de `routes/api.php` con caracterización
en ambos motores. Todas las PKs de negocio son `$table->id()` → `bigint`. El binding
implícito corre en `SubstituteBindings` dentro de la precedencia vigente
`auth:sanctum` (401) → binding (404/500) → `user.active` (401) → `has.role`/`admin`
(403) → Form Request (422). En SQLite todo segmento no numérico responde 404 (la
comparación `id = 'abc'` simplemente no encuentra fila); en PostgreSQL la misma
comparación aborta con `SQLSTATE[22P02]` (`22003` en overflow de bigint) y el handler
global devuelve el `500` genérico con `error_id`. Evidencia:
`tests/Feature/Routing/BigintRouteBindingCharacterizationTest.php` (16 tests en
SQLite — el 404 local **no** es evidencia de seguridad para PostgreSQL) y su espejo
`tests/Integration/Postgres/BigintRouteBindingCharacterizationTest.php` (grupo
`postgres`), que captura la excepción real antes del handler para que ningún `500` de
otro origen se cuente como `22P02`.

**Matriz de parámetros dinámicos (`routes/api.php`, 2026-11-05):**

| Parámetro | Destino / PK | Rutas | Resolución | Protección | Estado PostgreSQL |
|---|---|---|---|---|---|
| `{order}` | `Order` · orders · bigint | 18 (show, patch, attach/detach, activity-logs, can-finalize, finalize, reopen, tickets anidados, import, items) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 | 🟢 protegido |
| `{pallet}` | `Pallet` · pallets · bigint | 22 (show, patch, delete, activity-logs, can-finalize, finalize, reopen, attach-order, photos, bases anidadas, anotaciones, detach-pallet) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 | 🟢 protegido |
| `{customer}` | `Customer` · customers · bigint | 1 (GET show) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 | 🟢 protegido |
| `{item}` | `OrderItem` · order_items · bigint | 1 (PATCH order-items) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 | 🟢 protegido |
| `{ticket}` | `OrderTicket` · order_tickets · bigint | 6 (destroy, photos, ocr-status, highlights, trigger-ocr, destroyPhoto) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404; pertenencia al pedido verificada en controlador (404) | � protegido |
| `{photo}` (tickets) | `OrderTicketPhoto` · bigint | 4 (ocr-status, highlights, trigger-ocr, destroyPhoto) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404; pertenencia verificada en controlador | � protegido |
| `{base}` (PalletBaseController) | `PalletBase` · pallet_bases · bigint | 4 (update, adjust-item, destroy, migrate) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404; pertenencia pallet↔base verificada en controlador/servicio (404) | � protegido |
| `{base}` (fotos/anotaciones) | `PalletBase::findOrFailRouteId($baseId)` | 4 (store/destroy foto de base, index/store anotaciones) | manual + `findOrFailRouteId` del trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 sin consultar; pertenencia pallet↔base en controlador (404) | 🟢 protegido |
| `{photo}` (pallet/base/anotaciones) | `PalletBasePhoto`/`PalletPhoto::normalizeRouteId` + `find` por relación | 4 (destroy foto pallet, destroy foto base, index/store anotaciones) | manual + `normalizeRouteId` del trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 sin consultar; pertenencia foto↔base/pallet por relación en controlador (404) | 🟢 protegido |
| `{pendingItem}` | `PendingItem` · bigint | 2 (PATCH, DELETE) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 | 🟢 protegido |
| `{user}` | `User` · users · bigint | 2 (PATCH role, POST toggle-active) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 | 🟢 protegido |
| `{missingItemRequest}` | `MissingItemRequest` · bigint | 1 (PATCH review) | implícito + trait `RejectsInvalidIntegerRouteBindings` | ✅ entero ≥ 0 o `null` → 404 | 🟢 protegido |
| `{id}` (admin storage) | `Pallet`/`Order` por `whereKey` | 2 (DELETE storage/pallets, storage/orders) | manual + `normalizeRouteId` del trait `RejectsInvalidIntegerRouteBindings` dentro de la acción | ✅ entero ≥ 0 o `null` → 404 sin consultar; mismo 404 que inexistente | 🟢 protegido |
| `{id}` (`/auth/verify`) | — | 1 (GET verify) | método inexistente | — | ⚪ no aplica → H-052 |
| `{token}` | `public_token` de Order | 2 (GET order público, POST missing-items) | escalar + `where('[A-Za-z0-9]{48}')` | ✅ regex de ruta | 🟢 protegido |
| `{ean}` | `Product::where('ean')` | 1 (GET by-ean, público) | escalar saneado a dígitos | ✅ string, sin bigint | ⚪ no aplica |

**Hallazgos de la caracterización:**
- Precedencia: anónimo recibe `401` antes del binding; inactivo, sin-rol y no-admin
  reciben el resultado del binding (`404` SQLite / `500` PostgreSQL) antes que su
  `401`/`403`. `whereNumber()` movería ese corte al matching de ruta y convertiría
  también el `401` de anónimo en `404` — mismo motivo por el que se descartó para
  `{pendingItem}`.
- Pertenencia: los hijos anidados se resuelven por id global (Laravel no scopea
  bindings implícitos por defecto) y el controlador/servicio verifica el padre
  (ticket↔order, photo↔ticket, base↔pallet) respondiendo `404`: ningún hijo ajeno se
  opera como propio. Sin hallazgo de ownership.
- Efectos secundarios: cero filas y cero `activity_logs` ante cualquier segmento
  inválido; el `500` expone sólo el cuerpo genérico con `error_id` correlacionado.
- `{id}` de admin storage produce `500` por `TypeError` en ambos motores — variante
  PHP del mismo defecto, independiente del motor de base de datos.
- `/auth/verify/{id}` y `/auth/email/resend` apuntan a métodos inexistentes de
  `AuthController` (`500` por `Error`, independiente del motor): registrado como H-052.

**Plan de corrección recomendado (inventario hecho; arquitectura por decidir):**
- Familia 1 — admin: `{user}`, `{missingItemRequest}` (escrituras privilegiadas).
- Familia 2 — núcleo anidado: `{order}`, `{pallet}`, `{ticket}`, `{photo}` de tickets.
- Familia 3 — simples: `{customer}`, `{item}`, `{base}` implícito.
- Familia 4 — resoluciones manuales `{base}`/`{photo}` (normalizar el segmento antes
  de `findOrFail`/`find`, o migrarlas a bindings tipados al tocar cada familia de H-020).
  ✅ aplicada 2026-11-06: el trait D-033 expuso `normalizeRouteId`/`findOrFailRouteId`
  como autoridad común y las 5 rutas de fotos/anotaciones la adoptaron en su punto de
  resolución (`hardening/manual-photo-bigint-parameters`).
- Familia 5 — `{id}` de admin storage (`int` → normalización explícita o restricción).
  ✅ aplicada 2026-11-28: `normalizeRouteId` del trait dentro de la acción,
  en el punto de la consulta (`hardening/admin-storage-id-validation`).
- Alternativas evaluadas: (a) `resolveRouteBinding` tipado por modelo — conserva la
  precedencia y es el patrón ya probado en `PendingItem`, pero toca ~9 modelos;
  (b) `Route::bind` explícito en un provider — efecto equivalente, centralizado fuera
  del modelo; (c) mecanismo común reutilizable (trait o clase base con la regla
  entero ≥ 0 compartida) — cubre todos los implícitos de una vez, pero no las
  resoluciones manuales ni el `int $id`; (d) `whereNumber()` — cambia `401`/`403` a
  `404` al fallar en matching de ruta: aceptable en rutas públicas, no en las
  autenticadas. **Elegida para implícitos: (c) como trait
  `RejectsInvalidIntegerRouteBindings` (D-033), aplicada por familia sobre (a)**;
  las manuales exigen normalización propia en cada punto.

**Corrección (familia admin + mecanismo común, 2026-11-05, rama
`hardening/admin-bigint-route-bindings`, base `1cebe12`):** se implementó el
trait `App\Models\Concerns\RejectsInvalidIntegerRouteBindings` y se aplicó a
`User`, `MissingItemRequest` y `PendingItem`; la implementación duplicada de
`PendingItem::resolveRouteBinding` se eliminó sin cambiar su contrato. La
guarda sólo actúa cuando el binding apunta a la PK entera del modelo (campo
nulo → route key = key name, `getKeyType() === 'int'`): un segmento que no es
un entero no negativo dentro del rango bigint se rechaza con `filter_var`
(`FILTER_VALIDATE_INT`, `min_range: 0`) devolviendo `null` →
`ModelNotFoundException` → `404` dentro de `SubstituteBindings`, antes de
emitir la consulta por PK; los ids válidos se normalizan a `int` y delegan en
`resolveRouteBindingQuery` sin cambios. Bindings sobre campos alternativos
(`{modelo:campo}`) y PKs string conservan la resolución por defecto.
`resolveSoftDeletableRouteBinding` recibe la misma guarda
(`withoutGlobalScope(SoftDeletingScope::class)`, equivalente al `withTrashed`
del framework) para futuros modelos con SoftDeletes. No se creó `BaseModel` ni
se tocó la herencia del dominio.

Contrato fijado en ambos motores (`tests/Feature/Admin/AdminRouteBindingContractTest.php`
y su espejo `tests/Integration/Postgres/AdminRouteBindingContractTest.php`,
grupo `postgres`; `PendingItemRouteBindingContractTest` como regresión del
trait): `abc`, `12abc`, `1.5`, `-1`, `01`, overflow (`99999999999999999999`,
`9223372036854775808`) → `404` **sin emitir la consulta por PK** (probado con
`DB::listen`, no sólo por el código de estado); numérico inexistente → `404`
con la consulta emitida; válido sin admin → `403`; válido con admin → flujo
normal (cambio de rol con revocación de tokens D-007 y auditoría, toggle
active con revocación, revisión de faltante con pendiente derivado y log,
segunda revisión `409`, pedido `done` `409`); inválido → cero cambios, cero
pendientes derivados y cero `activity_logs`. La precedencia
`auth:sanctum` → binding → `user.active` → `admin` → Form Request quedó
acreditada: anónimo `401`, inactivo `404`/`401`, no-admin `404`/`403`. Los
casos límite del filtro (`+id`, espacios, ceros a la izquierda) quedaron
caracterizados en ambos contratos. En PostgreSQL las excepciones de clase 22
(`22P02`/`22003`) desaparecieron para esta familia: `excepcionDe` acredita
`ModelNotFoundException` y las pruebas de no-consulta confirman que la PK
bigint nunca se consulta con un segmento inválido.

**Corrección (núcleo `{order}`/`{pallet}`, 2026-11-05, rama
`hardening/order-pallet-bigint-bindings`, base `042fac7`):** se aplicó el
mismo trait `RejectsInvalidIntegerRouteBindings` (D-033) a `Order` y
`Pallet`, sin copiar `resolveRouteBinding` ni tocar el trait, controladores
ni servicios. Las 40 rutas afectadas (18 con `{order}` + 22 con `{pallet}`,
una compartida: `DELETE /orders/{order}/detach-pallet/{pallet}`) resuelven
por binding implícito sobre la PK bigint y quedan cubiertas por la guarda:
un segmento que no es entero ≥ 0 dentro del rango devuelve `null` →
`ModelNotFoundException` → `404` dentro de `SubstituteBindings`, antes de
emitir la consulta por PK. `{order}` precede a `{ticket}`/`{photo}` en las
rutas anidadas y `{pallet}` precede a `{base}`: un padre inválido corta
antes de intentar los bindings hijos, que siguen sin protección (deuda).
Las resoluciones manuales `{base}`/`{photo}` de fotos y anotaciones no se
ven afectadas: reciben ids válidos o escalares y conservan su forma de
defecto.

Contrato fijado en ambos motores
(`tests/Feature/Routing/OrderPalletRouteBindingContractTest.php` — 14
tests/550 assertions en SQLite — y su espejo
`tests/Integration/Postgres/OrderPalletRouteBindingContractTest.php`,
grupo `postgres` — 6 tests/439 assertions): las 18 rutas `{order}` y las
22 `{pallet}` se ejercitaron con segmentos inválidos
(`abc`, `12abc`, `1.5`, `-1`, `01`, overflow) → `404` **sin emitir la
consulta por PK** (probado con `DB::listen` sobre `orders`/`pallets` y,
en rutas anidadas, sobre `order_tickets`/`order_ticket_photos`/
`pallet_bases`); numérico inexistente → `404` con la consulta emitida;
válido → flujo normal (show, PATCH de estado, tickets, attach/detach,
items, import hasta validación, finalize/reopen, bases, photos,
attach-order, DELETE). La precedencia quedó acreditada: anónimo `401`,
inactivo `404`/`401`, sin-rol `404`/`403`, binding antes del Form Request
(`404` con payload inválido) y entidad `done` `409` sólo después de
resolver el binding. Un test estructural inventaría las rutas: exige 18
`{order}` + 22 `{pallet}`, el type-hint `Order`/`Pallet` en cada acción y
el trait en ambos modelos — una ruta futura que escape del binding
esperado lo rompe. En PostgreSQL las excepciones de clase 22
(`22P02`/`22003`) desaparecieron para esta familia: `excepcionDe` acredita
`ModelNotFoundException` y las pruebas de no-consulta confirman que la PK
bigint nunca se consulta con un segmento inválido. Los casos de
`{order}`/`{pallet}` de `BigintRouteBindingCharacterizationTest` (SQLite y
`postgres`) pasaron a contrato 404 y la caracterización quedó sólo con
las familias todavía vulnerables.

**Corrección (`{ticket}`/`{photo}` de tickets, 2026-11-05, rama
`hardening/ticket-photo-bigint-bindings`, base `e17e44c`):** se aplicó el
mismo trait `RejectsInvalidIntegerRouteBindings` (D-033) a `OrderTicket`
y `OrderTicketPhoto`, sin copiar `resolveRouteBinding` ni tocar el trait,
controladores ni servicios. Las 10 rutas afectadas (6 con `{ticket}` +
4 con `{photo}` de tickets, todas bajo `auth:sanctum` → `user.active` →
`has.role`, con `throttle:10,1` adicional en `trigger-ocr`) resuelven por
binding implícito sobre PKs bigint: un segmento que no es entero ≥ 0
dentro del rango devuelve `null` → `ModelNotFoundException` → `404`
dentro de `SubstituteBindings`, antes de emitir la consulta por PK. La
pertenencia al padre no cambia: el binding resuelve por id global y el
controlador verifica ticket↔order y photo↔ticket respondiendo `404`
(`"Ticket no encontrado"` / `"Foto no encontrada"`), así que ningún hijo
ajeno se opera como propio ni el binding global habilita acceso cruzado.
Las resoluciones manuales `{base}`/`{photo}` de pallets, bases y
anotaciones no se ven afectadas: reciben escalares y conservan su forma
de defecto (deuda abierta).

Contrato fijado en ambos motores
(`tests/Feature/Routing/TicketPhotoRouteBindingContractTest.php` — 14
tests/190 assertions en SQLite — y su espejo
`tests/Integration/Postgres/TicketPhotoRouteBindingContractTest.php`,
grupo `postgres` — 8 tests/199 assertions): las 6 rutas `{ticket}` y las
4 `{photo}` se ejercitaron con segmentos inválidos (`abc`, `12abc`,
`1.5`, `-1`, `01`, overflow `99999999999999999999`/`9223372036854775808`)
→ `404` **sin emitir la consulta por PK** (probado con `DB::listen` sobre
`order_tickets`/`order_ticket_photos`); numérico inexistente → `404` con
la consulta emitida; válido → flujo normal (DELETE ticket, POST photo con
`Storage::fake`, DELETE photo con intención durable, ocr-status,
highlights `ready:false`, trigger-ocr con `Queue::fake` → `ProcessTicketOcr`
encolado). La precedencia quedó acreditada: anónimo `401`, inactivo
`404`/`401`, sin-rol `404`/`403`, `{order}`/`{ticket}` inválidos cortan
antes de los bindings hijos, binding antes del Form Request (`404` con
payload inválido) y pedido `done` `409` sólo después de resolver el
binding. Un test estructural inventaría las rutas: exige las 6 rutas con
`{ticket}` y las 4 `{photo}` con type-hint `OrderTicket`/`OrderTicketPhoto`
— una ruta futura que escape del binding esperado lo rompe. En
PostgreSQL las excepciones de clase 22 (`22P02`/`22003`) desaparecieron
para esta familia: `excepcionDe` acredita `ModelNotFoundException` —
antes del trait, `DELETE tickets/abc` y `GET .../photos/abc/ocr-status`
producían `QueryException` `22P02` → `500` genérico (caracterización
previa: 9 tests/118 assertions). Los casos `{ticket}`/`{photo}` de
`BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) pasaron a
contrato 404 y la caracterización quedó sólo con las familias todavía
vulnerables.

**Corrección (`{base}` de PalletBaseController, 2026-11-05, rama
`hardening/pallet-base-bigint-bindings`, base `c44f505`):** se aplicó el
mismo trait `RejectsInvalidIntegerRouteBindings` (D-033) a `PalletBase`,
sin copiar `resolveRouteBinding` ni tocar el trait, controladores ni
servicios. Las 4 rutas afectadas (`PATCH /pallets/{pallet}/bases/{base}`,
`PATCH .../adjust-item`, `DELETE .../{base}`, `POST .../migrate`, todas
bajo `auth:sanctum` → `user.active` → `has.role`) resuelven por binding
implícito sobre la PK bigint y quedan cubiertas por la guarda: un
segmento que no es entero ≥ 0 dentro del rango devuelve `null` →
`ModelNotFoundException` → `404` dentro de `SubstituteBindings`, antes
de emitir la consulta por PK. La pertenencia no cambia: el binding
resuelve por id global y el controlador/servicio verifica
`base->pallet_id === pallet->id` respondiendo `404` (`"Base no
encontrada"` / `"Base no encontrada en este pallet"`), así que ninguna
base ajena se opera como propia. Las resoluciones manuales `{base}`/
`{photo}` de `PalletBasePhotoController` y `PhotoAnnotationController`
no se ven afectadas: reciben escalares y conservan su forma de defecto
(deuda abierta).

Contrato fijado en ambos motores
(`tests/Feature/Routing/PalletBaseRouteBindingContractTest.php` — 15
tests/165 assertions en SQLite — y su espejo
`tests/Integration/Postgres/PalletBaseRouteBindingContractTest.php`,
grupo `postgres` — 8 tests/132 assertions): las 4 rutas `{base}` se
ejercitaron con segmentos inválidos (`abc`, `12abc`, `1.5`, `-1`, `01`,
overflow `99999999999999999999`/`9223372036854775808`) → `404` **sin
emitir la consulta por PK** (probado con `DB::listen` sobre
`pallet_bases`; el binding de `{pallet}` sí consulta `pallets`,
acreditando que el request llegó al punto de binding); numérico
inexistente (`0`, `99999`, `9223372036854775807`) → `404` **con** la
consulta emitida; válido, `+id` y espacios exteriores → flujo normal
según D-033. La precedencia quedó acreditada: anónimo `401`, inactivo
`404`/`401`, sin-rol `404`/`403`, `{pallet}` inválido corta antes de
consultar `pallet_bases`, base inválida gana al Form Request (`404` con
payload inválido) y pallet `done` `409` sólo después de resolver los
bindings. Un test estructural inventaría las rutas: exige exactamente
las 4 rutas con type-hint `PalletBase` y el trait en el modelo — una
ruta futura que escape del binding esperado lo rompe. En PostgreSQL las
excepciones de clase 22 desaparecieron para esta familia: `excepcionDe`
acredita `ModelNotFoundException` — antes del trait, `PATCH
bases/abc` producía `QueryException` `22P02` → `500` genérico, y la
medición directa de PDO registró `22P02` para `abc`/`12abc`/`1.5` y
`22003` para `99999999999999999999`/`9223372036854775808`; además `01`
coaccionaba a `1` y encontraba la base en ambos motores (200 pre-fix).
Los casos `{base}` implícitos de
`BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) pasaron
a contrato 404 y la caracterización quedó sólo con las familias todavía
vulnerables.

**Corrección (resoluciones manuales `{base}`/`{photo}` de fotos y
anotaciones, 2026-11-06, rama `hardening/manual-photo-bigint-parameters`,
base `3b6971b`):** el trait `RejectsInvalidIntegerRouteBindings` (D-033)
expuso su contrato de segmento como API pública reutilizable —
`normalizeRouteId()` (segmento → `?int`) y `findOrFailRouteId()`
(segmento → modelo o `ModelNotFoundException`) — con una sola
implementación del `filter_var` ya gobernado; la guarda de
`integerRouteBindingValue` delega en `normalizeRouteId` sin cambiar el
comportamiento de los bindings implícitos. Se aplicó el trait a
`PalletBasePhoto` y `PalletPhoto` (modelos cuyas PKs aparecen como
parámetros manuales) y se actualizaron las 5 rutas afectadas — 4
apariciones de `{base}` (POST/DELETE foto de base, GET/POST
anotaciones) y 4 de `{photo}` (DELETE foto de pallet, DELETE foto de
base, GET/POST anotaciones), con 3 rutas que contienen ambos parámetros
— en el punto exacto donde cada acción resolvía el segmento:
`PalletBase::findOrFailRouteId` sustituye al `findOrFail` global de la
base y `normalizeRouteId` antecede al `find` por relación
(`$base->photos()`, `$pallet->photos()`), que conserva su scope de
ownership. La precedencia no cambia: la resolución manual corre dentro
de la acción, después de `auth:sanctum` → `{pallet}` → `user.active` →
`has.role`, así que inactivo (`401`) y sin-rol en escritura (`403`)
nunca llegan al segmento, y `done` conserva su `409` en el punto exacto
donde cada acción lo evaluaba (los DELETE lockean el pallet antes de
buscar la foto; las anotaciones resuelven la foto antes de abrir la
transacción).

Contrato fijado en ambos motores
(`tests/Feature/Routing/ManualPhotoParameterContractTest.php` — 19
tests/329 assertions en SQLite — y su espejo
`tests/Integration/Postgres/ManualPhotoParameterContractTest.php`,
grupo `postgres` — 5 tests/210 assertions): segmentos inválidos (`abc`,
`12abc`, `1.5`, `-1`, `01`, overflow `99999999999999999999`/
`9223372036854775808`) → `404` **sin emitir la consulta por PK**
(`DB::listen`: `pallet_bases` intacto para `{base}` inválido;
`pallet_photos`/`pallet_base_photos`/`photo_annotations` intactos para
`{photo}` inválido; los padres válidos sí consultan); numérico
inexistente (`0`, `99999`, `9223372036854775807`) → `404` **con** la
consulta emitida; válido, `+id` y espacios exteriores → flujo normal
según D-033. Ownership: base de otro pallet → `"Base no encontrada"`,
foto de otra base o de otro pallet → `"Foto no encontrada"`, sin acceso
cruzado por id. Precedencias acreditadas: anónimo `401`, inactivo `401`
con segmento válido o inválido (a diferencia del binding implícito, que
responde `404`), sin-rol `403` en escrituras y `404` en el GET de
anotaciones, `{pallet}` inválido corta antes de consultar bases/fotos,
base inválida corta antes de consultar fotos, payload inválido → `422`
sólo tras resolver los segmentos y pallet `done` → `409` en su punto
exacto (incluido `done` + segmento de foto inválido en los DELETE, que
lockean el pallet antes de buscar la foto). Efectos preservados: upload
válido `201` con archivo en disco, upload sobre `done` `409` con
compensación (cero archivos), DELETE válido con
`pending_file_deletions` durable y auditoría atómica, anotaciones con
reemplazo atómico y log, y repetición → `404`. Un test estructural
inventaría las rutas: exige exactamente las 5 con parámetros escalares
sin type-hint (4 apariciones `{base}`, 4 `{photo}`, 3 rutas con ambos),
los tokens de la autoridad común en cada acción y el trait en los tres
modelos — una ruta manual nueva o una acción que deje de usar la
autoridad lo rompe. En PostgreSQL `excepcionDe` acredita
`ModelNotFoundException` para `{base}` y respuesta `404` limpia para
`{photo}`: antes del cambio ambos producían `QueryException`
`22P02`/`22003` → `500` genérico (caracterización previa: 9 tests).
Los casos manuales de `BigintRouteBindingCharacterizationTest` (SQLite
y `postgres`) pasaron a contrato 404 y la caracterización quedó sólo
con las familias todavía vulnerables.

**Corrección (`{customer}`/`{item}`, 2026-11-26, rama
`hardening/customer-item-bigint-bindings`, base `40bd304`):** se aplicó
el mismo trait `RejectsInvalidIntegerRouteBindings` (D-033) a `Customer`
y `OrderItem`, sin copiar `resolveRouteBinding` ni tocar el trait,
controladores ni servicios. Las 2 rutas afectadas — únicas restantes
con binding implícito sobre bigint — son `GET /customers/{customer}`
(`CustomerController@show`, lectura: `has.role` la deja pasar a todo
autenticado activo) y `PATCH /order-items/{item}`
(`OrderItemController@update`, escritura: exige rol). Un segmento que
no es entero ≥ 0 dentro del rango devuelve `null` →
`ModelNotFoundException` → `404` dentro de `SubstituteBindings`, antes
de emitir la consulta por PK. Son rutas de binding simple (sin padre
anidado): no hay pertenencia que verificar ni resolución manual.

Contrato fijado en ambos motores
(`tests/Feature/Routing/CustomerItemRouteBindingContractTest.php` — 14
tests/110 assertions en SQLite — y su espejo
`tests/Integration/Postgres/CustomerItemRouteBindingContractTest.php`,
grupo `postgres` — 6 tests): segmentos inválidos (`abc`, `12abc`,
`1.5`, `-1`, `01`, overflow `99999999999999999999`/
`9223372036854775808`) → `404` **sin emitir la consulta por PK**
(`DB::listen`: `customers`/`order_items` intactos); numérico
inexistente (`0`, `99999`, `9223372036854775807`) → `404` **con** la
consulta emitida; válido, `+id` y espacios exteriores → flujo normal
según D-033; ceros a la izquierda → `404`. Precedencias acreditadas:
anónimo `401`, inactivo `404`/`401`, sin-rol `404`/`200` en el GET
(lectura libre) y `404`/`403` en el PATCH, binding antes del Form
Request (`404` con payload inválido) y `409` de dominio sólo después
de resolver el binding. Regresiones R-05 sobre el binding protegido:
reducción por debajo de lo asignado → `409` con `assigned`/`requested`,
`done_qty` > `qty` → `409`, pedido `done` → `409`, y ante id inválido
cero cambios de cantidad, cero asignaciones tocadas y cero
`activity_logs`. Un test estructural inventaría las rutas: exige
exactamente 1 ruta `{customer}` → `Customer` y 1 `{item}` → `OrderItem`
con el trait en ambos modelos — una ruta futura que escape del binding
esperado lo rompe. En PostgreSQL `excepcionDe` acredita
`ModelNotFoundException`: antes del trait, `GET customers/abc` y
`PATCH order-items/abc` producían `QueryException` `22P02`/`22003` →
`500` genérico (caracterización previa). Los casos `{customer}`/`{item}`
de `BigintRouteBindingCharacterizationTest` (SQLite y `postgres`)
pasaron a contrato 404 y la caracterización quedó sólo con el `{id}`
int de admin storage y los hallazgos ajenos a bindings.

**Corrección (`{id}` de admin storage, 2026-11-28, rama
`hardening/admin-storage-id-validation`, base `964252d`):** era la
última forma de defecto de la matriz — los 2 DELETE de
`/admin/storage/pallets/{id}` y `/admin/storage/orders/{id}`
declaraban `int $id` y un segmento no numérico producía `TypeError`
de coerción PHP → `500` genérico en **ambos** motores (variante PHP
del defecto, no `QueryException`). La guarda se aplicó con la misma
autoridad de D-033 sin cambiar de mecanismo:
`Pallet::normalizeRouteId()`/`Order::normalizeRouteId()` normalizan
el segmento dentro de la acción, en el punto exacto donde antes
corría el `whereKey` — después de `auth:sanctum` → `user.active` →
`admin`, por lo que anónimo (`401`), inactivo (`401`) y no-admin
(`403`) nunca llegan al segmento, a diferencia del `404` que el
binding implícito daría antes del rol. Un segmento inválido
devuelve `null` y la acción responde el mismo `404`
`{"message":"…no encontrado"}` que un id inexistente, sin consultar
la tabla objetivo ni abrir efectos; los válidos conservan el
contrato completo (inexistente → `404` con la consulta emitida,
`done` → `409` de D-031, borrado → filas + `pending_file_deletions`
durables + `activity_logs` con el filesystem post-commit por
D-018/D-027). Las otras 3 rutas de admin storage (`stats`, listados
de pallets y de orders) no tienen parámetros y quedan fuera.

Contrato fijado en ambos motores
(`tests/Feature/Admin/AdminStorageIdContractTest.php` — 8
tests/160 assertions en SQLite — y su espejo
`tests/Integration/Postgres/AdminStorageIdContractTest.php`,
grupo `postgres` — 5 tests): segmentos inválidos (`abc`, `12abc`,
`1.5`, `-1`, `01`, overflow `99999999999999999999`/
`9223372036854775808`) → `404` **sin emitir la consulta por PK**
(`DB::listen`: `pallets`/`orders` intactos) y sin tocar archivos,
filas, `activity_logs`, jobs ni `pending_file_deletions`;
numérico inexistente (`0`, `99999`, `9223372036854775807`) → `404`
con la consulta emitida; `+id` y espacios exteriores → flujo
normal según D-033; ceros a la izquierda → `404` (la coerción
anterior los habría llevado a la entidad real). Precedencias
acreditadas: anónimo `401`, inactivo `401`, no-admin `403` — todos
antes del segmento—, guarda antes del `409` de dominio (segmento
inválido sobre `done` → `404`), borrado válido con intención
durable por objeto y auditoría. Un test estructural inventaría las
rutas: exige exactamente las 5 de `admin/storage`, las 2 DELETE con
`{id}` escalar (sin type-hint de modelo) y `normalizeRouteId` en
cada acción — una ruta futura que escape del contrato lo rompe. En
PostgreSQL `excepcionDe` acredita que la respuesta es un `404`
limpio sin excepción: antes del cambio el mismo request producía
`TypeError` → `500` genérico (caracterización previa). Los casos
`{id}` de `BigintRouteBindingCharacterizationTest` (SQLite y
`postgres`) pasaron a contrato 404 y la caracterización quedó sólo
con los hallazgos ajenos a bindings (`{token}` con regex, `{ean}`
escalar, pertenencia de hijos y las rutas muertas de H-052).

**Estado:** ✅ resuelto (2026-11-28,
`hardening/admin-storage-id-validation`). Cubierto el inventario
completo de la matriz: las reglas `exists` no tipadas de pendientes
y solicitudes de faltantes (`bail` + `integer`), los 56 bindings
implícitos sobre bigint y las resoluciones de segmentos escalares
— las 5 manuales `{base}`/`{photo}` de fotos y anotaciones y el
`{id}` de admin storage — con la autoridad común
`RejectsInvalidIntegerRouteBindings` (D-033). Quedan como
hallazgos separados, fuera del alcance de bindings: H-052 (las
rutas `/auth/verify/{id}` y `/auth/email/resend` apuntan a métodos
inexistentes → `Error` → `500`) y la uniformación `bail`/`exists`
restante de otras familias bajo H-020.

#### H-051 — El service worker persistía respuestas autenticadas y evidencia privada entre sesiones
```
Severidad:   � medio · Categoría: seguridad (datos privados en navegador)
Ubicación:   pallet-frontend/vite.config.js (workbox.runtimeCaching); cierre en src/auth/AuthContext.jsx
Referencia:  `FE-PWA`, `FE-DATA`, `FE-SESSION`, `SEC-DATA`, `SEC-BROWSER`, `SEC-IDENTITY`, `DO-EDGE`, `QA-SEC`, `QA-COMPAT`
Origen:      rebanada dedicada de hardening PWA sobre `e0a9883`
```
**Qué estaba pasando:** `generateSW` registraba dos rutas runtime en el `sw.js` generado (verificado inspeccionando el artefacto del build, no sólo la configuración):
- `NetworkFirst` sobre `/api/v1/*` → cache `api-cache`, `networkTimeoutSeconds: 10`, hasta 100 entradas y 24 h. Ante timeout o fallo de red servía la respuesta cacheada: pedidos, pallets, clientes, pendientes y `/auth/me` consultados por un usuario quedaban disponibles para el siguiente.
- `CacheFirst` sobre `/storage/*.webp` → cache `photos-cache`, hasta 500 entradas y 7 días. Las fotos y tickets son evidencia documental (`DOMINIO.md`), no datos públicos por tener URL de storage.

Las claves de Cache Storage son la URL: no distinguen usuario ni bearer token. El cierre de sesión (D-024) limpiaba token, usuario y React Query, pero nunca Cache Storage. `cleanupOutdatedCaches` de Workbox sólo elimina caches de precache (`workbox-precache-*`), así que quitar `runtimeCaching` de la configuración **no** borra las caches ya instaladas en dispositivos con la PWA previa.

**Escenarios caracterizados:** usuario A → logout → usuario B con la misma URL obtiene datos de A ante fallo de red; usuario A → logout → navegador offline recibe respuestas autenticadas de A; un `401` autenticado cerraba la sesión lógica pero dejaba las caches llenas; una nueva sesión heredaba las entradas del token anterior; una instalación PWA actualizada conservaba ambas caches legacy por no ser precaches.

**Resolución:** política sin fallback offline de datos mientras `GAP-OFFLINE` siga abierto (D-030):
- `runtimeCaching` retirado por completo; la configuración de Workbox vive en `pwa-workbox.config.js` como fuente única testeable. Sobreviven precache del shell estático, manifest, instalación y `navigateFallback` con denylist de `/api` y `/storage`.
- `src/auth/privateCaches.js` es la única autoridad que elimina por nombre exacto `api-cache` y `photos-cache`. Idempotente, lista cerrada (nunca borra caches ajenas ni `workbox-precache-*`) y nunca rechaza: la ausencia de Cache API no rompe arranque, login, logout ni `401`.
- Integración: `endSession` (logout, `401` autenticado y `/auth/me` fallido comparten la autoridad de D-024), bootstrap de `main.jsx` y login/registro con auto-login.

**Revisión 2026-11-03 — carrera de publicación de identidad corregida:**
la primera versión ejecutaba la purga fire-and-forget (`void clearPrivateCaches()`) y publicaba identidad sin esperarla, y confiaba sólo en el JS de la página para las instalaciones que actualizaban: un service worker viejo podía seguir controlando la primera carga y recrear las caches legacy hasta que el nuevo se activara. Correcciones:
- `bootstrapApp` espera `clearPrivateCaches()` antes de montar React: ninguna sesión ni request autenticada comienza con restos en Cache Storage. Un fallo de Cache API no bloquea el arranque (resuelve y monta).
- `login()` y el auto-login de `register()` esperan la purga antes de guardar el token o publicar `user`.
- `endSession` queda fire-and-forget por diseño (ver revisión de D-030): el borrado es inherentemente asíncrono y la barrera para la identidad nueva la dan bootstrap y login.
- `public/sw-cleanup.js` se inyecta en el worker generado vía `importScripts` de `generateSW` y elimina exactamente `api-cache`/`photos-cache` durante `activate`: la limpieza ocurre dentro del ciclo de vida del worker nuevo, aunque la aplicación todavía no haya montado. No se migró a `injectManifest`.

**Evidencia:** inspección del `sw.js` anterior con las dos rutas y sus expiraciones vs. el nuevo sin ninguna y con `importScripts("sw-cleanup.js")`. 59 tests: unitarios de `clearPrivateCaches` (nombres exactos, cache ajena preservada, idempotencia, sin Cache API, fallos de `keys`/`delete`), de política sobre `pwa-workbox.config.js` y `vite.config.js`, de barrera con promesas diferidas (React no monta ni login/registro publican token/usuario antes de la purga; fallo de Cache API no bloquea el arranque), de `activate` evaluando `sw-cleanup.js` con `self`/`caches` falsos (borra exactamente las dos caches, preserva precache y ajenas, tolera Cache API rota), e integrados con `AuthProvider` (logout y `401` purgan además de token/usuario/queries). `scripts/verify-sw.mjs` falla el build de CI si `sw.js` contiene `api-cache`, `photos-cache`, `NetworkFirst`, `CacheFirst` o `api/v1`, si falta precache del shell, `manifest.webmanifest`, el `importScripts` de `sw-cleanup.js` o el propio archivo con `activate` y ambos nombres. Limitación: jsdom no ejecuta un service worker real; la limpieza en `activate` se acredita evaluando el script con el contrato del evento y verificando su inclusión en el artefacto, no por una corrida E2E del SW viejo → nuevo.
**Estado:** ✅ resuelto en `0938c88` y la carrera corregida en `51b476d`; Actions run `41580895922` con `ci`, `postgres-concurrency` y `container-security` verdes.

#### H-052 — Las rutas de verificación de email apuntan a métodos inexistentes
```
Severidad:   🟢 bajo · Categoría: calidad / contrato
Ubicación:   routes/api.php — GET /auth/verify/{id} → AuthController::verifyEmail,
             POST /auth/email/resend → AuthController::resendVerification
Referencia:  `BE-API`, `BE-ERR`
Origen:      inventario de bindings bigint (H-050, 2026-11-05)
```
**Qué está pasando:** ambas rutas están registradas pero `AuthController` no define
`verifyEmail` ni `resendVerification`: cualquier request llega al dispatcher y produce
`Error` ("undefined method") → `500` genérico en ambos motores, independiente del
segmento. El frontend no consume estos endpoints (sin referencias en `src/`, y
`git log -S` confirma que nunca los llamó) y el primer usuario salta la verificación
por diseño, así que hoy no hay flujo roto visible; la ruta nombrada
`verification.verify` existe por si se habilita `MustVerifyEmail`.
**Resolución:** se retiraron ambas rutas y todo el andamiaje del flujo
(`b1b9c17`, 2026-04-22, ya había eliminado los métodos y la pantalla de
"revisá tu correo" por decisión de producto: herramienta interna donde el
acceso lo gobierna el rol, no el email). El retiro se completó en
`hardening/remove-dead-email-verification` (2026-11-28): rutas fuera de
`routes/api.php`, `VerifyEmailMail` y `emails/verify.blade.php` borrados,
`MustVerifyEmail` quitado del modelo, ramas muertas del frontend
eliminadas (`AuthContext.register` sin `needsVerification`, handlers de
`?verified`/`?error` en `Login`). Se conservaron la columna
`email_verified_at`, sus valores, la exposición admin y el badge; el
alta mantiene su comportamiento efectivo: `email_verified_at` queda NULL
(el `=> now()` que `register()` declaraba nunca se aplicó porque el campo
no era fillable, y la ampliación de `$fillable` propuesta en la primera
pasada se revirtió en revisión para no cambiar ese contrato). Contrato:
ambas rutas → `404` en SQLite y PostgreSQL; `RegisterTest` nuevo cubre
primer superadmin, usuario sin rol, registro deshabilitado y email
duplicado, acreditando `email_verified_at` NULL en ambos altas.
**Estado:** ✅ resuelto en `hardening/remove-dead-email-verification`
(2026-11-28). H-004 queda cerrado como duplicado histórico de este
hallazgo.

#### H-028 — `RESET_ON_STARTUP=true` borra toda la DB operativa
```
Severidad:   🔴 crítico
Categoría:   integridad de datos (pérdida total)
Ubicación:   docker-entrypoint.sh:41-45 — app/Console/Commands/ResetForProduction.php
Referencia:  `DO-INFRA`, `DO-DR`
```
**Qué está pasando:** si esa env var queda en `true` en Render, el próximo boot ejecuta `php artisan app:reset --confirm` automáticamente — `--confirm` viene hardcodeado en el script, cero paso humano intermedio.
**Por qué importa acá:** el propio comentario del script ("Acordate de borrar la variable...") indica que ya es un riesgo conocido/casi ocurrido. Borra orders, pallets, bases, items, users, activity_logs — todo excepto `products`.
**Resolución:** el entrypoint ya no consulta `RESET_ON_STARTUP` ni puede ejecutar `app:reset`. `D-011` limita el borrado al comando manual con `--confirm`, preflight de esquema, transacción DB y tests de preservación de productos. Una variable residual en Render queda sin efecto.
**Estado:** ✅ resuelto estructuralmente en `f908d39`; Actions run `40982444647` verde.

#### H-029 — Fotos sin garantía de persistencia en redeploy
```
Severidad:   🔴 crítico
Categoría:   integridad de datos (pérdida total)
Ubicación:   config/filesystems.php:16 (default `local`) — .env.example (default `public`)
Referencia:  `DO-INFRA`, `DO-DR`
```
**Qué está pasando:** el contenedor no tiene volumen persistente; si `FILESYSTEM_DISK` en Render no está explícitamente en `r2`, todas las fotos (evidencia central del dominio) se pierden en el próximo deploy.
**Por qué importa acá:** depende de configuración externa y no puede verificarse sólo desde el repositorio.
**Estado:** 🟡 evidencia favorable en staging — **alcance productivo pendiente**. En `pallet-control-staging` (`srv-dc5r4vp7lnhs73d18op0`, SHA `9a1dbd9`) el dashboard mostró `FILESYSTEM_DISK=r2` y `R2_BUCKET=pallet-control-staging`; además el ensayo `wbswp-20261203T1724Z-k7m2` borró dos objetos ficticios del bucket mediante el runtime real y comprobó su ausencia por API S3 autenticada. Esto no acredita todavía el entorno productivo ni un ciclo completo de fotos por el endpoint; H-038 sigue abierto.

#### H-030 — Contenedor corre como root
```
Severidad:   🟠 alto · Categoría: seguridad
Ubicación:   Dockerfile (sin USER) — supervisord.conf (sin user=)
Referencia:  `DO-CONTAINER`
```
**Resolución:** la imagen declara `USER www-data`, limita ownership a rutas de escritura y supervisor ejecuta web/worker como `www-data`. CI construye la imagen, inspecciona `Config.User` y comprueba que el UID efectivo no sea 0.
**Estado:** ✅ resuelto en `7cf1875` + `f01bc14`; Actions run `40967326459`, job `container-security` verde.

#### H-031 — Sin CI de ningún tipo
```
Severidad:   🟠 alto · Categoría: calidad / proceso
Ubicación:   sin .github/workflows propio del proyecto
Referencia:  `DO-CI`, `QA-GATE`
```
**Estado:** ✅ implementado en `e431642`; runs posteriores registrados en EJECUCION acreditan el CI existente (incluido 47428636508 sobre 88d7136 según la entrega previa). La espera del primer run quedó superada. El gate D-034 (`project-consistency`) tiene verde remoto acreditado en PR #11 (`6e2c126`) y PR #13 (`24f85c0`), según las capturas externas versionadas. La protección efectiva sigue limitada a la candidata, renombrada `release/migration-preflight-plan` el 2026-12-11 (ruleset `pallet-control-stack-ci`, mismas reglas); no cubre `master` ni se amplía por este documento.

#### H-032 — `pallet-frontend/.env` trackeado en git
```
Severidad:   🟠 alto · Categoría: seguridad
Ubicación:   pallet-frontend/.env — sin entrada en .gitignore ni .dockerignore
Referencia:  `DO-ENV`, `SEC-SECRET`
```
**Qué está pasando:** contenido actual inofensivo (`VITE_API_BASE_URL=/api/v1`), pero el patrón de protección está roto para este archivo específico.
**Resolución:** el archivo real fue retirado del índice sin borrar la copia local, Git y Docker lo ignoran, y `pallet-frontend/.env.example` conserva sólo `VITE_API_BASE_URL=/api/v1` como documentación pública.
**Estado:** ✅ resuelto en `7cf1875`; Actions run `40967326459` verde.

#### H-033 — Imagen final incluye el binario de Composer
```
Severidad:   🟡 medio · Categoría: seguridad/calidad
Ubicación:   Dockerfile:38
```
**Resolución:** Composer se usa sólo en `vendor-build`; runtime copia `vendor/` ya resuelto. CI ejecuta `command -v composer` dentro de la imagen y exige resultado vacío.
**Estado:** ✅ resuelto en `0860d46`; Actions run `40981608096`, job `container-security` verde.

#### H-034 — `.dockerignore` incompleto
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   .dockerignore (falta *.md, tests/, storage/logs/*, scraper/node_modules)
```
**Resolución:** el contexto excluye documentación, tests backend, logs, caches, secretos, VCS, `scraper/node_modules` y el bot de WhatsApp inactivo. CI acredita que tests y README backend no existen en runtime.
**Estado:** ✅ resuelto en `0860d46`; Actions run `40981608096` verde.

#### H-035 — Imágenes base sin pinear a patch/digest
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   Dockerfile (php:8.4-cli-alpine, node:22-alpine, composer:2)
```
**Resolución:** Node 22 Alpine, PHP 8.4 CLI Alpine y Composer 2 quedaron fijados a sus digests oficiales vigentes al 2026-10-29; `D-010` exige actualización revisada y repetición de gates.
**Estado:** ✅ resuelto en `0860d46`; Actions run `40981608096` verde.

#### H-036 — Sin `HEALTHCHECK` en el Dockerfile
```
Severidad:   🟡 medio · Categoría: calidad
Ubicación:   Dockerfile
```
**Resolución:** `/up` conserva liveness y `/ready` verifica DB con respuesta mínima 200/503. Docker declara healthcheck contra readiness y existen tests de disponibilidad y fallo sin fuga de detalles.
**Estado:** ✅ resuelto en `0860d46`; Actions run `40981608096` verde.

#### H-037 — `ResetForProduction` referencia tabla inexistente
```
Severidad:   ⚪ bajo · Categoría: calidad
Ubicación:   app/Console/Commands/ResetForProduction.php (tabla `movements`)
```
**Resolución:** `movements` fue retirada; se incorporaron las tablas operativas vigentes y el comando cancela antes de borrar si el esquema no coincide con lo esperado. Tests cubren falta de confirmación, reset correcto, preflight fallido y ausencia de trigger por entrypoint.
**Estado:** ✅ resuelto en `f908d39`; Actions run `40982444647` verde.

#### H-038 — `nixpacks.toml` de vigencia ambigua junto al Dockerfile
```
Severidad:   ⚪ bajo · Categoría: calidad
Ubicación:   nixpacks.toml
```
**Estado:** 🔲 abierto — el dashboard de staging mostró runtime Docker y logs de supervisord para `web`, `worker` y `file-cleanup`, pero falta resolver formalmente si `nixpacks.toml` sigue vigente en producción u otro entorno.

---

### 🟡 PERFORMANCE

#### H-040 — `PendingItemController::index` sin paginación
```
Severidad:   🟡 medio · Categoría: performance
Ubicación:   app/Http/Controllers/Api/PendingItemController.php:14-29 (usa ->get(), no ->paginate())
```
**Resolución:** el listado ahora exige un estado válido, pagina en servidor con 25 registros por defecto y máximo 100, y devuelve metadatos estables. El frontend consulta pendientes y resueltos por separado, conserva totales del servidor y ofrece navegación accesible. Un test de contrato cubre límites, páginas y presupuesto constante de consultas.

Con 120 registros sobre SQLite local, el escenario reproducible pasó de 120 a 25 filas por respuesta, de 44.332 a 9.060 bytes y de p95 23,56 ms a 6,63 ms. Es evidencia comparativa local, no una afirmación de latencia productiva; detalle en `benchmarks/results/2026-10-29-h040-pending-items.md`.

**Estado:** ✅ resuelto en commit `1b67a32`; Actions run `41000461628` con `ci`, `postgres-concurrency` y `container-security` verdes.

**N+1 — candidatos identificados, sin medir todavía:** ver `benchmarks/README.md` (5 endpoints priorizados: `orders/{id}`, `public/orders/{token}`, `pallets/{id}`, `orders` listado, webhook de Telegram). `Model::preventLazyLoading()` y Debugbar ya están activos en local (`BE-PERF`) — el baseline con k6 está pendiente de correr.

#### H-053 — Finalizar/reabrir pedido muestra éxito aunque la mutación falle
```
Severidad:   🟡 medio · Categoría: calidad / contrato frontend
Ubicación:   pallet-frontend/src/hooks/useOrderDetail.js:84-88 (expone
             finalizeMutation.mutate / reopenMutation.mutate) y
             useOrderDetailPage.js:128-165 (await finalize()/await reopen())
Referencia:  `FE-MUTATION`, `FE-UI`, `QA-CONTRACT`
Origen:      relevamiento acotado de fallos y recuperación (2026-12-09, SHA 04d442e)
```
**Qué está pasando:** `useOrderDetail` expone `finalize`/`reopen` como
`mutation.mutate`, que en React Query v5 devuelve `void`. Los handlers de la
página hacen `await finalize()` / `await reopen()`: el `await` resuelve al
instante, `toastSuccess("Pedido finalizado/reabierto correctamente")` se
muestra siempre —incluidos `409`, `500` y cortes de red—, `refetch()` corre
antes de la respuesta y el `catch` es código muerto. Las mutaciones no tienen
`onError`, por lo que el fallo real nunca llega a la UI. La página de pallet
(`usePalletDetailPage`) y la de lista (`useMyOrdersPage`) sí usan `apiPost`
directo con `await` real: el defecto es exclusivo del detalle de pedido.
**Impacto:** escritura crítica de negocio con feedback falso; un `409`
"ya finalizado" o un `500` se presentan como éxito.
**Estado:** ✅ corregido y verificado localmente sobre la base `04d442e`;
consolidado en el commit que contiene el registro H-053 de `docs/bloques/`,
en la rama `codex/h053-finalize-feedback`. Sin publicar, merge ni deploy.
`useOrderDetail` ahora expone `finalizeAsync`/`reopenAsync`
(`mutateAsync`); `useOrderDetailPage` espera la promesa real, muestra
`toastError` ante fallo y añadió guardia de un solo envío en vuelo.
Pruebas: `orderDetailFinalize.test.jsx` — regresión inicial de 10 tests
que reprodujo el defecto antes del arreglo (8/10 fallaban) y pasó 10/10
después; ampliada a 16 tests cubriendo ambas acciones ×
éxito/409/500/red/cancelación/bloqueo durante la espera, estado
`isPending` y su restablecimiento, y reenvío tras fallo (guardia no
trabada). Suite Vitest 75/75, lint/build/verify-sw/audit OK. El
`refetch()` redundante tras éxito se eliminó: la reconciliación la hacen
las invalidaciones de `onSuccess`.

#### H-054 — Un OCR fallido queda persistido como "procesado" y es irreversible sin borrar la foto
```
Severidad:   🟡 medio · Categoría: integridad de datos / contrato
Ubicación:   pallet-backend/app/Services/TicketOcrService.php:106-155
             (persiste ocr_data=null + ocr_processed_at=now() cuando
             extractEans devuelve null) y
             app/Http/Controllers/Api/OrderTicketController.php:368-370
             (trigger-ocr responde 409 permanente)
Referencia:  `BE-ERR`, `BE-ASYNC`, `QA-CONTRACT`, `DOMINIO` (evidencia documental)
Origen:      relevamiento acotado de fallos y recuperación (2026-12-09, SHA 04d442e)
```
**Qué está pasando:** cuando el proveedor OCR no está configurado, falla
(cURL/HTTP/JSON inválido) o la imagen falta en disco, `processPhoto` persiste
igual `ocr_processed_at=now()` con `ocr_data=null` y cierra `ocr_log` con
"Listo.". El frontend ve `done` + `eansCount=0`, indistinguible de "0 EANs
válidos"; `trigger-ocr` responde `409` para siempre. La única recuperación es
borrar y resubir la foto. En cambio, una excepción no controlada sigue otro
camino (reintento del job y foto re-disparable), así que el comportamiento
depende del tipo de fallo. Además `ocr_log` incluye la ruta absoluta del
servidor y extractos de error del proveedor (`TicketOcrService.php:85,458`),
visibles en la UI.
**Impacto:** fotos de ticket —evidencia documental— quedan marcadas como
escaneadas sin datos y sin vía de reintento; el usuario no puede distinguir
fallo de "sin resultados".
**Estado:** 🟡 parcial — backend corregido tras revisión Codex, publicado
como PR #19 en borrador con CI 4/4 verde sobre `0aafc99` (sin merge ni
deploy); frontend adaptado al contrato y verificado localmente sin
commit en `fix/ocr-recovery-frontend` (misma base): cinco estados
efectivos en badges/terminal/contadores/acciones de TicketCard y
AddTicketModal, reintento manual sólo desde pendiente/fallido con
advertencia de costo, sondeo D-024 con correlativo/época que impide
que consultas solapadas retrocedan la generación o pisen terminales,
guarda de doble envío, reconciliación
de fotos, camino de consulta GET para encolado/ejecutando en ambas
vistas y bloqueo de toda escritura OCR sobre pedidos done también
dentro del modal de seguimiento (D-031/D-036). Pendientes:
merge/publicación de ambos PR, despliegue
y activación operativa D9. El hallazgo sigue abierto: no hay despliegue
ni evidencia productiva; las fotos históricas ambiguas no se
reclasifican (D5 de la propuesta).

#### H-055 — `trigger-ocr` admite disparo duplicado concurrente
```
Severidad:   🟢 bajo · Categoría: calidad / costo
Ubicación:   pallet-backend/app/Http/Controllers/Api/OrderTicketController.php:362-402
             (chequeo de ocr_processed_at fuera de transacción y sin lock;
             dispatch posterior al commit sin idempotencia) y
             app/Jobs/ProcessTicketOcr.php:30-40 (no reverifica estado)
Referencia:  `BE-ASYNC`, `BE-ERR`, `SEC-ABUSE` (throttle:10,1 existente)
Origen:      relevamiento acotado de fallos y recuperación (2026-12-09, SHA 04d442e)
```
**Qué está pasando:** dos requests concurrentes a `trigger-ocr` pasan el
chequeo `ocr_processed_at === null` antes de cualquier lock y despachan dos
`ProcessTicketOcr` sobre la misma foto: doble request pago al proveedor OCR
(Azure) y escrituras de `ocr_log`/`ocr_data` con última-escritura-gana. El
throttle `10,1` limita la tasa pero no impide el par concurrente, y
`confirmScan` del frontend no tiene guarda de "en curso".
**Impacto:** costo duplicado por request al proveedor y `ocr_log`/
`ocr_data` con última-escritura-gana (posible entrelazado de líneas de log).
No se verificó si el estado persistido final puede quedar inconsistente:
"mismo cálculo sobre la misma foto" no está probado (dos llamadas al
proveedor pueden diferir; p.ej. respuesta transitoria distinta).
**Estado:** 🟡 parcial — corregido en backend local sin commit
(`fix/ocr-recovery-backend`, base `214eedc`, con corrección tras
revisión Codex): la exclusión es el lock de la foto `FOR UPDATE` +
UPDATE condicional en el trigger, el claim atómico
`encolado→ejecutando` por UUID de generación en el job y la guarda de
intento vigente en todas las escrituras, incluidas las transiciones
del job bajo autoridad del pedido D-031 (D-036). El frontend ya tiene la
guarda de "en curso" (doble envío bloqueado durante el POST y acciones
por estado efectivo) y el camino de consulta GET para fotos en curso,
ambos verificados localmente sin commit en
`fix/ocr-recovery-frontend`. Pendientes: publicación/merge de ambos PR,
gates remotos del futuro HEAD, verificación en entorno real y
activación operativa D9.
Revisión local posterior de Codex: 90 tests PG y 1828 assertions en verde,
incluidos los siete escenarios OCR y el contrato reparado; 543 tests
SQLite, dos omitidos, y cinco reproducciones independientes en verde.
La ejecución usó PostgreSQL 17 temporal con datos ficticios y no acredita
producción ni CI remoto. Evidencia:
[revisión local](docs/evidencia/2026-12-11-ocr-revision-local.json).
H-055 sigue abierto hasta completar los pendientes del bloque.

#### H-056 — Un fallo transitorio de `/auth/me` destruye la sesión en el arranque
```
Severidad:   🟡 medio · Categoría: calidad / disponibilidad de sesión
Ubicación:   pallet-frontend/src/auth/AuthContext.jsx:36-43
             (refreshMe: catch incondicional → endSession)
Referencia:  `FE-SESSION`, `FE-DATA`, `QA-RESILIENCE`
Origen:      relevamiento acotado de fallos y recuperación (2026-12-09, SHA 04d442e)
```
**Qué está pasando:** `refreshMe` captura **cualquier** error de
`GET /auth/me` —incluidos `500`, timeout de 15 s y cortes de red— y ejecuta
`endSession()`: borra el token, limpia React Query y purga caches privadas,
obligando a re-login aunque el token siga siendo válido en servidor. El usuario
no distingue "sesión vencida" de "backend caído". El `401` sí corresponde a
`endSession` (autoridad única de D-024); el problema es extenderlo a fallos
transitorios sin respuesta de invalidación.
**Impacto:** indisponibilidad evitables de la sesión ante inestabilidad del
backend o de la red; en producción con Render Free (cold starts) el arranque
puede coincidir con `/auth/me` lento.
**Estado:** ✅ corregido y verificado localmente sobre la base `6e2c126`,
rama `codex/h056-session-resilience`, con cambios sin commit al cierre del
bloque. `refreshMe` ya no ejecuta `endSession` ante cualquier fallo: la
excepción quedó acotada a los fallos transitorios previstos —`5xx` con
respuesta, timeout, corte de red sin respuesta y `200` con identidad
inválida según el contrato— que conservan el token y publican un estado
recuperable con reintento manual (`SessionUnavailable` + `retrySession`),
sin identidad ni pantallas privadas hasta el `200`. La identidad sólo se
confirma con la forma real de `AuthController::me` (`user` objeto con `id`
numérico, `name` y `email` no vacíos): un `200` truthy con `{}`, array,
string o campos faltantes no publica usuario. `401`/`403` y cualquier otro
error HTTP —incluidos otros `4xx`— mantienen el cierre por la autoridad
única de D-024. Las respuestas tardías se descartan si el token cambió o
la sesión se cerró. Regresión
`src/auth/sessionResilience.test.jsx`: 9/11 tests fallaban antes del
arreglo reproduciendo H-056; tras la corrección de la revisión de Codex,
10/13 casos nuevos fallaban sobre la versión anterior (identidad truthy y
`404` degradado) y los 24/24 pasan junto a la suite frontend completa
(99/99), lint, build, verify-sw y audit en verde. La adaptación de
D-024/D-030 quedó aprobada por el usuario en D-035 el 2026-12-11.
Commit/push/PR draft autorizados; CI del nuevo HEAD, merge y deploy
no acreditados por esta evidencia local.
**Continuación 2026-12-11:** la revisión UI/accesibilidad del cambio
publicado (PR #13 draft en `b32247a`, harness CDP loopback con API
ficticia; informe externo `h056-ui-review`) verificó los recorridos de
arranque, reintento, teclado, responsive y contraste, y detectó una
pérdida de foco: `disabled={checking}` enviaba el foco a `body` al
activar «Reintentar» por teclado y no lo recuperaba tras la falla.
Corrección acotada en el bloque `h056-session-focus-fix`:
`SessionUnavailable` usa `aria-disabled` más guard en `onClick`, sin
`disabled` nativo ni gestión forzada de foco; regresiones Vitest nuevas
y verificación en navegador 14/14 (foco conservado durante y después del
vuelo, un solo envío, reactivación tras falla, sin secuestro de foco,
recuperación 200 y cierre 401 intactos). El hallazgo del drawer móvil se
registró aparte como H-062 (preexistente, fuera del diff). Limitaciones
declaradas: sin lector de pantalla real y zoom 200 % aproximado por
viewport equivalente; la conformidad completa de accesibilidad no se
declara. Publicación del nuevo diff, CI remoto, merge y deploy pendientes
de Codex.

#### H-057 — Los catch de Telegram registran `getMessage()` y pueden volcar el token del bot
```
Severidad:   🟡 medio · Categoría: seguridad
Ubicación:   pallet-backend/app/Helpers/TelegramNotifier.php (catch de `send`)
             y app/Http/Controllers/Api/TelegramBotController.php (catch de
             `createBaseAndUpload`, `runUpload` y `handlePhotoWithCaption`)
Referencia:  `SEC-LOG`, `SEC-SECRET`, `BE-ERR`, `QA-SEC`
Origen:      relevamiento acotado de fallos y recuperación (2026-12-09,
             SHA 04d442e — Recorrido 4, observación de saneamiento de logs);
             saneado en bloque posterior sobre 2f8259d
```
**Qué está pasando:** los cuatro `catch (\Throwable)` registraban
`$e->getMessage()` concatenado al mensaje de log. El token del bot viaja en el
path de la URL (`bot{token}`) y el mensaje de error cURL de Guzzle incluye la
URI (`CurlFactory::createRejection` agrega ` for <uri>`; `redactUserInfo`
solamente oculta userinfo, no el path). Un timeout o fallo de conexión con
`api.telegram.org` podía escribir el token en el log de aplicación.
**Exposición productiva no acreditada:** no se examinaron logs reales; el
riesgo queda sustentado por lectura del camino del mensaje de excepción.
**Impacto:** quien acceda al log podría obtener el token del bot y operar la
cuenta de Telegram configurada. El saneamiento se limita a los cuatro caminos
examinados; no acredita protección global de todos los logs.
**Estado:** ✅ corregido y verificado localmente sobre la base `2f8259d`, rama
`codex/telegram-log-redaction`, con cambios sin commit al cierre del bloque.
Los cuatro registros usan mensaje estático y contexto mínimo permitido
(`operation`, `provider`, `exception` = clase de la excepción); niveles
conservados (`warning` en el notifier, `error` en el bot) y respuestas al
usuario sin cambios. Regresión
`tests/Feature/Telegram/TelegramErrorLogRedactionTest.php`: antes del
arreglo 5/7 tests fallaban con el token ficticio visible en el mensaje;
después 7/7 OK junto a la suite backend completa. Sin publicar, merge ni
deploy.

#### H-058 — `nesbot/carbon` 3.15.1 con dos advisories moderadas de complejidad algorítmica
```
Severidad:   🟡 medio · Categoría: seguridad / supply chain
Ubicación:   pallet-backend/composer.lock (`nesbot/carbon` 3.15.1, transitivo
de laravel/framework v12.74.0, que requiere ^3.8.4)
Referencia:  `DO-SUPPLY`, `SEC-SUPPLY`, `QA-SEC`
Origen:      gate `ci` de PR #8 sobre `bd43c901` (run 48446729774, job
             148812209918; evidencia externa reportada por Codex el 2026-12-09);
             reproducido localmente con `composer audit --locked`
```
**Qué está pasando:** `composer audit` reportó 2 advisories moderadas sobre
`nesbot/carbon` 3.15.1: GHSA-2v85-79j8-g549 / CVE-2026-141398
(PKSA-f7y1-63y2-26n7; complejidad cuadrática de `isoFormat()`/`translatedFormat()`
en la longitud del formato, `>=2.0.0, <=3.15.1`) y GHSA-5m4p-gmwq-gpww /
CVE-2026-140253 (PKSA-4m8w-st5d-6d84; complejidad cuadrática de
`CarbonInterval::fromString()`/`parseFromLocale()` en la cantidad de partes,
`>=1.25.0, <=3.15.1`). Ambas están parcheadas en 3.15.2, publicada el
2026-12-02 según Packagist y el release oficial de CarbonPHP/carbon.
**Impacto:** el paso `composer audit` del job `ci` quedó en rojo sobre el HEAD
de PR #8 y bloqueó el gate aunque los demás checks habían pasado; los npm audits
posteriores quedaron omitidos por ese fallo. Las superficies vulnerables exigen
un formato de fecha o un string de duración controlado por el usuario; no se
encontró en `app/`, `routes/`, `config/` ni `database/` ningún uso de
`isoFormat`, `translatedFormat`, `fromString`, `parseFromLocale` ni
`setFormatFunction`, y en `vendor/laravel` sólo hay anotaciones `@method`
docblock de `parseFromLocale` (método de fecha, no `CarbonInterval`). Riesgo de
presencia en la cadena de suministro: sin explotación demostrada ni exposición
productiva acreditada.
**Estado:** ✅ corregido y verificado localmente sobre la base `bd43c901`, rama
`codex/carbon-security-fix`, con cambios sin commit al cierre del bloque.
`composer update nesbot/carbon` aplicó la actualización mínima —0 installs,
0 removals, `composer.json` intacto— a 3.15.2 (`43b1607`); `composer audit`
reporta 0 advisories; Pint `--test`, PHPStan, suite backend completa
(494 passed/2 skipped) y audits npm de ambos componentes activos en verde.
Evidencia saneada en `docs/evidencia/2026-12-09-carbon-security-audit.json`.
Sin commit, push, PR, merge ni deploy; el CI remoto del arreglo y la
publicación de PR #8 siguen pendientes de la revisión de Codex.

#### H-059 — `laravel/framework` 12.74.0 y `guzzlehttp/guzzle` 7.16.1 con 14 advisories
```
Severidad:   🟡 medio · Categoría: seguridad / supply chain
Ubicación:   pallet-backend/composer.lock (`laravel/framework` v12.74.0;
             `guzzlehttp/guzzle` 7.16.1 transitivo; `nesbot/carbon` ya en
             3.15.2 y fuera de los avisos)
Referencia:  `DO-SUPPLY`, `SEC-SUPPLY`, `QA-SEC`
Origen:      gate `ci` de PR #10 sobre `4a43573` (run 48613763370, job
             149392887410; evidencia externa reportada por Codex el
             2026-12-10, captura saneada
             `docs/evidencia/2026-12-10-pr10-publicacion-codex.json`);
             reproducido localmente con `composer audit --locked`
```
**Qué está pasando:** `composer audit` reportó 14 advisories sobre 2 paquetes:
9 medias sobre `laravel/framework` v12.74.0 y 5 sobre `guzzlehttp/guzzle`
7.16.1 (2 medias, 3 bajas). Las de Laravel se agrupan en tres tandas de
parche: 12.75.0 (tres advisories de la regla `distinct`: bypass con claves
UTF-8 inválidas, DoS y bypass con claves vacías), 12.76.0 (cinco: dos de
`X-Forwarded-Prefix` vía proxies confiables, una de agotamiento de memoria
en mensajes de validación, una de inyección HTML en tags `@vite` y un open
redirect en `enforceSameOrigin()`) y 12.77.0 (inyección de operador en la
forma de dos argumentos de `whereRelation()`/`wherePivot()`/`whereNot()`,
GHSA-4829-mfp9-g3rr). Las de Guzzle cubren parseo de headers/host/fragmentos
y credenciales de proxy, con parches entre 7.16.3 y 7.17.4.
**Impacto:** el paso `composer audit` del job `ci` quedó en rojo sobre el HEAD
de PR #10 y bloqueó el gate; los npm audits posteriores quedaron omitidos.
Evaluación de alcanzabilidad por lectura (sin afirmar explotación ni
exposición productiva): `whereRelation`/`wherePivot`/`whereNot` no se usan
en `app/`; los advisories de `X-Forwarded-Prefix` exigen proxies confiables
y el checkout examinado no configura `trustProxies()` ni `trustedproxy`.
Con esos valores y sin activarse la detección automática de Laravel
Cloud/Forge/Vapor, no se confiaría en esos headers. No se inspeccionaron
la configuración efectiva ni el entorno de Render: la lectura local no
acredita ausencia de exposición productiva. `redirect()`/
`RedirectResponse` no se usa en rutas ni controladores; la regla `distinct`
sí se usa en `StorePalletBaseRequest` y `MigratePalletBaseRequest` sobre
`items.*.order_item_id` (entrada autenticada); Guzzle se alcanza vía Laravel
HTTP client (URLs fijas de Telegram) y aws-sdk-php (R2), sin proxy
configurado en código y sin verificación de variables de entorno productivas.
Riesgo de presencia en la cadena de suministro: se actualiza porque existe
versión compatible, como exige `DO-SUPPLY`.
**Estado:** ✅ corregido y verificado localmente sobre la base `4a43573`,
rama `codex/carbon-security-fix`, con cambios sin commit al cierre del
bloque. `composer update laravel/framework "guzzlehttp/guzzle:7.17.4"
guzzlehttp/promises guzzlehttp/psr7` aplicó el cambio mínimo —0 installs,
4 updates, 0 removals, `composer.json` intacto— a `laravel/framework`
v12.77.0, `guzzlehttp/guzzle` 7.17.4, `guzzlehttp/promises` 2.6.2 y
`guzzlehttp/psr7` 2.13.7 (éstos dos forzados por los requires de Guzzle);
`nesbot/carbon` se conserva en 3.15.2. `composer audit` y
`composer audit --locked` reportan 0 advisories; instalación limpia desde
lock en entorno aislado OK; Pint `--test`, PHPStan, suite backend completa
(494 passed/2 skipped) y audits npm de ambos componentes activos en verde.
El backport de GHSA-4829 a 12.77.0 quedó verificado en el advisory, el
release notes y Packagist (no se asumió ni se saltó a Laravel 13). Evidencia
saneada en `docs/evidencia/2026-12-10-laravel-guzzle-security-audit.json`.
Sin commit, push, PR, merge ni deploy; el CI remoto del arreglo y la
publicación en PR #10 siguen pendientes de la revisión de Codex.

#### H-060 — `POST /customers` con `name` duplicado devuelve `500` por falta de regla `unique`
```
Severidad:   🟡 medio · Categoría: calidad / contrato de error
Ubicación:   pallet-backend/app/Http/Requests/StoreCustomerRequest.php
             (`name` sin `unique:customers,name`); la constraint
             `UNIQUE` existe en `database/migrations/0002_create_customers_table.php`
Referencia:  `BE-VALID`, `BE-ERR`, `SEC-INPUT`, `QA-CONTRACT`
Origen:      caracterización de H-020 (bloque `h020-customer-validation`,
             2026-12-10, rama histórica `codex/h020-customer-validation`; actual `refactor/h020-customer-validation`)
```
**Qué está pasando:** la validación de `store` exige `required|string|max:255`
sobre `name` pero no `unique`, mientras la columna `customers.name` es `UNIQUE`
a nivel de tabla. Un alta con un `name` ya existente pasa la validación, llega
a `Customer::create()` y la constraint aborta con `QueryException`: el handler
global responde `500` con `{"message":"Ocurrió un error inesperado.",
"error_id":"<uuid>"}` y header `X-Error-Id`. `quit` sí tiene regla `unique` y
responde `422` `validation.unique` — el mismo caso en `name` no.
**Por qué importa:** entrada de usuario válida según el contrato produce un
error interno genérico en vez de un `422` de validación; el cliente no puede
distinguir "nombre repetido" de una falla del servidor. En el caso probado, la constraint impidió crear una fila duplicada; el
contrato de error es el equivocado (misma familia de criterio que H-021/H-050).
**Evidencia:** `CustomerStoreContractTest::store_name_duplicado_choca_con_unique_de_base`
caracteriza el comportamiento vigente (500 + `error_id` + header, sin fila
nueva) en SQLite. PostgreSQL no fue ejecutado localmente; el gate remoto
postgres-concurrency no sustituye ejecutar estos 14 tests de contrato en ese motor.
**Estado:** 🔲 abierto. Detectado durante la extracción a Form Request de
H-020; **no se corrigió en ese bloque** por consigna de preservar el contrato
observable. Corregirlo (agregar `unique:customers,name`) cambia el contrato:
`500` → `422` `validation.unique`, y exige revisar si el frontend maneja el
caso. Requiere decisión propia.

#### H-061 — `league/commonmark` 2.10.4 con tres advisories de denegación de servicio
```
Severidad:   🟡 medio · Categoría: seguridad / supply chain
Ubicación:   pallet-backend/composer.lock (`league/commonmark` 2.10.4,
             transitivo de laravel/framework v12.77.0, que requiere ^2.8.1)
Referencia:  `DO-SUPPLY`, `SEC-SUPPLY`, `QA-SEC`
Origen:      estado comprobado por Codex en el prompt del bloque
             `commonmark-security-fix` (2026-12-11) sobre la base
             `6e2c126`; reproducido localmente con `composer audit
             --locked`
```
**Qué está pasando:** `composer audit --locked` reportó 3 advisories sobre
`league/commonmark` 2.10.4: GHSA-jj45-w5cj-2hc8 / PKSA-2bmm-q557-5vc9
(media; expresiones regulares ineficientes con DoS especialmente con PCRE
JIT deshabilitado, afectadas `<=2.10.8`, parche 2.10.9), GHSA-h4px-59g8-q37c
/ PKSA-m1cp-gj4q-vmzp (baja; `max_delimiters_per_line` subcontaba rachas
largas de delimitadores, afectadas `>=2.6.0,<2.10.8`, parche 2.10.8) y
GHSA-8q9g-2c37-97xp / PKSA-r8hh-2rbv-9n38 (media; backtracking excesivo en
`AttributesExtension`, afectadas `>=2.0.0,<2.10.8`, parche 2.10.8). Las tres
están verificadas en las páginas oficiales de GitHub Security Advisories;
la más restrictiva (GHSA-jj45-w5cj-2hc8) declara parche en 2.10.9.
**Impacto:** las tres son de disponibilidad (complejidad algorítmica sobre
Markdown no confiable); GHSA-8q9g-2c37-97xp exige además la extensión
opt-in `AttributesExtension`, que ningún código propio ni configuración de
Laravel registra. Evaluación de alcanzabilidad por lectura (sin afirmar
explotación ni exposición productiva): `composer why` muestra que sólo
`laravel/framework` requiere la librería; en Illuminate sus únicos
consumidores son `Str::markdown()`/`Stringable::markdown()` y
`Illuminate\Mail\Markdown` (correos/notificaciones markdown). No hay
llamadas `Str::markdown()`, `->markdown()`, `->notify()`, `Notification::`
ni `Mail::` en `app/`; no existen `app/Notifications` ni `app/Mail`; el
trait `Notifiable` de `User` no es invocado; `MAIL_MAILER=log` y
`resources/views` sólo contiene `welcome.blade.php`. Los `parse_mode`
`Markdown` de Telegram/WhatsApp son marcado de la Bot API interpretado del
lado del proveedor, no de esta librería. Riesgo de presencia en la cadena
de suministro: se actualiza porque existe versión compatible, como exige
`DO-SUPPLY`.
**Estado:** ✅ corregido y verificado localmente sobre la base `6e2c126`,
rama `codex/commonmark-security-fix`, con cambios sin commit al cierre del
bloque. `composer update "league/commonmark:2.10.9"` aplicó el cambio
mínimo —0 installs, 1 update, 0 removals, `composer.json` intacto— a
2.10.9 (`ab5ff8c8`); `composer audit` y `composer audit --locked` reportan
0 advisories; instalación limpia desde lock en directorio aislado OK;
Pint `--test`, PHPStan, suite backend completa (494 passed/2 skipped) y
audits npm de ambos componentes activos en verde. En Packagist existen
2.10.10–2.10.12, fuera del cambio mínimo indicado; ninguna advisory
publicada afecta a 2.10.9. Evidencia saneada en
`docs/evidencia/2026-12-11-commonmark-security-audit.json`.
Sin commit, push, PR, merge ni deploy; el CI remoto del arreglo sigue
pendiente de la revisión de Codex.
**Actualización de Codex 2026-12-11:** publicado en `7417df5` e integrado
mediante PR #12 (`1d19593`); cuatro checks y probe 8/8 verificados sobre
el SHA de merge. Captura externa saneada en
`docs/evidencia/2026-12-11-pr12-integracion-codex.json`. Sin deploy.

#### H-062 — Drawer móvil fuera de pantalla permanece en el orden de Tab
```
Severidad:   🟡 medio · Categoría: calidad / accesibilidad
Ubicación:   pallet-frontend/src/ui/SidebarLayout.jsx (`aside` con
             `-translate-x-full` por debajo de `lg` sin `visibility:hidden`
             ni `inert` mientras está cerrado)
Referencia:  `FE-A11Y`, `FE-UI`, `QA-A11Y`
Origen:      revisión UI/accesibilidad del estado H-056 (2026-12-11,
             harness CDP loopback, informe externo `h056-ui-review`);
             preexistente al diff del PR #13
```
**Qué está pasando:** en viewport <`lg` el `<aside>` queda trasladado fuera
de pantalla (`-translate-x-full`) pero sigue renderizado y enfocable: las
primeras ~10 paradas de Tab («Cerrar menú», los 8 enlaces del nav y el
toggle de tema del sidebar) caen sobre controles con `rect.right <= 0`,
antes de alcanzar los controles visibles («Abrir menú», «Modo oscuro» del
header y el contenido). Afecta a toda ruta autenticada en móvil, no sólo
al estado recuperable de H-056.
**Impacto:** el usuario de teclado móvil debe atravesar ~10 paradas de Tab
con foco invisible antes de llegar a la acción principal; el foco no es visible
(WCAG 2.4.3 Focus Order y 2.4.7 Focus Visible). No bloquea la tarea pero
degrada la navegación por teclado en móvil.
**Estado:** 🔲 abierto — hallazgo preexistente registrado durante la
revisión UI de H-056; fuera del diff de ese PR y sin corrección en él.
Corrección acotada propuesta: `max-lg:invisible` (o `inert` +
`aria-hidden`) en el `aside` cerrado en móvil para excluirlo del tab
order; pendiente de bloque separado.

---

## 3. RESUMEN POR CATEGORÍA

| Categoría | 🔴 | 🟠 | 🟡 | ⚪ | Total |
|---|---|---|---|---|---|
| Seguridad | 1 | 3 | 9 | 0 | 13 |
| Integridad de datos | 7 | 6 | 4 | 2 | 19 |
| Performance | 0 | 0 | 1 | 0 | 1 |
| Calidad | 0 | 3 | 14 | 8 | 25 |
| **Total** | **8** | **12** | **28** | **10** | **58** |

*(H-043 y H-044 provienen de la auditoría posterior sobre `127b828`; H-045 y H-046, de la rebanada de finalización; H-048, de la auditoría de `pallet:archive`; H-051, de la rebanada PWA; H-053 a H-056, del relevamiento acotado de fallos y recuperación del 2026-12-09 sobre `04d442e`; H-057, del saneamiento acotado de logs de Telegram del mismo día sobre `2f8259d`; H-058, del gate de seguridad de PR #8 del mismo día sobre `bd43c901`; H-059, del gate de seguridad de PR #10 del 2026-12-10 sobre `4a43573`; H-061, del bloque `commonmark-security-fix` del 2026-12-11 sobre `6e2c126`; H-062, de la revisión UI/accesibilidad de H-056 del mismo día sobre `b32247a` (PR #13). H-060 proviene de la caracterización de clientes del 2026-12-10, integrada localmente sobre `c6e33c4` el 2026-12-11; permanece abierto.)*

*(algunos hallazgos tocan más de una categoría; se contaron en la categoría dominante — p. ej. H-019 es fuga de información pero se cuenta como seguridad, H-030/H-032 son de Docker/git pero también seguridad)*

---

## 4. BASELINE DE PERFORMANCE

| Endpoint | p50 | p95 | Queries | Fecha |
|---|---|---|---|---|
| `GET /api/v1/pending-items?status=pending&per_page=25` (120 registros, SQLite local) | 5,76 ms | 6,63 ms | 6 | 2026-10-29 |
| _(pendiente — correr `benchmarks/k6-hot-endpoints.js`)_ | | | | |

**Cómo se mide:** ver `benchmarks/README.md`.

---

## Consolidación documental 2026-12-07 — D-034

Se corrigen instrucciones desactualizadas y la espera histórica del primer run de
H-031. Runner Vitest existe (D-023); RESET_ON_STARTUP fue retirado del candidato
(D-011), mientras el código desplegado viejo conserva otro alcance. No se realizó
una nueva auditoría funcional/productiva ni se reabrieron hallazgos cerrados.
H-029: env/bucket productivos aportados por el usuario son evidencia favorable,
no prueba de persistencia ante redeploy; sigue abierto en ese alcance. H-038
sigue requiriendo la decisión sobre Nixpacks aunque Docker esté confirmado.
Evidencia y límites: EJECUCION y docs/bloques/2026-12-07-contexto-continuidad.json.
