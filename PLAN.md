# 🗺️ PLAN — Pallet Control

> **Qué es esto:** el backlog vivo. Qué falta, en qué orden, y en qué estado está cada cosa.
> **Se actualiza:** en cada sesión de trabajo. Es lo primero que lee la IA para saber dónde estamos.
> **Referencia a teoría:** con `§`, nunca copiando texto de las biblias. El detalle de cada hallazgo vive en `AUDITORIA.md` (`H-XXX`) — acá solo se prioriza y se ordena el trabajo.

**Última actualización:** 2026-12-04
**Rama integradora:** `modernizacion/base`
**Entrada obligatoria:** `ROUTER.md`
**Trabajo actual:** subidas con compensación (`D-017`) y borrados de fotos/tickets/pallets/bases con intención durable, job post-commit y barrido supervisado (`D-018`); `H-011`/`H-017` resueltos para los flujos auditados. Colas y limpieza operables con estado, alerta por antigüedad y fallos terminales auditados (`D-019`). Invariante agregada asignado ≤ pedido protegida en base para todo escritor (`H-006`, `D-020`). Atribución de creación de pallets y diagnóstico del índice de auditoría (`H-014`/`H-016`, `D-021`). Contrato único de validación de subidas de fotos (`H-020` parcial, `D-022`). Runner de tests frontend con Vitest/jsdom/Testing Library integrado a CI (`D-023`). Flujos críticos frontend caracterizados; polling OCR acotado, cache privada limpiada al cerrar sesión y 401 de login corregido (`D-024`). Conflictos de estado restantes normalizados a `409` (`H-023`/`H-027`, `D-025`). Auditoría posterior: un `401` autenticado cierra la sesión completa desde `AuthProvider` (`H-043`, revisión de `D-024`) y el import ya no elimina ítems ausentes con asignaciones (`H-044`, revisión de `D-020`). Finalizar y reabrir tienen una autoridad transaccional única con locks ordenados, re-evaluación y efectos post-commit (`H-045`, `D-026`); el `PATCH` de estado sin reglas se cerró (`H-046`, `D-031`). Pedidos y pallets `done` son inmutables para todo escritor directo e indirecto hasta la reapertura auditada; se agregó `POST /orders/{order}/reopen` y `DomainConflictException` para conflictos dentro de subidas (`H-046`, `D-031`). Ciclo de vida completo de las intenciones de borrado: reclamo por lease, intentos sin pérdidas, retención de 30 días y purga manual auditada con dry-run (`H-047`, `D-027`). `pallet:archive` ya no está programado y pasó a ser un inventario de sólo lectura; su borrado queda bloqueado por `GAP-RETENTION` (`H-048`, `D-028`). Validación de pendientes migrada a Form Requests sin cambio de contrato (`H-020` parcial); la caracterización reveló `H-049` y `H-050`. `H-029` tiene evidencia favorable en staging, pero producción sigue pendiente; `H-038` permanece abierto hasta resolver formalmente la vigencia de Nixpacks. Baseline transversal de los 5 endpoints calientes guardado sin N+1 medible (`benchmarks/results/2026-11-02-backend-baseline.md`); hot path recomendado: `GET /api/v1/orders`. `H-050` quedó **parcial** tras la auditoría de bindings del 2026-11-05: reglas `exists` tipadas con `bail`+`integer` y bindings de `{pendingItem}`, `{user}` y `{missingItemRequest}` corregidos con el trait común `RejectsInvalidIntegerRouteBindings` (`D-033`, familia admin en `hardening/admin-bigint-route-bindings`); las familias order/pallet, ticket/photo, pallet-base y las 5 resoluciones manuales `{base}`/`{photo}` de fotos y anotaciones también quedaron corregidas con el mismo trait (`hardening/*-bigint-route-bindings`, `hardening/manual-photo-bigint-parameters`). Quedan 2 bindings implícitos (`{customer}`, `{item}`) y el `{id}` int de admin storage (`TypeError` en ambos motores); corrección por familias en `AUDITORIA.md` (bajo `H-020`). Hallazgo nuevo `H-052`: rutas de verificación de email hacia métodos inexistentes. Las solicitudes de faltantes migraron sus tres operaciones a Form Requests conservando la precedencia `404` del token público y la atomicidad de la revisión (`H-020` parcial). `OrderController::attachPallet` migró a `AttachPalletToOrderRequest` con `bail`+`integer`+`exists` y sin cambio de contrato observable (`H-020`/`H-050` parciales). La PWA ya no persiste respuestas autenticadas ni evidencia en caches reutilizables entre sesiones: `runtimeCaching` retirado y purga de caches legacy por nombre en arranque, logout, `401` y cambio de sesión (`H-051`, `D-030`); `GAP-OFFLINE` sigue abierto y no hay fallback offline de datos de negocio. Los 8 advisories Symfony publicados el 2026-11-04 quedaron parchados con actualización mínima del lockfile (`7.4.23`/`8.1.11`, sin ignores; `H-042`, detalle y alcanzabilidad en `AUDITORIA.md`). `H-050` quedó cerrado con el `{id}` de admin storage bajo `normalizeRouteId` (`hardening/admin-storage-id-validation`). `H-052` quedó cerrado retirando las rutas muertas de verificación de email junto con su andamiaje (`hardening/remove-dead-email-verification`); `H-004` se cerró como duplicado.

**Consolidación operativa 2026-12-03:** migración `e9af8ab`→`9a1dbd9`, backup/restauración PostgreSQL, recuperación de migración parcial, objetos R2 y recuperación conjunta PostgreSQL+R2 quedaron acreditados con fixtures en laboratorios PostgreSQL 17.x; el ensayo conjunto autoritativo `20261203T015349Z-fe9ccbf7` usó escrituras congeladas. En staging real `pallet-control-staging` sobre SHA `9a1dbd9`, PostgreSQL 18.7/TLS 1.3, el worker procesó la intención 2/job 6 y el barrido supervisado recuperó la intención 3 sin job (`wbswp-20261203T1724Z-k7m2`). Esto aporta evidencia favorable a `H-029`, pero no cierra recuperación productiva ni la decisión `H-038`; detalles y rutas de evidencia en `EJECUCION.md`. El paquete de diagnóstico de migración (`pallet-backend/database/preflight/`) quedó además acreditado en PostgreSQL 18.7 con datos ficticios (16 escenarios; no es recuperación integral ni diagnóstico sobre datos reales).

**Diagnóstico productivo y runbook (2026-12-04):** el paquete se ejecutó por primera vez sobre datos reales — sólo lectura, Neon `pallet_control`/`production`/`neondb`, PostgreSQL `17.12 (82f091e)`, identidad verificada campo a campo (`host` = `inet_server_addr()` del proxy, distinto del hostname de conexión) — con resultado `datos/esquema/global=LIMPIO`, exit 0 (informe y SHA256 en `EJECUCION.md`). Es un snapshot puntual con la aplicación activa y comprobación nominal de catálogo: no acredita recuperación productiva ni autoriza migrar. Se agregó `RUNBOOK-MIGRACION-PRODUCCION.md` con el procedimiento concreto de ventana (identificación del SHA, orden de los PR apilados, backup, coordinación de escritores, preflight final + migración + verificación, transición D-006 y parada/recuperación por punto) y la lista de decisiones que requieren respuesta antes de autorizarla.

**Fase Fundacional:** ✅ cerrada — cinco biblias normativas, gobierno, router estable, dominio y producto. Auditoría: `AUDITORIA-BIBLIAS.md`.

---

## 📍 ESTADO GENERAL

```
Fase 0 — Reconocimiento        ✅ hecho   (AUDITORIA.md — 42 hallazgos, H-001 a H-041 + H-006b; H-042 a H-044 agregados después)
Fase 1 — Red de seguridad      ✅ hecho (gates activos y caracterización completos)
Fase Fundacional — Normativa  ✅ cinco autoridades y router por IDs estables
Fase 2 — Rebanadas verticales  ✅ 7 de 7 cerradas
Fase 3 — Dominio específico    🔲
Fase 4 — Performance           🟡 (H-040 medido y cerrado; baseline transversal guardado 2026-11-02 — sin N+1 medible; hot path siguiente: GET /orders)
Fase 5 — Infraestructura       🔲
Fase 6 — Presentación          🔲
```

---

## 🔥 PRIORIDAD INMEDIATA

_(Estos 3 primero, antes que cualquier rebanada. Los dos primeros no son código — son 5 minutos en el dashboard de Render.)_

1. **Reset productivo seguro** — ✅ `RESET_ON_STARTUP` ya no tiene efecto; sólo existe comando manual confirmado y probado. `H-028`, `H-037`, `D-011`.
2. **`FILESYSTEM_DISK=r2` verificado en staging; producción pendiente** — staging mostró `FILESYSTEM_DISK=r2`/`R2_BUCKET=pallet-control-staging` y borró fixtures por el runtime real. Confirmar el mismo alcance en producción antes de declarar persistencia acreditada. `H-029`.
3. **Normalizar errores y evitar fugas internas** — ✅ cerrado en `ce48ca3`; contrato `D-008`, handler global y 5xx correlacionables. `H-018`, `H-019`, `H-024`.

---

## 🎯 PRÓXIMO PASO OPERATIVO

**Ejecutar el preflight final y la ventana de migración según `RUNBOOK-MIGRACION-PRODUCCION.md`**, previa autorización expresa por fase. El diagnóstico de sólo lectura ya se ejecutó sobre producción el 2026-12-04 (`global=LIMPIO`; snapshot puntual, no autorización): lo que falta es responder las decisiones del runbook §8 — SHA/ref de release e integración de los PR apilados, RPO/RTO y retención, autorización de ventana y comunicación, estrategia de escritores, tipo de backup, migración manual vs. entrypoint, reenvío de enlaces D-006 y criterio go/no-go sobre `HALLAZGOS` — y re-correr `preflight.sql` dentro de la ventana. El paquete `pallet-backend/database/preflight/` está acreditado con datos ficticios en PostgreSQL 17.12 y 18.7 y ya produjo un diagnóstico real `LIMPIO`; `LIMPIO` nunca autoriza migrar por sí solo. La revisión pre-aceptación endureció el paquete: identidad verificada contra parámetros `-v esperado_*` antes de cualquier consulta de negocio, esquema fijado por `search_path`, completitud de historial (31 migraciones históricas sin faltantes, duplicados ni desconocidas, más las 11 tablas que las candidatas tocan), `bloquea` calculado desde `ocurrencias`, resultado global separado en tres ámbitos (`datos`/`esquema`/`global`, cada uno `LIMPIO`/`HALLAZGOS`; el global nunca es `LIMPIO` con migraciones `parcial_o_inconsistente` —incluidos triggers inactivos— ni datos en infracción), envoltorio `run-preflight.sh` que propaga el código de salida real, y estados `NO_EVALUABLE`/`DETENIDO` con exit ≠ 0. Antes de cualquier ejecución productiva deben quedar definidos y autorizados por separado:

- versión objetivo de PostgreSQL y recuperación representativa;
- backups automatizados fuera del fallo principal y custodia/rotación de claves;
- RPO/RTO y responsables;
- coordinación de tráfico, cola y limpieza durante la ventana;
- transición de enlaces antiguos por código a tokens según `D-006`.

---

## 🧭 CÓMO SE PRIORIZÓ

Orden pedido: **riesgo de seguridad > corrupción/pérdida de datos > performance > calidad.**
Dentro de cada categoría, por severidad (`AUDITORIA.md` §3). El detalle de "qué está pasando" y "por qué importa" de cada `H-XXX` está en `AUDITORIA.md` — acá solo esfuerzo, impacto y si se puede automatizar.

**Esfuerzo:** 🟢 bajo (<1h, mecánico) · 🟡 medio (horas, requiere diseño/tests) · 🔴 alto (multi-día, toca varios archivos o cambia comportamiento).
**Automatizable:** ✅ sí (tooling/migración/CI, sin juicio de negocio) · 🟡 parcial (tooling detecta o hace el 80%, un humano decide/cierra el 20%) · ❌ no (requiere diseño y código a mano).

### 🔴 Seguridad

| ID | Hallazgo | Esfuerzo | Impacto | Automatizable |
|---|---|---|---|---|
| H-001 | IDOR/enumeración en `GET /public/orders/{code}` | 🟡 medio | Alto | ❌ no (resuelto mediante decisión D-006) |
| H-019 | `$e->getMessage()` filtrado al cliente en 4 controladores — ✅ resuelto | 🟢 bajo | Medio | 🟡 parcial |
| H-030 | Contenedor corre como root — ✅ resuelto | 🟢 bajo | Alto | ✅ sí |
| H-032 | `pallet-frontend/.env` trackeado en git — ✅ resuelto | 🟢 bajo | Medio | ✅ sí |
| H-002 | Webhook Telegram falla abierto sin secret | 🟢 bajo | Medio | ✅ sí |
| H-003 | Desactivar usuario no revoca tokens | 🟡 medio | Medio | ❌ no |
| H-025 | `APP_DEBUG` sin safeguard en el deploy — ✅ resuelto | 🟢 bajo | Medio | ✅ sí |
| H-004 | Rutas de verificación de email rotas — ✅ resuelto como duplicado de H-052 | 🟢 bajo | Bajo | ✅ sí |
| H-043 | `401` autenticado dejaba el usuario en memoria — ✅ resuelto (revisión D-024) | 🟢 bajo | Medio | ❌ no |
| H-051 | Service worker persistía API autenticada y evidencia entre sesiones — ✅ resuelto (D-030) | 🟡 medio | Alto | ✅ sí (`verify-sw.mjs` en CI) |

### 🔴 Integridad / pérdida de datos

| ID | Hallazgo | Esfuerzo | Impacto | Automatizable |
|---|---|---|---|---|
| H-028 | `RESET_ON_STARTUP` puede borrar toda la DB — ✅ resuelto estructuralmente | 🟢 bajo (verificar) / 🟡 medio (rediseñar el safeguard) | **Altísimo** | ✅ verificación / ❌ rediseño |
| H-029 | Fotos sin persistencia garantizada en redeploy — 🟡 evidencia favorable en staging (`FILESYSTEM_DISK=r2`, worker/barrido reales sobre R2); pendiente producción | 🟢 bajo (verificar) / 🟡 medio (warning en boot) | **Altísimo** | 🟡 parcial |
| H-005 | Race condition en `createBase`/`updateBase` | 🔴 alto | Alto | ❌ no |
| H-006 | Sin CHECK constraint "asignado ≤ pedido" — ✅ resuelto (D-020) | 🟡 medio | Alto | 🟡 parcial |
| H-006b | `adjustItem` sin techo de validación | 🟡 medio | Alto | ❌ no |
| H-007 | `migrate` lee stock antes de abrir la transacción | 🟡 medio | Alto | ❌ no |
| H-008 | Race duplicando EAN en `order_items` | 🟡 medio | Alto | ✅ sí |
| H-009 | Cero soft deletes en todo el esquema | 🔴 alto | Alto | 🟡 parcial |
| H-010 | Reducir `qty` sin validar lo ya asignado | 🟡 medio | Medio | ✅ sí |
| H-044 | Import eliminaba ítems ausentes con asignaciones — ✅ resuelto (revisión D-020) | 🟡 medio | Alto | ❌ no |
| H-045 | Finalizar/reabrir sin transacción ni lock — ✅ resuelto (D-026) | 🟡 medio | Alto | ❌ no |
| H-046 | `PATCH` de pallet/pedido escribe `status` sin reglas — ✅ resuelto (D-031) | 🟡 medio | Medio | ❌ no |
| H-047 | Intenciones de borrado sin retención ni exclusión entre procesos — ✅ resuelto (D-027) | 🟡 medio | Medio | ❌ no |
| H-048 | `pallet:archive` borraba storage antes que la base y purgaba audit logs — 🟡 contenido (D-028); borrado bloqueado por `GAP-RETENTION` | 🟡 medio | Alto | ❌ no (requiere política de negocio) |
| H-011 | Escrituras multi-tabla sin transacción — ✅ resuelto en flujos auditados (D-015 a D-018) | 🟡 medio | Medio | 🟡 parcial |
| H-012 | FKs sin índice (Postgres) — ✅ resuelto | 🟢 bajo | Medio | ✅ sí |
| H-013 | `activity_logs.pallet_id` no es FK real — ✅ resuelto | 🟢 bajo | Bajo | ✅ sí |
| H-015 | Sin CHECK constraints generales — ✅ resuelto para reglas por fila auditadas | 🟡 medio | Bajo | 🟡 parcial |
| H-017 | `ActivityLogger::log()` no atómico — ✅ resuelto en flujos auditados | 🟢 bajo | Bajo | ✅ sí (efecto colateral de H-011) |

### 🟡 Performance

| ID | Hallazgo | Esfuerzo | Impacto | Automatizable |
|---|---|---|---|---|
| H-040 | `PendingItemController::index` sin paginación — ✅ resuelto | 🟢 bajo | Medio | ✅ sí |
| — | Baseline de los 5 endpoints candidatos a N+1 — ✅ medido (PHPUnit, dataset fijo; `benchmarks/results/2026-11-02-backend-baseline.md`); k6 sigue pendiente para concurrencia real | 🟢 bajo | — (es medición, no fix) | ✅ sí |

### ⚪ Calidad

| ID | Hallazgo | Esfuerzo | Impacto | Automatizable |
|---|---|---|---|---|
| H-039 | Prácticamente sin tests | 🔴 alto | Alto | 🟡 parcial (scaffolding sí, tests de negocio no) |
| H-018 | Sin handler global de excepciones — ✅ resuelto | 🟡 medio | Medio | ❌ no |
| H-031 | Sin CI de ningún tipo | 🟢 bajo | Alto | ✅ sí |
| H-020 | Controladores validan inline — 🟡 parcial: fotos (D-022), pendientes, solicitudes de faltantes y `attachPallet` migrados; quedan 12 con inventario en `AUDITORIA.md` | 🔴 alto (por familias) | Bajo | 🟡 parcial |
| H-049 | Mensajes de validación devueltos como claves sin traducir (`validation.required`) | 🟢 bajo | Bajo | ❌ no (requiere decisión de texto) |
| H-050 | Id no tipado en regla `exists` o route binding sobre `bigint` produce `500` en PostgreSQL — ✅ resuelto: `exists` y los bindings `{pendingItem}`/`{user}`/`{missingItemRequest}`/`{order}`/`{pallet}`/`{ticket}`/`{photo}` de tickets/`{base}` de PalletBaseController/`{customer}`/`{item}` corregidos con el trait `RejectsInvalidIntegerRouteBindings` (`D-033`, 56 rutas con binding implícito), las 5 resoluciones manuales `{base}`/`{photo}` de fotos y anotaciones con la API pública del mismo trait y el `{id}` escalar de admin storage con `normalizeRouteId` dentro de la acción. Matriz y plan por familias en `AUDITORIA.md`; la uniformación `bail`/`exists` restante sigue bajo H-020 | 🟡 medio | Medio | ✅ sí |
| H-052 | Rutas de verificación de email (`/auth/verify/{id}`, `/auth/email/resend`) apuntaban a métodos inexistentes → `500` — ✅ resuelto: rutas, mailable, plantilla, `MustVerifyEmail` y ramas frontend retirados (la verificación ya se había eliminado en `b1b9c17`); el alta conserva su comportamiento efectivo (`email_verified_at` NULL); ambas rutas → `404` | 🟢 bajo | Bajo | ✅ sí |
| H-021 / H-022 / H-023 / H-027 | Códigos HTTP inconsistentes (401/403/409 vs 422/400) — ✅ resueltos (R-07, D-025) | 🟢 bajo c/u | Bajo | 🟡 parcial (CI puede flaggear, no decidir) |
| H-024 | Formato de error no estandarizado — ✅ resuelto | 🟡 medio (depende de H-018) | Bajo | ❌ no |
| H-041 | Larastan/PHPStan no instalado | 🟢 bajo | Medio | ✅ sí |
| H-033 / H-034 / H-035 / H-036 | Docker: Composer, contexto, digests y healthcheck — ✅ resueltos | 🟢 bajo c/u | Bajo | ✅ sí |
| H-014 / H-016 / H-026 / H-037 / H-038 | Varios ⚪ (columna muerta, índice duplicado, etc.) — H-014/H-016 ✅ cerrados (D-021), H-004 ✅ cerrado como duplicado de H-052 | 🟢 bajo c/u | Bajo | ✅ sí (salvo H-038, es decisión) |

---

## 📦 REBANADAS VERTICALES

> Protocolo de 8 puntos por endpoint, gobernado por `ROUTER.md` y `QA-GATE`. Un endpoint no se cierra hasta tener los 8 en verde.
> **Orden: empezando por los endpoints de escritura de stock** (la tabla real de stock es `pallet_base_order_items`, no un endpoint "movimientos" — este proyecto no tiene ese endpoint genérico, tiene estos 6).

### R-01 · `PATCH /pallets/{pallet}/bases/{base}/adjust-item`
```
✅ 1. Auth                  → auth:sanctum + has.role; 401 acreditado
✅ 2. Validación            → pertenencia y techo global dentro de la transacción
✅ 3. Negocio (tx + lock)   → lockForUpdate sobre order_items + locks pivot ordenados
🟡 4. Datos                 → invariante agregada protegida por lock; defensa DB transversal sigue en H-006
✅ 5. Respuesta (HTTP)      → conflicto de estado devuelve 409 con available/requested
✅ 6. Audit log             → misma transacción; rollback forzado acreditado
✅ 7. Tests                 → SQLite verde y concurrencia PostgreSQL verde en Actions run `40826632779`
✅ 8. Medición              → 9 queries constantes con 20 bases; `benchmarks/results/2026-10-29-r01-adjust-item.md`
```
**Estado:** ✅ cerrada. CI general y PostgreSQL concurrente verdes en Actions run `40827127268` sobre `78786b1`.
**Por qué primero:** es el endpoint con el gap más simple de cerrar (una sola escritura, sin la complejidad de `sync()` de los otros) y establece el patrón (lock + transacción + constraint) que R-02 y R-03 van a reusar.
**Hallazgos que resuelve:** H-006b, H-005 (patrón), H-006 (si se agrega constraint acá), H-023, H-017.

---

### R-02 · `POST /pallets/{pallet}/bases` + `PATCH /pallets/{pallet}/bases/{base}` (con items)
```
✅ 1. Auth                  → has.role preservado; ownership base/pallet devuelve 404
✅ 2. Validación            → Form Request rechaza items duplicados; pertenencia y techo se validan bajo lock
✅ 3. Negocio (tx + lock)   → create/update atómicos; order_items y pivots se bloquean en orden D-003
✅ 4. Datos                 → techo global entre pallets protegido; defensa DB transversal sigue en H-006
✅ 5. Respuesta (HTTP)      → conflictos de pertenencia, estado y disponibilidad devuelven 409
✅ 6. Audit log             → confirma dentro de la transacción; rollback forzado acreditado en create/update
✅ 7. Tests                 → 57 tests/135 assertions locales; PostgreSQL concurrente verde
✅ 8. Medición              → 14 queries constantes con 20 bases; `benchmarks/results/2026-10-29-r02-create-base.md`
```
**Nota:** se agrupan los dos endpoints porque comparten `PalletBaseService` — separarlos no reduce el riesgo, la corrección es una sola.
**Estado:** ✅ cerrada en `87d6a4b`; jobs `ci` y `postgres-concurrency` verdes en Actions run `40919324208`.
**Hallazgos que resuelve:** H-005, H-006, H-011 (parcial).

---

### R-03 · `POST /pallets/{pallet}/bases/{base}/migrate`
```
✅ 1. Auth                  → auth:sanctum + has.role; 401 y pertenencia origen acreditados
✅ 2. Validación            → items distintos y coherencia pallet/base destino
✅ 3. Negocio (tx + lock)   → pallets, bases, order_items y pivots bloqueados en orden determinista
✅ 4. Datos                 → débito, crédito y asociación del pedido confirman como una operación
✅ 5. Respuesta (HTTP)      → conflictos de estado, destino y stock devuelven 409
✅ 6. Audit log             → misma transacción; rollback forzado acreditado
✅ 7. Tests                 → 65 tests/165 assertions locales; PostgreSQL concurrente verde
✅ 8. Medición              → 15 queries constantes con 20 bases; `benchmarks/results/2026-10-29-r03-migrate-base.md`
```
**Estado:** ✅ cerrada en `28e6cf6`; jobs `ci` y `postgres-concurrency` verdes en Actions run `40922987827`.
**Hallazgos que resuelve:** H-007.

---

### R-04 · `POST /orders/{order}/items`
```
✅ 1. Auth                  → auth:sanctum + has.role; 401 acreditado
✅ 2. Validación            → `StoreOrderItemRequest`; EAN y últimos cuatro numéricos
✅ 3. Negocio (tx + lock)   → pedido bloqueado; alta y auditoría en una transacción
✅ 4. Datos                 → `UNIQUE(order_id, ean)` reversible y con preflight no destructivo
✅ 5. Respuesta (HTTP)      → duplicado devuelve 409 con el item existente
✅ 6. Audit log             → misma transacción; rollback forzado acreditado
✅ 7. Tests                 → 71 tests/177 assertions; concurrencia PostgreSQL `201/409` acreditada
✅ 8. Medición              → 7 queries constantes con 20 items; `benchmarks/results/2026-10-29-r04-add-order-item.md`
```
**Estado:** ✅ cerrada en `82af27c`; Actions run `40929456582` con `ci` y `postgres-concurrency` verdes. El commit `2ffc4de` agregó reintento acotado solo para fallos operativos de Packagist.
**Hallazgos que resuelve:** H-008, H-020 (parcial, solo este endpoint).

---

### R-05 · `PATCH /order-items/{item}`
```
✅ 1. Auth                  → auth:sanctum + has.role; 401 acreditado
✅ 2. Validación            → límite agregado se evalúa dentro de la transacción
✅ 3. Negocio (tx + lock)   → item y pivots bloqueados; reducción compite con asignaciones
✅ 4. Datos                 → suma global entre todas las bases, sin constraint simple inaplicable
✅ 5. Respuesta (HTTP)      → 409 estable con assigned/requested
✅ 6. Audit log             → misma transacción; rollback forzado acreditado
✅ 7. Tests                 → 75 tests/185 assertions; reducción vs. asignación concurrente acreditada
✅ 8. Medición              → 6 queries constantes con 20 asignaciones; `benchmarks/results/2026-10-29-r05-update-order-item.md`
```
**Estado:** ✅ cerrada en `85daa84`; Actions run `40931851828` con `ci` y `postgres-concurrency` verdes.
**Hallazgos que resuelve:** H-010.

---

### R-06 · `GET /public/orders/{token}`
```
✅ 1. Acceso                → token opaco de 48 caracteres; límites por IP + recurso (`D-006`)
✅ 2. Validación            → sólo 48 caracteres alfanuméricos; código o token inexistente devuelven 404
✅ 3. Negocio               → GET y solicitud de faltantes comparten la misma capacidad
✅ 4. Datos                 → token único, backfill reversible y oculto por defecto
✅ 5. Respuesta (HTTP)      → contrato público no expone el token; abuso devuelve 429 + Retry-After
✅ 6. Audit log             → no se registra cada lectura; se limitan y observan patrones (`D-006`)
✅ 7. Tests                 → 82 tests/226 assertions; token, contrato y rate limit acreditados en CI
✅ 8. Medición              → 6 queries con 20 ítems; `benchmarks/results/2026-10-29-r06-public-order.md`
```
**Estado:** ✅ cerrada en `f344770`; Actions run `40933450650` con `ci` y `postgres-concurrency` verdes.
**Hallazgos que resuelve:** H-001.

---

### R-07 · Auth transversal (login / desactivación / webhook Telegram)
```
✅ 1. Auth                  → 401 genérico; inactivos bloqueados; tokens revocados (`D-007`)
✅ 2. Validación            → identidad inexistente, password e inactivo no son distinguibles
✅ 3. Negocio               → Telegram falla cerrado sin secret y compara de forma segura
✅ 4. Datos                 → desactivación/rol, tokens y auditoría comparten transacción
✅ 5. Respuesta (HTTP)      → login inválido 401; secret inválido 401; config ausente 503
✅ 6. Audit log             → desactivación, reactivación y cambio de rol auditados sin secretos
✅ 7. Tests                 → 90 tests/256 assertions; auth, revocación, rollback y webhook acreditados
✅ 8. Medición              → n/a; operaciones acotadas por usuario
```
**Estado:** ✅ cerrada en `9bd77b7`; Actions run `40965649678` con `ci` y `postgres-concurrency` verdes.
**Hallazgos que resuelve:** H-002, H-003, H-021, H-022.

---

## 🧱 TAREAS TRANSVERSALES

> No son de un endpoint — son la base que hace posible cerrar las rebanadas de arriba sin reabrir todo después.

```
🔥 URGENTE, no-código:
✅ Eliminar RESET_ON_STARTUP del arranque y probar comando manual → H-028, H-037
□ Verificar FILESYSTEM_DISK=r2 en producción               → H-029 (staging ya acreditado)

Antes de tocar código de negocio (Fase 1 — red de seguridad):
✅ GitHub Actions: Pint → PHPStan → tests → composer audit      → H-031, `DO-CI`
✅ Larastan/PHPStan nivel 5 con baseline legacy                 → H-041
□ Branch protection en main                                     → `DO-CI`
✅ Tests de caracterización de los 6 endpoints de stock ANTES   → `QA-LEVELS` (`f114458` + `c44cafd`)
  de tocarlos — congelan el comportamiento actual para detectar
  regresiones durante R-01 a R-05
✅ Remediar H-042 en todos los componentes activos               → PHP/frontend/backend npm: ✅;
  gate de supply chain frontend verde (`npm audit` reportó 0       (`D-029` actualizado; `D-004` no
  vulnerabilidades el 2026-12-03; `whatsapp-bot/` fuera de gates)   reportó bajos en ese audit)
  (`whatsapp-bot/` es legado inactivo y queda fuera de gates/deploy)
□ Handler global de excepciones + respuesta de error estándar   → H-018, H-024
□ Model::preventLazyLoading() en local                          → ✅ HECHO (esta sesión)
□ Debugbar en dev                                                → ✅ HECHO (esta sesión)
□ /benchmarks con script k6 + README                             → ✅ HECHO (esta sesión) —
                                                                     falta CORRER y guardar baseline

Constraints e índices (una migración, bajo riesgo, alto retorno):
✅ Índices en FKs sin cubrir (Postgres)                           → H-012, D-013
✅ activity_logs.pallet_id → FK real + preflight                  → H-013, D-013
□ CHECK constraint / trigger para "asignado ≤ pedido"            → H-006 (decidir enfoque
                                                                     junto con R-01/R-02)

Docker/infra (mecánico, bajo riesgo):
✅ USER no-root en Dockerfile + user= en supervisord.conf         → H-030
✅ Sacar pallet-frontend/.env de git (git rm --cached) + gitignore → H-032
✅ .dockerignore: agregar *.md, tests/, storage/logs/*            → H-034
✅ HEALTHCHECK en Dockerfile                                       → H-036
✅ Pinear versiones de imágenes base a digest                      → H-035
✅ Sacar Composer de la imagen final (stage vendor separado)       → H-033
□ Decidir si nixpacks.toml sigue vigente o se borra                → H-038

Decisiones que necesitan entrada en DECISIONES.md antes de ejecutarse:
□ Soft delete vs. borrado físico en las tablas de movimiento       → H-009, `BE-DATA`
□ Estrategia de locking (lockForUpdate vs. optimista con versión)  → H-005, H-006b, H-007, `BE-TX`
✅ Code público de pedido: token opaco + límites por IP/recurso      → D-006, H-001, `SEC-ABUSE`

Más adelante (Fase 3+):
🟡 Migración de controladores a Form Request (fotos, pendientes y faltantes hechos) → H-020
✅ Códigos HTTP: pasada de consistencia (422→409/403/401 según caso) → H-021,022,023,027 (D-025)
✅ PendingItemController::index con paginación y evidencia             → H-040, D-012
□ Infraestructura futura                                                → `DO-INFRA`, `DO-EDGE`, `DO-RELEASE`
□ Observabilidad y uptime                                               → `DO-OBS`
□ Backups + restauración probada                                       → `DO-DR`
□ README con evidencia de performance                                  → `BE-PERF`, `QA-PERF`
```

## 🧩 GAPS TEÓRICOS FUTUROS

No habilitan implementación hasta completar `BIBLIAS-GOBERNANZA.md §8`:

- `GAP-OFFLINE` — almacenamiento local y sincronización.
- `GAP-DESKTOP` — distribución y actualización Windows.
- `GAP-MOBILE` — clientes móviles y publicación.
- `GAP-TENANCY` — aislamiento SaaS multiempresa.
- `GAP-DEVICE` — identidad y revocación de dispositivos.

### GAP-RETENTION — Retención, archivado y eliminación de datos históricos

**Abierto:** 2026-10-31 · **Origen:** H-048, H-009, `DOMINIO.md` (preguntas abiertas) · **Bloquea:** cualquier borrado, anonimización o archivado de datos de negocio, incluido el modo destructivo de `pallet:archive` (D-028).

**Pregunta:** ¿qué datos históricos se pueden descartar o mover, después de qué hecho de negocio y con qué retención?
- Fotos de ticket (objeto y fila), `ocr_data` y `ocr_log`, tickets vacíos, pedidos finalizados.
- `activity_logs`: ¿se conservan siempre o por clase de evento?
- ¿"Archivar" significa mover a almacenamiento frío o exportar, o significa borrar?
- Hecho que inicia el plazo: hoy no existe una fecha de finalización, y `updated_at` no sirve. ¿Cómo afecta una reapertura?
- Obligaciones legales o comerciales sobre la evidencia documental, tratamiento de las copias de backup y quién autoriza una corrida.

**Riesgo:** borrar evidencia irrecuperable o el audit log, o hacerlo en base a un corte incorrecto. Si no se decide nada, el crecimiento queda sin límite (`DO-DR`).
**Impacto:** sin la respuesta, el modo destructivo no se implementa. El inventario de sólo lectura sirve para dimensionar la decisión.
**Salida esperada:** una decisión de dominio en `DOMINIO.md` con su D-XXX. Una vez aprobada, el rediseño debe cumplir los requisitos mínimos listados en D-028.

---

## 🤖 QUÉ SE AUTOMATIZA CON TOOLING (en vez de arreglar a mano)

| Tooling | Reemplaza arreglo manual de | Estado |
|---|---|---|
| **GitHub Actions** (lint+static+test+audit en cada push) | Revisión manual de "¿esto rompe algo?" en cada PR — atrapa regresiones automáticamente | ✅ implementado; falta validar la ejecución remota (H-031) |
| **Larastan/PHPStan nivel 5 + baseline** | Errores de tipos y nulls sin bloquear por deuda legacy | ✅ implementado (H-041) |
| **Pint** | Estilo de código | ✅ ejecutado por CI en modo `--test` |
| **`composer audit` en CI** | Revisión manual de dependencias PHP vulnerables | ✅ implementado; `npm audit` queda pendiente de definir por componente |
| **Migración de índices** (una sola migración con varios `->index()`) | Arreglar cada FK sin índice una por una | 🔲 mecánico, H-012 |
| **`Model::preventLazyLoading()`** | Revisión manual de cada endpoint buscando N+1 — tira excepción sola en desarrollo | ✅ activo desde esta sesión |
| **Laravel Debugbar** | Contar queries a mano por endpoint | ✅ instalado desde esta sesión |
| **k6 (`benchmarks/`)** | "Me parece que está lento" sin número — da p50/p95/p99 reproducible | ✅ script armado, falta correrlo |
| **CHECK constraint en Postgres** | Repetir la validación "asignado ≤ pedido" en cada controlador nuevo que toque stock — la DB la garantiza una vez, para siempre | 🔲 falta decidir expresión exacta (H-006) |
| **`unique(order_id, ean)`** | El check-then-insert manual de `OrderItemController::store` — Postgres rechaza el duplicado solo | ✅ implementado en R-04 (H-008) |
| **CI check simple** (`grep -r "getMessage()" en respuestas json`) | No previene el bug ya existente, pero evita que se reintroduzca una vez arreglado H-019 | 🔲 se puede armar como parte del pipeline de H-031 |

**Lo que NO se automatiza — necesita diseño humano:**
`lockForUpdate()` + transacciones en R-01 a R-04 (dónde exactamente poner el lock es una decisión de concurrencia, no mecánica) · el handler global de excepciones (H-018) · la decisión soft-delete vs. físico (H-009) · si el `code` público pasa a ser un token opaco (H-001) · los tests de negocio reales (H-039 — el scaffolding de factories sí se automatiza, el "qué probar" no).

---

## 🚫 DECIDIDO QUE NO

> Cosas que se evaluaron y se descartaron a propósito. Evita rediscutirlas cada sesión.

| Qué | Por qué no | Fecha |
|---|---|---|
| | | |
