# Ejecución de la modernización

**Última actualización:** 2026-12-13
**Entrada obligatoria:** `ROUTER.md`
**Último bloque:** [frontend OCR recovery H-054/H-055](docs/bloques/2026-12-11-ocr-recovery-frontend.json).
Las próximas sesiones indicadas en entradas antiguas son historia; estado actual: PLAN.

Una sesión aborda una tarea acotada en una rama/worktree propio. Antes de planear se combinan todas las rutas del router. Al cerrar se ejecutan gates y se actualizan evidencia, decisiones y plan.

## Sesión 0 — Riesgos operativos manuales

Verificar en Render antes de un deploy:

- `RESET_ON_STARTUP` ausente o `false` (`H-028`).
- `FILESYSTEM_DISK=r2` (`H-029`).
- `APP_DEBUG=false` (`H-025`).

Ruta: `DO-ENV`, `DO-INFRA`, `SEC-SECRET`, `DO-DR`.

## Fase Fundacional — cerrada

Resultado: gobierno común, Backend/Frontend/DevOps/Security/Quality, dominio, producto, auditoría documental y router por IDs estables.

No reabrir teoría durante una feature: si falta, aplicar `GAP-XXX` según `BIBLIAS-GOBERNANZA.md`.

## Sesión R-01 — `adjust-item` cerrada

Rama: `hardening/r01-adjust-item`.

Ruta obligatoria:

- `DOMINIO.md` — invariante asignado ≤ pedido.
- `BE-VALID`, `BE-ERR`, `BE-TX`.
- `SEC-AUTHZ`, `SEC-LOG`.
- `QA-INVARIANT`, `QA-RISK`, `BE-GATE`.
- `PLAN.md` R-01 y `AUDITORIA.md` H-006b, H-023, H-017.

Implementado:

1. Techo global y pertenencia bajo transacción.
2. Lock del `order_item` y locks pivot por `base_id`.
3. Conflictos de disponibilidad y pertenencia con `409`.
4. Activity log atómico con rollback acreditado.
5. Suite focal SQLite: 28 tests, 60 assertions.
6. Decisión registrada en D-003.
7. Dependencias afectadas por advisories actualizadas sin salto mayor; `composer audit` quedó en cero.
8. Presupuesto de 9 queries constante con 20 bases, guardado en `benchmarks/results/2026-10-29-r01-adjust-item.md`.
9. Gate PostgreSQL agregado a CI: dos servidores Laravel compiten por el mismo item; se exige un `200`, un `409`, total 6 y un solo activity log.
10. Concurrencia PostgreSQL verde en Actions run `40826632779`. El CI general reveló que faltaba compilar la PWA antes de probar `/`; se agregó el build y se actualizaron lockfiles npm.

Evidencia final: Actions run `40827127268`, commit `78786b1`, jobs `ci` y `postgres-concurrency` verdes.

## Sesión cerrada — R-02 bases con items

Crear la rama desde el cierre de R-01, nunca desde `master`. Aplicar `DOMINIO.md`, `BE-VALID`, `BE-ERR`, `BE-TX`, `SEC-AUTHZ`, `SEC-LOG`, `QA-INVARIANT`, `QA-RISK` y `BE-GATE`.

Implementado localmente:

1. `createBase()` y `updateBase()` ejecutan base, pivots y activity log en una sola transacción.
2. Locks deterministas de `order_items` y asignaciones reutilizan D-003 y calculan disponibilidad global entre pallets.
3. Conflictos de pertenencia, pedido finalizado y sobreasignación responden `409`; items duplicados responden `422` desde el Form Request.
4. Fallas forzadas del activity log revierten base, nombre y cantidades.
5. Suite backend completa verde: 57 tests, 135 assertions; Pint, PHPStan, Composer audit, npm audit activo, lint y build verdes.
6. Creación medida en 14 queries constantes con 20 bases; resultado en `benchmarks/results/2026-10-29-r02-create-base.md`.
7. Gate PostgreSQL extendido: dos `POST bases` concurrentes deben producir un `201`, un `409`, total asignado 6, una sola base y dos logs.

Evidencia final: commit `87d6a4b`, Actions run `40919324208`, jobs `ci` y `postgres-concurrency` verdes.

## Sesión cerrada — R-03 migración entre bases

Crear la rama desde el cierre de R-02, nunca desde `master`. Aplicar `DOMINIO.md`, `BE-VALID`, `BE-ERR`, `BE-TX`, `SEC-AUTHZ`, `SEC-LOG`, `QA-INVARIANT`, `QA-RISK` y `BE-GATE`.

Implementado localmente:

1. La operación salió del controlador y vive en `PalletBaseService::migrateBase()`.
2. Disponibilidad, validación, débito, crédito, asociación del pedido y activity log comparten una transacción.
3. Orden de locks: pallets por ID, bases por ID, `order_items` por ID y asignaciones por item/base; extiende D-003 sin invertir locks con R-02.
4. Destino incoherente, misma base, pallet finalizado o stock insuficiente devuelven `409`; items duplicados o base sin pallet destino devuelven `422`.
5. Rollback forzado acredita que origen, destino y `order_pallet` no quedan parciales si falla auditoría.
6. Suite completa local verde: 65 tests, 165 assertions; Pint, PHPStan, audits, lint y build verdes.
7. Presupuesto de 15 queries con 20 bases, guardado en `benchmarks/results/2026-10-29-r03-migrate-base.md`.
8. Gate PostgreSQL agregado: dos migraciones simultáneas de 6 sobre 10 deben producir `200/409`, origen 4, destino 6 y un solo log.

Evidencia final: commit `28e6cf6`, Actions run `40922987827`, jobs `ci` y `postgres-concurrency` verdes.

## Última sesión cerrada — R-04 unicidad de ítems por pedido

Crear la rama desde el cierre de R-03, nunca desde `master`. Aplicar `DOMINIO.md`, `BE-VALID`, `BE-ERR`, `BE-TX`, `BE-DATA`, `SEC-AUTHZ`, `SEC-LOG`, `QA-INVARIANT`, `QA-RISK` y `BE-GATE`.

Implementado localmente:

1. `StoreOrderItemRequest` reemplaza validación inline y exige formatos numéricos válidos.
2. `OrderItemService` bloquea el pedido y confirma item + activity log en una transacción.
3. Una migración agrega `UNIQUE(order_id, ean)`; su preflight detiene el deploy si existen duplicados históricos, sin fusionarlos ni borrarlos.
4. La misma EAN sigue permitida en pedidos diferentes; un duplicado dentro del pedido devuelve `409`.
5. Fallo forzado de auditoría revierte el item; la DB rechaza una inserción directa duplicada.
6. Migración probada localmente en secuencia `up → down → up` sobre SQLite temporal.
7. Suite completa local verde: 71 tests, 177 assertions; Pint, PHPStan, audits, lint y build verdes.
8. Presupuesto de 7 queries con 20 items, guardado en `benchmarks/results/2026-10-29-r04-add-order-item.md`.
9. Gate PostgreSQL agregado: dos altas simultáneas deben producir `201/409`, un item y un log.

Evidencia final: commit funcional `82af27c`; Actions run `40929456582` con jobs `ci` y `postgres-concurrency` verdes. El commit `2ffc4de` limita los reintentos de `composer audit` a fallos operativos de red; los hallazgos de vulnerabilidades continúan fallando de inmediato. Antes de un deploy real, ejecutar el preflight de duplicados en una copia o ventana controlada.

## Última sesión cerrada — R-05 reducción segura de cantidad

Crear la rama desde el cierre documental de R-04, nunca desde `master`. Volver a recorrer `ROUTER.md` y aplicar como mínimo `DOMINIO.md`, `BE-VALID`, `BE-ERR`, `BE-TX`, `BE-DATA`, `SEC-AUTHZ`, `SEC-LOG`, `QA-INVARIANT`, `QA-RISK` y `BE-GATE`. El objetivo es impedir que `PATCH /order-items/{item}` reduzca `qty` por debajo de la cantidad ya asignada a pallets, incluso ante concurrencia.

Implementado localmente:

1. `OrderItemService::update()` bloquea el item y sus asignaciones por `base_id` dentro de una transacción.
2. Una reducción menor que `SUM(pallet_base_order_items.qty)` devuelve `409` con `assigned` y `requested`; el límite exacto está permitido.
3. Cambio de item y activity log confirman juntos; un fallo forzado de auditoría revierte la actualización.
4. El controlador sólo adapta request, resultado y respuesta; se retiraron dos supresiones obsoletas del baseline PHPStan.
5. Suite completa local verde: 75 tests, 185 assertions; Pint, PHPStan, audits, lint y build verdes.
6. Presupuesto de 6 queries con 20 asignaciones, guardado en `benchmarks/results/2026-10-29-r05-update-order-item.md`.
7. Gate PostgreSQL agregado: una reducción a 5 compite con una asignación que llevaría el total de 4 a 6; sólo una operación puede confirmar y siempre queda `asignado ≤ pedido`.

Evidencia final: commit `85daa84`; Actions run `40931851828` con jobs `ci` y `postgres-concurrency` verdes.

## Última sesión cerrada — R-06 acceso público a pedidos

Crear la rama desde el cierre documental de R-05, nunca desde `master`. Recorrer `ROUTER.md` y aplicar `PRODUCTO.md`, `SEC-THREAT`, `SEC-AUTHZ`, `SEC-ABUSE`, `SEC-DATA`, `BE-API`, `BE-ERR`, `QA-RISK`, `QA-SEC` y `QA-CONTRACT`. Antes de cambiar el contrato público, registrar la decisión sobre código enumerable, token opaco y compatibilidad.

Implementado localmente:

1. `D-006` clasifica datos, actores, amenazas, compatibilidad y riesgo residual.
2. `orders.public_token` usa 48 caracteres aleatorios, índice único, backfill de existentes y generación automática para nuevos pedidos.
3. El modelo oculta el token por defecto; sólo store/show autenticados lo hacen visible para link y QR.
4. GET público y POST de faltantes resuelven únicamente por token. Los links históricos basados en código quedan revocados.
5. Límites nombrados combinan cuota por IP y por IP/recurso; el contrato de exceso es `429` con `Retry-After`.
6. Frontend, QR, compartir y formulario de faltantes usan el token sin mostrarlo en errores ni en la respuesta pública.
7. Migración probada `up → down → backfill de pedido legacy → up → down` sobre SQLite temporal.
8. Tests focalizados cubren token, código enumerable rechazado, entrega autenticada, faltantes y rate limit.
9. Presupuesto de 6 queries con 20 ítems, guardado en `benchmarks/results/2026-10-29-r06-public-order.md`.
10. Suite completa local verde: 82 tests, 226 assertions; Pint, PHPStan, audits, lint y build verdes.

Evidencia final: commit `f344770`; Actions run `40933450650` con jobs `ci` y `postgres-concurrency` verdes.

## Última sesión cerrada — R-07 autenticación y Telegram

Crear la rama desde el cierre documental de R-06, nunca desde `master`. Volver a recorrer `ROUTER.md` y aplicar `BE-AUTH`, `BE-ASYNC`, `BE-ERR`, `SEC-IDENTITY`, `SEC-SECRET`, `SEC-ABUSE`, `SEC-LOG`, `QA-RISK`, `QA-SEC`, `QA-CONTRACT` y `QA-RESILIENCE`. El bot activo es Telegram dentro del backend; `whatsapp-bot/` permanece fuera de alcance.

Implementado localmente:

1. `D-007` registra el ciclo de vida actual de tokens Sanctum y su riesgo residual.
2. Login inexistente, password incorrecto y cuenta inactiva devuelven el mismo `401` genérico.
3. `user.active` protege toda ruta autenticada aunque sobreviva una credencial residual.
4. Desactivar una cuenta bloquea la fila, revoca todos sus tokens y audita dentro de una transacción; reactivar también se audita.
5. Cambiar un rol revoca sesiones y audita el cambio de privilegio en la misma transacción.
6. Un fallo forzado de auditoría revierte estado y tokens.
7. Telegram devuelve `503` y registra un error crítico si falta `TELEGRAM_WEBHOOK_SECRET`; un valor incorrecto devuelve `401` y sólo el correcto permite procesar el update.
8. `.env.example` documenta Telegram como integración activa y el secreto obligatorio. WhatsApp no fue modificado.
9. Reglas administrativas prohibidas usan `403`; un admin no puede degradar ni desactivar a un superadmin.
10. Suite completa local verde: 90 tests, 256 assertions; Pint, PHPStan, audits, lint y build verdes.

Evidencia final: commit `9bd77b7`; Actions run `40965649678` con jobs `ci` y `postgres-concurrency` verdes. Con R-07 quedan cerradas las siete rebanadas verticales de Fase 2.

## Última sesión cerrada — contrato global de errores

Rama creada desde el cierre documental de R-07. Se aplicaron `BE-ERR`, `BE-API`, `SEC-LOG`, `QA-CONTRACT`, `QA-SEC` y `FE-DATA`.

1. `D-008` conserva los contratos 4xx esperados y fija `message` como campo común.
2. Toda excepción API 5xx devuelve mensaje genérico, UUID `error_id` y `X-Error-Id` aun con debug habilitado.
3. La misma referencia se agrega al contexto del log para correlación.
4. Los cuatro controladores de H-019 dejaron de exponer mensajes o clases de excepción; Telegram tampoco muestra el detalle técnico al usuario.
5. Tests verifican forma, redacción, correlación y compatibilidad del 422 existente.
6. Suite local verde: 92 tests, 272 assertions; Pint, PHPStan, Composer audit, backend npm audit, lint y build verdes. El audit frontend conserva los cuatro bajos aprobados por `D-004`.

Evidencia funcional: commit `ce48ca3`; Actions run `40966390873` con jobs `ci` y `postgres-concurrency` verdes.

## Última sesión cerrada — hardening de deploy y contenedor

Rama creada desde el cierre documental del contrato de errores. Se aplicaron `DO-ENV`, `DO-CONTAINER`, `DO-RELEASE`, `DO-SUPPLY`, `SEC-SECRET`, `SEC-SUPPLY`, `QA-SEC` y `QA-RESILIENCE`.

1. `D-009` centraliza el guard productivo para Docker y Nixpacks.
2. Producción fuerza `APP_DEBUG=false` antes de cachear configuración.
3. La imagen y ambos procesos supervisor ejecutan como `www-data`; sólo storage, cache y public reciben ownership de runtime.
4. El `.env` frontend deja de estar versionado y se reemplaza por un ejemplo sin secreto.
5. El nuevo job `container-security` construye el artefacto real, inspecciona usuario/UID y ejecuta el guard de debug.
6. Actions run `40967326459`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commits `7cf1875`, `2aadfc6` y `f01bc14`.

`H-028` y `H-029` siguen abiertos porque requieren verificar el estado externo de Render; este cambio no presume ni reemplaza esa comprobación.

## Última sesión cerrada — higiene y operabilidad de imagen

Rama creada desde el cierre de hardening anterior. Se aplicaron `DO-CONTAINER`, `DO-SUPPLY`, `DO-RELEASE`, `SEC-SUPPLY`, `QA-SEC` y `QA-RESILIENCE`.

1. `D-010` define stages separados y política de actualización de digests.
2. Runtime ya no contiene Composer; recibe `vendor/` desde una etapa aislada.
3. Node, PHP y Composer están fijados por tag legible + digest oficial.
4. `.dockerignore` excluye material de desarrollo, secretos y el bot legado.
5. `/up` es liveness; `/ready` comprueba DB y devuelve 503 mínimo ante fallo.
6. Docker declara `HEALTHCHECK` sobre `/ready`.
7. Suite local verde: 94 tests, 278 assertions; Pint, PHPStan, Composer audit, backend npm audit, frontend lint/build y audit desde severidad moderada verdes. Los cuatro bajos frontend siguen gobernados por `D-004`.
8. Actions run `40981608096`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commit `0860d46`.

## Última sesión cerrada — comando destructivo

Rama creada desde el cierre de imagen. Se aplicaron `DO-ENV`, `DO-RELEASE`, `DO-DR`, `SEC-SECRET`, `QA-SEC` y `QA-RESILIENCE`.

1. `D-011` elimina el reset automático productivo.
2. `docker-entrypoint.sh` no contiene `RESET_ON_STARTUP` ni invoca `app:reset`.
3. El comando manual exige `--confirm` y cancela antes de borrar si falta una tabla esperada.
4. Tablas DB se vacían dentro de una transacción; archivos se eliminan sólo después del commit.
5. `movements` fue retirada y se agregaron tablas operativas vigentes.
6. Tests prueban confirmación, preservación de productos, limpieza, preflight y entrypoint.
7. Suite local verde: 98 tests, 292 assertions; Pint y PHPStan verdes.
8. Actions run `40982444647`: pipeline verde, incluida construcción e inspección de imagen.

Evidencia funcional: commit `f908d39`.

`H-038` continúa abierto: decidir Docker vs. Nixpacks exige acreditar el entorno real de Render. `H-029` también requiere comprobar storage externo. Ninguno se cierra por inferencia desde el repositorio.

## Última sesión cerrada — baseline y paginación de pendientes

Rama creada desde el cierre del comando destructivo. Se aplicaron `BE-PERF`, `BE-API`, `FE-DATA`, `QA-PERF`, `QA-CONTRACT` y `DO-OBS`.

1. Se midió el contrato original con 120 registros antes de modificarlo.
2. `D-012` establece paginación por estado, 25 filas por defecto, máximo 100 y respuesta `{ data, meta }`.
3. El frontend mantiene páginas independientes, usa totales reales y expone navegación accesible.
4. Tests cubren contrato, validación, páginas y presupuesto constante de seis queries.
5. La comparación local redujo payload 79,6% y p95 71,9%; no se extrapola a producción.
6. Gates locales: Pint, PHPStan, 100 tests/310 assertions más un benchmark condicional, audits, lint y build verdes; las cuatro vulnerabilidades npm bajas siguen aceptadas por `D-004`.
7. Actions run `41000461628`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commit `1b67a32`; medición en `benchmarks/results/2026-10-29-h040-pending-items.md`.

## Última sesión cerrada — índices y FK de auditoría

Rama creada desde el cierre documental de H-040. Se aplicaron `BE-DATA`, `BE-VALID`, `DO-RELEASE`, `QA-DATA` y `QA-RESILIENCE`.

1. La auditoría distinguió FK sin cobertura de índices ya cubiertos por prefijos compuestos o unicidad.
2. Se agregaron nueve índices explícitos para H-012, sin duplicar cobertura existente.
3. `activity_logs.pallet_id` ahora referencia a `pallets`, con preflight de huérfanos y `nullOnDelete` según D-013.
4. La reversión retira primero la FK y luego cada índice por nombre estable.
5. Tests inspeccionan el esquema y prueban que eliminar un pallet conserva su log sin referencia inválida.
6. Gates locales: Pint, PHPStan, 110 tests/322 assertions y Composer audit verdes.
7. Actions run `41001431227`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commit `da4a7f4`.

## Última sesión cerrada — constraints por fila

Rama creada desde el cierre documental de H-012/H-013. Se aplicaron `BE-DATA`, `BE-VALID`, `BE-TX`, `DOMINIO.md`, `DO-RELEASE`, `QA-DATA`, `QA-INVARIANT` y `QA-RESILIENCE`.

1. D-014 limita H-015 a siete reglas por fila observables; H-006 permanece separado.
2. PostgreSQL agrega checks nombrados como `NOT VALID` y luego los valida.
3. SQLite aplica triggers `BEFORE INSERT/UPDATE` con expresiones equivalentes.
4. El preflight falla antes del cambio si encuentra una fila incompatible.
5. `down()` y reaplicación están probados en ambos motores mediante el gate PostgreSQL.
6. Actualizar un ítem devuelve `409` si el estado final dejaría `done_qty > qty`.
7. Gates locales: Pint, PHPStan, 120 tests/338 assertions y Composer audit verdes.
8. Actions run `41002593369`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commit `1020075`.

## Última sesión cerrada — revisión atómica de solicitudes faltantes

Rama creada desde el cierre documental de H-015. Se aplicaron `BE-TX`, `BE-VALID`, `BE-ERR`, `SEC-LOG`, `QA-INVARIANT`, `QA-RESILIENCE` y `DOMINIO.md`.

1. D-015 permite revisar una solicitud exactamente una vez.
2. El servicio bloquea la solicitud y reevalúa su estado dentro de la transacción.
3. Aprobación, pendiente derivado y audit log confirman o revierten juntos.
4. Una revisión repetida devuelve `409` sin duplicar efectos.
5. Fallos forzados al crear pendiente o log acreditan rollback total.
6. PostgreSQL enfrenta dos aprobaciones reales: resultado `200/409`, un pendiente y un log.
7. Gates locales: Pint, PHPStan, 124 tests/358 assertions y Composer audit verdes.
8. Actions run `41003369719`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commit `eaadf87`.

## Última sesión cerrada — asociación pedido/pallet atómica

Rama creada desde el cierre documental de solicitudes faltantes. Se aplicaron `BE-ARCH`, `BE-TX`, `BE-VALID`, `BE-ERR`, `SEC-LOG`, `QA-INVARIANT` y `QA-RESILIENCE`.

1. D-016 centraliza los dos endpoints que escriben `order_pallet`.
2. El orden de locks es pallet y luego pedido en ambos recorridos.
3. Pivot y audit log confirman o revierten juntos; crear por código incluye también pedido y log de alta.
4. Una asociación existente devuelve `409` sin nuevo log ni notificación.
5. Telegram se ejecuta después del commit, fuera de los locks.
6. Fallos forzados de auditoría acreditan rollback para pedido nuevo y existente.
7. PostgreSQL cruza ambos endpoints: `201/409`, una fila pivot y un log.
8. Gates locales: Pint, PHPStan, 128 tests/375 assertions y Composer audit verdes.
9. Actions run `41003991454`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commit `a59022b`.

## Última sesión cerrada — compensación de subidas de fotos

Rama creada desde el cierre documental de asociación pedido/pallet. Se aplicaron `BE-ARCH`, `BE-TX`, `BE-ERR`, `SEC-FILE`, `SEC-LOG`, `DO-INFRA`, `QA-INVARIANT` y `QA-RESILIENCE`.

1. D-017 define storage primero, transacción DB después y compensación del objeto ante cualquier rollback.
2. Un servicio común aplica la misma regla a pallet, base y ticket tanto en endpoints web como en el servicio usado por Telegram.
3. `ImageConverter` deja de tratar como éxito un `put()` que devuelve `false`.
4. El ticket creado por Telegram ya no puede quedar huérfano si falla la conversión, la foto o la auditoría.
5. Cuatro tests fuerzan el fallo de `activity_logs` y acreditan ausencia de filas y archivos residuales.
6. Gates locales: Pint, PHPStan, 132 tests/388 assertions y Composer audit verdes.
7. Actions run `41005625780`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commit `ee41860`.

## Última sesión cerrada — borrado recuperable de fotos y tickets

Rama `hardening/photo-deletion-recovery`, creada desde el cierre de compensación de subidas (`1792aaa`). Se aplicaron `BE-TX`, `BE-ASYNC`, `BE-ERR`, `BE-DATA`, `SEC-FILE`, `SEC-LOG`, `DO-INFRA`, `QA-INVARIANT` y `QA-RESILIENCE`. No existía un mecanismo equivalente reutilizable: sólo borrados directos best-effort.

1. D-018 define una intención durable por objeto (`pending_file_deletions`) registrada en la misma transacción que borra la entidad y crea la auditoría.
2. Foto de pallet, foto de base, foto de ticket, ticket completo, pallet y base bloquean y releen sus filas, borran, auditan y registran intenciones sin llamar al storage.
3. `DeleteStoredFile` se despacha después del commit; `delete()` en `false` con objeto presente o una excepción incrementan intentos con backoff y dejan la intención pendiente. Un objeto inexistente satisface la limpieza.
4. `storage:retry-pending-deletions` recupera intenciones vencidas sin depender de la cola, incluidas las perdidas por crash entre commit y dispatch. Supervisor lo ejecuta cada diez minutos como programa propio; no se activó el scheduler para no encender `pallet:archive`.
5. Tras diez intentos la intención queda agotada, se alerta como crítica y sólo se reprocesa con `--include-exhausted`.
6. Cola: producción usa `database` con worker supervisado; tests usan `sync`, donde un fallo post-commit del job no convierte en 500 un borrado ya confirmado.
7. Dieciocho tests cubren rollback por auditoría o por fallo al crear la intención, intención durable hasta procesarla, fallo y recuperación de storage, idempotencia, archivo inexistente, intenciones agotadas, ticket con varias fotos, pallet y base.
8. Migración probada `up → down → up` sobre SQLite temporal.
9. Gates locales: Pint, PHPStan, 150 tests/517 assertions más un benchmark condicional omitido, y Composer audit verdes.
10. Actions run `41013814687`: `ci`, `postgres-concurrency` y `container-security` verdes sobre `5936d07`; los tests adicionales de `03e4ba8` se acreditan en Actions run `41015014288` sobre `e7ed05b`, con los tres jobs verdes.

Evidencia funcional: commit `60a0c6c`.

Pendiente al cierre de esa sesión (histórico): `pallet:archive` borraba objetos antes que filas y no se ejecutaba sólo porque no había scheduler activo; desde D-028 el comando es un inventario de sólo lectura sin programación (H-048). Nixpacks no corre worker ni barrido (H-038); las intenciones completadas aún no tienen política de retención.

## Última sesión cerrada — operabilidad de colas y limpieza

Rama `hardening/storage-cleanup-operability`, creada desde `hardening/photo-deletion-recovery` (`122aea8`). Se aplicaron `BE-ASYNC`, `BE-ERR`, `DO-CONTAINER`, `DO-RELEASE`, `DO-OBS`, `DO-DR`, `SEC-LOG` y `QA-RESILIENCE`.

1. D-019 fija `retry_after=150` por encima del timeout del worker (120) y de cada job; un test lo verifica contra `supervisord.conf`.
2. `ProcessTicketOcr` declara dos intentos, backoff de 30 y timeout de 110, y registra su fallo terminal sin mensaje interno.
3. El borrado de objetos relanza una excepción saneada: `failed_jobs` y logs no reciben mensajes ni URLs del proveedor.
4. La transición a intención agotada y su activity log confirman juntos; reprocesar agotadas queda auditado.
5. `storage:cleanup-status` informa pendientes, antigüedad, agotadas, completadas y jobs fallidos, y falla al superar `STORAGE_CLEANUP_ALERT_MINUTES` o con agotadas. El barrido emite log crítico con el mismo criterio.
6. El procedimiento de recuperación tras crash está en D-019; `/ready` conserva el alcance de D-010.
7. Dieciséis tests cubren consistencia de timeouts, retry, job duplicado, registro resuelto, proceso interrumpido, saneamiento, fallo terminal auditable con rollback, estado y alerta.
8. Gates locales: Pint, PHPStan, 166 tests/570 assertions y Composer audit verdes.

Evidencia funcional: commit `f485f1b`; Actions run `41016913079` sobre `60b2b76` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: conectar `storage:cleanup-status` a un monitor externo depende de la plataforma real (H-029/H-038); `composer dev` no ejecuta el barrido, que en desarrollo se corre manualmente.

## Última sesión cerrada — invariante agregada asignado ≤ pedido

Rama `hardening/aggregate-stock-invariant`, creada desde `hardening/storage-cleanup-operability` (`a069e22`). Se aplicaron `DOMINIO.md`, `BE-TX`, `BE-DATA`, `BE-VALID`, `BE-ERR`, `SEC-LOG`, `DO-RELEASE`, `QA-INVARIANT`, `QA-DATA` y `QA-RESILIENCE`.

1. Inventario de escritores de `pallet_base_order_items` y `order_items.qty`: adjust-item, crear/actualizar/migrar base, actualizar y crear ítem, import, desvinculación de pallet, cascadas y reset manual. El import y la desvinculación estaban fuera de la regla D-003.
2. D-020 fija el orden global de locks `pallets → bases → order_items → orders → asignaciones`; los recorridos existentes ya lo respetan.
3. Triggers en PostgreSQL bloquean el `order_item`, recalculan la suma y rechazan con `23514` tanto asignaciones excesivas como reducciones de cantidad. SQLite aplica triggers equivalentes.
4. La migración hace preflight y no crea la guarda si ya existe sobreasignación; `down()` la retira por nombre.
5. El import bloquea ítems y pedido, devuelve `409` con `conflicts` sin escribir nada y audita `order_imported` en la misma transacción.
6. La desvinculación de pallet confirma asignaciones, pivot y auditoría juntos; Telegram queda después del commit.
7. Un fixture de migración entre bases partía de un estado sobreasignado (13 sobre 10). Se corrigió la preparación sin cambiar ninguna aserción.
8. Tests SQLite: guarda directa, límite exacto, preflight, import (conflicto, límite, éxito, rollback) y desvinculación (éxito, rollback, 404). Tests PostgreSQL: triggers, carrera real entre dos conexiones, import contra adjust, recorridos cruzados sin deadlock y migración `down → up`.
9. Gates locales: Pint, PHPStan, 178 tests/617 assertions y Composer audit verdes. Las pruebas PostgreSQL corren en CI y contra un PostgreSQL 17 portable local.
10. La corrida `41021357373` sobre `1a8562b` reveló, mediante la anotación nueva, un deadlock intermitente entre desvinculación y adjust-item: las FKs toman `FOR KEY SHARE` sobre el padre después del lock del ítem. Se reprodujo de forma determinista con dos conexiones SQL locales. `6b4b48b` adquiere `FOR SHARE` sobre los padres antes del ítem en seis recorridos y agrega la carrera migrar contra adjust. Repetir 30 veces cada carrera cruzada no produjo fallos.
11. Presupuestos de queries actualizados por los locks nuevos: crear base 14→15, adjust-item 9→11, agregar ítem 7→8, actualizar ítem 6→8. Las mediciones históricas de `benchmarks/` conservan los valores originales.
12. Actions run `41024434735` sobre `9d1e11d`: `ci`, `postgres-concurrency` y `container-security` verdes.

10. La corrida `41021357373` sobre `1a8562b` reveló, mediante la anotación nueva, un deadlock intermitente entre desvinculación y adjust-item: las FKs toman `FOR KEY SHARE` sobre el padre después del lock del ítem. Se reprodujo de forma determinista con dos conexiones SQL locales. `6b4b48b` adquiere `FOR SHARE` sobre los padres antes del ítem en seis recorridos y agrega la carrera migrar contra adjust. Repetir 30 veces cada carrera cruzada no produjo fallos.
11. Presupuestos de queries actualizados por los locks nuevos: crear base 14→15, adjust-item 9→11, agregar ítem 7→8, actualizar ítem 6→8. Las mediciones históricas de `benchmarks/` conservan los valores originales.
12. Actions run `41024434735` sobre `9d1e11d`: `ci`, `postgres-concurrency` y `container-security` verdes.

Evidencia funcional: commits `39a45ab` y `24b5eea`. Actions run `41018979777` sobre `39a45ab` falló en `postgres-concurrency` sin logs accesibles sin permisos de administrador; el gate no falló en cinco corridas locales contra PostgreSQL 17. La causa más probable, no confirmada, es el plazo de 10 segundos para observar la espera de lock en la carrera entre conexiones. `24b5eea` amplía ese plazo a 30 segundos sin cambiar aserciones y publica los fallos del gate como anotaciones legibles por API. Actions run `41020938251` sobre `24b5eea`: `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: el import sigue eliminando ítems ausentes junto con sus asignaciones (política abierta en H-009). Los borradores de fotos y tickets bloquean la foto antes de que el activity log tome `FOR KEY SHARE` sobre pallet o pedido. Frente a un borrado simultáneo del pallet o la base puede producirse un deadlock detectado, que termina en `5xx` y rollback completo sin corrupción. Los borradores de fotos y tickets bloquean la foto antes de que el activity log tome `FOR KEY SHARE` sobre pallet o pedido; frente a un borrado simultáneo del pallet o la base puede producirse un deadlock detectado, que termina en `5xx` y rollback completo sin corrupción.

## Última sesión cerrada — limpieza de esquema

Rama `hardening/schema-cleanup`, creada desde `hardening/aggregate-stock-invariant` (`10c17b0`). Se aplicaron `BE-DATA`, `DO-RELEASE`, `SEC-LOG`, `QA-DATA`, `QA-RESILIENCE` y `DOMINIO.md`.

1. H-014 se confirmó: `pallets.created_by` siempre era `null` y nadie lo leía. D-021 lo puebla con el usuario autenticado, agrega FK `nullOnDelete` e índice con preflight, y prohíbe usarlo para autorización.
2. El test de caracterización que fijaba `created_by = null` se actualizó como cambio de contrato documentado en D-021. El frontend no consume ese campo.
3. H-016 no se reprodujo: ambos motores tienen un único índice sobre `activity_logs.order_id`. El `down()` histórico que elimina el índice ajeno queda documentado, sin editar una migración aplicada.
4. Tests SQLite y PostgreSQL de FK, `nullOnDelete`, índice, preflight e índice único de auditoría.
5. Migración probada `up → down → up` en SQLite temporal y en PostgreSQL 17 local.
6. Gates locales: Pint, PHPStan, 184 tests/635 assertions, Composer audit y grupo PostgreSQL (16 tests/56 assertions) verdes.

Evidencia funcional: commits `7cc6b07` y `6461327` (formato de un test PostgreSQL detectado por Pint en la corrida `41026362144`). Actions run `41026830057` sobre `6461327`: `ci`, `postgres-concurrency` y `container-security` verdes.

## Última sesión cerrada — validación de subidas de fotos

Rama `hardening/photo-request-validation`, creada desde `hardening/schema-cleanup` (`0a8d46e`). Se aplicaron `BE-API`, `BE-VALID`, `BE-ERR`, `SEC-FILE`, `SEC-INPUT` y `QA-CONTRACT`.

1. `f3aeb3f` caracteriza el contrato previo de las tres subidas: éxito, 401, archivo ausente, contenido no imagen, extensión falsa, tamaño, nota, gif y el fallback de base.
2. La caracterización acredita que el fallback de base nunca producía un alta y que base y ticket responden `404` de pertenencia antes de validar.
3. D-022 define una allowlist jpeg/png/webp verificada por contenido, 20 MB y mensajes en español en `StorePhotoRequest`. Pallet la usa como Form Request; base y ticket aplican las mismas reglas después del `404` para no cambiar el orden.
4. `e987c13` actualiza los tests afectados como cambios de contrato documentados: gif en pallet pasa a `422`, y base usa el `422` estándar sin `error_code`.
5. Gates locales: Pint, PHPStan, 199 tests/678 assertions y Composer audit verdes.

Evidencia funcional: commits `f3aeb3f` y `e987c13`. Actions run `41028487256` sobre `211f267`: `ci`, `postgres-concurrency` y `container-security` verdes. `f3aeb3f` se publicó junto a la implementación y no tuvo corrida propia; su verde contra el código anterior se acreditó localmente.

Pendiente: el resto de H-020 (otros controladores con validación inline) y el endpoint legado del bot, fuera de alcance.

## Última sesión cerrada — base de tests frontend

Rama `quality/frontend-test-foundation`, creada desde `hardening/photo-request-validation` (`85e1647`). Se aplicaron `FE-GATE`, `FE-DATA`, `FE-STATE`, `QA-LEVELS`, `QA-CONTRACT`, `QA-DATA`, `QA-FLAKY`, `QA-GATE`, `DO-CI`, `DO-SUPPLY` y `SEC-SUPPLY`. La elección de herramienta es una decisión de proyecto según `BIBLIAS-GOBERNANZA.md`; no hubo GAP teórico.

1. D-023 adopta Vitest 5.0.5, jsdom 30.1.3, Testing Library React 16.3.3, DOM 10.4.2 y user-event 14.6.8, todas publicadas al menos siete días antes y compatibles con Vite 7, React 19 y Node 22.
2. `vitest.config.js` es independiente para que el plugin PWA no corra en tests. El setup común limpia DOM, `localStorage`, temporizadores y globals; cada test crea su propio `QueryClient` sin reintentos.
3. Nueve tests del cliente API cubren token, headers, FormData, errores, 401 con redirección y timeouts de 15 y 30 segundos con reloj controlado.
4. Cinco tests de pendientes paginados cubren carga, totales desde `meta`, vacío, error recuperable y navegación de página, con `fetch` reemplazado en el límite.
5. El test de error reveló que los callbacks `onError` de `useQuery` no existen en React Query v5: un fallo mostraba el estado vacío. Ahora la pantalla muestra una alerta con "Reintentar" y el toast se emite una vez por fallo.
6. CI ejecuta ESLint, tests y build frontend en el job `ci`; antes no corría ESLint frontend.
7. Audit frontend sin hallazgos nuevos: siguen los cuatro bajos de D-004.
8. Gates locales: lint, 14 tests en tres corridas deterministas, build y audit desde moderado verdes.

Evidencia funcional: commit `b40db93`. El workflow sólo se disparaba en `master`, `modernizacion/**` y `hardening/**`, por lo que `e717409` no tuvo corrida. `67888c3` agrega `quality/**` al trigger. Actions run `41032563385` sobre `67888c3`: `ci` (incluye lint, tests y build frontend), `postgres-concurrency` y `container-security` verdes.

Pendiente: `MyClients.jsx` conserva callbacks `onError` muertos en sus queries; se tratará con los flujos críticos.

## Última sesión cerrada — flujos críticos frontend

Rama `quality/frontend-critical-flows`, creada desde `quality/frontend-test-foundation` (`bbbe30c`). Se aplicaron `FE-DATA`, `FE-STATE`, `FE-SESSION`, `BE-ERR`, `BE-ASYNC`, `QA-LEVELS`, `QA-CONTRACT`, `QA-RESILIENCE` y `QA-A11Y` (los IDs solicitados `FE-ERR`, `FE-AUTH` y `QA-ACCESS` no existen; se usaron sus equivalentes vigentes).

1. `376b3f9` caracteriza login, sesión expirada, `RequireAuth`, crear base con `409` sin perder el formulario, apertura del modal de conflicto de cantidad, subida de foto con `FormData` y `422` de D-022, polling OCR y visibilidad de opciones administrativas por rol (sólo presentación; la autorización real es el `403` backend).
2. La caracterización expuso dos defectos: un `401` por contraseña incorrecta se mostraba como "Sesión expirada", y el polling OCR no tenía límite de tiempo ni de errores.
3. D-024 limita el polling a cinco minutos o cinco errores consecutivos, con mensaje recuperable; el flujo de sesión expirada corre sólo para peticiones con token. Logout y `401` autenticado cancelan y limpian la cache de queries. `MyClients.jsx` emite sus toasts desde efectos.
4. Los tests que fijaban los defectos se actualizaron al comportamiento corregido, y se agregaron casos de corte por tiempo, corte por errores, reinicio del contador y limpieza de cache.
5. Gates locales: lint, 32 tests frontend en tres corridas, build y audit desde moderado verdes; el backend no cambió.

Evidencia funcional: commits `376b3f9` y `46d4f54`. Actions run `41034937602` sobre `5307801`: `ci` (lint, tests y build frontend incluidos), `postgres-concurrency` y `container-security` verdes.

Pendiente: un E2E con navegador real para cámara, escáner y service worker.

## Última sesión cerrada — consistencia de status HTTP

Rama `hardening/api-status-consistency`, creada desde `quality/frontend-critical-flows` (`570b7c5`). Se aplicaron `BE-API`, `BE-ERR`, `BE-VALID`, `FE-DATA`, `QA-CONTRACT` y `SEC-LOG`.

1. El inventario de `4xx` confirmó H-021 y H-022 cerrados en R-07, y servicios transaccionales que ya usaban `409`.
2. D-025 cambia a `409` cinco conflictos de estado: finalizar y reabrir pallet, finalizar pedido, ajustar ítem en un pallet finalizado y solicitud de faltante duplicada. Los cuerpos no cambian.
3. Los `422` de entrada semánticamente inválida se conservan; un test fija ese límite.
4. Tests verifican status, mensaje, detalles y ausencia de cambios de estado o auditoría. El test previo de adjust en pallet finalizado se actualizó como cambio de contrato documentado.
5. El frontend ya mostraba el `message`; un test nuevo lo acredita para finalizar pallet.
6. Gates locales: Pint, PHPStan, 205 tests/706 assertions, Composer audit, grupo PostgreSQL 16/56, y frontend con lint, 33 tests y build, todos verdes.

Evidencia funcional: commit `7344135`. Actions run `41036574975` sobre `cb0ff6f`: `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: finalizar y reabrir siguen sin lock ni transacción; el resto de H-020; H-029, H-038, branch protection y backups requieren evidencia externa.

## Última sesión cerrada — correcciones de la auditoría posterior

Rama `hardening/devin-review-fixes`, creada desde `hardening/api-status-consistency` (`127b828`). Se aplicaron `FE-SESSION`, `FE-STATE`, `FE-DATA`, `SEC-IDENTITY`, `BE-TX`, `BE-DATA`, `BE-VALID`, `BE-ERR`, `SEC-LOG`, `QA-CONTRACT`, `QA-INVARIANT`, `QA-DATA`, `QA-RESILIENCE` y `DOMINIO.md`. El ID solicitado `FE-ERR` no existe; sus requisitos están cubiertos por `FE-DATA` y `BE-ERR`.

1. H-043: un `401` autenticado borraba el token y la cache, pero `AuthProvider` conservaba `user`. `6e888bf` concentra el cierre en `endSession` del provider, usado por logout, arranque fallido y `401`. El cliente invalida sólo si el token sigue siendo el de la petición y deja la navegación a `RequireAuth`. `setNavigate` y el callback de `main.jsx` desaparecen. Revisión de D-024.
2. Tests frontend: sesión visible y `401` posterior (token, usuario, cache y contenido protegido eliminados; termina en login), dos `401` concurrentes sin errores ni reintentos, login con contraseña incorrecta sin flujo de expiración, e invalidación única y token reemplazado en el cliente. Los tests que esperaban navegación desde el cliente se actualizaron como cambio de contrato documentado.
3. H-044: el import eliminaba ítems ausentes del archivo y la cascada borraba sus asignaciones. `03b9c9f` devuelve `409` con `requested: 0` y `reason: "removed"` para los ausentes asignados, junto con las reducciones (`reason: "reduced"`). No escribe nada ante un conflicto y borra sólo ítems bloqueados sin asignaciones. El orden de locks de D-020 no cambió. Revisión de D-020.
4. Tests backend: ausente asignado, tres conflictos juntos (incluida la suma entre dos bases), ausente sin asignación eliminado con `removed = 1` en la auditoría, archivo vacío o ininterpretable con `422`, límite exacto y rollback por fallo de auditoría ya existentes. PostgreSQL: un import que omite un ítem compite con una asignación sobre ese ítem; nunca confirman ambos ni hay `5xx`. 10 repeticiones locales estables.
5. Gates locales: Pint, PHPStan, 209 tests/740 assertions (1 skip PostgreSQL en SQLite), Composer audit y grupo PostgreSQL 17/61 verdes. Frontend: lint, 38 tests en tres corridas, build y audit desde moderado (sólo los cuatro bajos de D-004).

Evidencia funcional: commits `6e888bf` y `03b9c9f`. Actions run `41101014456` sobre `c33ab9f`: `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: la pantalla de import muestra sólo el `message` del `409`, no el detalle de `conflicts`. La conservación histórica de ítems eliminados sigue en H-009.

## Última sesión cerrada — atomicidad de finalización

Rama `hardening/finalization-atomicity`, creada desde `hardening/devin-review-fixes` (`0cf0516`, informada por el usuario). Se aplicaron `BE-ARCH`, `BE-TX`, `BE-VALID`, `BE-ERR`, `BE-ASYNC`, `SEC-LOG`, `QA-INVARIANT`, `QA-RESILIENCE` y `DOMINIO.md`.

1. Inventario de escritores de estado: los tres endpoints de transición, más `PATCH /pallets/{pallet}` y `PATCH /orders/{order}`, que escriben `status` sin reglas (H-046, registrado y no tratado).
2. Inventario de escritores de requisitos y sus locks: para el pallet, bases, fotos de base y asignaciones; para el pedido, ítems, cantidades, asociaciones y asignaciones. Dos desvíos: adjust-item comprobaba `done` fuera de su transacción y el borrado de foto de base bloqueaba la foto antes que el pallet.
3. D-026: `FinalizationService` bloquea en el orden D-020 extendido con fotos de base, re-evalúa con los evaluadores puros de `can-finalize`, confirma estado y auditoría juntos y deja Telegram después del commit. Repetir una transición responde `409` sin log. La auditoría registra el estado anterior real.
4. Carreras analizadas: adjust-item, crear/actualizar/eliminar base, migrar, asociar/desasociar, agregar/actualizar ítem, import y subir/eliminar foto de base. Todas se serializan con la transición por el pallet, los ítems o las asignaciones, sin ciclos de locks.
5. Tests SQLite (20): éxito, `paused`, requisitos, repetición, reapertura, rollback por auditoría ×3, Telegram post-commit ×3 y 10 queries constantes. PostgreSQL (6 escenarios × 3 iteraciones, con compuerta de lock que fuerza superposición real): finalizar pallet contra adjust-item y contra borrar foto, finalizar pedido contra cambio de cantidad, dobles finalizaciones y finalizar contra reabrir.
6. Gates locales: Pint, PHPStan (baseline sólo reduce conteos), 229 tests/840 assertions (1 skip), Composer audit y grupo PostgreSQL 23 tests/163 assertions; el archivo nuevo repetido 5 veces sin fallos. Frontend sin cambios.

Evidencia funcional: commit `74586a3`. Actions run `41173522786` sobre `01f01b7`: `postgres-concurrency` y `container-security` verdes. En `ci` pasaron Pint, PHPStan, tests, Composer audit y el audit npm del backend; falló sólo `npm audit --audit-level=moderate` del frontend. Ese audit encontró avisos moderados nuevos de `glob` (GHSA-3g3m-2fjr-6pw4) y `minimatch` (GHSA-g3hv-75wg-m249), transitivos de eslint y workbox-build. La rama no tocó el frontend, ni su lockfile. Remediarlos es un cambio de dependencias (`DO-SUPPLY`) para otra sesión, y no se bajó el umbral de D-004.

Pendiente: los avisos npm del frontend que bloquean el job `ci`. H-046. Los recorridos que siguen permitidos sobre una entidad finalizada, como bases y fotos en un pallet `done` o cantidades en un pedido `done`, requieren una decisión de dominio sobre el ciclo de transiciones. El resto de H-020 y H-009 sigue abierto.

## Última sesión cerrada — ciclo de vida de la limpieza de storage

Rama `hardening/storage-cleanup-lifecycle`, creada desde `hardening/finalization-atomicity` (`1dd07d0`). Se aplicaron `BE-ASYNC`, `BE-TX`, `BE-DATA`, `DO-OBS`, `DO-DR`, `SEC-LOG`, `QA-RESILIENCE` y `QA-DATA`. No hubo GAP: `DO-DR` y `SEC-LOG` exigen retención definida, y `BE-TX` prohíbe llamadas de red dentro del lock. El plazo y el mecanismo son decisión de proyecto (D-027), porque D-018 y D-019 dejaban la retención pendiente.

1. H-047: completadas retenidas para siempre, job y barrido procesando la misma intención, e incrementos de `attempts` perdidos en fallos concurrentes.
2. D-027: reclamo por lease de 300 s con un `UPDATE` condicional, sin transacción durante el storage. La completitud es idempotente sin exigir el token. El fallo incrementa bajo lock corto y sólo el dueño vigente reprograma.
3. Migración nueva `claim_token`/`claimed_until`, probada `up → down → up` en SQLite temporal y en PostgreSQL 17 local.
4. Retención de 30 días (mínimo 2), configurable con `STORAGE_CLEANUP_RETENTION_DAYS`. `storage:prune-deletions` es manual, con dry-run y auditoría `file_deletions_pruned` sin rutas, por decisión del usuario; no se conectó a supervisor. Pendientes, reintentando, en proceso y agotadas nunca se purgan.
5. `storage:cleanup-status` suma procesando, leases vencidos, retenidas, purgables y retención; el criterio de alerta de D-019 no cambió. El barrido informa `omitidas`.
6. Tests: 15 SQLite con reloj controlado y 2 PostgreSQL con dos barridos reales bajo compuerta, tres iteraciones cada uno. El test de fallo concurrente deja 1 intento con el código anterior y 2 con el nuevo. Los tests previos de limpieza pasan sin cambios.
7. Gates locales: Pint, PHPStan sin crecer la baseline, 244 tests/932 assertions (1 skip PostgreSQL en SQLite), Composer audit, archivo nuevo repetido 5 veces y grupo PostgreSQL 25 tests/223 assertions (archivo nuevo 3 veces más). Frontend sin cambios.

Evidencia funcional: commit `249b3d1`. Actions run `41183803393` sobre `eb784ce`: `postgres-concurrency` (incluye las carreras nuevas) y `container-security` verdes. En `ci` pasaron frontend lint/tests/build, Pint, PHPStan, tests, Composer audit y el audit npm del backend. Falló sólo `npm audit --audit-level=moderate` del frontend, por los mismos avisos transitivos de la sesión anterior; la rama no toca el frontend ni su lockfile.

Pendiente: la purga depende de un operador o cron externo (H-029/H-038). Los avisos npm moderados del frontend siguen bloqueando el último paso del job `ci`, como en la sesión anterior; por decisión del usuario no se tratan en este bloque.

## Última sesión cerrada — seguridad de `pallet:archive`

Rama `hardening/archive-old-data-safety`, creada desde `hardening/storage-cleanup-lifecycle` (`85b57e0`). Se aplicaron `BE-TX`, `BE-DATA`, `BE-ASYNC`, `SEC-FILE`, `SEC-LOG`, `SEC-DATA`, `DO-DR`, `DO-RELEASE`, `QA-RESILIENCE` y `DOMINIO.md`.

1. Auditoría (H-048): el comando estaba programado mensualmente en `routes/console.php`, sin runtime que ejecute el scheduler. Borraba objetos antes que filas, vaciaba `ocr_log`, purgaba todo `activity_logs` de más de seis meses y cortaba por `orders.updated_at`. "Archive" significaba borrado físico.
2. No existe una política de retención del negocio. Se abrió `GAP-RETENTION` en `PLAN.md`, con ruta en `ROUTER.md`, y se detuvo la parte destructiva. Los tests de fallo de DB, fallo de storage con intención y lote parcial quedan como criterios del rediseño (D-028), no se implementaron.
3. D-028: se retiró la programación de `pallet:archive`. El comando pasó a ser un inventario de sólo lectura: `--dry-run` informa los conteos y sin la opción falla con código 1 sin modificar nada. Ninguna opción ni variable de entorno habilita el borrado.
4. Tests (7): sin confirmación no modifica, dry-run no modifica y reporta conteos exactos, datos dentro y fuera del corte y logs históricos permanecen, repetición segura, `pallet:archive` ausente del scheduler, guarda sobre los runtimes versionados conocidos (`supervisord.conf`, `docker-entrypoint.sh`, `nixpacks.toml`, `Dockerfile`) sin `schedule:` ni `pallet:archive`, y guarda estática sin escrituras, storage, `pluck()` ni `env()` en el comando. La guarda de runtimes no cubre crons externos ni configuración de plataforma fuera del repositorio. El inventario cuenta en la base mediante subconsultas, sin materializar listas de IDs.
5. Gates locales con PHP 8.4: Pint, PHPStan sin cambios de baseline, 251 tests/1004 assertions (1 skip) y el archivo nuevo repetido 3 veces. Frontend sin cambios.

Evidencia: commits `9279c5e` (contención) y `d3658d1` (conteos en base y guardas acotadas). Actions run `41185684370` sobre `630aca3`: `postgres-concurrency` y `container-security` verdes. En `ci` pasaron frontend build, Pint, PHPStan, tests, Composer audit y el audit npm del backend. Falló sólo `npm audit --audit-level=moderate` del frontend, el mismo paso que en las dos sesiones anteriores; la rama no toca `pallet-frontend/`.

Pendiente: `GAP-RETENTION` (decisión de dominio) y los avisos npm del frontend (`DO-SUPPLY`).

## Última sesión cerrada — validación de pendientes (H-020)

Rama `hardening/request-validation-next-slice`, creada desde `hardening/archive-old-data-safety` (`28e53ee`). Se aplicaron `BE-API`, `BE-VALID`, `BE-ERR`, `SEC-INPUT`, `SEC-AUTHZ` y `QA-CONTRACT`.

1. Inventario de validación inline restante: 13 controladores agrupados por familia, más listados con filtros sin validar (ver H-020 en `AUDITORIA.md`). Se eligió sólo la familia de pendientes: un controlador, tres validaciones y sin pertenencia previa a la validación.
2. Caracterización antes del refactor: `PendingItemValidationContractTest` (20 tests, 97 assertions) con `assertExactJson` y orden de claves de `errors`. Valores registrados:
   - `401` en los cinco endpoints.
   - `403` de `has.role` para escrituras sin rol, aun con cuerpo inválido.
   - `404` de binding antes del `403` y de la validación, incluso para un usuario sin rol.
   - `422` estándar para entrada inválida, y `422` `{"message":"El producto no pertenece a ese pedido"}` sin `errors` ni efectos para la pertenencia, que sólo se evalúa si la validación pasa.
   - Campos fuera del allowlist ignorados.
   - Ningún `409`: re-resolver un resuelto responde `200` y conserva `resolved_at`/`resolved_by`.
3. Refactor: tres Form Requests con `authorize()` en `true` y reglas idénticas. El controlador consume `validated()` y conserva la pertenencia y la lógica de estado. El mismo archivo de tests pasó sin cambios antes y después. La única entrada de baseline PHPStan afectada cambió de tipo (`array` → `array<string, mixed>`), sin crecer.
4. Hallazgos nuevos, no corregidos para no cambiar el contrato: H-049, mensajes de validación como claves sin traducir; H-050, `exists` sin `integer` produce `500` en PostgreSQL 17 local, frente a `422` en SQLite. El `404` de binding expone el nombre de la clase del modelo en `message`; es comportamiento preexistente de Laravel y no se cambió.
5. Gates locales con PHP 8.4: Pint, PHPStan sin errores, tests focalizados `--filter Pending` (30 tests, 1 skip de benchmark), suite completa 271 tests/1101 assertions (1 skip) y Composer audit sin avisos. Frontend sin cambios.

Evidencia funcional: commit `ac4f871`. Actions run `41186832405` sobre `3e6dc31`: `postgres-concurrency` y `container-security` verdes. En `ci` pasaron Pint, PHPStan, tests, Composer audit y el audit npm del backend; falló sólo `npm audit --audit-level=moderate` del frontend, por los mismos avisos transitivos de las sesiones anteriores. La rama no toca el frontend ni su lockfile.

Pendiente: resto del inventario de H-020 por familia, H-049 y H-050.

## Última sesión cerrada — baseline backend de endpoints calientes

Rama `performance/backend-baseline`, creada desde `hardening/request-validation-next-slice`. Se aplicaron `BE-PERF`, `QA-PERF` y `DO-OBS`. Bloque de sólo medición: ningún cambio funcional.

1. Se creó `tests/Feature/Performance/HotEndpointsBenchmarkTest.php` con dataset fijo reproducible (20 pedidos × 12 ítems × 3 pallets × 3 bases × fotos/asignaciones/tickets) y medición por endpoint: queries (query log aislado por request), payload, p50/p95/p99 en 30 iteraciones y memoria.
2. Cubre los cinco candidatos de `benchmarks/README.md`: `/orders`, `/orders/{id}`, `/public/orders/{token}`, `/pallets/{id}` y la rama de sólo lectura del webhook de Telegram (`/vermas`). El rate limit público se limpia entre iteraciones sin desactivarlo.
3. Resultado guardado en `benchmarks/results/2026-11-02-backend-baseline.md` con hardware, versiones, metodología, limitaciones y budgets. PHP 8.4.27 NTS / Laravel 12.70.2 / SQLite `:memory:`.
4. Hallazgo acotado: con dos cardinalidades (4 y 20 pedidos) el conteo de queries es constante en los cinco caminos — el test lo afirma con `assertSame` chico/grande y budgets `≤ observado+1` como assertions. No se afirma ausencia general de N+1 fuera del shape medido. Latencias observacionales (rango de 3 corridas), sin umbral artificial.
5. `/public/orders/{token}` mide 11 queries aquí vs. 6 del baseline R-06; la diferencia es de dataset y quedó registrada como observación, no como regresión.
6. Budgets locales definidos sólo para queries (≤ observado+1, como assertions del test). La latencia es observacional — se documenta como rango de corridas, sin umbral. Nada se extrapola a producción.
7. Siguiente hot path recomendado: `GET /api/v1/orders` (mayor p50/p95 y payload; 5 subqueries correlacionadas por fila).
8. Script reproducible: `benchmarks/run-backend-baseline.ps1`. k6 no está instalado en la máquina; sigue siendo la vía para concurrencia real.
9. Gates locales: Pint y PHPStan verdes sobre el archivo nuevo; benchmark verde con `RUN_PERFORMANCE_BENCHMARKS=1` (skipeado por defecto, no afecta la suite).

## Última sesión cerrada — ids no numéricos en pendientes (H-050)

Rama `hardening/pending-id-validation`, creada desde `origin/performance/backend-baseline` (`20e5d19`, verificado como ancestro). Se aplicaron `BE-VALID`, `BE-ERR`, `BE-API`, `BE-GATE`, `SEC-INPUT`, `SEC-LOG`, `SEC-GATE`, `QA-CONTRACT`, `QA-DATA`, `QA-RISK` y `QA-GATE`. Alcance: sólo la familia de pendientes; H-049 quedó sin tocar.

1. Inventario previo: en `StorePendingItemRequest`, `order_id` y `order_item_id` combinaban `required` + `exists` sin chequeo de tipo. `UpdatePendingItemRequest` e `IndexPendingItemsRequest` no tienen reglas `exists`. El inventario completo de reglas `exists` sin `bail` en otras familias quedó registrado en `AUDITORIA.md` (H-050), junto con el route binding de `/pending-items/{pendingItem}`, que produce el mismo `500` en PostgreSQL con id no numérico.
2. Causa: las reglas combinaban `required` + `exists` sin chequeo de tipo, así que el id no numérico llegaba a la consulta `exists` y PostgreSQL 17 respondía `SQLSTATE[22P02]` al comparar `bigint` con un string; el handler global lo traduce a `500` genérico. SQLite acepta la comparación y devuelve `422` `validation.exists`.
3. Corrección: `['bail', 'required', 'integer', 'exists:...']` en ambos ids. `integer` es lo que impide que el valor inválido llegue a `exists` (Laravel 12 además omite `exists`/`unique` tras un fallo previo del mismo atributo — verificado en la rebanada de attachPallet); `bail` explicita el cortocircuito y uniforma el patrón. Cambio de contrato acotado: para ids no numéricos el `422` pasa de `validation.exists` a `validation.integer`; todo lo demás se conserva (401/403/404, pertenencia, allowlist, enters inexistentes → `validation.exists`, strings numéricos → 201, orden determinista de claves de `errors` igual al orden de declaración de reglas, sin efectos ante validación fallida).
4. Tests: `PendingItemValidationContractTest` pasó de 20 a 24 tests (114 assertions) con `assertExactJson`, conteos de `pending_items`/`activity_logs` en cero y caso de strings numéricos que crean el pendiente. `PendingItemIdValidationTest` nuevo en el gate `postgres` (2 tests, 13 assertions): falla con `500` sobre las reglas anteriores y devuelve `422` con la corrección — acreditado localmente contra PostgreSQL 17.11 real (binarios EDB, SHA-256 verificado), antes y después del cambio.
5. Gates locales con PHP 8.4.27: Pint verde, PHPStan sin errores ni baseline nuevo, tests focalizados `--filter PendingItemValidationContractTest` verdes, suite completa 275 tests/1118 assertions (2 skips preexistentes), grupo `postgres` completo 27 tests/239 assertions verde y `composer audit` sin avisos. Frontend sin cambios (build local sólo para correr `ExampleTest`, como en CI).

Evidencia: commit `cd185f4` (código) y `43af706` (documentación). Actions runs `41526955046`, `41527716296` y `41528468113`: `postgres-concurrency` y `container-security` verdes en los tres. En `ci` pasaron frontend build, Pint, PHPStan, tests, Composer audit y el audit npm del backend; falló sólo `npm audit --audit-level=moderate` del frontend, el mismo aviso transitivo conocido de las sesiones anteriores. La rama no toca `pallet-frontend/`.

Pendiente: el resto del inventario de H-050 (otras familias con `exists` sin `bail` y el route binding no numérico), resto de H-020 por familia y H-049.

## Sesión cerrada — supply chain del frontend (advisories glob/minimatch)

Rama `hardening/frontend-supply-chain`, creada desde `origin/hardening/pending-id-validation` (`e85a32d`, verificado descendiente de `20e5d19` con working tree limpio). Se aplicaron `DO-SUPPLY`, `DO-CI`, `DO-GATE`, `SEC-SUPPLY`, `SEC-GATE`, `QA-SEC`, `QA-RISK`, `QA-GATE`, `QA-STATIC`, `FE-GATE`, `FE-PWA` y `FE-PERF`. Alcance: sólo `pallet-frontend/` y documentación operativa.

1. Diagnóstico con `npm ci` limpio sobre `e85a32d`: 15 vulnerabilidades (2 low, 13 moderate). Los moderados venían de dos advisories publicados el 2026-10-27: `GHSA-3g3m-2fjr-6pw4` (glob `>=9.0.0 <=14.0.1`, parche sólo en `14.0.2`) vía `vite-plugin-pwa → workbox-build → glob@11.1.0`, y `GHSA-g3hv-75wg-m249` (minimatch `<11.0.1`, parche sólo en `11.0.1`) vía `eslint@9 → minimatch@3.1.5`, `@eslint/config-array`/`@eslint/eslintrc → minimatch@3`, `workbox-build → @trickfilm400/rollup-plugin-off-main-thread → ejs → jake → filelist → minimatch@5.1.9` y `glob@11 → minimatch@10.2.5`.
2. Ningún consumidor tiene rango corregido: `workbox-build@7.4.1` es la última versión y exige `glob@^11`; `eslint@10` aún usa `minimatch@^10`; `vite-plugin-pwa@2.0.0` sigue trayendo `workbox-build@^7.4.1`. La única propuesta de npm era el downgrade mayor `vite-plugin-pwa@1.1.0`, rechazado.
3. Remediación: overrides acotados `"glob": "14.0.3"` y `"minimatch": "11.0.4"` en `package.json` (D-029). Compatibilidad verificada por consumo real: `workbox-build` sólo usa `globSync`; ESLint/`config-array`/`eslintrc`/`filelist` sólo usan `Minimatch`/`minimatch.match`, todos presentes en las versiones parcheadas. Sin cambios de dependencias directas ni de código.
4. Gates locales (Node 24, npm 11): `npm ci`, `npm ls --all` sin inválidos ni extraneous (sólo UNMET OPTIONAL de plataformas ajenas de Tailwind Oxide), `npm run lint` verde, `npm test` 38 tests/8 archivos verdes, `npm run build` verde con `generateSW`: `sw.js`, `workbox-3a3a58c4.js`, `manifest.webmanifest` y 48 entradas de precache en `pallet-backend/public/app/` (output ignorado por git, como antes). `npm audit --audit-level=moderate` exit 0.
5. PWA sin cambios funcionales: misma configuración `generateSW`/`autoUpdate`, `runtimeCaching` idéntico (`photos-cache` CacheFirst, `api-cache` NetworkFirst), `navigateFallback` y denylist conservados. El bundle de aplicación no cambió: los overrides sólo afectan tooling (workbox-build corre en Node durante el build; minimatch en ESLint).
6. Estado del audit: antes 2 low + 13 moderate; después 4 low + 0 moderate. Los 4 bajos son `deepmerge` (`GHSA-gcqx-w48m-w2h4`), gobernados por `D-004` con vencimiento 2027-01-29. `npm audit --json` confirma `{"low":4,"moderate":0,"high":0,"critical":0}`.

Evidencia: commits `aed1002` (overrides y lockfile) y `fd30929` (documentación); Actions run `41576492263` con los tres jobs verdes: `ci` (incluye `npm audit --audit-level=moderate` del frontend), `postgres-concurrency` y `container-security`.

## Última sesión cerrada — caches privadas de la PWA (H-051)

Rama `hardening/pwa-private-cache`, creada desde `origin/hardening/frontend-supply-chain` (`e0a9883`, verificado descendiente de `e85a32d` con working tree limpio). Se aplicaron `FE-PWA`, `FE-SESSION`, `FE-DATA`, `FE-GATE`, `SEC-DATA`, `SEC-BROWSER`, `SEC-IDENTITY`, `SEC-AUTHZ`, `SEC-GATE`, `QA-SEC`, `QA-CONTRACT`, `QA-RISK`, `QA-COMPAT`, `QA-GATE`, `DO-EDGE`, `DO-SUPPLY`, `DO-GATE`, `DOMINIO.md`, `D-023`, `D-024` y `D-029`. Alcance: `pallet-frontend/`, el paso frontend del job `ci` y documentación operativa. Sin dependencias nuevas ni cambios en los overrides de `D-029`.

1. Caracterización: `npm run build` sobre `e0a9883` generó un `sw.js` con `registerRoute` `NetworkFirst` → `cacheName:"api-cache"` (`networkTimeoutSeconds:10`, `maxAgeSeconds:86400`) sobre `/api/v1/*` y `CacheFirst` → `cacheName:"photos-cache"` (`maxAgeSeconds:604800`) sobre `/storage/*.webp`. Las claves son sólo URL; logout/401 no tocaban Cache Storage; `cleanupOutdatedCaches` no elimina caches no-precache, así que las caches legacy sobreviven a la actualización del SW.
2. Corrección: `runtimeCaching` retirado; configuración Workbox extraída a `pwa-workbox.config.js` (fuente única). `clearPrivateCaches()` (`src/auth/privateCaches.js`) borra exactamente `api-cache`/`photos-cache`, es idempotente y nunca rechaza sin Cache API. Integrada en `main.jsx` (arranque, purga legacy), `endSession` (logout, `401` autenticado, `/auth/me` fallido — misma autoridad de D-024) y `login`/auto-registro.
3. Verificación: `scripts/verify-sw.mjs` inspecciona el `sw.js` generado tras el build y se enchufó al paso frontend del job `ci`. Falla si aparecen `api-cache`, `photos-cache`, `NetworkFirst`, `CacheFirst` o `api/v1`, o si falta precache del shell o `manifest.webmanifest`.
4. Gates locales (Node 24, npm 11): `npm ci`, `npm run lint` verde, `npm test` 51 tests/10 archivos verdes, `npm run build` verde (`generateSW`, 48 entradas de precache, `sw.js` + `workbox-*.js` + `manifest.webmanifest`), `node scripts/verify-sw.mjs` OK, `npm audit --audit-level=moderate` exit 0, `npm audit --json` → `{"low":4,"moderate":0,"high":0,"critical":0}` (deepmerge, `D-004`), `npm ls --all` sin inválidos ni extraneous.
5. El `sw.js` nuevo no contiene `api-cache`, `photos-cache`, `NetworkFirst`, `CacheFirst` ni `api/v1`; conserva `precacheAndRoute`, `cleanupOutdatedCaches` y la ruta de navegación con `denylist:[/^\/api/,/^\/storage/]`.
6. Limitación declarada: jsdom no ejecuta un service worker real; la actualización desde caches legacy se acredita por la purga de arranque, la evaluación del script de `activate` y la inspección del artefacto. Verificación manual DevTools recomendada en el próximo deploy.
7. Documentación: `H-051` en `AUDITORIA.md`, `D-030` en `DECISIONES.md`, `PLAN.md` actualizado. `GAP-OFFLINE` continúa abierto; no se promete uso offline de datos de negocio.
8. Corrección post-revisión (carrera de publicación de identidad): la primera versión corría la purga fire-and-forget y confiaba sólo en el JS de la página. Ahora `bootstrapApp` espera la purga antes de montar React; `login()` y el auto-registro esperan antes de publicar token/usuario; `endSession` queda fire-and-forget por decisión (la barrera de la identidad nueva la dan bootstrap y login); y `public/sw-cleanup.js` se importa en el worker vía `importScripts` de `generateSW` para borrar las dos caches legacy en `activate`. `verify-sw.mjs` exige ese `importScripts` y el archivo en el artefacto. 59 tests verdes, incluidos los de promesas diferidas (sin montaje ni publicación antes de la purga) y los de `activate` con `self`/`caches` falsos. Gates repetidos tras la corrección: lint, tests, build, verify-sw, `npm audit --audit-level=moderate` y `npm ls --all` verdes; `sw.js` generado contiene `importScripts("sw-cleanup.js")` y `sw-cleanup.js` llega al artefacto con `activate` y ambos nombres. CI de la corrección: Actions run `41580895922` sobre `b502bea` con los tres jobs verdes.

Commits: `3ddfe07` (caracterización y tests), `0938c88` (corrección PWA y limpieza legacy), `0e114f1` (documentación). Evidencia CI remoto: Actions run `41580029108` sobre `hardening/pwa-private-cache` con `ci`, `postgres-concurrency` y `container-security` verdes; el job `ci` ejecutó `verify-sw.mjs` tras el build.

## Última sesión cerrada — inmutabilidad de pedidos y pallets finalizados (H-046)

Rama `hardening/finalized-entity-immutability`, creada desde `origin/hardening/pwa-private-cache` (`7f35674`, verificado descendiente de `e0a9883` con working tree limpio). Se aplicaron `BE-VALID`, `BE-TX`, `BE-API`, `BE-ERR`, `BE-DATA`, `BE-ARCH`, `SEC-AUTHZ`, `SEC-INPUT`, `SEC-LOG`, `QA-INVARIANT`, `QA-CONTRACT`, `QA-DATA`, `QA-RISK`, `QA-RESILIENCE`, `DOMINIO.md`, `FE-MUTATION`/`FE-DATA`/`FE-FORM` (revisión de consumidores), D-020, D-025, D-026 y H-045/H-046. Decisión de negocio ya aprobada por el usuario: `done` es inmutable, `paused` sin cambios, sin GAP.

1. Guarda central: `FinalizationService::lockPalletForWrite`/`lockOrderForWrite` toman `FOR SHARE` sobre la autoridad y releen el estado (serializa contra el `FOR UPDATE` de finalize/reopen); `assert*Writable` lanza `DomainConflictException` → `409` para callbacks de subida (compensa el archivo). `POST /orders/{order}/reopen` agrega la reapertura auditada que faltaba.
2. H-046: PATCH de estado corre en transacción con `FOR UPDATE`; `done` actual u objetivo → `409`; `open`↔`paused` conservado con nuevos logs `*_status_changed`.
3. Escritores cubiertos: attach/detach (ambos lados), import, items add/update, bases create/update/destroy/migrate/adjust (ítems de pedido `done` incluidos), fotos pallet/base/ticket, anotaciones, tickets, trigger-ocr + job OCR (`writePhotoWhileOrderOpen`: lock pedido + lock foto + escritura en una sola transacción; descarta resultado si el pedido finalizó), pendientes, faltantes públicos y su revisión, borrados de entidad web/admin (admin storage ahora con lock real dentro de transacción), uploads del bot y creación de base por Telegram (ahora vía `PalletBaseService`).
4. Frontend (revisión de consumidores): `updateStatus` apuntaba a `/…/status` inexistente → corregido a `/orders/{id}` y `/pallets/{id}`; acción "Reabrir pedido" en `OrderDetailActions` con `useOrderDetail::reopen`.
5. Tests: `FinalizedEntityImmutabilityTest` (≈35 casos SQLite: rechazo 409 sin efectos en cada escritor, compensación de archivos, paused con auditoría, mutabilidad restaurada tras reopen). PostgreSQL: escenarios con compuerta corregidos — finalize pallet vs delete foto ya no acepta escritura posterior (done ⇒ delete 409 y foto intacta; delete primero ⇒ finalize reevalúa) y finalize pedido vs PATCH item igual — más dos nuevos (finalize pallet vs crear base; finalize pedido vs PATCH estado) y dos de OCR (`test:ocr-persist`, comando exclusivo de `APP_ENV=testing`, invoca `writePhotoWhileOrderOpen`): finalize confirma primero por cola FIFO y la persistencia incremental y final se descartan, ×5 iteraciones.

Corrección post-revisión: Pint aplicado a los 4 archivos en rojo; OCR reescrito al patrón transaccional (se eliminó el check-then-write); guards auditados — todos los locks comparten transacción con su escritura, incluido `StorageController` admin que ahora bloquea dentro de `DB::transaction`.

Segunda corrección: `admin/storage` ya no ejecuta `Storage::delete()` con la transacción abierta — dentro de la tx corta sólo quedan lock FOR UPDATE de la entidad, re-lectura del estado `done`, delete de filas, activity log y `StorageCleanupService::scheduleDeletion` (intenciones durables + dispatch `afterCommit`, D-018/D-027); un crash recupera por `storage:retry-pending-deletions`. Tests nuevos: `AdminStorageDeletionTest` (6 casos: 409 sin efectos, intención por archivo, cero I/O en tx con `Queue::fake`, recuperación por barrido, idempotencia, auditoría). Se corrigieron además el mensaje `409` de adjust-item (contrato existente), los conteos acotados de queries (+1 lock `orders` en adjust y migrate), el import faltante de `ActivityLogger` y los errores PHPStan (`ticket()` genérico, `getKey()` en uniones Model, baseline reducido 2→1 en TelegramBotController). Gates locales con PHP 8.4.27: `pint --test` verde, PHPStan sin errores, suite SQLite completa 322 tests verdes (2 skipped por flag), `composer audit` sin advisories.

Corrección del gate PostgreSQL (run 41585098217 falló): `test_finalize_de_pedido_vs_patch_de_estado` exigía exactamente {200,409}, pero el PATCH puede tomar el FOR UPDATE primero, escribir `paused` y finalizar luego — `paused` no bloquea la finalización, así que ambos 200 es un orden legal (la escritura precede al commit de finalize). Contrato corregido: finalize siempre 200 con pedido `done`, PATCH 200-auditado (ganó el lock) o 409; ramas delete-foto y crear-base ahora exigen que el finalize perdedor responda 409. Todos los escenarios repiten ×5.

Evidencia CI: Actions run `41587490864` sobre `3388488` con `ci`, `postgres-concurrency` y `container-security` verdes.

## Última sesión cerrada — inventario de route bindings bigint (H-050)

Rama `audit/bigint-route-bindings`, creada desde `origin/security/symfony-advisories-2026-11-04` (`734af12`, verificado como HEAD de la base con working tree limpio). Se aplicaron `BE-API`, `BE-ERR`, `BE-DATA`, `BE-VALID`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `BIBLIAS-GOBERNANZA.md` y D-031. Alcance: sólo auditoría y caracterización — dos suites nuevas, trigger `audit/**` en el workflow y documentación. Sin solución transversal, sin `whereNumber()` masivo, sin modelos tocados, sin avance de H-020 y sin frontend.

1. Inventario: 17 parámetros dinámicos en `routes/api.php` clasificados en binding implícito sobre bigint (`{order}` ×18 rutas, `{pallet}` ×22, `{customer}`, `{item}`, `{ticket}` ×6, `{photo}` tickets ×4, `{base}` ×4, `{user}` ×2, `{missingItemRequest}`), resolución manual sobre bigint (`{base}` ×4, `{photo}` ×4 en fotos de pallet/base y anotaciones), `{pendingItem}` ya protegido con `resolveRouteBinding`, `{id}` de admin storage con type-hint `int`, `{id}` de `/auth/verify` (método inexistente), `{token}` con regex y `{ean}` escalar. Matriz completa en `AUDITORIA.md` H-050.
2. Caracterización SQLite (`tests/Feature/Routing/BigintRouteBindingCharacterizationTest.php`, 16 tests/122 assertions): todo segmento no numérico (`abc`, `12abc`, `-1`, `1.5`, overflow) devuelve `404` en bindings implícitos y resoluciones manuales — la comparación `id = 'abc'` simplemente no encuentra fila. Registrado como divergencia, no como evidencia de seguridad.
3. Caracterización PostgreSQL (`tests/Integration/Postgres/BigintRouteBindingCharacterizationTest.php`, grupo `postgres`): cada caso captura la excepción real sin handler (`QueryException` SQLSTATE `22P02`/`22003` para bindings y resoluciones manuales, `TypeError` para el `int $id`, `Error` para la ruta muerta, `ModelNotFoundException` para `-1` e ids inexistentes) y luego acredita el `500` genérico con `error_id` — ningún `500` ajeno se cuenta como `22P02`. Nominados para reemplazo por tests de contrato 404 durante la corrección.
4. Precedencia medida: `auth:sanctum` (401) → binding (404/500) → `user.active` (401) → `has.role`/`admin` (403) → Form Request. Anónimo recibe 401 antes del binding; inactivo, sin-rol y no-admin reciben el resultado del binding antes que su 401/403. Por eso `whereNumber()` queda descartado para rutas autenticadas (convertiría el 401 en 404 en el matching).
5. Pertenencia de anidados: Laravel resuelve hijos por id global; controladores/servicios verifican padre y responden `404` — ningún hijo ajeno se opera como propio. Sin hallazgo de ownership.
6. Hallazgos nuevos: `{id}` int de admin storage devuelve `500` por `TypeError` en **ambos** motores (variante PHP del defecto, no depende de PostgreSQL) y las rutas `/auth/verify/{id}` + `/auth/email/resend` apuntan a métodos inexistentes → nuevo hallazgo H-052. H-050 pasa de cerrado a **parcial** en `AUDITORIA.md`/`PLAN.md` con la matriz separando protegido/vulnerable/no aplica; el plan de corrección por familias y las alternativas (resolución por modelo, binding explícito, mecanismo común, `whereNumber`) quedan registrados sin elegir arquitectura.
7. Corrección documental menor: la evaluación de alcanzabilidad de H-042 decía "ninguna" superficie Symfony era ejercida; corregido a "la mayoría no se alcanzaba directamente" con `Request::getBaseUrl()` sí alcanzable por request, mitigado por proxy y ya parchado. Sin tocar el cierre ni la evidencia.
8. Gates locales (PHP 8.4.24, Composer 2.10.2): `pint --test` verde, PHPStan 89 archivos sin errores ni baseline nuevo, suite SQLite completa 394 tests/1601 assertions (2 skips preexistentes de benchmark), `composer audit` → 0 advisories. Grupo `postgres` y build de imagen no corren en esta estación (sin servidor PG ni Docker); los acredita CI.

Commits: `6c3e886` (inventario y tests de caracterización + trigger `audit/**`), `744d3c0` (documentación, matriz H-050, plan de corrección y corrección H-042/H-052) y el de evidencia CI. Actions run `41965492370` sobre `744d3c0` con `ci`, `postgres-concurrency` y `container-security` verdes; el run `41965294771` sobre `6c3e886` también quedó verde en los tres jobs — allí el grupo `postgres` acreditó el `500`/`22P02` vigente en PostgreSQL 17 (los tests de caracterización afirman la excepción real y el cuerpo genérico).

## Sesión anterior — advisories Symfony del 2026-11-04 (H-042)

Rama `security/symfony-advisories-2026-11-04`, creada desde `origin/hardening/pending-item-route-binding` (`7ccd2e0`, verificado como HEAD de la base con working tree limpio). Se aplicaron `DO-SUPPLY`, `DO-CI`, `DO-GATE`, `SEC-SUPPLY`, `SEC-GATE`, `QA-SEC`, `QA-RISK`, `QA-GATE`, `BE-GATE` y D-004/D-029 como precedentes (aquí hubo parche directo: no aplicó excepción). Alcance: sólo `pallet-backend/composer.lock` y documentación; sin cambios de código, constraints ni frontend.

1. Evidencia previa: `composer audit --format=json` reportó 8 advisories en 5 paquetes, todos publicados el 2026-11-04 — `symfony/http-foundation` 7.4.22 (GHSA-xg2q-4rrq-657q trusted proxies `private_ranges`, CVE-2026-118514 HEAD vs `MethodRequestMatcher`, GHSA-3h27-hjv7-fqjx path rules, GHSA-5mx8-mwrp-5693 host en URLs generadas), `symfony/http-kernel` 7.4.22 (GHSA-wg5q-m2ww-f3c9 fragmentos inline + payloads CSV/YAML), `symfony/routing` 7.4.22 (CVE-2026-118516 host placeholders), `symfony/filesystem` 8.1.5 (GHSA-6prc-h956-hxjq prefijo `://` como raíz) y `symfony/yaml` 8.1.10 (GHSA-hwfg-qwvh-2wfx parseo exponencial/cuadrático). Rangos afectados parcheados en 7.4.23 y 8.1.11.
2. Fuentes oficiales: `symfony.com/blog/symfony-7-4-23-released` (2026-11-04) y changelog `v8.1.10...v8.1.11` de `symfony/symfony`; ambos releases son security releases del mismo día.
3. Alcance de dependencias: `http-foundation`/`http-kernel`/`routing` los exige `laravel/framework ^7.2.0` (rama 7.4); `filesystem` lo exige `aws/aws-sdk-php` (cliente R2, producción); `yaml` sólo llega por `laravel/sail` (`require-dev`, fuera de la imagen `--no-dev`).
4. Actualización mínima: `composer update symfony/http-foundation symfony/http-kernel symfony/routing symfony/filesystem symfony/yaml` → exactamente 5 updates, 0 installs, 0 removals; diff del lock limitado a versión/reference/time de esos 5 paquetes. Sin `--with-all-dependencies` (no hizo falta), sin tocar `composer.json`, sin ignores.
5. Alcanzabilidad evaluada por advisory (detalle en `AUDITORIA.md` H-042): firewall Symfony Security, fragmentos ESI/HInclude, matchers compilados y el shortcut `private_ranges` no son ejercidos por Laravel; `yaml` es dev-only; `filesystem` no recibe paths externos; `getBaseUrl()` sí corre por request pero el host lo fija el proxy. Se parchó todo igual: existía versión compatible y `DO-SUPPLY` no admite "no alcanzable" como excusa del audit.
6. Gates locales (PHP 8.4.27, Composer 2.10.2): `composer validate` OK, `composer install --dry-run` "Nothing to install" (lock sincronizado), `composer audit` → 0 advisories, `pint --test` verde, PHPStan 89 archivos sin errores ni baseline nuevo, suite SQLite completa 378 tests/1479 assertions (2 skips preexistentes). Grupo `postgres` y build de imagen no corren en esta estación (sin servidor PG ni Docker); los acredita CI.
7. Verificación de superficies: `bootstrap/app.php` sólo define aliases de middleware (sin `trustProxies`); `TrustProxies` de Laravel usa IPs explícitas o `*`, nunca `private_ranges`; no hay `MapRequestPayload`, `_fragment` ni uso de `symfony/routing` en `app/`; uploads pasan por `league/flysystem`, no por `symfony/filesystem`.

Commits: `1567882` (lockfile), `6b84017` (documentación) y `c69f87b` (trigger `security/**` en el workflow). El patrón de branches del workflow no cubría `security/*`, así que se agregó de forma aditiva para que el gate exigido pudiera ejecutarse; ningún check se debilitó. Actions run `41947422812` sobre `c69f87b` con `ci` (incluye `composer audit` en 0 advisories), `postgres-concurrency` y `container-security` verdes.

## Sesión anterior — route binding numérico de pending items (H-050)

Rama `hardening/pending-item-route-binding`, creada desde `origin/hardening/order-attach-pallet-validation` (`cc5bedc`, verificado como HEAD de la base con working tree limpio y descendiente de `c25ca82`). Se aplicaron `BE-API`, `BE-VALID`, `BE-ERR`, `BE-DATA`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DOMINIO.md` y D-031. Alcance: sólo `PATCH`/`DELETE /pending-items/{pendingItem}` y la resolución de `PendingItem $pendingItem`; H-049 sin tocar, sin GAP.

1. Caracterización previa (`2f2a502`): `PendingItemRouteBindingContractTest` con 11 tests/43 assertions congeló la precedencia vigente — `auth:sanctum` (401) → `SubstituteBindings` (404/500) → `user.active` (401) → `has.role` (403) → Form Request. El binding corre antes que `user.active` y `has.role`: un inactivo o sin-rol recibe el resultado del binding antes que su 401/403. En SQLite todo id inválido (`'abc'`, `'12abc'`, `'1.5'`, `'-1'`, overflow, caracteres codificados) devolvía 404, con cero filas y cero logs.
2. Evidencia del defecto: `PendingItemRouteBindingTest` (gate `postgres`) acreditó el `500` real en PATCH y DELETE para `'abc'` antes del fix — el segmento llega sin tipo a la comparación `bigint` y PostgreSQL responde `SQLSTATE[22P02]`, traducido por el handler global al 500 genérico.
3. Solución (`911a041`): `PendingItem::resolveRouteBinding` devuelve `null` para segmentos que no son un entero no negativo dentro del rango bigint (`filter_var` + `min_range: 0`); el framework emite el `404` estándar (`ModelNotFoundException`) en el mismo punto de precedencia. Se descartó `whereNumber()` porque falla en el matching de ruta, antes de cualquier middleware, y convertiría el `401` de anónimo en `404`. Sin casts permisivos ni captura de `QueryException`.
4. Tests posteriores: el test PostgreSQL se actualizó deliberadamente al contrato 404 (documentado como evidencia antes/después); `'abc'`/`'12abc'`/`'1.5'`/`'-1'`/overflow → 404 en ambos métodos, ids numéricos inexistentes → 404, válidos → flujo normal con auditoría, y el `409` de pedido `done` conservado para ids válidos.
5. Gates locales: `pint --test` verde, PHPStan sin errores ni baseline nuevo, suite SQLite 378 tests/1479 assertions (2 skips benchmark preexistentes), grupo `postgres` completo 37 tests/468 assertions contra PostgreSQL 17.11 local y `composer audit` sin avisos. Frontend sin cambios.

Evidencia funcional: commits `2f2a502`, `911a041` y `2344612`. Actions run `41606237868` sobre `2344612` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: uniformización de `bail` y guardas de binding en las demás familias (bajo H-020: bindings implícitos `{order}`, `{pallet}`, `{item}`, etc. comparten la misma forma de defecto, no verificados en este bloque) y H-049 abierto para una rebanada de idioma/UX.

## Sesión anterior — validación de attach-pallet (H-020/H-050)

Rama `hardening/order-attach-pallet-validation`, creada desde `origin/hardening/missing-item-request-validation` (`c25ca82`, verificado como HEAD de la base con working tree limpio y descendiente de `055eb45`). Se aplicaron `BE-VALID`, `BE-API`, `BE-ERR`, `BE-TX`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-INVARIANT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DOMINIO.md`, D-020, D-025 y D-031. Alcance: sólo `OrderController::attachPallet`; H-049 quedó sin tocar y no hubo GAP (el patrón `bail`+`integer`+`exists` ya estaba gobernado).

1. Caracterización previa (`1da6eff`): `AttachPalletValidationContractTest` con 16 tests/58 assertions congeló el contrato — `401` anónimo e inactivo, `403` de `has.role` aun con payload inválido, `404` de binding antes del `403` y de la validación, `422` con cuerpo exacto y orden de claves, cero pivot y cero activity logs ante fallo, `201` con `message`/`pallet`/`pallets`, `409` de asociación repetida y de pedido o pallet `done` sin efectos, campos extra ignorados, string numérico que asocia y Telegram sólo en el éxito.
2. Hallazgo de la caracterización: con `integer` antes de `exists`, Laravel 12 ya omite la regla `exists` tras un fallo previo del mismo atributo (`hasNotFailedPreviousRuleIfPresenceRule`, "to avoid possible database type comparison errors"), así que `'abc'` ya devolvía `422` `validation.integer` — el `500` `22P02` de H-050 no se materializaba en este endpoint. El inventario de H-050 se corrigió en consecuencia: las reglas restantes con `integer` previo están cubiertas por la misma guarda y el `500` real sigue sólo en el route binding de `/pending-items/{pendingItem}`.
3. Refactor (`5c3db71`): `AttachPalletToOrderRequest` con `authorize()` en `true` (autorización en `auth:sanctum`, `user.active` y `has.role`), reglas `['bail','required','integer','exists:pallets,id']` como array y el controlador consumiendo `validated()`. `bail` hace explícita la garantía H-050 sin depender del detalle interno del validador. Sin cambio de contrato observable: los 16 tests pasaron sin modificaciones.
4. Evidencia PostgreSQL: `AttachPalletIdValidationTest` (gate `postgres`) prueba `'abc'` → `422` `validation.integer` sin `22P02` ni efectos, entero inexistente → `422` `validation.exists` y string numérico → `201`. La carrera cruzada `attachPallet`/`attachOrder` del gate siguió verde (`201`/`409`, una fila pivot, un log). Grupo `postgres` completo local: 35 tests/450 assertions contra PostgreSQL 17.11.
5. Gates locales con PHP 8.4.24/8.4.27: `pint --test` verde, PHPStan sin errores ni baseline nuevo (`--memory-limit=1G`), suite SQLite completa 367 tests/1436 assertions (2 skips de benchmark preexistentes) y `composer audit` sin avisos. Frontend sin cambios.

Evidencia funcional: commits `1da6eff`, `5c3db71` y `4680292`. Actions run `41598502797` sobre `4680292` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: resto del inventario de H-020 (12 controladores + listados) y de H-050 (uniformizar `bail` en las familias restantes y el route binding no numérico), y H-049 abierto para una rebanada de idioma/UX.

## Sesión anterior — validación de solicitudes de faltantes (H-020/H-050)

Rama `hardening/missing-item-request-validation`, creada desde `origin/hardening/finalized-entity-immutability` (`055eb45`, verificado como HEAD de la base con working tree limpio). Se aplicaron `BE-VALID`, `BE-API`, `BE-ERR`, `BE-TX`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-ABUSE`, `SEC-LOG`, `QA-CONTRACT`, `QA-INVARIANT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DOMINIO.md` y D-031. Alcance: sólo `MissingItemRequestController`; H-049 quedó sin tocar.

1. Caracterización previa (`ad8043a`): `MissingItemRequestValidationContractTest` con 29 tests/82 assertions congeló el contrato — `401` anónimo, `403` de `admin` con cuerpo `{"error": ...}` (distinto del `message` de sanctum), `404` de binding antes del `403`, `404` de token desconocido antes de validar, `422` estándar con orden de claves según declaración, pertenencia ítem/pedido `422` sin `errors`, techo de cantidad, anti-duplicado `409`, `409` de pedido `done` tanto en el alta pública como en la revisión, `429` del throttle `public-order-write`, allowlist de campos y cero filas/logs ante fallo.
2. Refactor (`9abe2b2`): `IndexMissingItemRequestsRequest`, `StoreMissingItemRequestRequest` y `UpdateMissingItemRequestRequest` con las mismas reglas en el mismo orden y `authorize()` en `true`. El store conserva la precedencia `404` del token resolviéndolo en `prepareForValidation` con `HttpResponseException` (cuerpo exacto `{"message":"Pedido no encontrado"}` en cualquier `APP_DEBUG`). Pertenencia, techo, anti-duplicado y la revisión transaccional quedaron en sus límites; nada de lógica de negocio se movió al Form Request.
3. Cambios de contrato deliberados: `order_item_id` pasó a `['bail','required','integer','exists:order_items,id']` (H-050 — antes no tenía ni `integer`, así que `'abc'` daba `422` `validation.exists` en SQLite y `500` `22P02` en PostgreSQL) y el filtro `status` del index pasó de lectura cruda (valor inválido → `200` lista vacía) a `in:` (`422` `validation.in`), criterio consistente con la familia de pendientes y gobernado en `D-032`. Los tests de caracterización fijaron el `200 []` y el `validation.exists` previos; sólo esos dos se modificaron deliberadamente para fijar el contrato nuevo, el resto pasó sin cambios.
4. Evidencia PostgreSQL: `MissingItemRequestIdValidationTest` (gate `postgres`) prueba `'abc'` → `422` `validation.integer` sin `22P02` ni efectos, entero inexistente → `422` `validation.exists` y string numérico → `201`. El grupo `postgres` completo corrió en CI, incluida la carrera de dos aprobaciones concurrentes (`200`/`409`, un pendiente y un log) — la atomicidad de la revisión no se rompió.
5. Consumidor frontend revisado para `D-032`: `usePendingItemsPage` no envía `status` y trata cualquier error como toast (nunca lista vacía); `RequestCard` sólo emite `approved`/`rejected`. Sin cambios de frontend.
6. Gates locales con PHP 8.4.27: `pint --test` verde, PHPStan sin errores ni baseline nuevo (`--memory-limit=1G`), suite SQLite completa 351 tests/1378 assertions (2 skips de benchmark preexistentes) y `composer audit` sin avisos. Frontend sin cambios.

Evidencia funcional: commits `ad8043a` y `9abe2b2`. Actions run `41591367510` sobre `9abe2b2` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: resto del inventario de H-020 (12 controladores + listados) y de H-050 (reglas `exists` sin `bail` en otras familias y el route binding no numérico), y H-049 abierto para una rebanada de idioma/UX.

## Última sesión cerrada — familia admin de bindings bigint (H-050)

Rama `hardening/admin-bigint-route-bindings`, creada desde `origin/audit/bigint-route-bindings` (`1cebe12`, verificado como HEAD de la base con working tree limpio). Se aplicaron `BE-API`, `BE-ERR`, `BE-DATA`, `BE-ARCH`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, D-007, D-031 y la matriz H-050 de `AUDITORIA.md`. Alcance: sólo `{user}` (PATCH role, POST toggle-active), `{missingItemRequest}` (PATCH review) y el refactor de `{pendingItem}` al mecanismo común; sin frontend, sin H-052 ni H-020/H-049.

1. Mecanismo (D-033): trait `App\Models\Concerns\RejectsInvalidIntegerRouteBindings`. La guarda sólo aplica cuando el binding apunta a la PK entera del modelo (campo nulo → route key = key name, `getKeyType() === 'int'`): `filter_var(FILTER_VALIDATE_INT, min_range: 0)` rechaza con `null` → `ModelNotFoundException` → `404` dentro de `SubstituteBindings`, antes de la consulta por PK; los válidos se normalizan a `int` y delegan en `resolveRouteBindingQuery`. Bindings con campo explícito y PKs string conservan la resolución por defecto; `resolveSoftDeletableRouteBinding` recibe la misma guarda vía `withoutGlobalScope(SoftDeletingScope::class)` (equivalente al `withTrashed` del framework, expresión tipada para PHPStan). `whereNumber()` descartado: rechaza en el matching de ruta y convertiría el `401` de anónimo en `404`.
2. Aplicación: `User`, `MissingItemRequest` y `PendingItem` usan el trait; la `resolveRouteBinding` duplicada de `PendingItem` se eliminó conservando su matriz (inválido/inexistente → 404, válido → flujo, precedencias intactas). Sin `BaseModel` ni cambio de herencia.
3. Tests: `AdminRouteBindingContractTest` nuevo en SQLite (14 tests) y espejo en grupo `postgres` — segmentos inválidos (`abc`, `12abc`, `1.5`, `-1`, `01`, overflow) → `404` con prueba de no-consulta por `DB::listen`, id numérico inexistente → `404` con la consulta emitida, precedencias `401`/`404`/`403`/`422`, flujos admin con revocación de tokens y auditoría D-007, revisión de faltante con pendiente derivado y log, `409` de segunda revisión y de pedido `done`, cero efectos ante binding inválido y casos límite del filtro (`+id`, espacios, ceros a la izquierda). `BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) quedó sólo con familias pendientes: los casos admin/`{pendingItem}` migraron a contrato 404 y los no corregidos siguen caracterizando el `500`/`22P02` temporal.
4. Gates locales (PHP 8.4.27): `pint --test` verde, PHPStan sin errores ni baseline nuevo (`--memory-limit=1G`), suite SQLite completa 408 tests/1668 assertions (2 skips de benchmark preexistentes), grupo `postgres` completo 52 tests/708 assertions contra PostgreSQL 17.11 local y `composer audit` → 0 advisories. Frontend sin cambios.
5. Deuda restante exacta: 7 bindings implícitos sin protección (`{order}` ×18 rutas, `{pallet}` ×22, `{ticket}` ×6, `{photo}` de tickets ×4, `{base}` ×4, `{customer}` ×1, `{item}` ×1), las resoluciones manuales de `{base}`/`{photo}` en fotos y anotaciones, y el `{id}` int de admin storage (`TypeError`, ambos motores). H-050 sigue **parcial**; el trabajo por familias continúa bajo H-020.

Commits: `6e67373` (trait + tests), `39fb906` (documentación) y el de evidencia CI. Actions run `41970190863` sobre `39fb906` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: siguientes familias de bindings bigint con el trait (núcleo anidado `{order}`/`{pallet}`/`{ticket}`/`{photo}`, simples `{customer}`/`{item}`/`{base}`), resoluciones manuales `{base}`/`{photo}` (normalización propia en cada punto), `{id}` de admin storage, resto de H-020 y H-049.

## Última sesión cerrada — núcleo order/pallet de bindings bigint (H-050)

Rama `hardening/order-pallet-bigint-bindings`, creada desde `origin/hardening/admin-bigint-route-bindings` (`042fac7`, verificado como HEAD de la base con working tree limpio). Se aplicaron `BE-API`, `BE-ERR`, `BE-DATA`, `BE-ARCH`, `BE-TX`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DOMINIO.md`, `BIBLIAS-GOBERNANZA.md`, D-006, D-020, D-026, D-031, D-033 y la matriz H-050 de `AUDITORIA.md`. Alcance: sólo `{order}` (18 rutas) y `{pallet}` (22 rutas, una compartida con `{order}`); sin `{ticket}`/`{photo}`/`{base}`/`{customer}`/`{item}`, sin resoluciones manuales, sin admin storage `{id}`, sin H-052, sin H-020/H-049 y sin frontend.

1. Mecanismo: el trait existente `RejectsInvalidIntegerRouteBindings` (D-033) aplicado a `Order` y `Pallet` — sin copiar `resolveRouteBinding`, sin tocar el trait, controladores ni servicios, sin `whereNumber()` ni scoped bindings. La guarda sólo aplica a la PK entera: segmento no entero ≥ 0 dentro del rango bigint → `null` → `ModelNotFoundException` → `404` en `SubstituteBindings`, antes de la consulta por PK.
2. Inventario automático: `route:list` + test estructural — exactamente 18 rutas con `{order}` y 22 con `{pallet}` (39 únicas, `detach-pallet` tiene ambos); cada acción declara el parámetro con el type-hint `Order`/`Pallet` correspondiente, que es lo que habilita el binding implícito protegido.
3. Tests: `OrderPalletRouteBindingContractTest` nuevo en SQLite (14 tests/550 assertions) y espejo en grupo `postgres` (6 tests/439 assertions). Segmentos inválidos (`abc`, `12abc`, `1.5`, `-1`, `01`, overflow `99999999999999999999`/`9223372036854775808`) → `404` en las 40 rutas con prueba de no-consulta por `DB::listen` (`orders`/`pallets` y, en anidadas, `order_tickets`/`order_ticket_photos`/`pallet_bases`); numérico inexistente → `404` con la consulta emitida; válido → flujo normal; precedencias `401`/`404`/`403`/`422`/`409` (`done` sólo después de resolver el binding); casos límite del filtro (`+id`, espacios aceptados; ceros a la izquierda rechazados). `excepcionDe` en PostgreSQL acredita `ModelNotFoundException` — las clases 22 (`22P02`/`22003`) desaparecieron para esta familia.
4. `BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) quedó sólo con familias vulnerables: los casos `{order}`/`{pallet}` migraron a contrato 404 y las precedencias/deuda se re-expresaron sobre `{customer}`, `{item}`, `{ticket}`, `{photo}`, `{base}` y las resoluciones manuales.
5. Gates locales (PHP 8.4.27): `pint --test` verde, PHPStan sin errores ni baseline nuevo (`--memory-limit=1G`), suite SQLite completa 422 tests/2207 assertions (2 skips de benchmark preexistentes), grupo `postgres` completo 58 tests/1090 assertions contra PostgreSQL local (incluye `FinalizationConcurrencyTest`, `FinalizedEntityImmutabilityTest`, `OrderPalletAssociationTest`, stock/migración y OCR/fotos sin cambios de contrato) y `composer audit` → 0 advisories. Frontend sin cambios.
6. Deuda restante exacta: 5 bindings implícitos sobre bigint sin protección — `{ticket}` (6 rutas), `{photo}` de tickets (4), `{base}` de PalletBaseController (4), `{customer}` (1), `{item}` (1) — las resoluciones manuales de `{base}`/`{photo}` en fotos y anotaciones, y el `{id}` int de admin storage (`TypeError` en ambos motores). H-050 sigue **parcial**; el trabajo por familias continúa bajo H-020.

Commits: `a4a3c96` (trait + tests), `ca9467f` (documentación) y el de evidencia CI. Actions run `41978757215` sobre `ca9467f` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: siguientes familias de bindings bigint con el trait (`{ticket}`/`{photo}` de tickets, `{base}` de PalletBaseController, `{customer}`, `{item}`), resoluciones manuales `{base}`/`{photo}` (normalización propia en cada punto), `{id}` de admin storage, resto de H-020 y H-049.

## Última sesión cerrada — familia ticket/photo de bindings bigint (H-050)

Rama `hardening/ticket-photo-bigint-bindings`, creada desde `origin/hardening/order-pallet-bigint-bindings` (`e17e44c`, verificado como HEAD de la base con working tree limpio). Se aplicaron `BE-API`, `BE-ERR`, `BE-DATA`, `BE-ARCH`, `BE-TX`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-INVARIANT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DOMINIO.md`, `BIBLIAS-GOBERNANZA.md`, D-031, D-033 y la matriz H-050 de `AUDITORIA.md`. Alcance: sólo `{ticket}` (6 rutas) y `{photo}` de tickets con binding implícito a `OrderTicketPhoto` (4 rutas); sin `{base}`/`{customer}`/`{item}`, sin resoluciones manuales de fotos/bases/anotaciones, sin admin storage `{id}`, sin H-052, sin H-020/H-049 y sin frontend.

1. Mecanismo: el trait existente `RejectsInvalidIntegerRouteBindings` (D-033) aplicado a `OrderTicket` y `OrderTicketPhoto` — sin copiar `resolveRouteBinding`, sin tocar el trait, controladores ni servicios, sin `whereNumber()` ni scoped bindings ni cambios de routing. La guarda sólo aplica a la PK entera: segmento no entero ≥ 0 dentro del rango bigint → `null` → `ModelNotFoundException` → `404` en `SubstituteBindings`, antes de la consulta por PK.
2. Inventario automático: `route:list` — 8 rutas de la familia ticket (6 con `{ticket}` + las 4 con `{photo}` implícito a `OrderTicketPhoto`, todas anidadas bajo `{order}` y `{ticket}`); los `{photo}` de pallets/bases/anotaciones se resuelven a mano con escalar `$photoId` y quedaron fuera. `trigger-ocr` lleva `throttle:10,1` además del stack común `auth:sanctum` → `user.active` → `has.role`.
3. Tests: `TicketPhotoRouteBindingContractTest` nuevo en SQLite (14 tests/190 assertions) y espejo en grupo `postgres` (8 tests/199 assertions). Segmentos inválidos (`abc`, `12abc`, `1.5`, `-1`, `01`, overflow `99999999999999999999`/`9223372036854775808`) → `404` en las 10 rutas con prueba de no-consulta por `DB::listen` (`order_tickets`/`order_ticket_photos`); numérico inexistente → `404` con la consulta emitida; válido → flujo normal (DELETE ticket, POST photo con `Storage::fake`, DELETE photo con intención durable, ocr-status, highlights `ready:false`, trigger-ocr con `Queue::fake` → `ProcessTicketOcr` encolado); precedencias `401`/`404`/`403`/`409` (`done` sólo después de resolver el binding); ownership verificado — ticket/foto ajenos al padre → `404` sin tocar filas ni auditoría; padre inválido corta antes de los bindings hijos. Test estructural: inventaría las rutas y exige 6 `{ticket}` + 4 `{photo}`→`OrderTicketPhoto` con el type-hint correcto y el trait en ambos modelos. En PostgreSQL, `excepcionDe` acredita `ModelNotFoundException`: antes del trait, `DELETE tickets/abc` y `GET .../photos/abc/ocr-status` producían `QueryException` `22P02` → `500` (caracterización previa 9 tests/118 assertions).
4. `BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) quedó sólo con familias vulnerables: los casos `{ticket}`/`{photo}` migraron a contrato 404 y la deuda se re-expresó sobre `{base}`, `{customer}`, `{item}` y las resoluciones manuales.
5. Gates locales (PHP 8.4.27): `pint --test` verde, PHPStan sin errores ni baseline nuevo (`--memory-limit=1G`), suite SQLite completa 435 tests/2386 assertions (2 skips preexistentes), grupo `postgres` completo 66 tests/1280 assertions contra PostgreSQL local (incluye `FinalizationConcurrencyTest`, `FinalizedEntityImmutabilityTest`, storage/fotos/OCR sin cambios de contrato) y `composer audit` → 0 advisories. Frontend sin cambios.
6. Deuda restante exacta: 3 bindings implícitos sobre bigint sin protección — `{base}` de PalletBaseController (4 rutas), `{customer}` (1), `{item}` (1) — las resoluciones manuales de `{base}`/`{photo}` en fotos y anotaciones, y el `{id}` int de admin storage (`TypeError` en ambos motores). H-050 sigue **parcial**; el trabajo por familias continúa bajo H-020.

Commits: `4e5669d` (trait en modelos), `041f6d9` (tests de contrato), `d1cdbf7` (caracterización), `3e25af5` (documentación) y el de evidencia CI. Actions run `41985644742` sobre `3e25af5` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: siguientes familias de bindings bigint con el trait (`{base}` de PalletBaseController, `{customer}`, `{item}`), resoluciones manuales `{base}`/`{photo}` (normalización propia en cada punto), `{id}` de admin storage, resto de H-020 y H-049.

## Última sesión cerrada — familia pallet-base de bindings bigint (H-050)

Rama `hardening/pallet-base-bigint-bindings`, creada desde `origin/hardening/ticket-photo-bigint-bindings` (`c44f505`, verificado como HEAD de la base con working tree limpio). Se aplicaron `BE-API`, `BE-ERR`, `BE-DATA`, `BE-ARCH`, `BE-TX`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-INVARIANT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DOMINIO.md`, `BIBLIAS-GOBERNANZA.md`, D-020, D-026, D-031, D-033 y la matriz H-050 de `AUDITORIA.md`. Alcance: sólo los 4 bindings implícitos `{base}` de `PalletBaseController` (`PATCH` update, `PATCH` adjust-item, `DELETE` destroy, `POST` migrate); sin resoluciones manuales `{base}`/`{photo}` de `PalletBasePhotoController`/`PhotoAnnotationController`, sin `{customer}`/`{item}`, sin admin storage `{id}`, sin H-052, sin H-020/H-049 y sin frontend.

1. Mecanismo: el trait existente `RejectsInvalidIntegerRouteBindings` (D-033) aplicado a `PalletBase` — sin copiar `resolveRouteBinding`, sin tocar el trait, controladores ni servicios, sin `whereNumber()` ni middleware ni regex duplicadas. La guarda sólo aplica a la PK entera: segmento no entero ≥ 0 dentro del rango bigint → `null` → `ModelNotFoundException` → `404` en `SubstituteBindings`, antes de la consulta por PK.
2. Inventario automático: `route:list` — exactamente 4 rutas con `{base}` implícito a `PalletBase` (las 4 acciones declaran `PalletBase $base`, verificado por reflexión en el test estructural); las otras 4 rutas con `{base}` en la URL (`POST`/`DELETE` fotos de base, `GET`/`POST` anotaciones) reciben `$baseId` escalar y resuelven a mano con `PalletBase::findOrFail`, conservando su forma de defecto.
3. Caracterización previa: SQLite devolvía `404` para segmentos no numéricos pero **con** la consulta emitida, y `01`/`+id`/espacios coaccionaban al id real (`200`, operaba sobre la base); PostgreSQL 17.11 medido por PDO directo: `abc`/`12abc`/`1.5` → `22P02`, `99999999999999999999`/`9223372036854775808` → `22003`, `01` → encontraba la base (coerción), `-1`/`0`/`9223372036854775807` → consulta válida sin fila.
4. Tests: `PalletBaseRouteBindingContractTest` nuevo en SQLite (15 tests/165 assertions) y espejo en grupo `postgres` (8 tests/132 assertions). Segmentos inválidos (`abc`, `12abc`, `1.5`, `-1`, `01`, overflow `99999999999999999999`/`9223372036854775808`) → `404` en las 4 rutas con prueba de no-consulta por `DB::listen` (`pallet_bases` nunca se consulta; `pallets` sí, acreditando que el request llegó al binding); numérico inexistente → `404` con la consulta emitida; válido, `+id` y espacios → flujo normal según D-033; precedencias `401`/`404`/`403`/`409` (`done` sólo después de resolver los bindings); `{pallet}` inválido corta antes de consultar `pallet_bases`; base de otro pallet → `404` del controlador/servicio sin operar; payload inválido con base inválida → `404`; cero efectos ante binding inválido (sin filas, sin `activity_logs`, sin `pending_file_deletions`). Test estructural: inventaría las rutas y exige exactamente las 4 con type-hint `PalletBase` y el trait en el modelo. En PostgreSQL, `excepcionDe` acredita `ModelNotFoundException`: antes del trait, `PATCH bases/abc` producía `QueryException` `22P02` → `500` (caracterización previa).
5. `BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) quedó sólo con familias vulnerables: los casos `{base}` implícitos migraron a contrato 404 y la deuda se re-expresó sobre las resoluciones manuales `{base}`/`{photo}`, `{customer}`, `{item}` y el `{id}` int de admin storage.
6. Gates locales (PHP 8.4.27): `pint --test` verde, PHPStan sin errores ni baseline nuevo (`--memory-limit=1G`), suite SQLite completa 450 tests/2546 assertions (2 skips preexistentes), grupo `postgres` completo 74 tests/1406 assertions contra PostgreSQL 17.11 local (incluye `AdjustItemConcurrencyTest`, `FinalizationConcurrencyTest`, `StorageCleanupConcurrencyTest`, `AggregateAllocationGuardTest`, stock/migración y finalización sin cambios de contrato) y `composer audit` → 0 advisories. Frontend sin cambios.
7. Deuda restante exacta: 2 bindings implícitos sobre bigint sin protección — `{customer}` (1) y `{item}` (1) — las resoluciones manuales de `{base}`/`{photo}` en fotos y anotaciones, y el `{id}` int de admin storage (`TypeError` en ambos motores). H-050 sigue **parcial**; el trabajo por familias continúa bajo H-020.

Commits: `f84fb19` (trait en modelo), `3189ce9` (tests de contrato), `3bd0cdc` (caracterización), `92c7646` (documentación) y el de evidencia CI. Actions run `41993869560` sobre `92c7646` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: siguientes familias de bindings bigint con el trait (`{customer}`, `{item}`), resoluciones manuales `{base}`/`{photo}` (normalización propia en cada punto), `{id}` de admin storage, resto de H-020 y H-049.

## Última sesión cerrada — resoluciones manuales {base}/{photo} de fotos y anotaciones (H-050)

Rama `hardening/manual-photo-bigint-parameters`, creada desde `origin/hardening/pallet-base-bigint-bindings` (`3b6971b`, verificado como HEAD de la base con working tree limpio). Se aplicaron `BE-API`, `BE-ERR`, `BE-DATA`, `BE-ARCH`, `BE-TX`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-INVARIANT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DOMINIO.md`, `BIBLIAS-GOBERNANZA.md`, D-017, D-018, D-020, D-022, D-026, D-027, D-031, D-033 y la matriz H-050 de `AUDITORIA.md`. Alcance: sólo las 5 rutas con resolución manual de `{base}`/`{photo}` (4 apariciones `{base}`, 4 `{photo}`, 3 rutas con ambos); sin `{customer}`/`{item}`, sin admin storage `{id}`, sin H-052, sin H-020/H-049 y sin frontend.

1. Inventario automático confirmado con `route:list` y firmas: `POST`/`DELETE` foto de base y `GET`/`POST` anotaciones resuelven `{base}` con `PalletBase::findOrFail($baseId)`; esas mismas rutas más `DELETE` foto de pallet resuelven `{photo}` con `find`/`lockForUpdate()->find` por relación. Las rutas `{photo}` de tickets son bindings implícitos ya protegidos (`OrderTicketPhoto`); los `$baseId` internos de Telegram no son parámetros de ruta.
2. Diseño: el trait `RejectsInvalidIntegerRouteBindings` (D-033) expuso su contrato como API pública — `normalizeRouteId()` (`?int`) y `findOrFailRouteId()` (`ModelNotFoundException` del framework) — con una sola implementación del `filter_var`; `integerRouteBindingValue` delega sin cambiar los bindings implícitos. Se aplicó el trait a `PalletBasePhoto` y `PalletPhoto`; los controladores normalizan en el punto exacto de la resolución anterior (`findOrFailRouteId` para la base global, `normalizeRouteId` antes del `find` por relación que conserva el scope pallet↔base↔photo).
3. Precedencia verificada y preservada: la resolución manual corre dentro de la acción, después de `auth:sanctum` → `{pallet}` → `user.active` → `has.role` — inactivo `401` y sin-rol `403` en escritura nunca llegan al segmento (a diferencia del `404` del binding implícito); `done` conserva `409` donde cada acción lo evaluaba (los DELETE lockean el pallet antes de buscar la foto; las anotaciones resuelven la foto antes de la transacción).
4. Tests: `ManualPhotoParameterContractTest` nuevo en SQLite (19 tests/329 assertions) y espejo en grupo `postgres` (5 tests/210 assertions). Matriz de segmentos inválidos × rutas con prueba de no-consulta por `DB::listen` (`pallet_bases` intacto para `{base}`; `pallet_photos`/`pallet_base_photos`/`photo_annotations` intactos para `{photo}`); numérico inexistente → `404` con consulta; `+id`/espacios → flujo normal; ownership base↔pallet y foto↔base/pallet sin acceso cruzado; cero filas/logs/jobs/archivos/intenciones ante segmento inválido; upload válido 201, upload en `done` 409 con compensación, DELETE válido con intención durable y auditoría, anotaciones con reemplazo atómico, repetición → 404. Test estructural: inventaría las rutas y exige las 5 manuales con tokens de la autoridad común y el trait en los tres modelos. En PostgreSQL `excepcionDe` acredita `ModelNotFoundException` (`{base}`) y 404 limpio (`{photo}`): antes del cambio ambos daban `QueryException` `22P02`/`22003` → `500`.
5. `BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) quedó sólo con familias vulnerables: los casos manuales migraron a contrato 404; la deuda se re-expresó sobre `{customer}`, `{item}` y el `{id}` int de admin storage.
6. Gates locales (PHP 8.4.27): `pint --test` verde, PHPStan sin errores ni baseline nuevo (`--memory-limit=1G`), suite SQLite completa y grupo `postgres` completo contra PostgreSQL 17 local, `composer audit` → 0 advisories. Frontend sin cambios.
7. Deuda restante exacta: 2 bindings implícitos sobre bigint sin protección — `{customer}` (1) y `{item}` (1) — y el `{id}` int de admin storage (`TypeError` en ambos motores). H-050 sigue **parcial**; el trabajo por familias continúa bajo H-020.

Commits: `ec33591` (código: trait + modelos + controladores + baseline), `2f31f77` (tests de contrato y caracterización), `e8af855` (documentación) y el de evidencia CI. Actions run `42000393766` sobre `e8af855` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: bindings `{customer}` y `{item}` con el trait, `{id}` de admin storage, resto de H-020 y H-049.

## Última sesión cerrada — bindings {customer}/{item} y advisories Composer 2026-11 (H-050/H-042)

Rama `hardening/customer-item-bigint-bindings`, creada desde `origin/hardening/manual-photo-bigint-parameters` (`40bd304`, verificado como HEAD de la base con working tree limpio). Se aplicaron `BE-API`, `BE-ERR`, `BE-DATA`, `BE-ARCH`, `BE-VALID`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `SEC-SUPPLY`, `QA-CONTRACT`, `QA-INVARIANT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DO-SUPPLY`, `DOMINIO.md`, `BIBLIAS-GOBERNANZA.md`, D-017, D-018, D-020, D-022, D-026, D-027, D-031, D-033 y la matriz H-050 de `AUDITORIA.md`. Alcance: los 2 bindings implícitos restantes sobre bigint (`{customer}`, `{item}`) con el trait existente; `composer.lock` para una ola nueva de advisories aprobada por el usuario dentro de esta rama; sin `{id}` de admin storage, sin H-052, sin H-020/H-049 y sin frontend.

1. Inventario confirmado con `route:list` y firmas: `GET /customers/{customer}` → `CustomerController@show` (lectura, sólo `auth:sanctum`) y `PATCH /order-items/{item}` → `OrderItemController@update` (escritura, `has.role`). Son las únicas rutas con binding implícito sobre bigint que quedaban; ambos modelos no tenían el trait.
2. Corrección: `use RejectsInvalidIntegerRouteBindings` en `Customer` y `OrderItem`, siguiendo el patrón de `PalletBase`; sin copiar `resolveRouteBinding`, sin tocar trait, controladores ni servicios. Segmento no entero ≥ 0 dentro de bigint → `null` → `ModelNotFoundException` → `404` dentro de `SubstituteBindings`, antes de la consulta por PK. En PostgreSQL ambos daban `QueryException` `22P02`/`22003` → `500` genérico (caracterización previa).
3. Tests: `CustomerItemRouteBindingContractTest` nuevo en SQLite (14 tests/110 assertions) y espejo en grupo `postgres` (6 tests). Segmentos inválidos y overflow → `404` sin consulta por PK (`DB::listen`); numérico inexistente → `404` con consulta; `+id`/espacios/ceros a la izquierda según D-033; precedencia `401` anónimo → binding → `user.active` → `has.role` → Form Request; regresiones R-05 (asignado ≤ pedido, `done_qty` ≤ `qty`, pedido `done` → `409`; id inválido sin cambios de cantidad, sin asignaciones tocadas y sin `activity_logs`). Test estructural: inventaría las rutas y exige exactamente 1 `{customer}` → `Customer` y 1 `{item}` → `OrderItem` con el trait. `BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) migró los casos `{customer}`/`{item}` a contrato y quedó sólo con el `{id}` int de admin storage y los hallazgos ajenos.
4. Advisories Composer: `composer audit` reportó 6 advisories nuevos sobre el lockfile intacto — `laravel/framework` v12.70.2 (CVE-2026-128083/GHSA-63hm-g96r-2m2q, fix ≥12.71.0, publicado 2026-11-13) y `symfony/http-kernel`/`mailer`/`routing` 7.4.x (CVE-2026-133743/133751/133755/133746/133754, fix 7.4.24, publicado 2026-11-25). La base `40bd304` fallaba igual; por decisión del usuario se parchó en esta rama con `composer update` mínimo: laravel/framework `v12.70.2 → v12.74.0`, symfony http-foundation/http-kernel/routing `v7.4.23 → v7.4.24`, mailer `v7.4.22 → v7.4.24` — 5 updates, 0 installs, 0 removals, `composer.json` intacto. Alcanzabilidad evaluada en `AUDITORIA.md` H-042: `Concurrency` y mailer sin uso (`MAIL_MAILER=log`, sin `Mail::`/`Notification::`), kernel/routing no despachan requests en Laravel; se parchó todo por `DO-SUPPLY`.
5. Gates locales (PHP 8.4.27, Composer 2.10.2): `pint --test` verde, PHPStan 90 archivos sin errores ni baseline nuevo, suite SQLite completa 476 tests/2938 assertions (2 skips benchmark preexistentes), `composer audit` → 0 advisories. Grupo `postgres` no corre en esta estación (sin servidor PG); lo acredita CI.
6. Deuda restante exacta: sólo el `{id}` int de admin storage (`TypeError` en ambos motores), para su propio bloque. H-050 sigue **parcial**; los 56 bindings implícitos sobre bigint quedan cubiertos por el trait.

Commits: `3efcc99` (modelos), `81f8e44` (advisories Composer), `d67fe8f` (contratos y caracterización), `3ac1d06` (documentación) y el de evidencia CI. Actions run `45928392051` sobre `3ac1d06` con `ci`, `postgres-concurrency` y `container-security` verdes.

Pendiente: `{id}` de admin storage con su propio bloque, resto de H-020 y H-049.

## Última sesión cerrada — {id} escalar de admin storage y cierre de H-050

Rama `hardening/admin-storage-id-validation`, creada desde `origin/hardening/customer-item-bigint-bindings` (`964252d`, verificado como HEAD de la base con working tree limpio tras `git fetch`). Se aplicaron `BE-API`, `BE-ERR`, `BE-DATA`, `BE-ARCH`, `BE-TX`, `SEC-INPUT`, `SEC-AUTHZ`, `SEC-LOG`, `QA-CONTRACT`, `QA-RISK`, `QA-DATA`, `QA-GATE`, `DOMINIO.md`, `BIBLIAS-GOBERNANZA.md`, D-017, D-018, D-020, D-022, D-026, D-027, D-031, D-033 y la matriz H-050 de `AUDITORIA.md`. Alcance: sólo las 2 acciones de Admin Storage que reciben `int $id` (`DELETE /admin/storage/pallets/{id}` → `deletePallet`, `DELETE /admin/storage/orders/{id}` → `deleteOrder`); las otras 3 rutas del grupo (stats y listados) no tienen parámetros; sin frontend, sin H-052 (rutas de verificación de email, hallazgo separado que queda abierto) y sin H-020/H-049.

1. Inventario confirmado con `route:list` y firmas: exactamente 5 rutas bajo `api/v1/admin/storage`; sólo las 2 DELETE declaran parámetro, con type-hint `int $id` — el `TypeError` de coerción PHP que producía `500` en ambos motores (caracterización previa, no `QueryException`). Middleware vigente: `auth:sanctum` → `user.active` → `admin` (el grupo admin es hermano de `has.role`, no está anidado en él).
2. Corrección: la firma pasó a `$id` escalar y la guarda usa la autoridad común de D-033 — `Pallet::normalizeRouteId()`/`Order::normalizeRouteId()` dentro de la transacción, en el punto exacto donde antes corría el `whereKey` (mismo patrón que las resoluciones manuales de fotos). Segmento no entero ≥ 0 dentro de bigint → `null` → la acción responde el mismo `404` `{"message":"…no encontrado"}` que un id inexistente, sin consultar la tabla ni abrir efectos. La precedencia se preserva por construcción: al correr dentro de la acción, `401` anónimo, `401` inactivo y `403` no-admin siempre ganan al segmento — diferencia deliberada respecto al binding implícito, ya gobernada por la revisión de D-033.
3. Contrato intacto para el resto: inexistente numérico → `404` con la consulta emitida; `done` → `409` de D-031 en su punto exacto (la guarda gana con `404`); borrado válido → filas eliminadas + `pending_file_deletions` por objeto + `activity_logs`, con filesystem post-commit vía `StorageCleanupService` (D-018/D-027).
4. Tests: `AdminStorageIdContractTest` nuevo en `tests/Feature/Admin` (8 tests/160 assertions, SQLite) y espejo en grupo `postgres` (`tests/Integration/Postgres`, 5 tests). Segmentos inválidos (`abc`, `12abc`, `1.5`, `-1`, `01`, overflow `99999999999999999999`/`9223372036854775808`) → `404` sin consulta por PK (`DB::listen`: `pallets`/`orders` intactos) y sin tocar archivos, filas, `activity_logs`, jobs ni intenciones; numérico inexistente → `404` con consulta; `+id`/espacios → flujo normal; ceros a la izquierda → `404` (la coerción anterior los habría llevado a la entidad real); precedencias `401`/`403` antes del segmento; borrado válido con intención durable y auditoría; `done` → `409`. Test estructural: inventaría las rutas y exige las 5 de admin/storage, las 2 DELETE con `{id}` escalar y `normalizeRouteId` en cada acción. En PostgreSQL `excepcionDe` acredita `404` limpio sin excepción — antes del cambio era `TypeError` → `500`. `BigintRouteBindingCharacterizationTest` (SQLite y `postgres`) migró los casos `{id}` a contrato y quedó sólo con los hallazgos ajenos a bindings (`{token}` regex, `{ean}`, pertenencia de hijos, H-052).
5. Gates locales (PHP 8.4.27): `pint` verde tras auto-fix de fin de línea/operadores en los tests nuevos, PHPStan sin errores ni baseline nuevo (`--memory-limit=1G`), suite SQLite completa 483 tests/3091 assertions (2 skips benchmark preexistentes), `composer audit` → 0 advisories. Grupo `postgres` no corre en esta estación (sin servidor PG); lo acredita CI.
6. H-050 queda **cerrado**: el inventario completo de la matriz quedó cubierto — reglas `exists` de pendientes/faltantes, los 56 bindings implícitos bigint, las 5 resoluciones manuales `{base}`/`{photo}` y el `{id}` de admin storage, todo bajo `RejectsInvalidIntegerRouteBindings` (D-033). H-052 sigue abierto como hallazgo separado.

Commits: pendiente de evidencia CI. Actions run por informar.

Pendiente: resto de H-020 y H-049; H-052 (implementar o retirar las rutas de verificación de email) como bloque propio.

## Última sesión cerrada — retiro de rutas muertas de verificación de email (H-052)

Rama `hardening/remove-dead-email-verification`, creada desde `origin/hardening/admin-storage-id-validation` (`ced12d6`, verificado como HEAD de la base con working tree limpio tras `git fetch`). Se aplicaron `BE-AUTH`, `BE-API`, `BE-ERR`, `SEC-IDENTITY`, `QA-SEC`, `QA-CONTRACT`, `FE-SESSION`, `FE-DATA`, `DOMINIO.md`, `PRODUCTO.md`, `DECISIONES.md` (D-007, D-030), `AUDITORIA.md` (H-004, H-050, H-052) y `b1b9c17` como evidencia de la decisión histórica que eliminó la verificación de email ("for an internal tool, email verification adds friction without security benefit since access is controlled by the role system"). Alcance: retiro de `GET /auth/verify/{id}` y `POST /auth/email/resend` y su andamiaje; frontend, README y ROADMAP; sin merge ni PR.

1. Inventario de consumidores: el frontend nunca llamó ninguno de los dos endpoints (`git log -S` vacío sobre todo `pallet-frontend/`); el único consumidor histórico de `verify` era el link firmado del email (expiración 48 h, `b1b9c17` lo eliminó hace ~7 meses). `VerifyEmailMail`, `emails/verify.blade.php`, `MustVerifyEmail` y las ramas `needsVerification`/`?verified`/`?error` del frontend eran dead code confirmado. Se conservaron la columna `email_verified_at`, sus valores, la exposición en `GET /admin/users` y el badge "Email no verificado" de `AdminUsers`.
2. Backend: rutas fuera de `routes/api.php` (incluido el `name('verification.verify')`); `app/Mail/VerifyEmailMail.php` y `resources/views/emails/verify.blade.php` borrados; `app/Mail/` eliminado por quedar vacío; `User` ya no implementa `MustVerifyEmail`. Alta, login, roles y activación sin cambios de contrato.
3. Hallazgo adicional (revisado): `email_verified_at` nunca estuvo en `User::$fillable`, por lo que el `'email_verified_at' => now()` de `register()` se descartaba en masa y **todo usuario creado por API quedaba con NULL** (el badge se mostraba para el 100% de las cuentas). La primera pasada lo hizo fillable para que el auto-verify declarado fuera real; la revisión focalizada determinó que el alcance de H-052 es retirar el flujo muerto **preservando el comportamiento efectivo del alta**, así que se revirtieron tanto la ampliación de `$fillable` como la asignación descartada, y los tests acreditan `email_verified_at` NULL en el primer registro y en los posteriores. Sin backfill: los valores históricos se conservan.
4. Frontend: `AuthContext.register` ya no tiene la rama inalcanzable `needsVerification` (siempre devuelve `{ autoLogin: true, user }`, forma que `sessionBootstrap.test.jsx` ya esperaba); `Login` perdió el `useEffect` de query params `verified`/`error` y el import de `useLocation`, que ningún emisor genera desde `b1b9c17`.
5. Tests: `BigintRouteBindingCharacterizationTest` (SQLite y espejo `postgres`) migró el caso de rutas muertas de "500 por `Error`" a contrato `404` (sin ruta registrada, antes de middlewares); se eliminó el helper `excepcionDe` que quedó sin uso. Nuevo `tests/Feature/Auth/RegisterTest` (4 tests): primer registro → `superadmin` + token + `email_verified_at` NULL; registro posterior → `role=null` + token + NULL; `REGISTRATION_ENABLED=false` rechaza con usuarios existentes (`403`) pero permite el primero; email duplicado → `422` sin crear fila.
6. Documentación: README y ROADMAP corregidos (ya no afirman que los usuarios deben verificar email); H-052 cerrado con evidencia y H-004 marcado como duplicado histórico en `AUDITORIA.md`; `PLAN.md` actualizado (H-004, H-052 y "Trabajo actual").
7. Gates locales (PHP 8.4.27): Pint verde tras auto-fix de fin de línea en `RegisterTest`, PHPStan sin errores, suite SQLite completa 487 tests/3124 assertions (2 skips benchmark preexistentes), `composer audit` → 0 advisories. Grupo `postgres` no corre en esta estación (sin servidor PG); lo acredita CI. Frontend: `npm run lint` verde, `npm test` 59 tests/11 archivos verdes (incluye la barrera de registro de `sessionBootstrap.test.jsx` y los flujos de login de `auth-flows.test.jsx`), `npm run build` verde, `node scripts/verify-sw.mjs` OK, `npm audit --audit-level=moderate` → 0 vulnerabilidades.

Commits: `f085567` (retiro y tests), `612701c` (documentación), `666ea67` (reversión del cambio de `$fillable`/asignación tras revisión focalizada, tests NULL), `68b5d30` (corrección documental del contrato NULL) y este commit (registro de evidencia). Evidencia CI remoto: Actions run `46120311108` sobre `b760c55` con `ci`, `postgres-concurrency` y `container-security` verdes — el grupo `postgres` acreditó el contrato `404` de ambas rutas retiradas sobre PostgreSQL 17; run `46121107524` sobre `68b5d30` también verde en los tres jobs.

## Sesión documental — consolidación de evidencia staging/DR (2026-12-03)

Rama `codex/staging-operational-evidence`, creada desde `9a1dbd9cfdc1232b8f952df0b30f95b7fd8b3ab9`. Sólo se actualizaron `AGENTS.md`, `PLAN.md`, `AUDITORIA.md` y `EJECUCION.md`; no hubo cambios de aplicación, commits fuera de esta rama, merge ni deploy. Al cierre autorizado del bloque se creó el commit `3de6e2e`, se hizo push de la rama y se abrió el PR borrador #1 contra `hardening/remove-dead-email-verification`.

### Evidencia revisada

Los informes Markdown y los archivos de texto/estado citados fueron inspeccionados directamente. Los JSON estructurados y el backup cifrado se registran por existencia y SHA-256 como artefactos del ensayo; sus resultados detallados provienen del informe original. Los backups, claves, dumps, `.env` y payloads sensibles no se copiaron al repositorio.

| Ensayo | Ruta / identificador | Fecha | Entorno | SHA | Hash SHA-256 principal |
|---|---|---|---|---|---|
| Migración `e9af8ab`→`9a1dbd9`, casos A/B/C | `C:/Users/tomis/AppData/Local/Temp/pallet-migration-lab/evidence/` — sin informe Markdown consolidado; evidencia por archivos | 2026-12-02 UTC (logs locales 2026-12-02 19:05–19:10 -03) | PHP 8.4.27, PostgreSQL 17.12, `127.0.0.1:55432` | viejo `e9af8abc32e1c78c312978101d903c0209d78cd1`; candidato `9a1dbd9cfdc1232b8f952df0b30f95b7fd8b3ab9` | `environment.txt` `fefcaaf138c60c85af9aa0e9235091742843840d9671b2368fc3e016b472a7c5`; `migration-inventory.txt` `89454c2620f270acd2943777466a05befe0493722128c57590aa233f53a98300` |
| Backup/restauración PostgreSQL | `C:/Users/tomis/AppData/Local/Temp/pallet-dr-backup-lab/evidence/INFORME-DR-POSTGRESQL-2026-12-02.md` | 2026-12-02 22:36–22:41 UTC | PHP 8.4.27, PostgreSQL 17.12, `127.0.0.1:55432` | candidato `9a1dbd9`; antecedente `e9af8ab` | informe `6381a967818b34bbffe84981caf149d743060406f6fea0b90f7115c8a0716e9c`; manifiesto `1f22f009f3d1071ff59f444a34bbf906ca11d0848d2b78f3ca4abd7dc1aeed36` |
| Recuperación de migración parcial, caso C | `C:/Users/tomis/AppData/Local/Temp/pallet-recovery-lab/evidence/INFORME-RECUPERACION-MIGRACION-PARCIAL-CASO-C.md` | 2026-12-02 | PHP 8.4.27, PostgreSQL 17.12, `127.0.0.1:55432` | candidato `9a1dbd9`; esquema anterior `e9af8ab` | informe `5955465c704218f93d6cfded82f1a430944da7a8a0199303bd0698869da87b4a`; manifiesto `d468d694fea85957947fe1d9607242428f6d80bcc6064f0f828c56f320984c4b` |
| Recuperación de objetos R2 | `C:/Users/tomis/Documents/pallet-dr-lab/20261203T004931Z-ed48088e/INFORME-DR-LAB.md` | 2026-12-03 UTC | bucket `pallet-control-staging`, PHP 8.4.27, Laravel 12.74.0, AWS SDK 3.393.5 | `9a1dbd9` | informe `a3a9c3ed9f329ef9720db451a1d4f495533d04fcb64712d93d189944dfea3e9c`; `execution-results.json` `25b3dadb02d9df8a5d6bf3cb4c06fed72617da5f69ef68dee091841da2a67a0e`; `backup.encrypted.json` `7e78dea4e23827a58071db1876f7f9a4c1390f7a8a71c1ed6e86509f2c5cd7f5` |
| Recuperación conjunta autoritativa PostgreSQL+R2 | `C:/Users/tomis/Documents/pallet-dr-lab/20261203T015349Z-fe9ccbf7/INFORME-DR-JOINT-LAB.md` | 2026-12-03 UTC | PostgreSQL 17.11 local `127.0.0.1:55432`, bucket `pallet-control-staging`, PHP 8.4.27, Laravel 12.74.0 | `9a1dbd9` | informe `46752bbe7192f78a6be64621303899de446f1c699092b7ffbb9d68ee8a6f4ff7`; `execution-results.json` `305440e52c1cd236526f17b88c2e10db018e96c277e5bf9d0bc88d081c4127b0`; `laravel-verification.json` `d9f46dc277c22dca34b79d4ce083c10a479f0a504c150f060dc0b789d57cfed7` |
| Worker/barrido real en staging | `C:/Users/tomis/pallet-control-staging-evidence/2026-12-03-worker-barrido-externaldb-k7m2/INFORME.md`; run `wbswp-20261203T1724Z-k7m2` | 2026-12-03 | Render `pallet-control-staging`, PostgreSQL 18.7/TLS 1.3, bucket `pallet-control-staging`, PHP local sólo para fixtures/observación | `9a1dbd9cfdc1232b8f952df0b30f95b7fd8b3ab9` | informe `844aaf89154e6cc78aa61491f729d79760136451026d4a0e95e7cffcf1cdd9b3`; `verify.json` `548403168ce3a505589f465774ae075be77fba090f21d1b7fc96ffd47c15358e`; `observe-final.json` `6bec1dfdf69147f0ba14a4984206b38e856b141c905ed5dc283083e578214638`; `cleanup-status-final.txt` `62df4dd465856ac72b51becd26aa644621010abb8ddcd1d9a4b52a4a98b22fc1` |

### Resultado consolidado por bloque

- **Migración `e9af8ab`→`9a1dbd9`:** caso A completó las 8 migraciones nuevas sobre fixture válido; caso B falló en el preflight de unicidad `order_id/EAN` sin registrar migraciones nuevas; caso C falló en la guarda agregada de asignaciones después de aplicar las 5 primeras migraciones nuevas. La evidencia no incluye un informe Markdown consolidado; los resultados se verificaron en `case-*-migrate-output.txt`, estados de esquema y diffs.
- **Backup/restauración PostgreSQL:** dump custom cifrado restaurado en base vacía del laboratorio PostgreSQL 17.12; datos, secuencias, tokens ficticios, constraints y triggers verificados sin diferencias funcionales. Cinco CHECK de status cambiaron sólo de representación textual equivalente. No es una restauración realizada en PostgreSQL 18.7.
- **Recuperación de migración parcial:** dos rutas ensayadas. Restaurar el backup previo recuperó el esquema viejo sin corregir la sobreasignación `11/10`; completar hacia adelante requirió una corrección ficticia explícita `6→5` y dejó 39 migraciones, token estable y guardas activas. Tampoco es una restauración en PostgreSQL 18.7.
- **Objetos R2:** dos WebP ficticios se respaldaron localmente con AES-256-GCM, se restauraron a claves `restored/` ausentes y se verificaron por bytes/SHA256/metadatos y `Storage::disk('r2')`. No fue recuperación conjunta DB+storage.
- **Recuperación conjunta autoritativa `20261203T015349Z-fe9ccbf7`:** con escrituras congeladas y una sola sesión orquestada, PostgreSQL y los dos objetos referenciados por `pallet_photos` se restauraron desde backups protegidos; el remapeo transaccional `source/`→`restored/` quedó auditado y Laravel/Storage/URL TLS verificaron ambos objetos. Es la evidencia más fuerte disponible, pero sigue limitada a laboratorio PostgreSQL 17.11 y fixture mínimo.
- **Worker/barrido staging `wbswp-20261203T1724Z-k7m2`:** caso A acreditó worker sobre intención 2/job 6 (`6284dbb2-1862-460a-98fb-770b4d3e77c0`) con `available_at` todavía futuro; la preparación registró auditorías 57 (creación) y 58 (corrección horaria documentada antes del encolado). Caso B acreditó barrido supervisado sobre intención 3 sin job (auditoría 59). `storage:cleanup-status` se ejecutó localmente contra la DB externa de staging y terminó exit 0 sin pendientes, agotadas, leases activos/vencidos ni failed jobs del ensayo.

### Separación de entornos

Los ensayos de migración, backup PostgreSQL, migración parcial, objetos R2 y recuperación conjunta se hicieron en laboratorios locales con PostgreSQL 17.x. El ensayo worker/barrido se hizo contra staging real con PostgreSQL 18.7, TLS 1.3 y SHA `9a1dbd9`. Ningún resultado 17.x debe presentarse como restauración ejecutada en 18.7; staging aporta evidencia operativa del runtime, no una restauración productiva.

### Seguimiento resultante

- `H-029`: evidencia favorable en staging (`FILESYSTEM_DISK=r2`, `R2_BUCKET=pallet-control-staging`, worker/barrido reales sobre el bucket); producción y ciclo completo de fotos por endpoint siguen pendientes.
- `H-038`: permanece abierto; staging mostró runtime Docker y logs de `supervisord`, pero falta resolver formalmente la vigencia de `nixpacks.toml`.
- Recuperación productiva integral, RPO/RTO, backups automatizados fuera del fallo principal, claves y coordinación de tráfico/cola/limpieza siguen pendientes.
- `PLAN.md` deja como próximo paso preparar preflights de migración sobre datos reales con alcance y autorización separados.

## Sesión supply chain — remediación audit frontend (2026-12-03)

Rama `codex/frontend-dependency-security`, creada desde `3de6e2ebbcc2bdafafeba8cf13e8e719cd14e67e`. Alcance: `pallet-frontend/package.json`, `pallet-frontend/package-lock.json`, `PLAN.md`, `AUDITORIA.md`, `EJECUCION.md` y `DECISIONES.md`. No hubo cambios de backend, Docker, workflows, configuración desplegada, staging, producción, DB, R2, merge ni deploy.

El CI del PR documental #1 (`https://github.com/tomassalto/pallet-control/actions/runs/47174517767`, sobre `3de6e2e`) falló sólo en el paso frontend `npm audit --audit-level=moderate` del job `ci`: 12 vulnerabilidades (4 moderadas, 7 altas, 1 crítica). `postgres-concurrency` y `container-security` quedaron verdes. La reproducción local con Node 22.18.0/npm 10.9.3 y `npm ci` limpio confirmó el mismo estado antes de corregir.

### Clasificación y corrección

- `cross-spawn` 7.0.6→7.1.2 resolvió GHSA-ghv9-86vm-4v8m (crítica): cadena `eslint`, exposición en tooling de lint bajo Windows; no es runtime del navegador.
- `react-router`/`react-router-dom` 7.18.2→7.18.7 resolvió los seis advisories de routing reportados sobre la versión instalada (tres altos y tres moderados según `npm-audit-before.json`), incluyendo prototype pollution, ReDoS, open redirect/normalización y bypass CSRF cross-scheme.
- `terser` 5.46.1→5.51.4 resolvió GHSA-6jpm-p5cq-9q44 (moderada): tooling de build/sourcemaps.
- Overrides `D-029` actualizados de `glob@14.0.3`/`minimatch@11.0.4` a `glob@14.0.7`/`minimatch@11.0.10` para GHSA-qxr8-q827-836c y los tres advisories de minimatch; los consumidores seguían sin rangos corregidos, por lo que los overrides se mantienen.
- `npm update` selectivo actualizó además `eslint`/`@eslint/*`, `set-cookie-parser` y `@isaacs/nonrecursive-glob-match` dentro de las líneas compatibles. No se usó `npm audit fix --force`, upgrades de major, downgrades oportunistas ni reducción del umbral.
- `npm audit --audit-level=moderate` quedó en exit 0 y `npm audit --json` reportó 0 vulnerabilidades en el lockfile corregido.

### Gates frontend

Desde `npm ci` limpio con Node 22.18.0/npm 10.9.3: `npm ls --all`, `npm run lint`, `npm test` (59 tests en 11 archivos), `npm run build`, `node scripts/verify-sw.mjs` y `npm audit --audit-level=moderate` quedaron verdes. El service worker siguió la política `D-030`: sin `runtimeCaching` y con purga de `api-cache`/`photos-cache` en `src/auth/privateCaches.js`. Las instalaciones emitieron warnings `EBADENGINE` preexistentes: paquetes dev del lockfile corregido (`jsdom@30.1.3`, `undici@8.12.3`, `@asamuzakjp/css-color`, `@asamuzakjp/dom-selector`, `w3c-xmlserializer`) declaran engines `>=22.19.0`/`^22.22.2` que Node 22.18.0 no satisface; npm los trató como warning y los gates pasaron, pero ese entorno local no es equivalente a uno con engines conformes.

La evidencia cruda quedó fuera del repositorio en `C:/Users/tomis/pallet-control-frontend-security-evidence/2026-12-03-audit/` (`npm-audit-before.json`, `npm-audit-after.json`, `npm-audit-after-overrides.json`, `npm-audit-moderate.txt`, `npm-ci.log`, `npm-install-overrides.log`, `npm-update-targeted.log` y `explain-*.txt`).

Evidencia CI: Actions run `47190928088` (evento `pull_request`, PR #2) sobre `591f2beea5dc026e67d55dcfdfaefe34fb261ef0` terminó en verde con los tres jobs (`ci`, `postgres-concurrency`, `container-security`); el job `ci` ejecutó con Node 22.23.5/npm 10.9.9. Ese verde acredita el pipeline sobre la versión de Node que `setup-node` resuelve para `22` —que sí satisface los engines citados—, no una repetición de los gates locales en un entorno equivalente.

## Sesión preflight de migración — paquete de diagnóstico (2026-12-03)

Rama `codex/migration-preflight-plan`, creada desde `e06dda60da5feb01d5d8d719f42587c0aff2e6bd`. Alcance: paquete nuevo `pallet-backend/database/preflight/` (`preflight.sql`, `GUIA.md`, `fixtures/`), `PLAN.md` y `EJECUCION.md`. Sin cambios de aplicación, dependencias, Docker ni workflows; sin conexión a staging, producción, DB externa ni R2; sin merge ni deploy.

### Qué se entregó

- `preflight.sql`: diagnóstico psql de sólo lectura dentro de una transacción `REPEATABLE READ READ ONLY` con `statement_timeout`/`lock_timeout` acotados. Secciones: identidad (base, usuario, host, puerto, versión), tablas base esperadas, estado de migraciones (las 8 candidatas más deriva contra el inventario conocido de 39), estado de los 31 objetos que el candidato crea (catálogo vs. registro en `migrations`, con `pendiente`/`aplicada`/`parcial_o_inconsistente`) y 11 chequeos de datos `B01`–`B11` con `ocurrencias` y `muestra` de IDs mínimos. Sólo lee objetos del esquema histórico y catálogos: no falla por ausencia de los objetos nuevos.
- `GUIA.md`: cobertura regla→migración, ejecución futura autorizada (entorno e identidad a comprobar, SHAs a revalidar, credenciales por canal seguro sin valores, permisos, comandos exactos, interpretación, puntos de parada, evidencia mínima del operador y distinción entre snapshot diagnóstico y preflight final en ventana) y separación explícita entre consultar y promover (`DO-RELEASE`/`DO-DR`/`D-006` quedan pendientes, no resueltos).
- `fixtures/`: cuatro datasets ficticios (válido, EAN duplicado, sobreasignación 11/10, violaciones múltiples), `alterar-estado-parcial.sql` para simular deriva y `snapshot-verificacion.sql` para demostrar no-escritura.

Los chequeos no inventan reglas: cada uno espeja literalmente el preflight o la constraint de las 8 migraciones entre `e9af8ab` y `9a1dbd9`.

### Validación local

PostgreSQL 17.12 desechable (referencia observada de staging: 18.7; la acreditación en la versión objetivo queda pendiente y los fixtures no son preflights sobre datos reales). Bases `preflight_*`: fixture válido → los 11 checks en 0 y `artisan migrate` del candidato exit 0; EAN duplicado → B01=1 y migrate exit 1 en `2026_10_29_000001`; sobreasignación → B02=1 y migrate exit 1 en `2026_10_30_000004`; violaciones → B03–B11 detectadas y migrate exit 1 en `2026_10_30_000001`; estado parcial → 4 `aplicada` / 1 `pendiente` / 3 `parcial_o_inconsistente`; esquema vacío → parada limpia con exit 0. Los snapshots antes/después del preflight fueron idénticos: sin escrituras de filas, esquema ni secuencias.

Evidencia cruda fuera del repositorio en `C:/Users/tomis/pallet-control-migration-preflight-evidence/` (incluye `environment.txt` y las salidas completas por escenario).

### Revisión pre-aceptación del paquete (misma rama, commit adicional)

Sobre la base revisada `924f7b2e852d97221d77bdc3ea5faee0ba61dcbb`, se aplicaron las correcciones pedidas en la revisión del PR #3, sin amend ni force-push y sin tocar aplicación, dependencias, Docker ni workflows:

- **Identidad antes de negocio**: la sección 0 ya no imprime y sigue; ahora exige seis parámetros `-v esperado_*` (base, usuario, host, puerto, esquema, versión) y los compara campo por campo contra la sesión real. Parámetro ausente o identidad distinta ⇒ `DETENIDO` + `ERROR: preflight: ...` deliberado, exit ≠ 0, sin abrir la transacción ni consultar tablas de negocio. La GUIA documenta qué campos se comparan y qué demuestra la comprobación (el destino exacto de la sesión, no corrección de datos).
- **Esquema fijado**: dentro de la transacción `READ ONLY` se ejecuta `SET LOCAL search_path` al esquema esperado, por lo que ninguna referencia sin calificar puede mezclar objetos de otros esquemas.
- **Historial y esquema completos**: la sección 2 amplió las tablas base de 8 a 11 (agrega `orders`, `order_tickets` y `order_ticket_photos`, que las migraciones candidatas tocan) y verifica las 31 migraciones históricas registradas, sin duplicados ni desconocidas en `migrations`. Cualquier desvío ⇒ `NO EVALUABLE` + exit ≠ 0 sin ejecutar B01–B11: "sin desconocidas" ya no se confunde con historial completo. La detección de estados parciales se mantiene y la sección 4 suma `activo` para triggers (`tgenabled` `'O'`/`'A'`), documentando que la verificación es nominal y no compara definiciones completas.
- **Salida `bloquea` corregida**: ahora vale `ocurrencias > 0` (antes era `true` constante); se añadió la columna `veredicto` (`LIMPIO`/`HALLAZGOS`) por ventana sobre el resumen.
- **Comando reproducible**: GUIA §3.4 fija `psql -X`, `-v ON_ERROR_STOP=1`, `2>&1 | tee` para conservar stdout+stderr y `${PIPESTATUS[0]}` para el exit real de `psql`; distingue fallo técnico, `NO EVALUABLE`/`DETENIDO` y diagnóstico completo, y recuerda que ningún resultado autoriza migrar.
- **Fixtures nuevos**: `fixture-faltante-migracion.sql`, `fixture-migracion-duplicada.sql`, `fixture-sin-orders.sql`, `fixture-sin-order-tickets.sql` (renombres reversibles) y `fixture-rol-acotado.sql` (rol `pf_sin_lectura` con permisos insuficientes).

Validación focalizada repetida en el mismo clúster desechable 17.12 con bases `pf2_*` (evidencia en `pallet-control-migration-preflight-evidence/r2/`): válido ⇒ `LIMPIO` exit 0 con snapshots idénticos; inválido ⇒ `HALLAZGOS` con `bloquea=t` sólo en B03–B11; histórica faltante, duplicada, `orders` ausente, `order_tickets` ausente y esquema vacío ⇒ `NO EVALUABLE` exit 3 cada uno; identidad incorrecta y parámetros ausentes ⇒ `DETENIDO` exit 3 antes de negocio; permisos insuficientes ⇒ `ERROR: permission denied` conservado en evidencia, exit 3; estado parcial ⇒ mismos 4/1/3 estados de antes. La acreditación en PostgreSQL 18.7 sigue explícitamente pendiente.

Evidencia CI: Actions run `47216333283` (evento `pull_request`, PR #3) sobre `d5ee909326e6775b4007c7defeb727056ad8db9e` terminó en verde con los tres jobs (`ci`, `postgres-concurrency`, `container-security`).

### Segunda revisión del paquete (misma rama, commit adicional)

Sobre la base revisada `361aedd9e0b4e6f90410a8f52608fbc96aef15e6`, se aplicaron las correcciones pedidas en la segunda revisión del PR #3, sin amend ni force-push y sin tocar aplicación, dependencias, Docker ni workflows:

- **Veredicto realmente global**: nueva sección 6 que separa explícitamente `resultado_datos` (B01–B11 de la sección 5), `resultado_esquema` (estados de migración de la sección 4) y `resultado_global` (el peor de ambos). El global nunca es `LIMPIO` si hay migraciones `parcial_o_inconsistente` —lo que incluye triggers esperados inactivos (`activo=f` en `tgenabled` distinto de `'O'`/`'A'`)— ni chequeos de datos con `ocurrencias > 0`. Antes, `pf2_parcial` terminaba `LIMPIO` porque la ventana `MAX()` sólo agregaba B01–B11. Las secciones 4 y 5 duplican su cadena de evaluación en una segunda consulta agregada de una fila (`\gset`) porque la transacción `READ ONLY` no admite tablas temporales (verificado: `CREATE TEMP TABLE` → `cannot execute CREATE TABLE in a read-only transaction`) y `\gset` exige una sola fila; la GUIA documenta que ambas copias deben mantenerse sincronizadas. `DETENIDO`/`NO EVALUABLE` conservan exit ≠ 0 y ningún resultado autoriza migrar.
- **Propagación del código de salida**: nuevo `run-preflight.sh` en el paquete. Captura `PIPESTATUS` inmediatamente después del pipeline (antes de cualquier otro comando, porque hasta una asignación lo reinicia — verificado en bash), anota `exit_cmd=`/`exit_tee=` al final del log y devuelve al invocador el primer código ≠ 0 entre `psql`, `tee` y la propia anotación: un fallo de `psql` o de la captura del log ya no puede quedar oculto por un `echo|tee` posterior. La GUIA §3.4 documenta esta variante de shell como la validada.
- **Fixture nuevo**: `fixtures/fixture-trigger-deshabilitado.sql` (deshabilita `trg_pboi_assigned_le_ordered`; requiere las 8 migraciones candidatas aplicadas).

Validación focalizada repetida en el mismo clúster desechable **PostgreSQL 17.12** (evidencia cruda en `pallet-control-migration-preflight-evidence/r3/`, fuera del repo), todo a través de `run-preflight.sh`:

- `pf2_valido`: `datos=LIMPIO`, `esquema=LIMPIO`, `global=LIMPIO`, envoltorio exit 0; snapshots antes/después idénticos.
- `pf2_viol`: `datos=HALLAZGOS` (9 checks: B03–B11), `esquema=LIMPIO`, `global=HALLAZGOS`, exit 0.
- `pf2_parcial` (datos válidos + deriva de esquema): `datos=LIMPIO`, `esquema=HALLAZGOS` (4 `aplicada` / 1 `pendiente` / 3 `parcial_o_inconsistente`), **`global=HALLAZGOS`** — el caso que antes informaba `LIMPIO`.
- `pf2_trigger` (nuevo: `e9af8ab` + `fixture-valido` + migrate candidato 8/8 + trigger deshabilitado): `2026_10_30_000004` `parcial_o_inconsistente` con `activo=f`, `datos=LIMPIO`, `global=HALLAZGOS`.
- Identidad incorrecta (`esperado_base=pf2_otro`) y permisos insuficientes (`pf_sin_lectura`): envoltorio exit 3 con `DETENIDO` / `ERROR: permission denied for table order_items` conservados en el log (`exit_cmd=3`).
- Fallo de captura del log (ruta inexistente): envoltorio exit 1 aunque `psql` terminó en 0 — evidencia incompleta cuenta como fallo.
- Parámetros ausentes y `pf2_faltante`: envoltorio exit 3 con `DETENIDO`/`NO EVALUABLE` y `exit_cmd=3` en el log.

La acreditación en PostgreSQL 18.7 sigue explícitamente pendiente.

### Acreditación del paquete en PostgreSQL 18.7 (misma rama, commit documental)

Sobre el paquete del SHA `613e194d1f0c3021370ac3e5aa5e95b3b3a96712`, se repitió la batería completa de fixtures en un clúster PostgreSQL **18.7** desechable propio (directorio `pgdata18/data`, puerto 55433, autenticación `trust` local), con binarios oficiales EDB `postgresql-18.7-1-windows-x64-binaries.zip`. Sin tocar el clúster 17.12 del laboratorio anterior ni ningún servicio externo; datos 100% ficticios; sin staging, producción, bases externas ni R2.

- **16 escenarios**, todos coincidentes con lo esperado, ejecutados a través de `run-preflight.sh` + `psql -X` sobre bases `pf18_*`:
  - `pf18_valido`: `datos/esquema/global=LIMPIO`, exit 0; las 8 candidatas `pendiente`.
  - `pf18_ean` / `pf18_over`: B01 / B02 `bloquea=t` → `global=HALLAZGOS`.
  - `pf18_viol`: B03–B11 `bloquea=t` (9 checks) → `global=HALLAZGOS`.
  - `pf18_parcial`: 4 `aplicada` / 1 `pendiente` / 3 `parcial_o_inconsistente` → `esquema=HALLAZGOS`, `global=HALLAZGOS`.
  - `pf18_trigger`: `trg_pboi_assigned_le_ordered` `activo=f` → `2026_10_30_000004` `parcial_o_inconsistente` → `global=HALLAZGOS`.
  - `pf18_faltante` / `pf18_duplicada`: `historica_faltante` / `duplicada` → `NO EVALUABLE`, exit 3.
  - `pf18_sinorders` / `pf18_sintickets` / `pf18_vacio`: tabla(s) `presente=f` → `NO EVALUABLE`, exit 3.
  - Identidad incorrecta (`esperado_base=pf18_otro`) y parámetros ausentes: `DETENIDO` antes de negocio, exit 3.
  - Permisos insuficientes (`pf_sin_lectura`): `ERROR: permission denied for table order_items`, exit 3.
  - Fallo al escribir el log (directorio inexistente): `psql`=0 pero `tee`=1 → envoltorio exit 1.
- **Snapshots** `snapshot-verificacion.sql` — conteos de filas, catálogo de objetos y `last_value` de secuencias — antes/después **sólo** de la ejecución de `preflight.sql`, medidos por separado de la preparación de fixtures: idénticos en las tres bases medidas (`pf18_valido`, `pf18_migrada`, `pf18_parcial`).
- **Base válida migrada** `pf18_migrada` (`e9af8ab` + `fixture-valido` + migrate candidato 8/8): `migrations`=39 registros, las 8 candidatas `aplicada`; el preflight posterior informa `datos/esquema/global=LIMPIO`.
- **Informe consolidado**: `C:/Users/tomis/AppData/Local/Temp/pallet-migration-lab/evidence-preflight-pg18/INFORME-PG18.md`, SHA256 `31a9081217cdb625867bbecbc118ba23232f698759fc11d9af3ae58c2930c590` (evidencia cruda y `COMANDOS.md` sin secretos en el mismo directorio).
- **Clúster detenido al finalizar**: `pgdata18` (puerto 55433); el clúster PG 17.12 del laboratorio anterior (55432) quedó intacto.

Esto acredita el diagnóstico en la versión observada en staging; **no** acredita recuperación integral en 18.7, no hubo diagnóstico sobre datos reales y `LIMPIO`/`HALLAZGOS` no autorizan migrar. `H-029`/`H-038` y los pendientes productivos conservan su alcance.

## Sesión diagnóstico real + runbook de migración (2026-12-04)

Rama `codex/migration-preflight-plan`, SHA base `1768d099edf23043edde883f788395bf8179717b`. Alcance: ejecutar el paquete de preflight sobre la base de producción con autorización expresa de sólo lectura, registrar el resultado y preparar el runbook de ventana. Sin fixtures, migrate, seeders, escrituras SQL, cambios de roles, backups, workers, acceso a R2 ni modificaciones en Render/Neon; sin merge ni deploy.

### Diagnóstico real aprobado

- **Credenciales**: `PRODUCTION_DATABASE_URL` en `C:\Users\tomis\Documents\pallet-dr-lab.env` (el archivo previsto `pallet-prod-preflight.env` no existía; el usuario confirmó la ubicación real). La contraseña sólo existió en `PGPASSWORD` de entorno: nunca en comandos, logs ni repo.
- **Identidad** (sonda previa sin tablas de negocio + sección 0 del paquete, los seis `esperado_*` en `ok`): base `neondb`, usuario `neondb_owner`, puerto `5432`, esquema `public` presente, `server_version` = `17.12 (82f091e)` conservado completo con el sufijo Neon. `esperado_host` = `169.254.254.254` (`host(inet_server_addr())`, proxy Neon), deliberadamente distinto del hostname de conexión `ep-wandering-smoke-aqeojm0u.c-8.us-east-1.aws.neon.tech`: la IP del proxy no identifica por sí sola una rama Neon.
- **Sesión**: `psql -X` + `sslmode=require`, `default_transaction_read_only=on` desde el inicio, `statement_timeout=60s`/`lock_timeout=5s`, transacción `REPEATABLE READ READ ONLY`. Una sola corrida vía `run-preflight.sh`: `exit_cmd=0`, `exit_tee=0`, wrapper exit 0.
- **Resultado**: 11/11 tablas presentes; 31 migraciones históricas sin faltantes/duplicadas/desconocidas; 8 candidatas `pendiente` con 31 objetos esperados ausentes; B01–B11 `ocurrencias=0` → `datos=LIMPIO`, `esquema=LIMPIO`, **`global=LIMPIO`**. Contexto (sólo conteos): `order_items`=21, `pallet_base_order_items`=21, `activity_logs`=26, `pallets`=1, `missing_item_requests`=1, `pending_items`=0.
- **Evidencia**: `C:/Users/tomis/AppData/Local/Temp/pallet-migration-lab/evidence-preflight-prod/` — `INFORME-PROD.md` SHA256 `958134aa33240a0c9566157b5bd61b6aa6cb0c985f21da04482d770877a95a3e` (hash verificado antes de incorporar conclusiones), `preflight-neondb-20261204-175441.log`, `sonda-identidad.log`, `COMANDOS.md` sin secretos; escaneo sin hallazgos.
- **Límites**: snapshot puntual del 2026-12-04 20:54 UTC con la aplicación activa (no se pausó nada); comprobación nominal de catálogo; sin fixtures ni `snapshot-verificacion.sql`; no es recuperación productiva acreditada ni autorización para migrar. `H-029`/`H-038` y pendientes productivos conservan su alcance.

### Runbook de migración

Se creó `RUNBOOK-MIGRACION-PRODUCCION.md` (raíz del repo) con el procedimiento concreto y sus límites: identificación del código desplegado y del candidato separando hechos comprobados de verificaciones pendientes; orden de integración de los PR apilados (#1 → #2 → #3, los tres draft) y controles sobre el SHA final; backup de DB/objetos/configuración con cifrado, custodia separada y verificación de recuperación; coordinación de todos los escritores (web/worker/file-cleanup en un solo contenedor — `artisan down` no los detiene a todos); preflight final + `migrate --force` del entrypoint + verificación de datos/tokens/guardas/fotos/funcionamiento; transición de enlaces públicos D-006; y criterios de parada y recuperación por punto alcanzado, incluida migración parcial. Incluye la lista de decisiones que requieren respuesta (§8 del runbook): SHA/ref de release, RPO/RTO y retención, ventana y comunicación, estrategia de escritores, tipo de backup, migración manual vs. entrypoint, reenvío de enlaces y criterio go/no-go sobre `HALLAZGOS`.

También se actualizaron `PLAN.md` (consolidación 2026-12-04 y próximo paso operativo) y `GUIA.md` (registro del diagnóstico real en §5 y limitaciones en §6).

## Sesión documental — corrección del runbook de migración (2026-12-04)

Rama `codex/migration-preflight-plan`, sobre el SHA `b22973f10147000d5bb6081aa25ba989358ffadc`. Sólo se modificaron `RUNBOOK-MIGRACION-PRODUCCION.md` y `EJECUCION.md`; sin cambios de SQL, migraciones, aplicación, dependencias ni infraestructura; sin laboratorios, staging, producción, DB ni R2; sin merge ni deploy. Las correcciones se validaron contra el código del repo (`preflight.sql`, migraciones, `supervisord.conf`, `Dockerfile`, `docker-entrypoint.sh`, vendor de Laravel), los informes de evidencia existentes y documentación oficial (Cloudflare R2 S3 API compatibility, Render docs).

1. **Lote incompleto vs. migración inconsistente (§7)**: se corrigió la afirmación de que una ejecución interrumpida muestra `parcial_o_inconsistente`. Cada archivo de migración corre en su propia transacción, así que un corte deja mezcla `aplicada`+`pendiente` —posiblemente con `global=LIMPIO`, porque `pendiente` es también el estado previo esperado—. Se distinguen las tres condiciones (lote incompleto, incoherencia registro/catálogo, datos bloqueantes), los estados de referencia (0 aplicadas/8 pendientes antes; 8 aplicadas/0 pendientes/0 inconsistentes/39 registros después) y la exigencia de diagnóstico y decisión de recuperación para todo estado intermedio.
2. **CHECKs y mantenimiento (§1, §4, §5)**: los 7 CHECK se documentan como `ADD ... NOT VALID` seguido de `VALIDATE CONSTRAINT` en la misma migración (`2026_10_30_000002`), no como permanentemente no validados. `php artisan down` ya no se describe como neutro para el worker: `queue:work` sin `--force` deja de reservar jobs nuevos al detectar mantenimiento (verificado en `Worker::daemonShouldRun`), sin garantizar el fin de trabajos en curso ni detener `file-cleanup`, que no consulta mantenimiento.
3. **Backup y evidencia (§3)**: el informe PostgreSQL del 2026-12-02 se atribuye correctamente a CBC; AES-256-GCM se referencia al ensayo conjunto autoritativo `20261203T015349Z-fe9ccbf7` preservando su motor (PostgreSQL 17.11 local) y alcance (fixture mínimo, escrituras congeladas). Conteos/secuencias quedan como controles parciales: la aceptación exige integridad y funcionamiento. PITR/branch de Neon queda como complementario, no sustituto de copias separadas ni del respaldo de objetos/configuración de `DO-DR`.
4. **Capacidades de proveedores (§1, §3, §4)**: versionado y replicación S3 de R2 figuran como no implementadas en la documentación oficial — retirados como opciones. `HEALTHCHECK` del Dockerfile separado del `healthCheckPath` efectivo de Render (setting del servicio, no inspeccionado). Suspensión, escala a cero y secuencia de cutover quedan como pendientes de verificación para este servicio, no como hechos.
5. **Secuencia de parada y recuperación (§4, §5, §7)**: orden explícito congelar+comprobar escritores → backup consistente → preflight final → migración → validación → reapertura. Ante fallo, control de escritores antes de restaurar (un deploy fallido puede dejar el contenedor anterior activo); restaurar un backup puede perder escrituras posteriores y exige reconciliar DB y objetos al mismo punto de recuperación.
6. **Decisiones pendientes (§8)**: RPO/RTO, responsables y ventana siguen sin inventar; `HALLAZGOS` queda como no-go permanente y la decisión pendiente se precisó como quién investiga, autoriza la corrección y verifica el reintento.

## Próxima sesión

Sin bloque autónomo asignado. El diagnóstico real sobre producción quedó ejecutado (`global=LIMPIO`, 2026-12-04) y el runbook de ventana preparado y corregido en `RUNBOOK-MIGRACION-PRODUCCION.md`; el siguiente paso es responder las decisiones de su §8 y, con autorización expresa por fase, ejecutar el preflight final y la migración. Siguen abiertos `GAP-RETENTION`, perfilado de `GET /api/v1/orders`, resto de H-020, H-049, política H-009, `H-029`/`H-038` productivos y la integración de los PRs #1–#3.

## Sesiones R-02 a R-07

- R-02 bases: reutilizar decisiones de R-01; `BE-TX`, `QA-INVARIANT`.
- R-03 migrate: mover lectura bajo transacción; `BE-TX`, `QA-INVARIANT`.
- R-04 item/EAN: unicidad y conflicto; `BE-DATA`, `BE-TX`, `BE-ERR`.
- R-05 reducir cantidad: proteger asignaciones; `BE-VALID`, `DOMINIO.md`.
- R-06 pedido público: `SEC-THREAT`, `SEC-AUTHZ`, `SEC-ABUSE`.
- R-07 auth/Telegram: `BE-AUTH`, `BE-ASYNC`, `SEC-IDENTITY`, `SEC-SECRET`.

Cada sesión debe repetir la ruta completa del router; esta lista no la reemplaza.

## Integridad transversal

Después de R-01–R-05:

- índices/FK: `BE-DATA`;
- constraint o mecanismo de invariante agregada: `BE-VALID`, `BE-TX`, `QA-INVARIANT`;
- migraciones y recuperación: `DO-RELEASE`, `QA-RESILIENCE`.

## Errores y contratos

Para H-018/H-024/H-019/H-021/H-022/H-027 combinar `BE-ERR`, `BE-API`, `SEC-LOG`, `QA-CONTRACT` y `FE-DATA`.

## Performance

Para H-040 y hot paths combinar `BE-PERF`, `FE-PERF`, `QA-PERF`, `DO-OBS`. Guardar baseline y resultado en `benchmarks/`.

## Infraestructura y presentación

Seguir `DO-*`, `SEC-*` y `QA-*` indicados por router. Ninguna migración a VPS, desktop, offline, mobile o tenancy se inicia sin sus GAP aprobados.

## Cierre estándar

1. Ejecutar `QA-GATE` y gates técnicos de la ruta.
2. Actualizar H-XXX con evidencia y hash.
3. Registrar D-XXX si hubo decisión o excepción.
4. Actualizar fase, rebanada y siguiente acción en `PLAN.md`.
5. Confirmar que no se introdujo teoría fuera de las biblias.

Frenar si se toca alcance no autorizado, se cambia un test para aceptar un bug, se propone reescritura sin evidencia o se citan mejoras de performance no medidas.

---

## 2026-12-07 — Continuidad, consolidación y herramientas versionadas (D-034)

**Alcance:** configuración local del procedimiento de trabajo y CI; no ventana.
**Rama:** codex/project-context-guardrails desde
88d7136adb054e00dff6953d2a545f56de47a051, en worktree aislado. Se conserva el
AGENTS modificado previamente en el workspace original performance/backend-baseline.
Hora real y detalle de cierre: [registro del bloque](docs/bloques/2026-12-07-contexto-continuidad.json).

**Entregado:** AGENTS permanente, skill portable, comando de apertura selectiva,
verificador con tests negativos, workflow sin secretos y lint PHP en CI existente.
PLAN separa candidato/producción y pendientes; ROADMAP pasa a índice conservando
su texto anterior. No se reescriben cinco biblias ni se duplica teoría. Se corrigen
runner frontend y reset en AGENTS y entradas ya resueltas de la tabla de tooling;
H-031 conserva evidencia histórica de CI y no acredita el nuevo check remoto.

**Consolidación de informes y confirmaciones previas del usuario:** Render master
Live e9af8ab, Docker Free, Dockerfile raíz, healthCheckPath vacío; env r2/bucket
pallet-control, reset false, IMPORT_BULTO ausente. Auto-deploy Off y servicio
WhatsApp suspendido según confirmación del usuario; Telegram elegido. No hubo
inspección nueva de consola/runtime, DB ni R2 en este bloque. Es evidencia nominal
fechada, no demuestra congelamiento ni persistencia ante un nuevo redeploy.

Inventario anterior: 13 objetos / 10.663.806 bytes, 1 referencia en las tres tablas
consultadas / 45.752 bytes, 12 sin referencia en ese alcance. No son descartables.
Informe externo EVIDENCIA-RESUMEN.json:
C:/Users/tomis/Documents/pallet-prod-r2-inventory-20261205T002805Z/,
SHA256 5d90d4e61b0be8948987df022518ff08cfc7ba48b25d275ab8124d4467882ab9,
según entrega previa; no recalculado en esta consolidación ni repetida la consulta.
Preflight productivo del 2026-12-04: LIMPIO puntual con app activa, no autorización.
Se conserva su evidencia en las entradas anteriores.

**Paquete:** 23 archivos importados desde pallet-prod-backup-prep más su manifiesto,
SHA256 f78b9cecefeed16554facc0b5ad35711ba5722742b18d9c689c88c5eaf0c6195,
recalculado aquí y 23/23 hashes coincidentes. Sólo fuente, procedimiento, ejemplos
ficticios y mocks; se conserva su informe saneado. No se importan credenciales,
claves, fotos, dumps, exports ni runs. Lint PHP 8.4.27 sin cargar extensiones (-n):
17 PHP correctos. Los ensayos funcionales del paquete son evidencia heredada,
no reejecutada aquí. No hay WINDOW_OK real ni WINDOW_OK_VALIDACION integral nuevo.

**Custodia elegida, no ejecutada:** Drive privado para sobres cifrados y manifiestos
saneados; gestor de contraseñas para claves fuera de Drive. La carpeta creada en
la preparación anterior es Pallet Control - Backups cifrados (ID
1TAaKeiYnil3yRwvAdXozkpg0JMnC_oGz); no se inspeccionó ni cargó ningún archivo aquí.
RPO/RTO, retención, configuración recuperable/APP_KEY, destinos privados y atestación
real siguen pendientes. H-029/H-038 y GAP-RETENTION no se cierran por esta sesión.

**Validación local y limitaciones:** ver registro; Node local 24.19.0, workflow
preparado para Node 22.23.5. Tests/gate no prueban cumplimiento semántico total.
CI remoto, publicación e integración de esta rama, check requerido y primera
sesión nueva quedan pendientes; no se cambia cuenta/modelo en Devin ni servicios.

**Próxima sesión:** revisar/publicar rama, ejecutar CI sobre HEAD exacto y decidir
integración del contrato; comprobar apertura/cierre en sesión nueva antes de
retomar preparación de ventana del runbook. No desplegar por adoptar este contrato.

---

## 2026-12-07 — Gate de continuidad reservado a PR y fallo intencional (D-034)

**Alcance:** corrección del check `project-consistency` y prueba de detección en PR
desechable; sin protección de rama, merge ni operaciones remotas de servicios.
**Rama/base del bloque:** `codex/project-context-guardrails` desde
`9a809a2bf3a41e81782a25e7f41cf904e5463a22` (PR #4 contra
`codex/migration-preflight-plan`). Registro:
[docs/bloques/2026-12-07-gate-pr-failclosed.json](docs/bloques/2026-12-07-gate-pr-failclosed.json);
evidencia: [docs/evidencia/2026-12-07-gate-pr-failclosed.json](docs/evidencia/2026-12-07-gate-pr-failclosed.json).

**Cambio:** `project-consistency` queda sólo en `pull_request`; elimina los
disparadores `push`/`workflow_dispatch` que duplicaban el check con alcance
distinto. El job exige `pull_request.base.sha` resoluble y ejecuta
`verificar-coherencia --base`; si falta la base falla y nunca degrada a sólo
estructura. CONTRATO-BLOQUES y D-034 reflejan el ajuste; Backend CI no cambia.

**Prueba de detección:** se abre un PR desechable contra una rama con el workflow
corregido y un archivo ficticio sin registro de cierre; el check debe fallar por
esa omisión concreta y el PR se cierra sin merge. Esto acredita detección, no
bloqueo de merge.

**Estado al cierre de esta entrada:** corrección y gates locales en el registro;
resultado del PR desechable y CI del HEAD final en la evidencia del bloque.
Protección de rama y check requerido siguen pendientes; el CI verde ya verificado
sobre `9a809a2` es histórico y no se atribuye al HEAD corregido.

---

## 2026-12-07 — Protección efectiva del stack y estado documental (D-034)

**Alcance:** activar/verificar protección sólo en `codex/migration-preflight-plan`,
actualizar PLAN/PR #4 y registrar evidencia; sin merge, deploy ni otros patrones.
**Rama/base del bloque:** `codex/project-context-guardrails` desde
`7ea9cace0c3cad6a14609eca9505d2db5ff41633`. Registro:
[docs/bloques/2026-12-07-proteccion-stack-ci.json](docs/bloques/2026-12-07-proteccion-stack-ci.json);
evidencia: [docs/evidencia/2026-12-07-proteccion-stack-ci.json](docs/evidencia/2026-12-07-proteccion-stack-ci.json).

**Regla efectiva:** ruleset `pallet-control-stack-ci` (id 28945404), enforcement
active, sólo `refs/heads/codex/migration-preflight-plan`. Exige checks
`project-consistency`, `ci`, `postgres-concurrency` y `container-security` con
`integration_id` 15368 (GitHub Actions verificado en los check runs), rama
actualizada (`strict_required_status_checks_policy`), PR sin aprobaciones
obligatorias (`required_approving_review_count: 0`), sin force-push ni eliminación
y restricciones también para admin (sin bypass actors). No se tocaron `codex/**`
ni `master`; no había reglas previas que preservar.

**Verificación:** lectura posterior del ruleset y `rules/branches` confirma las
cuatro reglas. PR desechable #6 (no draft) contra la rama protegida con
`proteccion-fallo-sin-cobertura.txt` sin cobertura: `project-consistency` falló
por omisión concreta y `mergeable_state=blocked` con draft=false, atribuible a la
protección; cerrado sin merge. Distingue configuración, detección (PR #5) y
bloqueo efectivo (PR #6).

**Documentación:** PLAN refleja publicación, CI remoto y detección acreditados con
protección efectiva e integración pendientes; PR #4 corregido a gate sólo
`pull_request` fail-closed y prueba negativa realizada. CI del HEAD final de este
bloque se verifica tras publicar y no se registra como commit adicional.

---

## 2026-12-07 — Registro de integración del paquete preflight (D-034)

**Alcance:** cobertura de cierre de los 15 archivos de
`pallet-backend/database/preflight/` heredados del PR #3, anteriores al contrato;
actualización de PLAN y este registro. Sin cambios en SQL, fixtures, lógica del
producto, verificador ni exclusiones; sin merge, deploy ni ejecución del preflight
sobre datos reales.
**Rama/base del bloque:** `codex/project-context-guardrails` desde
`9d8ee118c85451c51aa79aea34174abce40205d9` (PR #4 contra
`codex/migration-preflight-plan`). Registro:
[docs/bloques/2026-12-07-integracion-preflight.json](docs/bloques/2026-12-07-integracion-preflight.json);
evidencia: [docs/evidencia/2026-12-07-integracion-preflight.json](docs/evidencia/2026-12-07-integracion-preflight.json).

**Motivo:** `verificar-coherencia --base e06dda60da5feb01d5d8d719f42587c0aff2e6bd`
(base del PR #3) reportaba 15 archivos sin cobertura de cierre. El contrato ya
prevé un registro de integración para pilas antiguas; se optó por declarar los
archivos explícitamente en lugar de excluirlos o relajar el gate.

**Verificación de contenido (ejecutada en este bloque, no retrospectiva):**
procedencia por archivo desde los commits `924f7b2`, `d5ee909`, `613e194`,
`1768d09` y `b22973f` (todos del PR #3, autor tomassalto); 14/15 blobs idénticos
al SHA `613e194d1f0c3021370ac3e5aa5e95b3b3a96712` acreditado en la cuarta pasada
PG 18.7, sin commits posteriores sobre ejecutables; `GUIA.md` sólo difiere por
los commits documentales que registran la acreditación 18.7 y el diagnóstico
productivo; `git diff 88d7136..HEAD` vacío sobre el paquete. Detalle por archivo
en la evidencia.

**Evidencia histórica y límites:** la fuente canónica sigue siendo GUIA.md §5
(cuatro pasadas de fixtures PG 17.12/18.7 y diagnóstico productivo 2026-12-04
`global=LIMPIO` puntual). Los logs crudos r2/r3 existen fuera del repo; los
informes consolidados PG 18.7 y producto referenciados en Temp ya no están en su
ruta registrada al 2026-12-07 — limitación declarada en la evidencia. CI histórico
de los seis commits del PR #3 verde (`ci`, `postgres-concurrency`,
`container-security`); `project-consistency` no existía entonces. Nada de esto
ejecuta el preflight ni acredita migración/recovery productiva.

**Estado al cierre de esta entrada:** registro y gates locales en el archivo de
bloque; CI del HEAD final de PR #4 y merge hacia `codex/migration-preflight-plan`
quedan como paso siguiente condicionado a checks verdes, sin declarar el merge
realizado. Después corresponde verificar el nuevo HEAD del PR #3, cuya base
`e06dda60` queda cubierta por este registro.

---

## 2026-12-07 — Consolidación de evidencia histórica fuera de Temp (D-034)

**Alcance:** comprobación del contrato en sesión nueva sobre `ff8beba`,
actualización de estado documental, inventario acotado de evidencia externa
referenciada y preservación local verificada. Sin merge, deploy, cambios de
protección, acceso a DB/R2/Render, cargas a Drive ni reejecución de ensayos.
**Rama/base del bloque:** `codex/evidencia-preflight-persistente` desde
`ff8beba422234d5c9c04411b74a73d713a51ab43` (head de
`codex/migration-preflight-plan` tras el merge del PR #4). Registro:
[docs/bloques/2026-12-07-evidencia-consolidada.json](docs/bloques/2026-12-07-evidencia-consolidada.json);
evidencia: [docs/evidencia/2026-12-07-evidencia-consolidada.json](docs/evidencia/2026-12-07-evidencia-consolidada.json).
**Instrucciones y rutas aplicadas:** AGENTS.md + ROUTER.md + skill pallet-bloques
(leídas en este worktree); apertura con `node tools/contexto-proyecto.mjs` y
normas `--ids DO-CI,QA-GATE,QA-STATIC,DO-DR,SEC-DATA` (ruta DevOps de
continuidad documental + preservación/saneado de evidencia). Sin cambios de
comportamiento: DOMINIO/PRODUCTO no aplican; ningún H ni D nuevo.

**Contrato comprobado en sesión nueva:** la rama contiene AGENTS, ROUTER, skill
y contrato; el gate `project-consistency` corre sólo en pull_request y el
ruleset `pallet-control-stack-ci` sigue activo sólo en
`codex/migration-preflight-plan`. PR #4 mergeado 2026-12-07 (merge
`ff8beba`) con CI verde de los cuatro checks sobre ese HEAD; PR #3 draft con
nuevo HEAD `ff8beba` y checks verdes, cuya base `e06dda60` queda cubierta
por el registro de integración del PR #4.

**Preservación:** copia byte a byte de 147 archivos de evidencia histórica a
`C:/Users/tomis/Documents/pallet-evidencia-consolidada-20261207/` con
`MANIFIESTO-SHA256.txt` propio; SHA256 origen/copia coincidente en 147/147 y
los 12 archivos con hash registrado en EJECUCION/registros verificados contra
sus valores acreditados. Paquetes: fixtures preflight PG 17.12 (r1/r2/r3),
staging worker/barrido, npm audit frontend, informes DR lab referenciados,
manifiesto backup-prep y paquete inventario R2. Excluidos .env, claves, dumps,
runs de backup, pgdata y assets no referenciados; originales conservados.

**No localizado (evidencia primaria perdida en Temp):** INFORME-PG18.md
(31a90812…c590), INFORME-PROD.md (958134aa…5a3e), evidencia migración
A/B/C (environment.txt fefcaaf1…, migration-inventory.txt 89454c26…),
INFORME-DR-POSTGRESQL-2026-12-02.md (6381a967…) e
INFORME-RECUPERACION-MIGRACION-PARCIAL-CASO-C.md (5955465c…) — directorios Temp
vacíos o inexistentes al 2026-12-07; resultados permanecen descritos en
documentos versionados con sus SHA, sin reconstrucción ni hash atribuido.
Detalle y límites en el manifiesto.

**Estado al cierre:** manifiesto, PLAN y este registro; gates locales en el
archivo de bloque. PR borrador hacia `codex/migration-preflight-plan` con CI
del HEAD final verificado tras publicar; sin commit adicional sólo para anotar
ese CI. Esta preservación local no acredita backup productivo.

---

## 2026-12-09 — Relevamiento acotado de fallos y recuperación (D-034)

**Alcance:** diagnóstico documental de cómo se comporta la candidata ante
fallos y propuesta de hasta tres mejoras compatibles, priorizadas y
verificables. Sin implementación, sin cambios de runtime/dependencias/
configuración/tests, sin merge/deploy ni operaciones DB/R2/Render/Drive.
GitHub sólo lectura. **Rama/base del bloque:** `codex/migration-preflight-plan`
desde `04d442e05b35f8fb3a9819e50e93d9c252e1c24e` (HEAD vigente, merge del
PR #7 verificado con `git ls-remote`; al abrir había un `nul` untracked
preexistente de 0 bytes — artefacto residual eliminado para cerrar el gate de
coherencia). Registro:
[docs/bloques/2026-12-09-relevamiento-fallos.json](docs/bloques/2026-12-09-relevamiento-fallos.json);
informe: [docs/relevamientos/manejo-fallos.md](docs/relevamientos/manejo-fallos.md).
**Instrucciones y rutas aplicadas:** AGENTS.md + ROUTER.md + skill pallet-bloques;
apertura con `node tools/contexto-proyecto.mjs` y normas `--ids` en dos tandas
(BE-ERR, BE-API, BE-ASYNC, FE-DATA, FE-MUTATION, FE-FORM, FE-SESSION, FE-UI,
DO-OBS, SEC-LOG, SEC-SECRET, SEC-ABUSE, QA-CONTRACT, QA-RESILIENCE + FE-PWA,
SEC-FILE, SEC-IDENTITY, SEC-AUTHZ, BE-TX, QA-INVARIANT, DO-CI, QA-GATE,
QA-STATIC, SEC-DATA, DO-EDGE, QA-LEVELS). DOMINIO/PRODUCTO consultados para
evidencia documental; D-008/D-017/D-018/D-019/D-022/D-024/D-025/D-030/D-034 y
H-018/H-019/H-024/H-043/H-045/H-049/H-050/H-051/H-052 revisados sin reabrir
cerrados.

**Trabajo realizado:** relevamiento de la infraestructura común de errores
(`bootstrap/app.php` handler 5xx con `error_id`, `client.js` timeouts/401/
JSON inválido, `AuthContext.refreshMe`/`endSession`) y cuatro recorridos:
arranque de sesión, escritura crítica (finalize/reopen pedido y pallet,
ajuste de stock), foto de ticket + OCR (`OrderTicketController`,
`TicketOcrService`, `ProcessTicketOcr`, `usePhotoOcr`, `TicketSection`) y
notificación Telegram post-operación (`TelegramNotifier`, `TelegramBotClient`,
compensación de uploads y cadena durable de borrados D-018/D-019).

**Hallazgos nuevos (AUDITORIA):** H-053 finalize/reopen de pedido muestra
éxito aunque la mutación falle (`await` sobre `mutate` que devuelve `void`;
catch muerto); H-054 OCR fallido persiste `ocr_processed_at` con
`ocr_data=null` → estado terminal indistinguible de "0 EANs" y sin reintento;
H-055 `trigger-ocr` admite doble disparo concurrente (jobs OCR duplicados);
H-056 un fallo transitorio de `/auth/me` destruye la sesión en el arranque.
Observaciones menores en el informe (ocr_log con ruta del servidor,
`TelegramNotifier` sin validar respuestas no-2xx, `TelegramBotClient` sin
timeouts, `resolveConflictAndSave` no atómico, precheck de
`useMyOrdersPage` silencioso).

**Verificación:** 33/33 tests Vitest ejecutados en este bloque
(`client.test.js`, `usePhotoOcr.test.jsx`, `auth-flows.test.jsx`,
`sessionBootstrap.test.jsx`, `palletFinalizeConflict.test.jsx`). Tests
PHPUnit **no ejecutados**: PHP no está instalado en este entorno; su
evidencia es por lectura de los archivos de test en el SHA, declarada como
tal en el informe. Checks de cierre del contrato en el archivo de bloque.

**Decisiones y continuidad:** ninguna D nueva — las propuestas P1–P3 del
informe son candidatas, no aprobadas. PLAN corregido con evidencia remota:
PR #7 integrado (merge `04d442e`, 2026-12-09), HEAD vigente; registrado que
el usuario **no** tiene gestor de contraseñas y que la custodia recuperable
de claves está pendiente — salvedad explícita sin alterar el paquete
importado `tools/backup-produccion` ni su pin. Objetivo de backup/migración
sigue visible: PostgreSQL, R2 incluidos objetos sin referencia del alcance
aprobado, configuración/APP_KEY, cifrado y claves separadas; Drive elegido;
sin backup ni recuperación productiva acreditados; RPO/RTO/retención/ventana
sin fijar. Siguiente bloque recomendado por el informe: P1 (corrección
acotada de finalize/reopen de pedido), pendiente de decisión del usuario.

---

## 2026-12-09 — Corrección documental del relevamiento + implementación de H-053 (D-034)

**Alcance:** (a) correcciones de precisión al cierre documental del bloque
anterior y (b) implementación exclusiva de H-053 en frontend. Sin cambios
backend, OCR, sesión, Telegram, dependencias, contratos API ni persistencia
offline. Sin merge/deploy/push/PR ni operaciones DB/R2/Render/Drive.
**Rama/base:** `codex/migration-preflight-plan` sobre
`04d442e05b35f8fb3a9819e50e93d9c252e1c24e`. El diff documental del relevamiento
previo (sin commit) se conservó y corrigió; el cambio de código es nuevo y
distinto. Registro: [docs/bloques/2026-12-09-h053-finalize-reopen.json](docs/bloques/2026-12-09-h053-finalize-reopen.json).

**Correcciones documentales aplicadas (trazabilidad: informe v1.1):**
- PR #3: HEAD verificado `04d442e` (`refs/pull/3/head` = HEAD de la rama,
  `git ls-remote`); el `ff8beba` de PLAN quedó desactualizado y corregido.
- `TelegramBotClient`: no establece timeout propio; se citan los defaults de
  Laravel `timeout=30`/`connect_timeout=10` (`PendingRequest.php:265-270`,
  framework v12.74.0 según `composer.lock`) — cada llamada puede bloquear
  ~30 s, no es infinito.
- Retirado el claim de que `ConnectionException` no incluye URL/token:
  `CurlFactory::createRejection` agrega ` for <uri>` al mensaje cURL
  (`redactUserInfo` sólo oculta userinfo, no el path `bot{token}`) y Laravel
  preserva `getMessage()` en `ConnectionException`
  (`PendingRequest.php:1207-1208`); `TelegramNotifier.php:33` loguea ese
  mensaje. Riesgo de token en logs **registrado sin afirmar exposición
  productiva** (no se examinó ningún log real).
- Suavizadas garantías no probadas: reintento por cantidades absolutas
  converge sólo para reintento secuencial del mismo actor (concurrencia no
  comprobada); retirado "sin corrupción de datos" de H-055 (última-escritura-
  gana y posible entrelazado de `ocr_log` sin verificar consistencia final).
- P2: separado cambio de esquema (campo nullable requiere migración) del
  tratamiento de filas históricas.
- P3: distinguidos `5xx` (con respuesta HTTP) de timeout/red (sin respuesta)
  en problema, criterio y prueba futura; corregida la sección Riesgo que
  limitaba la excepción a fallos sin respuesta — ahora cubre ambos grupos
  distinguiéndolos (un `5xx` es el caso más benigno: servidor vivo, token
  presumiblemente válido).
- Sección C: cobertura leída separada de pruebas ejecutadas; PHPUnit
  justificado como no aplicable **por alcance** al diff documental, con la
  ausencia de PHP declarada como limitación ambiental (no como causa).

**Implementación H-053:** `useOrderDetail` expone `finalizeAsync`/`reopenAsync`
(`mutateAsync` de React Query v5; `isPending`/invalidaciones conservan su
autoridad). `useOrderDetailPage` espera la promesa real en `handleFinalize`/
`handleReopen`: éxito sólo tras resolver el POST, `toastError` con `message`
del backend o fallback ante 409/500/red, `refetch()` redundante eliminado
(las invalidaciones de `onSuccess` reconcilian), y guardia `useRef` de un solo
envío en vuelo que cubre la ventana confirm→`isPending` (botones ya se
deshabilitaban vía `finalizing`/`reopening`). Sin reintentos automáticos ni
claims de idempotencia.

**Verificación:** test de regresión nuevo
`src/hooks/orderDetailFinalize.test.jsx` con React Query + fetch reales y
respuesta diferida. Corrida inicial sobre el código previo: 8/10 tests
fallaban (reproduce H-053: toast de éxito prematuro, catch muerto, POST
duplicado). Post-arreglo: 10/10 OK; regresiones ampliadas a 16 tests
cubriendo ambas acciones × éxito/409/500/red/cancelación/bloqueo durante
la espera, `isPending` y su restablecimiento, y reenvío confirmado tras
fallo (la guardia no queda trabada): 16/16 OK. Suite completa `npm test`
75/75; `npm run lint`, `npm run build`, `node scripts/verify-sw.mjs` y
`npm audit --audit-level=moderate` (0 vulns) todos OK. PHPUnit no aplicable
por alcance (diff frontend + documental; los tests backend no son gate).
Checks documentales de cierre en el archivo de bloque.

**Decisiones y continuidad:** DECISIONES no aplica — se cumple el contrato
existente (FE-MUTATION/FE-UI), sin decisión nueva. H-053 queda corregido en
worktree (diff sin commit al cierre; evidencia en AUDITORIA y el registro de
bloque). Backup/migración sigue pendiente sin cambios: PostgreSQL + R2 del
alcance aprobado + configuración/APP_KEY, cifrado, Drive y custodia separada
sin resolver; RPO/RTO/retención/ventana sin fijar. Siguientes candidatos del
relevamiento sin aprobar: P2 (estado fallido de OCR; requiere D y migración)
y P3 (sesión resiliente); observación nueva: riesgo de token de Telegram en
logs por mensajes cURL con URI.


**Seguimiento de cierre (2026-12-09T18:21:56-03:00):** el usuario pidió continuar los siguientes
pasos después de la revisión favorable. Se autoriza y prepara el commit local
del diff revisado en `codex/h053-finalize-feedback`, desde `04d442e`.
La revisión propia ejecutó Vitest completo (75/75), coherencia (11/11), el
verificador contra la base completa y whitespace, todos OK. Se corrigieron
las referencias de PLAN que aún presentaban P1 como pendiente; se precisó P3:
ni un 5xx ni la falta de respuesta acreditan validez o revocación del token.
No hubo cambios adicionales de código productivo. Este seguimiento amplía el
registro H-053 existente; no abre otro bloque funcional. La consolidación
local no publica la rama ni actualiza PR #3: push/PR/CI remoto del cambio,
merge y deploy siguen pendientes. Backup/migración y custodia de claves
conservan sus pendientes.

---

## 2026-12-09 — Responsabilidades Git y relectura de instrucciones (D-034)

**Pedido:** el usuario solicitó actualizar AGENTS y skills: Devin implementa y
entrega sin commit; Codex revisa y gestiona Git/GitHub con aprobación del usuario.
**Base:** 04d442e05b35f8fb3a9819e50e93d9c252e1c24e; worktree aislado
C:/xampp/htdocs/pallet-control/.worktrees/git-coordinacion/,
rama codex/git-coordination-contract. No se toca el trabajo de la otra sesión
observado en codex/h053-finalize-feedback.
**Ruta:** DO-CI, QA-GATE, QA-STATIC y gobierno §9; se amplía D-034 sin teoría nueva.
**Cambios:** roles breves en AGENTS, dos entregas en la skill, secuencia y permisos
concretos en el contrato; relectura al iniciar sesión o recibir cambios de normas.
PLAN distingue preparación local de publicación. Se conserva el historial previo.
Se corrige además la custodia pendiente: el usuario aclaró que no usa actualmente
gestor de contraseñas; la selección anterior no acredita una configuración real.
**Nota local adicional:** AGENTS del workspace principal recibe un aviso de roles
y la ruta de esta preparación; conserva su modificación previa de firmas. Ese
aviso no forma parte del diff de esta rama ni integra otras ramas automáticamente.
**Validación y hora real:** [registro](docs/bloques/2026-12-09-coordinacion-git.json).
**Estado:** listo para revisión y autorización de publicación por la otra sesión;
sin commit, push, PR, merge, cambios de protección, deploy ni operaciones de datos.

---

## 2026-12-09 — Saneamiento acotado de logs de errores de Telegram (D-034)

**Pedido:** bloque acotado sobre la base `2f8259dfec0da8817a3d9c47dcc6ff6abf9d155c`
(HEAD local de `codex/h053-finalize-feedback`, PR #8 en borrador): impedir que los
cuatro registros de `catch (\Throwable)` de Telegram incluyan token, URLs sensibles
o mensajes crudos de excepción, conservando comportamiento funcional y niveles.
**Base/rama:** `2f8259d`, rama local `codex/telegram-log-redaction`, worktree
`C:/xampp/htdocs/pallet-control/.worktrees/telegram-log-redaction`.
**Ruta:** BE-ERR, SEC-LOG, SEC-SECRET, QA-CONTRACT, QA-SEC y relaciones
aplicables (BE-ASYNC, SEC-ABUSE, QA-RESILIENCE, BE-GATE, QA-GATE, SEC-GATE,
DO-CI, QA-STATIC); D-008 y D-034; relevamiento `docs/relevamientos/manejo-fallos.md`.
**Cambios:** `TelegramNotifier::send` y los catch de `createBaseAndUpload`,
`runUpload` y `handlePhotoWithCaption` registran mensaje estático con contexto
mínimo (`operation`, `provider`, `exception` = clase); sin objeto de excepción,
mensaje, traza, URL, headers ni payload. Niveles conservados (`warning`/`error`)
y mensajes de dominio al usuario intactos. Regresión nueva
`tests/Feature/Telegram/TelegramErrorLogRedactionTest.php` (7 tests, credenciales
ficticias, `Http::preventStrayRequests`, logger PSR-3 de captura por `Log::swap`).
**Evidencia ejecutada:** antes del arreglo 5/7 tests nuevos fallaban con el
token ficticio visible en el mensaje de log; después 7/7 OK. Suite backend
completa `php artisan test`: 494 passed, 2 skipped, 0 failed (3189 assertions).
Pint `--test`, PHPStan (larastan), `composer audit` y `npm audit` (0 vulns, ambos
directorios frontend), `git diff --check` y los checks documentales de cierre:
ver [registro](docs/bloques/2026-12-09-telegram-log-redaction.json).
**Hallazgo:** H-057 registrado en AUDITORIA (🟡 seguridad, corregido y
verificado localmente). Exposición productiva no acreditada: no se examinaron
logs reales; la acreditación cubre sólo los cuatro caminos examinados, no una
protección global de logs.
**Estado:** verificado localmente, entrega sin commit/push/PR/merge/deploy.
P2 (OCR) y P3 (sesión) siguen como candidatos sin aprobar; backup/migración
conserva sus pendientes (PostgreSQL + R2 del alcance aprobado, configuración/
APP_KEY, cifrado, Drive y custodia separada sin resolver).

---

## 2026-12-09 — Parche mínimo de seguridad Composer: nesbot/carbon 3.15.2 (D-034)

**Pedido:** bloque acotado para desbloquear el gate de seguridad de PR #8:
actualización mínima de `nesbot/carbon` preservando H-053, la coordinación Git
y H-057 ya implementados; sin repetir esos arreglos ni iniciar OCR, sesión,
backup o migración.
**Base/rama:** `bd43c901e5048bcaff4ed9cfe565f14a8cd5b029` (merge de PR #9 en
`codex/h053-finalize-feedback`, HEAD de PR #8), rama local
`codex/carbon-security-fix`, worktree
`C:/xampp/htdocs/pallet-control/.worktrees/carbon-security-fix`.
**Ruta:** DO-SUPPLY, SEC-SUPPLY, QA-SEC, BE-GATE, QA-GATE, SEC-GATE y DO-CI/QA-STATIC
por relación; D-034; PLAN y H-042/H-053/H-057 de AUDITORIA.
**Evidencia externa:** run de CI del PR #8 reportado por Codex
(48446729774, job ci 148812209918): project-consistency, postgres-concurrency
y container-security OK; `ci` falló en `composer audit` sobre `nesbot/carbon`
3.15.1 con dos advisories moderadas — GHSA-2v85-79j8-g549 / CVE-2026-141398
(`isoFormat`/`translatedFormat` cuadráticos) y GHSA-5m4p-gmwq-gpww /
CVE-2026-140253 (`CarbonInterval::fromString` cuadrático), ambas con parche en
3.15.2. Reproducido localmente con `composer audit --locked`; fuentes
oficiales (GHSA, Packagist, release 3.15.2) verificadas por Devin.
**Cambios:** sólo `pallet-backend/composer.lock` — `nesbot/carbon` 3.15.1 →
3.15.2 (`43b1607`), 0 installs/0 removals, `composer.json` intacto. Sin cambios
de código funcional: la búsqueda de las superficies vulnerables en `app/`,
`routes/`, `config/` y `database/` no encontró usos, y en `vendor/laravel` sólo
hay anotaciones `@method` docblock; riesgo de supply chain sin explotación
demostrada ni exposición productiva acreditada. Evidencia saneada en
[docs/evidencia/2026-12-09-carbon-security-audit.json](docs/evidencia/2026-12-09-carbon-security-audit.json).
**Evidencia ejecutada:** `composer audit` 0 advisories; Pint `--test`,
PHPStan y suite backend completa (494 passed, 2 skipped, 3189 assertions)
sobre PHP 8.4.27; frontend lint/test (75/75)/build/verify-sw y `npm audit`
(0 vulns, ambos componentes activos). `whatsapp-bot` sin cambios.
**Hallazgo:** H-058 registrado en AUDITORIA (🟡 seguridad/supply chain,
corregido y verificado localmente). La evidencia histórica de H-042 se
conserva; no se afirma cierre productivo ni CI remoto del arreglo.
**Estado:** verificado localmente, entrega sin commit/push/PR/merge/deploy.
Ver [registro](docs/bloques/2026-12-09-carbon-security-fix.json).
**Revision de Codex:** diff real y hash de evidencia comprobados; audit del lock
en 0, instalacion limpia de Carbon 3.15.2 en vendor aislado sin scripts,
Pint, PHPStan y suite backend (494 passed, 2 skipped, 3189 assertions) OK.
El registro explicita las omisiones locales de postgres-concurrency y
container-security con riesgo, responsable y vencimiento previo al merge;
ambos siguen siendo gates remotos obligatorios sobre el nuevo HEAD.
P2 (OCR) y P3 (sesión) siguen como candidatos sin aprobar; backup/migración
conserva sus pendientes (PostgreSQL + R2 del alcance aprobado, configuración/
APP_KEY, cifrado, Drive y custodia separada sin resolver).

---

## 2026-12-10 — Cambio mínimo de seguridad Composer: Laravel 12.77.0 y Guzzle 7.17.4 (D-034)

**Pedido:** bloque `composer-security-followup` para corregir el bloqueo de
`composer audit` en PR #10, continuando en la misma rama y worktree y
preservando el parche de Carbon ya publicado (`4a43573`); sin commit.
**Base/rama:** `4a43573a980dc2995716dbffaad15d1ddf078197` (HEAD de PR #10
draft, base `codex/h053-finalize-feedback`), rama local
`codex/carbon-security-fix`, worktree
`C:/xampp/htdocs/pallet-control/.worktrees/carbon-security-fix`.
**Ruta:** DO-SUPPLY, SEC-SUPPLY, QA-SEC, BE-GATE, QA-GATE, SEC-GATE y
DO-CI/QA-STATIC por relación; D-034; PLAN y H-042/H-058 de AUDITORIA.
**Evidencia externa:** captura saneada de Codex del run de CI del PR #10
(run 48613763370, job ci 149392887410): project-consistency,
postgres-concurrency y container-security OK; `ci` falló en `composer
audit` con 14 advisories — `laravel/framework` v12.74.0 (9 medias) y
`guzzlehttp/guzzle` 7.16.1 (2 medias, 3 bajas); Carbon 3.15.2 fuera de los
avisos. Copia versionada con SHA-256 en
[docs/evidencia/2026-12-10-pr10-publicacion-codex.json](docs/evidencia/2026-12-10-pr10-publicacion-codex.json);
reproducido localmente con `composer audit --locked`; fuentes oficiales
(advisories GHSA, releases y Packagist) verificadas por Devin.
**Cambios:** sólo `pallet-backend/composer.lock` — `laravel/framework`
v12.74.0 → v12.77.0, `guzzlehttp/guzzle` 7.16.1 → 7.17.4, más
`guzzlehttp/promises` 2.6.0 → 2.6.2 y `guzzlehttp/psr7` 2.13.2 → 2.13.7
forzados por los requires de Guzzle (0 installs, 4 updates, 0 removals;
`composer.json` intacto; `nesbot/carbon` se conserva en 3.15.2). Sin
cambios de código funcional ni de constraints; el dry-run amplio con
`-W` (38 updates) se descartó por no ser mínimo. El backport de
GHSA-4829-mfp9-g3rr a 12.77.0 quedó verificado en el advisory, release
notes y Packagist; no se asumió ni se saltó a Laravel 13. Alcanzabilidad
por lectura sin afirmar explotación: sin `whereRelation`/`wherePivot`/
`whereNot`, sin configuración propia de `trustProxies` ni `trustedproxy`
en el checkout; no se verificó la configuración efectiva de Render para
determinar exposición a los advisories de `X-Forwarded-Prefix`. Sin `redirect()`/
`RedirectResponse`; `distinct` sí se usa en dos Form Requests sobre
`items.*.order_item_id`. Evidencia saneada en
[docs/evidencia/2026-12-10-laravel-guzzle-security-audit.json](docs/evidencia/2026-12-10-laravel-guzzle-security-audit.json).
**Evidencia ejecutada:** `composer validate` OK; instalación limpia desde
lock en directorio aislado (126 installs); `composer audit` y
`composer audit --locked` en 0; Pint `--test`, PHPStan (larastan) y suite
backend completa (494 passed, 2 skipped, 3189 assertions) sobre PHP
8.4.27; frontend lint/test (75/75)/build/verify-sw y `npm audit`
(0 vulns, ambos componentes activos). `whatsapp-bot` sin cambios.
**Hallazgo:** H-059 registrado en AUDITORIA (🟡 seguridad/supply chain,
corregido y verificado localmente). La evidencia histórica de H-042 se
conserva; no se afirma cierre productivo ni CI remoto del arreglo.
**Estado:** verificado localmente, entrega sin commit/push/PR/merge/deploy.
Ver [registro](docs/bloques/2026-12-10-laravel-guzzle-security-fix.json).
**Revisión de Codex:** cuatro paquetes modificados, `composer.json` intacto
y hash de captura externa coincidente. Audit del lock en 0, Pint, PHPStan,
suite backend (494 passed, 2 skipped, 3189 assertions) y coherencia OK.
La conclusión sobre proxies se acotó al checkout y a sus precondiciones;
la exposición productiva sigue sin verificarse. Guzzle 7.17.5 corrige
fallos de transporte fuera del conjunto de advisories de este bloque;
no se acreditó aquí el libcurl del contenedor ni un ensayo real de transporte
en él. Esa comprobación de compatibilidad queda pendiente antes del release.
**Pendientes:** postgres-concurrency y container-security no ejecutables
localmente (sin PostgreSQL/Docker); siguen siendo gates remotos
obligatorios sobre el nuevo HEAD junto a project-consistency. P2 (OCR) y
P3 (sesión) siguen como candidatos sin aprobar; backup/migración conserva
sus pendientes (PostgreSQL + R2 del alcance aprobado, configuración/
APP_KEY, cifrado, Drive y custodia separada sin resolver).
## 2026-12-10 — Probe de transporte Guzzle en la imagen candidata (D-034)

**Pedido:** bloque `candidate-transport-check` para comprobar el transporte
HTTP real de Guzzle en la imagen candidata con fixtures aislados, cerrando
la comprobación de compatibilidad pendiente del bloque
`composer-security-followup`, sin servicios ni datos productivos; sin
commit.
**Base/rama:** `597be4922c34743c003eb2153bb53b3ddf631a4b`
(`codex/migration-preflight-plan`, con PR #10 integrado vía `b4298ad` y
PR #8 vía `597be49`); rama local `codex/carbon-security-fix` en el worktree
`carbon-security-fix`, sincronizada por fast-forward desde `6b52aea` con
ancestría verificada y árbol idéntico (tree `3386771`).
**Evidencia externa:** `RESULTADO.json` de Codex con SHA-256
`cc85833ba569fdcf508729fbf3f67798a815a53e8732b856a3e2bbc1d7fb5841`
verificado antes de usarla; copia versionada en
[docs/evidencia/2026-12-10-pr10-pr8-integracion-codex.json](docs/evidencia/2026-12-10-pr10-pr8-integracion-codex.json).
**Ruta:** DO-CONTAINER, DO-CI, DO-SUPPLY, SEC-SUPPLY, QA-COMPAT,
QA-RESILIENCE y QA-GATE; D-034; H-058/H-059 y registros del bloque
anterior.
**Handlers inspeccionados:** Laravel `Http` llega a
`HandlerStack::create()` → `Utils::chooseHandler()` →
`Proxy::wrapSync(CurlMultiHandler, CurlHandler)`: las requests síncronas
(TelegramBotClient, TelegramNotifier, WhatsAppNotifier) usan `curl_exec` y
las asíncronas `curl_multi`. aws-sdk-php/R2 usa
`Aws\Handler\Guzzle\GuzzleHandler` → `new GuzzleHttp\Client()` por
defecto con `sendAsync()->wait()` sobre el disco `r2` de
`config/filesystems.php` (PutObject/GetObject/DeleteObject/ListObjects).
**Cambios:** nuevo `tools/guzzle-transport-probe/` (`probe.php`,
`fixture-server.php`, `LEEME.md`) — fixture HTTP/1.1 en loopback
(keep-alive, `Expect: 100-continue`, rutas `/ok`, `/echo`, `/upload`,
`/drop`, `/upload-drop`) y 8 escenarios de comportamiento: requests
sucesivas y concurrentes, POST con integridad sha256, upload de archivo
ficticio de 256 KiB por stream, cierre sin respuesta y upload cortado con
recuperación del mismo cliente, y callback `progress` que lanza excepción
con recuperación; más un paso `Verify Guzzle transport in production
image` en `container-security` que ejecuta el probe dentro de la imagen
con `--network none`, usuario no-root y montaje read-only. Sin cambios en
`composer.lock`/`composer.json`: ningún defecto reproducido.
**Guzzle 7.17.5 revalidado:** changelog y diff `7.17.4...7.17.5`
verificados (pool de handles tras errno 65/rewind pendiente/excepción de
callback, propagación de `callbackException`, `body_as_string`, no
reutilizar conexión tras upload cortado). Los fixes apuntan a libcurl
8.14/8.15 y a robustez incremental; 7.17.4 no se declara incompatible sin
defecto reproducido y 7.17.5 queda como candidata, no selección
automática. El probe registra `curl_version()` para contrastar la
libcurl real de la imagen.
**Revisión de Codex (misma fecha, `REVISION.json` del worktree
`revision-candidate-transport`):** el probe daba 8/8 pero con cuatro
falsos positivos, corregidos sin tocar Guzzle (sin defecto de producto
reproducido): (1) precondición de transporte — `extension_loaded('curl')`
no bastaba porque `disable_functions` deja la extensión cargada y
`chooseHandler()` cae a `StreamHandler`; ahora se exigen las funciones
`curl_*` efectivas de ambos caminos, `curl_version()`,
`CURLOPT_CUSTOMREQUEST`, `CurlVersion::supportsCurlHandler()` y la
presencia de `CurlMultiHandler`+`CurlHandler` en el handler efectivo
(desenvuelto del `HandlerStack`), con fallo y exit 1 si falta alguna;
(2) recuperación S5 — tras `postAsync('/upload-drop')` se usaba
`get()`/`post()` síncronos con pools separados; ahora recupera por el
mismo modo y verifica integridad sha256 del cuerpo de `/echo`; (3)
callback S6 — cualquier `Throwable` pasaba sin comprobar `$calls`; ahora
se exige callback ejecutado y la excepción centinela reconocida (misma
instancia o en su cadena `previous`), rechazando ajenas y timeouts; (4)
fallos S4/S5 — la excepción debe ser `ConnectException`/`RequestException`
sin respuesta HTTP, sobre el request esperado (método+path) y con `errno`
cURL presente, sin fijar un único errno por diferencias Windows/Linux.
Además `startFixture()` limpia sus temporales también ante fallo de
arranque. Control negativo de Codex reproducido: `LogicException` antes
del request en S6 ahora produce S6 fail y exit 1.
**Evidencia ejecutada:** `php -l` en ambos scripts; probe local completo
**8/8 escenarios pass, exit 0** con PHP 8.4.27, libcurl 8.23.0
(OpenSSL 3.0.22), Guzzle 7.17.4.0, ya con las aserciones corregidas;
controles negativos reproducibles: `disable_functions=curl_exec,
curl_multi_exec` → registro `precondition` fail, exit 1; excepción ajena
en S6 → S6 fail, exit 1; `node --test
 tools/tests/coherencia.test.mjs` 11/11; `verificar-coherencia` y
`git diff --check` OK. Evidencia saneada en
[docs/evidencia/2026-12-10-guzzle-transport-probe.json](docs/evidencia/2026-12-10-guzzle-transport-probe.json).
**Límites declarados:** Docker no disponible localmente — no se instaló y
no se afirma haber probado la imagen; el paso de CI queda como ejecución
pendiente del nuevo HEAD (causa: sin Docker local; riesgo: un defecto de
transporte propio de la imagen sería detectado por el propio gate;
responsable: CI remoto; vencimiento: antes de release/deploy). El probe
cubre la capa de transporte curl; no ejercita TLS/HTTP2/proxy, la firma
AWS, el retry de aws-sdk ni el arranque de la app Laravel.
**Estado:** verificado localmente con ejecución en contenedor pendiente;
entrega sin commit/push/PR/merge/deploy.
Ver [registro](docs/bloques/2026-12-10-candidate-transport-check.json).
**Segunda revisión de Codex:** probe normal 8/8, exit 0; controles negativos
de cURL deshabilitado y excepción ajena en S6, ambos exit 1 como corresponde.
Recuperación S5 verificada por el mismo modo; sintaxis, coherencia 11/11,
verificador contra `597be49` y diff check OK. Se reconciliaron las referencias
actuales de PLAN a PR #3/#8/#10 y se explicitaron riesgo, responsable y
vencimiento en el check de imagen pendiente del registro. Sin cambios
adicionales al código del probe ni a dependencias.
**Pendientes:** CI remoto del nuevo HEAD (incluye el paso del probe en la
imagen real), publicación por Codex con aprobación, merge y deploy.
Custodia de claves, backup/restauración, RPO/RTO, retención, ventana,
OCR (H-054/H-055) y sesión (H-056) sin cambios.

## 2026-12-11 — Cambio mínimo de seguridad Composer: league/commonmark 2.10.9 (D-034)

**Pedido:** bloque `commonmark-security-fix` para corregir las tres
advisories de `league/commonmark` 2.10.4 con una actualización mínima y
compatible; sin commit.
**Base/rama:** `6e2c126b973d2fcc84efb5edbbddc7929bf9b80e` (merge del PR
#11), rama local `codex/commonmark-security-fix` creada en el worktree
`C:/Users/tomis/.codex/worktrees/commonmark-security-fix/pallet-control`.
**Ruta:** DO-SUPPLY, SEC-SUPPLY, QA-SEC, BE-GATE, QA-GATE, SEC-GATE y
DO-CI/QA-STATIC por relación; D-034; PLAN y H-061 de AUDITORIA.
**Evidencia:** estado comprobado por Codex en el prompt (audit
`--locked` con 3 advisories; laravel/framework v12.77.0 requiere
commonmark `^2.8.1`; parche más restrictivo en 2.10.9), reproducido
localmente sobre la base; fuentes oficiales GHSA verificadas por Devin.
Sin captura de CI remota para este bloque. Evidencia saneada en
[docs/evidencia/2026-12-11-commonmark-security-audit.json](docs/evidencia/2026-12-11-commonmark-security-audit.json).
**Cambios:** sólo `pallet-backend/composer.lock` — `league/commonmark`
2.10.4 → 2.10.9 (0 installs, 1 update, 0 removals; `composer.json`
intacto). Advisory cubiertas: GHSA-jj45-w5cj-2hc8/PKSA-2bmm-q557-5vc9
(media, parche 2.10.9), GHSA-h4px-59g8-q37c/PKSA-m1cp-gj4q-vmzp (baja,
parche 2.10.8) y GHSA-8q9g-2c37-97xp/PKSA-r8hh-2rbv-9n38 (media, parche
2.10.8). Existen 2.10.10–2.10.12 en Packagist, fuera del cambio mínimo
indicado; ninguna advisory publicada afecta a 2.10.9. Alcanzabilidad por
lectura sin afirmar explotación: único dependiente `laravel/framework`;
consumidores en Illuminate limitados a `Str::markdown()` y
`Illuminate\Mail\Markdown`; sin llamadas `Str::markdown()`,
`->markdown()`, `->notify()`, `Notification::` ni `Mail::` en `app/`; no
hay `app/Notifications` ni `app/Mail`; `MAIL_MAILER=log`; los
`parse_mode` `Markdown` de Telegram/WhatsApp son de la Bot API, no de la
librería.
**Evidencia ejecutada:** `composer validate` OK; instalación limpia desde
lock en directorio aislado (126 installs, commonmark 2.10.9 verificado);
`composer audit` y `composer audit --locked` en 0; Pint `--test`, PHPStan
(larastan) y suite backend completa (494 passed, 2 skipped, 3189
assertions) sobre PHP 8.4.27; frontend lint/test (75/75)/build/verify-sw
y `npm audit --audit-level=moderate` (0 vulns); `npm audit` del backend en
0. La primera corrida de `artisan test` falló sólo en `ExampleTest` por
falta de `public/app/index.html` (build frontend pendiente, igual que en
CI); tras `npm run build` la suite quedó verde. `whatsapp-bot` sin
cambios.
**Hallazgo:** H-061 registrado en AUDITORIA (🟡 seguridad/supply chain,
corregido y verificado localmente). H-060 queda reservado por la entrega
de clientes. No se afirma cierre productivo ni CI remoto del arreglo.
**Estado:** verificado localmente, entrega sin commit/push/PR/merge/deploy.
Ver [registro](docs/bloques/2026-12-11-commonmark-security-fix.json).
**Pendientes:** postgres-concurrency y container-security no ejecutables
localmente (sin PostgreSQL/Docker); siguen siendo gates remotos
obligatorios sobre el nuevo HEAD junto a project-consistency. P2 (OCR),
P3 (sesión), H-060 y los pendientes de backup/migración sin cambios.

**Revisión de Codex (2026-12-11T02:23:56-03:00):** diff del lock limitado a CommonMark
2.10.4 → 2.10.9; composer validate y audit --locked (0 advisories)
confirmados; suite backend reejecutada: 494 passed, 2 skipped, 3189
assertions. Se corrigieron en PLAN las frases históricas que todavía
presentaban el probe de PR #11 como no publicado; el CI pendiente es el
del nuevo árbol CommonMark. Las otras entregas permanecen en sus worktrees.
Sin commit/push/PR/merge/deploy durante esta revisión.

## 2026-12-10 — Sesión resiliente ante fallos transitorios de /auth/me (H-056)

**Pedido:** bloque `h056-session-resilience` para corregir H-056: un `500`,
timeout o fallo de red de `GET /auth/me` no debe destruir el token ni
obligar a re-login; implementación y documentación para revisión de Codex,
sin commit.
**Base/rama:** `6e2c126b973d2fcc84efb5edbbddc7929bf9b80e`
(`codex/migration-preflight-plan`, merge del PR #11); rama local nueva
`codex/h056-session-resilience` en worktree propio, creada por Devin con la
base indicada. Fetch previo; sin rutas ni ramas preexistentes que preservar.
**Ruta:** FE-SESSION, FE-DATA, FE-STATE, FE-UI, FE-A11Y, SEC-IDENTITY,
SEC-AUTHZ, BE-API, BE-ERR, QA-CONTRACT, QA-RESILIENCE, FE-GATE, QA-GATE,
SEC-GATE; D-024, D-030 (adaptación propuesta en D-035); PRODUCTO;
H-056 y propuesta P3 del relevamiento de fallos.
**Cambios:** `AuthContext.jsx` — `refreshMe` clasifica el fallo: `401`/`403`
ejecutan `endSession` (autoridad única, con limpieza de caches y guardia de
token vigente en el cliente API); `5xx` con respuesta, timeout, corte de red
sin respuesta y `200` sin usuario válido conservan el token y publican
`sessionError`. Una sola promesa en vuelo comparte arranque, StrictMode y
reintento (`retrySession`); las respuestas tardías se descartan si el token
cambió o la sesión se cerró. `endSession` limpia también `sessionError`;
`login`/`register` lo reinician al publicar identidad. `RequireAuth.jsx` —
mientras `booting` muestra spinner; con `user` confirmado monta los hijos;
con `sessionError` y sin usuario monta `SessionUnavailable` (nuevo
componente: mensaje + «Reintentar» deshabilitado durante la verificación +
enlace a `/login`); si no, redirige a `/login` como antes. Sin backend,
migraciones, persistencia nueva, modo offline ni cambios al service worker.
**Pruebas:** regresión nueva `src/auth/sessionResilience.test.jsx` con el
cliente API real y fetch controlado — **9/11 fallaban antes del arreglo**
reproduciendo H-056 (500 con respuesta, fallo de red, timeout real por
AbortController a los 15 s con fake timers, reintento inexistente, logout
durante petición pendiente que restauraba sesión, respuesta tardía que
pisaba una sesión nueva, 200 sin usuario); **11/11 OK después**, incluidos
reintento exitoso, reintento→401 con purga de caches, doble envío
simultáneo (una sola petición en vuelo), 403/401 con semántica conservada.
`npm test` completo: 13 archivos, **86/86 OK**; `npm run lint`,
`npm run build`, `node scripts/verify-sw.mjs` y `npm audit
--audit-level=moderate` (0 vulns) en verde.
**Documentación:** AUDITORIA (H-056 corregido y verificado localmente),
DECISIONES (revisiones breves en D-024/D-030 y propuesta D-035 con
trade-offs, pendiente de aprobación del usuario), PLAN (estado actual) y
este registro. H-054/H-055 siguen abiertos; P2 sin implementar.
**Estado:** verificado localmente; entrega sin commit/push/PR/merge/deploy.
Ver [registro](docs/bloques/2026-12-10-h056-session-resilience.json).
**Pendientes:** revisión de Codex del diff, publicación autorizada, CI
remoto del nuevo HEAD, merge y deploy. D-035 queda como propuesta hasta
aprobación del usuario; revisión manual de accesibilidad del estado
degradado recomendada (FE-A11Y). Backup/migración conserva sus pendientes.
**Segunda revisión de Codex:** se reprodujeron dos fallos sobre la primera
versión —`200` con `{ user: {} }` publicaba identidad y montaba lo privado,
y `404` caía al estado degradado en lugar de cerrar sesión— con 10 de 13
casos nuevos fallando antes del ajuste. Correcciones: la excepción quedó
acotada a los fallos transitorios previstos (`5xx`, sin respuesta HTTP y
`200` inválido); `401`/`403` y cualquier otro error HTTP vuelven a ejecutar
`endSession`; la identidad se valida contra el contrato real de
`AuthController::me` (`user` objeto con `id` numérico, `name` y `email` no
vacíos) en lugar de aceptar cualquier valor truthy; y el mensaje de
`SessionUnavailable` ya no afirma que el servidor no respondió cuando hubo
respuesta HTTP. Se agregaron regresiones para cuerpo inválido (objeto
vacío, array, string, nulo, campos faltantes, `id` no numérico), `200`
válido explícito, reintento tras `200` inválido y `400`/`404`/`422` con
cierre previo; se ajustaron fixtures de `auth-flows.test.jsx` al contrato
real (`name` siempre presente). Suite completa 99/99 (24 en el archivo
nuevo), lint, build, verify-sw, audit, coherencia (11/11 y verificador
contra `6e2c126`) y `git diff --check` en verde.


## 2026-12-11 — Preparación de integración H-056 sobre la candidata actual

Codex trasladó el diff revisado de Devin desde `6e2c126` a un worktree separado,
`codex/h056-session-integration`, base `1d19593c246a6553a5f67ad80de2b5011e0bbdcb`.
La entrega original queda intacta. Se conserva CommonMark 2.10.9 y se reconcilian
PLAN/AUDITORIA/EJECUCION sin sustituir los avances del PR #12. El merge de PR #12,
sus cuatro checks y el probe 8/8 se acreditan con la captura externa de Codex
versionada en `docs/evidencia/2026-12-11-pr12-integracion-codex.json`.
D-035 sigue propuesta, pendiente de aprobación del usuario; no se integra ninguna
otra entrega paralela ni se reanuda la custodia pausada. Sin commit, publicación,
merge ni deploy de H-056. Validación de esta preparación y límites en
[registro](docs/bloques/2026-12-11-h056-integration-review.json).

Validación propia de Codex en esta preparación: npm ci, suite frontend 99/99,
lint, build, verify-sw y npm audit (0 vulnerabilidades); coherencia 11/11,
verificador contra 1d19593 y git diff --check OK. Código frontend idéntico
a la entrega revisada de Devin. Revisión visual y de accesibilidad pendiente
antes de merge; D-035 y publicación pendientes de aprobación.

**Autorización del usuario (2026-12-11T03:06:47-03:00):** aprobó D-035 y el commit,
push a origin/codex/h056-session-integration y PR draft contra
codex/migration-preflight-plan del diff propuesto. Codex registra la decisión
aprobada y ejecuta la publicación. Se verificarán los cuatro checks y el
probe del nuevo SHA; esos resultados se entregan como evidencia de publicación
sin fabricar otro commit para registrar su propio CI. Merge y deploy no
autorizados; revisión visual/accesibilidad pendiente antes de merge.

## 2026-12-11 — Corrección acotada de H-UI-1 (foco de «Reintentar» en sesión recuperable)

Bloque `h056-session-focus-fix` sobre `b32247a9af8882bad51f3c20012d6578d10277e0`
(HEAD de `codex/h056-session-integration`, PR #13 draft), en el mismo worktree.
Devin implementa y documenta **sin commit**; Codex revisa y propone publicación.
**Problema:** la revisión UI/accesibilidad de H-056 (harness CDP loopback,
informe externo `h056-ui-review`) documentó que `disabled={checking}` en
`SessionUnavailable` enviaba el foco a `body` al activar «Reintentar» por
teclado y no lo recuperaba tras la falla (WCAG 2.4.3/2.4.7, FE-A11Y).
**Ruta:** FE-SESSION, FE-UI, FE-A11Y, QA-A11Y, QA-CONTRACT; H-056, H-062.
**Cambios:** sólo `SessionUnavailable.jsx` — el botón pasa a
`aria-disabled={checking}` (enfocable durante el vuelo) con guard explícita
en `onClick` que ignora activaciones mientras `checking`, conserva
«Verificando…» y una apariencia de indisponibilidad (`opacity-60
cursor-not-allowed`); sin `disabled` nativo no hay pérdida de foco y no se
fuerza el foco si el usuario navegó voluntariamente al enlace `/login`.
Sin cambios en `Button` compartido, `AuthContext` ni `SidebarLayout`.
Regresiones nuevas en `sessionResilience.test.jsx` (26 tests en el archivo,
101 en la suite): aria-disabled durante el vuelo, guard contra doble
activación, reactivación tras falla y conservación de foco; jsdom no se
presenta como reproducción del foco nativo — la prueba de navegador es la
evidencia.
**Pruebas:** archivo de regresión 26/26; suite frontend completa 13
archivos 101/101; `npm run lint`, `npm run build`, `verify-sw` y
`npm audit --audit-level=moderate` (0 vulns) en verde. Harness existente
(únicamente loopback, API ficticia) con resultados nuevos separados
(`results-hui1.json`, `shots-hui1/`): 14/14 — foco sobre «Reintentar»
durante el request y tras la falla, `aria-disabled` sin `disabled`
nativo, Enter/Espacio repetidos = una sola solicitud, nueva activación
tras falla permitida, foco voluntario en `/login` no secuestrado, segundo
vuelo igual, recuperación con `200` válido y cierre con `401` intactos.
**Documentación:** AUDITORIA (continuación en H-056 y nuevo H-062 por el
hallazgo preexistente del drawer móvil, fuera del diff), PLAN (estado y
siguiente paso), este registro y
[registro](docs/bloques/2026-12-11-h056-session-focus.json). Los registros
históricos quedan intactos.
**Estado:** verificado localmente; entrega sin commit/push/PR/merge/deploy.
PHPUnit y gates backend `no_aplica` (diff sólo frontend).
**Pendientes:** revisión de Codex del diff, autorización y publicación del
nuevo commit sobre `codex/h056-session-integration` con actualización del
PR #13, cuatro checks y probe del nuevo HEAD, CI remoto. H-062 sigue
abierto como hallazgo preexistente separado; limitaciones declaradas:
sin lector de pantalla real (Narrator no automatizable, NVDA ausente) y
zoom 200 % aproximado por viewport equivalente — no se declara
conformidad completa de accesibilidad.

**Revisión propia de Codex:** diff y seis archivos comprobados, 101/101
tests, lint, build/PWA, verify-sw, audit (0 vulnerabilidades), coherencia
11/11 y verificadores contra b32247a y la base del PR (1d19593) OK.
Hashes del informe y resultados externos verificados; inspeccionadas las
capturas de request en vuelo y foco en enlace tras falla. Los 14 checks
de navegador son evidencia de Devin, no ejecución independiente de Codex.
Se precisa H-062: son paradas de Tab, no activaciones de los controles.
Sin commit ni publicación de esta corrección; se prepara propuesta.

**Autorización de publicación (2026-12-11T03:52:06-03:00):** el usuario autorizó
commit, push y actualización de PR #13 sobre esta misma rama. Mensaje
acordado: Preserve keyboard focus during session retries, sin trailers.
Conservar borrador y base; comprobar cuatro checks y probe del nuevo SHA.
Sin merge ni deploy. Resultados remotos se entregarán como evidencia de
publicación, sin crear otro commit para registrar su propio CI.


## 2026-12-10 — Revisión de preparación de release y reconciliación del runbook (D-034)

**Pedido:** bloque `release-readiness-review` — reconciliar el
roadmap/runbook con la candidata real y dejar preparada una publicación
controlada. Trabajo documental y de inspección local; NO ejecutar la
ventana; sin commit.
**Base/rama:** `6e2c126b973d2fcc84efb5edbbddc7929bf9b80e`
(`codex/migration-preflight-plan`, merge del PR #11); rama local nueva
`codex/release-readiness-review` en worktree propio, creada por Devin con
nombre y base indicados en el prompt; `git fetch` ejecutado, base y
cambios ajenos preservados, sin reset/rebase/force.
**Evidencia externa:** `RESULTADO.json` de Codex (observado_utc
2026-12-10 21:20:04 UTC), SHA-256
`3a6e9da4dd29e645424718775bb80b9f42f1adf72e49b777837a2beef9cf510b`
verificado antes de usarla; copia verbatim versionada en
[docs/evidencia/2026-12-10-pr11-merge-codex.json](docs/evidencia/2026-12-10-pr11-merge-codex.json)
(mismo hash). Acredita el merge del PR #11 en `6e2c126`, los cuatro checks
en verde y el probe 8/8 dentro de la imagen; no es ejecución propia.
**Verificación local del candidato (lectura, sin servicios):**
`Dockerfile` en la raíz (multi-stage, digests, `USER www-data`,
`HEALTHCHECK /ready`); `docker-entrypoint.sh` con `migrate --force` en
cada arranque, `storage:link` e `IMPORT_BULTO` opcional;
`supervisord.conf` con `web`/`worker` (`queue:work` sin `--force`)/
`file-cleanup --watch`; `routes/console.php` sin scheduler;
`pallet:archive` sólo lectura (D-028); `/ready` = `select 1` → 200/503;
`QUEUE_CONNECTION` default `database`; 39 archivos de migración (31
históricas + 8 candidatas `2026_10_29`–`2026_10_31`, todas con `down()`);
`git diff e06dda6..6e2c126 -- database/migrations` vacío; las migraciones
históricas difieren de `e9af8ab` sólo en formato Pint.
**Cambios documentales:** PLAN estado actual reconciliado (candidata
`6e2c126`, probe publicado vía PR #11 y ejecutado en imagen, custodia
KeePassXC elegida pero bóveda/recuperación no acreditadas y trabajo
pausado por el usuario, casillas H-031/automatización actualizadas);
RUNBOOK §1–§8 reconciliado (cuatro checks vigentes con distinción
histórico/candidato/producción, orden de ventana con comprobación de
recuperación explícita, límites concretos del rollback —volver a imagen
anterior no revierte esquema, datos ni efectos externos—, clasificación
preparación local / lectura remota / operaciones productivas y criterios
go/no-go visibles); AUDITORIA H-031 con caveat actualizado por la nueva
evidencia remota; DECISIONES sin cambios (no_aplica). `tools/backup-produccion`
intacto con su pin; sin tocar código, workflows, master ni PRs #1–#3.
**Límites declarados:** sin acceso a DB/R2/Render/Drive, sin backups ni
restores, sin arranque del entrypoint productivo, sin lectura de `.env` ni
datos sensibles; RPO/RTO, retención, ventana y responsables siguen sin
definir; H-029/H-038/H-054–H-056 y GAP-RETENTION abiertos; las entregas
paralelas H-056/OCR no se incorporaron.
**Estado:** verificado localmente (gates documentales); entrega sin
commit/push/PR/merge/deploy. Ver
[registro](docs/bloques/2026-12-10-release-readiness-review.json).

## 2026-12-11 — Continuación release-readiness-review: correcciones de revisión Codex (D-034)

**Pedido:** aplicar tres correcciones documentales de la revisión de
Codex sobre el runbook reconciliado; sólo documentación, sin commit ni
operaciones remotas/productivas.
**Correcciones aplicadas:** (1) RUNBOOK §2 — el orden de propagación de
la candidata hacia `hardening/remove-dead-email-verification` es **PR
#3 → #2 → #1** por la pila existente, con re-verificación de los cuatro
checks sobre el SHA resultante de cada etapa; declarado como propuesta
pendiente de autorización, sin ejecutar merges ni modificar PRs. (2)
RUNBOOK §1/§7 — diff verificado `e9af8ab`→`6e2c126` por `git show`:
el entrypoint desplegado conserva `RESET_ON_STARTUP=true` →
`app:reset --confirm` (borrado) e `IMPORT_BULTO=true` →
`app:import-bulto`, la imagen vieja corre sin `USER www-data` ni
`HEALTHCHECK` y con un supervisord de dos programas sin `file-cleanup`;
agregada la lectura de ambas variables del servicio como precondición
obligatoria antes de cualquier rollback (la confirmación del usuario no
es inspección de la configuración vigente). (3) RUNBOOK §5 paso 3 —
separado el ensayo previo del procedimiento de restauración de la
verificación del artefacto concreto elegido como punto de recuperación,
con snapshot/run y punto de recuperación identificados; cualquier
alternativa sujeta a RPO aprobado y evidencia específica. Criterio
go/no-go de §8 ajustado en consecuencia.
**Estado:** gates de coherencia y `git diff --check` re-ejecutados;
entrega sin commit. Ver
[registro](docs/bloques/2026-12-10-release-readiness-review.json).


## 2026-12-11 — Integración preparada del runbook sobre la candidata vigente

Codex trasladó la entrega documental revisada de Devin a un worktree separado,
`codex/release-readiness-integration`, base `24f85c0`. El worktree original y
sus registros quedan intactos. PLAN/AUDITORIA/EJECUCION se reconcilian por
impacto, conservando CommonMark, H-056 y H-062. No hay cambios de código,
esquema, workflows, dependencias ni al paquete pinneado de backup.
Se verificaron hashes de las capturas PR #11 y PR #13; el diff de runtime y
migraciones desde 6e2c126 está vacío. El runbook conserva las distinciones
del artefacto viejo, exige un punto de retorno concreto verificable y mantiene
PR #3 → #2 → #1 como propuesta sin autorización. Se precisa el origen de la
imagen en Render (Dockerfile o imagen preconstruida), sin asumir un selector
Nixpacks ni cerrar H-038; se citan docs públicas oficiales. La configuración
productiva sigue sin inspección. No hay custodia recuperable, backup real,
restauración productiva, ventana ni release acreditados; custodia pausada.
Validación y límites en
[registro](docs/bloques/2026-12-11-release-readiness-integration.json).
Sin commit, push, PR, merge, deploy ni operaciones productivas de este bloque.

Gates propios: coherencia 11/11, verificador contra 24f85c0 y diff check
OK. Se comprobó además que e06dda6..24f85c0 no cambia migraciones.
El inventario de ocho archivos es exclusivamente documental; DECISIONES
y el paquete tools/backup-produccion no se modifican. Se retiró de la
prioridad inmediata la integración de D-034, ya acreditada. La publicación
de esta integración requiere aprobación; no autoriza la ventana.


## 2026-12-11 — Nombres descriptivos y renombrado autorizado de ramas

El usuario rechazó nombres de agentes/IA en ramas nuevas y existentes. Se
renombraron 21 ramas locales y 13 remotas por la API nativa de GitHub, sin
reescribir commits, sin borrar ramas de trabajo y sin modificar sus contenidos.
Los SHAs locales divergentes de sus remotos se conservaron. Se actualizaron
los upstreams y se verificó que no quedan nombres de agentes en refs locales
ni remotas. Master sigue en e9af8ab. El usuario autorizó expresamente el
impacto de las tres ramas de la pila y el cambio de destino del ruleset:
#1→#14, #2→#15, #3→#16, reemplazos draft con los mismos commits.
La protección cubrió ambos nombres durante el cambio y queda sobre
release/migration-preflight-plan, con reglas y cuatro checks idénticos.
La regla permanente se agrega a AGENTS, la skill, el contrato y D-034; el
AGENTS del checkout principal conserva el cambio preexistente y suma sólo
la preferencia de nombres. Los registros históricos y las capturas se
conservan con los nombres originales. La publicación de preparación de
release, ya autorizada, usa docs/release-readiness-integration contra la
candidata renombrada. Sin merge ni deploy.
[Registro de nomenclatura](docs/bloques/2026-12-11-branch-naming.json).

CI relanzado por la recreación de PRs: #14 y #15 fallan en composer audit
sobre sus SHAs conservados (dependencias anteriores a los parches de la
candidata); container-security y PostgreSQL pasan. #16 registra Backend CI
y Project consistency success en 24f85c0. No se declara verde toda la pila
ni se propagan cambios sin autorización. La nueva publicación documental
se verificará sobre su propio SHA. Coherencia local 11/11 y verificador OK.


## 2026-12-10 — Validación de clientes a Form Request (H-020, rebanada)

Rama `codex/h020-customer-validation`, creada desde `6e2c126b973d2fcc84efb5edbbddc7929bf9b80e`
(HEAD de `codex/migration-preflight-plan` tras el merge del PR #11), worktree
propio. Se aplicaron `BE-ARCH`, `BE-VALID`, `BE-ERR`, `SEC-INPUT`, `SEC-AUTHZ`,
`SEC-LOG`, `QA-INVARIANT`, `QA-LEVELS`, `QA-CONTRACT`, `QA-RISK`, `QA-STATIC`,
`BE-GATE`, `QA-GATE`, `SEC-GATE`, `DOMINIO.md` y `PRODUCTO.md`. Alcance: sólo
`CustomerController::store` — extracción de la validación inline a
`StoreCustomerRequest` con contrato observable idéntico. Sin cambios en
`index`/`show`, sin tocar H-049 ni H-060, sin frontend ni dependencias.
**Trabajo:** antes del refactor se congeló el contrato real del endpoint con
14 tests de caracterización nuevos en `tests/Feature/Customer/
CustomerStoreContractTest.php` (73 assertions), todos en verde sobre el
código sin tocar: `401` anónimo (`Unauthenticated.`) e inactivo
(`Credenciales inválidas.`) aun con cuerpo inválido; `403` de `has.role`
aun con cuerpo inválido; `422` con cuerpo exacto `{"message","errors"}` y
orden de claves `name`→`quit`; reglas `name` required/string/max:255 y
`quit` nullable/string/max:255/unique; `quit` ausente/`null`/`''` → `201`
con `quit` null (normalización `ConvertEmptyStringsToNull` conservada);
campos extra ignorados por la allowlist (`validated()` + `$fillable`);
`201` con el modelo serializado. Después del refactor los mismos 14 tests
pasaron sin modificación. Defecto encontrado y documentado aparte: `name`
duplicado pasa la validación (sin regla `unique`) y la constraint `UNIQUE`
de la tabla produce `500` genérico con `error_id` — registrado como H-060
abierto, sin corregir por consigna de contrato.
**Evidencia ejecutada:** `php artisan test --filter=CustomerStoreContractTest`
14/14 antes y después; suite backend completa 508 passed/2 skipped;
`pint --test` OK (tras normalizar fin de línea de los archivos nuevos);
`phpstan analyse` sin errores; `composer audit` reporta 3 advisories
medias/bajas sobre `league/commonmark` — preexistentes sobre el lock
intacto, ajenas al bloque y sin actualizar dependencias por consigna;
grupo `postgres` de CI no ejecutable localmente (sin PostgreSQL ni Docker —
registrado como pendiente para el CI remoto del HEAD). `node --test
tools/tests/coherencia.test.mjs`, `verificar-coherencia --base 6e2c126` y
`git diff --check` OK.
**Estado:** implementado y verificado localmente; entrega sin
commit/push/PR/merge/deploy.
Ver [registro](docs/bloques/2026-12-10-h020-customer-validation.json).
**Pendientes:** revisión de Codex del diff, publicación con aprobación,
CI remoto del HEAD (incluye `composer audit`, que hoy reportaría los
advisories de `league/commonmark` también sobre la base), H-020 sigue
parcial por las familias restantes del inventario, H-049 y H-060 abiertos.

## 2026-12-11 — Integración revisada de clientes H-020

Entrega original importada sin modificar sus tres archivos PHP ni su registro,
desde la base histórica `6e2c126` a `refactor/h020-customer-integration`
sobre `c6e33c46d403d5c13c74953f9340c2036173214d` (PR #17). Worktree fuente intacto.
PLAN/AUDITORIA conciliados selectivamente: CommonMark, H-056/D-035, H-062,
runbook y nombres preservados; inventario H-020 sin recuento antiguo presentado
como vigente. H-060 abierto, sin corregir el 500 por nombre duplicado. H-049
mantiene claves validation.*; este test será otro consumidor al implementar traducciones.

Evidencia propia: contrato 14/14 (73 assertions); suite SQLite 508 passed,
2 skipped, 3262 assertions, sin fallos ni warnings; Pint y PHPStan OK;
composer validate y audit --locked en 0; build frontend y verify-sw OK.
Preparación igual que CI: .env.example copiado a .env ignorado y clave local
generada; APP_LOCALE/APP_FALLBACK_LOCALE es, APP_URL local y SQLite :memory:.
Las corridas iniciales detectaron diferencias de locale y falta del archivo
.env de pruebas; se corrigió el entorno sin tocar expectativas ni código.
El fallo de CommonMark del registro original se conserva como historia,
resuelto en la base actual por PR #12; composer.lock permanece intacto.

Captura externa del merge PR #17 importada verbatim y hash verificado
(85ea01e1…10fc): cuatro checks verdes y probe 8/8 de c6e33c4, sin atribuirlos
al futuro SHA. Grupo PostgreSQL, imagen y CI del cambio pendientes de publicación;
los 14 tests nuevos no están en el grupo postgres. No se acredita ese contrato
en PostgreSQL. Coherencia 11/11, verificador contra c6e33c4 y diff --check.

Sin commit/push/PR ni merge/deploy; se presenta propuesta concreta al usuario
según D-034. Custodia pausada y paquete de backup intacto. Ver
[registro](docs/bloques/2026-12-11-h020-customer-integration.json).


## 2026-12-10 — Propuesta de diseño OCR recovery (H-054/H-055) (D-034)

**Pedido:** bloque `ocr-recovery-design` para dejar una propuesta técnica
implementable para H-054/H-055 —diseño y evidencia local, sin implementar
cambios de esquema ni comportamiento productivo— sobre la base exacta
`6e2c126`, con rama/worktree nuevos autorizados, entrega sin commit.
**Base/rama:** `6e2c126b973d2fcc84efb5edbbddc7929bf9b80e` (merge del
PR #11); rama local
`codex/ocr-recovery-design` en el worktree
`C:\Users\tomis\.codex\worktrees\ocr-recovery-design\pallet-control`,
creado con `git worktree add -b` sin reset/rebase/force; worktrees y ramas
preexistentes preservados.
**Ruta:** SEC-FILE, BE-ASYNC, BE-TX, BE-DATA, DO-RELEASE, QA-RESILIENCE,
FE-DATA, FE-MUTATION, BE-API, BE-ERR, QA-CONTRACT, SEC-AUTHZ, DO-INFRA,
FE-RESPONSIVE, SEC-SECRET, QA-DATA, QA-LEVELS, QA-STATIC, DO-CI, QA-GATE;
D-017/D-018/D-019/D-024/D-025/D-026/D-027/D-030/D-031/D-034; DOMINIO,
PRODUCTO, H-054/H-055 y P2 de `docs/relevamientos/manejo-fallos.md`.
**Cambios:** nuevo
[docs/relevamientos/ocr-recuperacion-propuesta.md](docs/relevamientos/ocr-recuperacion-propuesta.md)
con las diez secciones pedidas: mapa del recorrido real
(trigger-ocr/dispatch/job/proveedor/persistencia/ocr-status/UI-polling con
referencias archivo:método), comparación de cuatro representaciones con
recomendación única (`ocr_status` + `ocr_attempt_id` + `ocr_error`),
máquina de estados y tabla de transiciones, contrato HTTP propuesto
(consulta, disparo idempotente, duplicado y reintento), resolución de
H-055 bajo PostgreSQL (UPDATE condicional como punto de exclusión,
dispatch `afterCommit`, encolado fallido → `encolado` durable para
barrido), jobs duplicados/atrasados/reintentos/proceso muerto con guarda
de intento vigente, separación explícita migración aditiva vs. filas
históricas ambiguas (sin backfill ni inferencia de "falló"),
compatibilidad de despliegue/workers antiguos/rollback, matriz de
pruebas backend/PostgreSQL/frontend con archivos que cambiarían, y
decisiones pendientes (D1–D10), riesgos residuales y alcance recomendado
del siguiente bloque. Experimento versionado `tools/ocr-state-sim/`
(`sim.mjs` + `LEEME.md`, sin dependencias ni servicios), rehecho como
modelo determinista por pasos claim/proveedor/escritura. **Revisión v1.1
(Codex):** elegibilidad del `UPDATE` unificada con el estado efectivo
(`processed_at`⇒`completado`, regresión histórica `200`+job→`409`),
recuperación de `ejecutando` stale especificada (`attempt_id` nuevo por
generación + `ocr_recovery_count`/`MAX_RECOVERIES` durable), compatibilidad
legado rehecha con guarda `ocr_status IS NULL` y ventana mixta sin
supuestos de despliegue, simulador con intercalaciones y 47 checks.
**Revisión v1.2 (Codex):** `processed_at` informado es terminal de sólo
lectura para todo el modelo nuevo — claim, escritura terminal, release,
`failed()` y barrido exigen `processed_at IS NULL`; se cerró la
contradicción que permitía a un `fallido` nuevo borrar un `processed_at`
escrito por worker viejo (regresión S18, 54 checks). Tracking mínimo:
PLAN enlaza la propuesta y aclara que P2 espera
decisión; AUDITORIA mantiene H-054/H-055 abiertos con enlace; este
registro en `docs/bloques/`.
**Evidencia ejecutada:** lectura completa del recorrido OCR
(`OrderTicketController::triggerOcr`/`photoOcrStatus`, `ProcessTicketOcr`,
`TicketOcrService::processPhoto`/`writePhotoWhileOrderOpen`/`extractEans`,
`routes/api.php`, `config/queue.php`, `supervisord.conf`, modelo y
migraciones de `order_ticket_photos`, `PublicOrderController`,
`usePhotoOcr.js`, `TicketSection.jsx`, tests existentes y
`RunsConcurrentRequests`/`phpunit.postgres.xml`/CI `postgres-concurrency`);
simulación Node aislada y versionada del modelo de estados propuesto en
`tools/ocr-state-sim/` —54/54 checks OK, exit 0, modelo determinista por
pasos— (doble trigger→un attempt, duplicado mismo intento→una llamada
al proveedor, histórico completado/ambiguo→409, job legado sólo en fila
virgen, fallido→attempt nuevo, zombie/`queue:retry` viejo→no-op,
excepción→reintento mismo attempt, encolado stale→mismo attempt,
ejecutando stale con ejecutor vivo→attempt nuevo con escritura vieja
descartada, presupuesto→`recovery_exhausted`, `processed_at` viejo antes
del claim→claim rechazado, `processed_at` viejo después del claim→todas
las escrituras nuevas descartadas y completado efectivo permanente);
`node tools/contexto-proyecto.mjs`
(+`--ids`), `node --test tools/tests/coherencia.test.mjs`,
`node tools/verificar-coherencia.mjs --base 6e2c126…` y `git diff --check`
al cierre. Gates de componentes no aplicables por alcance (diff
exclusivamente documental, sin cambios backend/frontend); PHPUnit no
ejecutado — PHP no instalado en el entorno, evidencia backend por
lectura declarada.
**Límites declarados:** la propuesta no está aprobada ni registrada como
decisión vigente; ninguna de las opciones D1–D10 está adoptada; no se
ejecutaron migraciones, backfills, borrados ni llamadas OCR reales; no
se tocaron dependencias, otros hallazgos, `tools/backup-produccion` ni el
contrato publicado de OCR. La simulación valida la lógica de diseño, no
el código PHP futuro.
**Estado:** implementado (documentación) y verificado localmente; H-054 y
H-055 permanecen abiertos. Sin commit, push, PR, merge ni deploy.
Ver [registro](docs/bloques/2026-12-10-ocr-recovery-design.json).
**Pendientes:** Codex revisa el diff v1.1 y presenta propuesta de
commit/push/PR; el usuario decide D1–D10 (representación, contrato
idempotente vs 409, re-disparo de "sin EANs", barrido de stale con
regeneración de attempt y `MAX_RECOVERIES`, filas históricas, borde
pedido `done`, saneamiento de `ocr_log`, límite de reintentos manuales,
topología/procedimiento de despliegue mixto, guarda legada obligatoria) y
aprueba el alcance del bloque de implementación recomendado
(`ocr-recovery-impl`).

## 2026-12-11 — Consolidación OCR v1.2 sobre PR #18

Pedido: consolidar la propuesta existente y presentar decisiones concretas
sin implementar ni publicar. Base `214eedc4cc16cedc6ce42f62e2062715264037b2`,
rama local `docs/ocr-recovery-integration`; origen `docs/ocr-recovery-design`
sobre `6e2c126` preservado byte a byte, incluidos sus cambios pendientes.

Se importa el registro histórico sin reinterpretarlo y se mantiene el
simulador/LEEME original. Propuesta v1.2 consolidada con notas de precisión:
cinco estados, UUID sin contador alternativo, campos aditivos con cambio
semántico, guardas distintas de trigger/barrido, presupuesto que no se
reinicia al rotar UUID, fallback UI por processed_at y límites de rollback.
El modelo usa 300 s; la recomendación operativa propone 360 s/60 s y tres
recuperaciones, sin afirmar que esos valores fueron ensayados en runtime.
Se señalan carreras/guardas SQL y escrituras de logs que requieren pruebas
reales. No se promete exactly-once ni costo agregado acotado.

[D1–D10 propuestas](docs/relevamientos/ocr-decisiones-propuestas.md) no aprobadas; D9 requiere
verificar topología antes de implementar según el diseño. No se inspecciona
Render ni se detienen workers. DECISIONES no cambia: ninguna recomendación
se adopta como vigente. H-054/H-055 siguen abiertos. H-020 clientes ya
integrado vía PR #18; PLAN/AUDITORIA conciliados sin sustituirlos por las
versiones antiguas del worktree de origen. H-049/H-060/H-062 preservados.

Evidencia de PR #18 copiada verbatim, SHA256 6943114e…9b13: cuatro checks
y probe 8/8 de 214eedc, no del diseño OCR. Recorrido OCR sin cambios entre
bases verificado por diff. Modelo determinista 54/54, coherencia 11/11,
verificador contra 214eedc y diff --check; no se ejecutan tests de producto
ni migraciones por alcance documental. Sin commit/push/PR/merge/deploy.
Custodia pausada y paquete tools/backup-produccion intacto. Ver
[registro](docs/bloques/2026-12-11-ocr-recovery-integration.json).

## 2026-12-11 — Backend OCR recovery H-054/H-055 con activación cerrada (D-034)

**Pedido:** implementar y verificar localmente el backend de recuperación
OCR H-054/H-055 con el modelo nuevo deshabilitado por defecto, en rama
`fix/ocr-recovery-backend` sobre la base exacta `214eedc`, entregando
cambios sin commit; el frontend queda como bloque dependiente.
**Base/rama:** `214eedc4cc16cedc6ce42f62e2062715264037b2`
(`origin/release/migration-preflight-plan`, reverificada); rama local
`fix/ocr-recovery-backend` en el worktree
`C:\Users\tomis\.codex\worktrees\ocr-recovery-backend\pallet-control`,
creado con `git worktree add -b`; los diez archivos documentales del
worktree `docs/ocr-recovery-integration` se trasladaron byte a byte
(SHA-256 verificado) y el diff contra la base coincide.
**Ruta:** BE-ASYNC, BE-TX, BE-DATA, BE-API, BE-ERR, SEC-AUTHZ,
SEC-SECRET, SEC-ABUSE, SEC-LOG, DO-RELEASE, DO-CONTAINER, DO-ENV,
DO-OBS, QA-CONTRACT, QA-INVARIANT, QA-RESILIENCE, QA-GATE; D-019,
D-020, D-025, D-031, D-034; DOMINIO, PRODUCTO, H-054/H-055, P2 de
`docs/relevamientos/manejo-fallos.md` y RUNBOOK (partes pertinentes).
**Cambios:** migración aditiva de cuatro columnas
(`ocr_status`, `ocr_attempt_id`, `ocr_error`, `ocr_recovery_count`) y
estado efectivo único en `OrderTicketPhoto` (`processed_at` informado ⇒
`completado`, también en legado); `TicketOcrService` refactorizado con
`writePhotoGuarded` (lock pedido FOR SHARE + foto FOR UPDATE + guarda de
generación/estado), `claimAttempt`, `releaseAttemptToQueued`,
`markAttemptExhausted` y `ocrFailureCode` saneado; `ProcessTicketOcr`
con `attemptId` opcional (payload legado sólo escribe sobre fila
virgen), timeout 110 conservado, `dispatchSafely` post-commit;
`triggerOcr` transaccional con 200 idempotente/409/503-recuperable y
`photoOcrStatus` con el nuevo contrato; `OcrRecoveryService` + comando
`ocr:recover-stale` (60 s/360 s/3 recuperaciones, advisory lock PG,
UPDATE condicional por candidato) supervisado como programa
`ocr-cleanup` en `supervisord.conf`; control `ocr.recovery_enabled`
cerrado por defecto en `config/ocr.php` y `.env.example`; comandos de
prueba `test:ocr-claim`/`test:ocr-sweep` sólo en `APP_ENV=testing`;
`RunsConcurrentRequests::startServer` admite variables de entorno.
**Decisiones:** D-036 registra la aprobación de D1–D8 y D10 como diseño
y D9 como requisito de transición, incluido el procedimiento futuro
(a–f) sin ejecutar; H-054/H-055 quedan parciales (backend local sin
commit; pendientes frontend, publicación y operación).
**Evidencia ejecutada:** `composer test` 539 passed/2 skipped (3449
assertions) en SQLite `:memory:`; 31 tests nuevos OCR (contrato trigger,
job, barrido) + `OcrRecoveryConcurrencyTest` (PostgreSQL, 4 escenarios)
listo para el gate remoto; Pint `--test` passed; PHPStan/Larastan sin
errores; `composer audit` sin advisories; build frontend integrado
(`npm ci` + `npm run build` → `public/app`, que además repara
`ExampleTest`); `php -l` del test PG. Regresiones corregidas en el
camino: timeout del job restaurado a 110 (contrato StorageCleanup),
regex del test de supervisord anclado a `[program:file-cleanup]` y
activación abierta sólo en el test de flujo legado.
**Límites declarados:** el grupo `postgres` de PHPUnit no es ejecutable
en este entorno (sin PostgreSQL local ni Docker): queda pendiente para
el CI del HEAD publicado, igual que el build de imagen del workflow
(`container-security`). No se ejecutaron migraciones sobre bases reales,
llamadas OCR reales ni transiciones D9. No hay exactly-once ni tope
global de gasto. `ocr_log` histórico conserva su deuda de saneamiento
(bloque separado).
**Estado:** implementado y verificado localmente; sin commit, push, PR,
merge ni deploy. Ver [registro](docs/bloques/2026-12-11-ocr-recovery-backend.json).
**Pendientes:** revisión del diff por Codex y propuesta de publicación;
bloque frontend dependiente del contrato; ejecución del gate
`phpunit.postgres.xml --group postgres` y del build de imagen en CI;
procedimiento D9 antes de cualquier activación.

## 2026-12-11 — Corrección del backend OCR tras revisión Codex (D-034)

**Pedido:** corregir la entrega `ocr-recovery-backend` en su rama y
worktree actuales, conservando los cambios pendientes y sin commit.
Alcance exclusivo: compatibilidad de payloads legados serializados,
autoridad D-031 en claim/release/agotamiento, contrato PostgreSQL del
flujo 200 y señal operativa D9 con `RENDER_INSTANCE_ID`.
**Identidad reverificada:** rama `fix/ocr-recovery-backend`, HEAD
`214eedc4cc16cedc6ce42f62e2062715264037b2`, sin drift; no se creó otra
rama ni se incorporó trabajo ajeno.
**Cambios de la corrección:**
- `ProcessTicketOcr`: `__wakeup` inicializa `attemptId`
  a `null` en payloads serializados sin la propiedad; `handle()` y
  `failed()` recorren sin error de propiedad no inicializada y la
  guarda legada de fila virgen se mantiene, incluidos logs
  incrementales.
- `TicketOcrService`: `claimAttempt`, `releaseAttemptToQueued` y
  `markAttemptExhausted` ahora resuelven el pedido y ejecutan
  `lockOrderForWrite` (FOR SHARE en PG) antes de `lockPhotoRowForJobTransition`
  (FOR UPDATE), revalidando estado del pedido, UUID vigente y guarda
  terminal antes de cada escritura; ningún campo ni timestamp de la
  foto cambia sobre pedido `done`. La escritura del resultado
  (`writePhotoGuarded`) conserva la misma autoridad.
- `tests/Integration/Postgres/TicketPhotoRouteBindingContractTest`:
  `ids_validos_conservan_el_flujo_normal` habilita
  `ocr.recovery_enabled` explícitamente para acreditar el flujo 200;
  el default cerrado y las pruebas de 503 no se tocaron.
- Señal operativa D9 (`OcrRecoverStale`): `render_instance_id` desde
  `RENDER_INSTANCE_ID`, `git_sha` acotado desde `RENDER_GIT_COMMIT`,
  flag `recovery_enabled` y `instance` con prefijo `local:` explícito
  cuando no hay ID de Render; sin API de Render, credenciales ni
  activación automática.
- Comandos de testing `test:ocr-release`/`test:ocr-fail` en
  `routes/console.php` (sólo `APP_ENV=testing`) para ejercitar las
  transiciones del job en PG.
**Pruebas nuevas:** payload serializado sin `attemptId` sin ejecutar
el constructor (`handle`, `failed`, fila virgen y fila reclamada);
transiciones del job sobre pedido `done` sin escrituras (modelo nuevo
y legado); señal D9 con identificadores ficticios y fallback local;
programa `ocr-cleanup` en `supervisord.conf`; y en PG tres escenarios
nuevos: claim del job vs finalización bajo gate de lock, rotación de
generación por barrido con rechazo de transiciones viejas y del
intento vigente, y transiciones sobre pedido `done` (7 escenarios OCR
en total en `OcrRecoveryConcurrencyTest`).
**Evidencia ejecutada (corrección):** `composer test` 543 passed,
2 skipped, 3488 assertions en SQLite `:memory:`; Pint `--test` passed
(tras fix `concat_space` en el test del job); PHPStan/Larastan sin
errores (`--memory-limit=4G`); `composer audit` sin advisories;
`npm run build` integrado OK; `php -l` de los archivos tocados;
`node --test tools/tests/coherencia.test.mjs` 11/11;
`verificar-coherencia --base 214eedc` OK tras agregar el test de
contrato PG al registro; `git diff --check` limpio.
**Límites declarados (corrección):** este entorno sigue sin
PostgreSQL local ni Docker; Codex ejecutó el grupo postgres con 87
tests localmente, un fallo de contrato (corregido con la habilitación
explícita del flujo 200) y los cuatro escenarios OCR iniciales en
verde. Los tres escenarios OCR nuevos y el contrato reparado quedan
pendientes de la misma ejecución PG local/CI del HEAD; el arranque
real de Supervisor sólo lo acredita la imagen en CI (el workflow por
sí solo no lo demuestra). Sin llamadas OCR reales, sin migraciones
sobre bases reales, sin operaciones Render/Neon/staging/producción.
**Estado:** corrección aplicada y verificada localmente; sin commit,
push, PR, merge, deploy ni activación. H-054/H-055 siguen abiertos y
D9 operativa sin ejecutar.
**Pendientes:** misma lista del bloque (revisión/publicación del diff,
bloque frontend, gates PG e imagen en CI, procedimiento D9).


## 2026-12-11 — Revisión local de la corrección OCR por Codex (D-034)

**Fecha de consolidación:** 2026-12-11T21:14:11.205-03:00 (`America/Argentina/Buenos_Aires`).
**Identidad:** `fix/ocr-recovery-backend`, base/HEAD `214eedc4cc16cedc6ce42f62e2062715264037b2`; candidata remota reverificada en el mismo SHA.
**Revisión:** las cuatro correcciones comprobadas en archivos y pruebas, sin nuevos bloqueantes identificados en ese alcance. No se modificó código durante la revisión; sólo se consolidó su evidencia documental.
**Ejecución independiente:** PostgreSQL 17 temporal: 90 tests, 1828 assertions, sin fallos ni skips, incluidos siete escenarios OCR. SQLite aislada: 543 passed, 2 skipped, 3488 assertions; cinco reproducciones originales: 5 passed, 6 assertions. Pint --test y PHPStan --memory-limit=4G pasan. Coherencia 11/11, verificador contra base y diff --check OK antes de consolidar; se repiten tras la consolidación.
**Interferencia corregida:** la primera ejecución simultánea de SQLite y PG produjo dos fallos por archivos ausentes de Storage::fake. Comparten directorios temporales; se repitió SQLite completa sin PG ejecutándose y pasó. No atribuir esos fallos al producto ni ejecutar ambas suites a la vez sobre ese mismo storage.
**Límites:** datos ficticios y conexiones locales; cluster detenido y puerto sin respuesta. Audit y build frontend conservan la evidencia de Devin, no se reejecutaron en esta revisión. Imagen, arranque efectivo de Supervisor y CI del futuro HEAD pendientes. D9 operativa sin ejecutar, frontend pendiente y H-054/H-055 abiertos. Sin commit/push/PR/merge/deploy/activación.
**Evidencia:** [revisión local](docs/evidencia/2026-12-11-ocr-revision-local.json), asociada al [registro del bloque](docs/bloques/2026-12-11-ocr-recovery-backend.json). Siguiente paso: propuesta Git concreta para autorización del usuario.

## 2026-12-11 — Frontend OCR recovery H-054/H-055 sobre backend PR #19 draft (D-034)

**Pedido:** adaptar la experiencia OCR del frontend al backend
publicado en PR #19 draft (`fix/ocr-recovery-backend`, CI 4/4 verde,
sin merge), cubriendo `usePhotoOcr`, `TicketSection` (TicketCard y
AddTicketModal) y sus tests, sin cambios backend, runtime ni
activación; entrega sin commit.
**Base/rama:** `0aafc99f46a2bb879b8171db1db30ecca4a4a970`; rama local
`fix/ocr-recovery-frontend` en el worktree
`C:\Users\tomis\.codex\worktrees\ocr-recovery-frontend\pallet-control`,
creado con `git worktree add -b` desde ese SHA exacto; los demás
worktrees y la rama del backend quedaron intactos.
**Ruta:** FE-ARCH, FE-STATE, FE-DATA, FE-MUTATION, FE-A11Y, FE-UI,
FE-RESPONSIVE, FE-GATE, QA-STATIC, QA-CONTRACT, QA-INVARIANT,
QA-A11Y, QA-COMPAT, QA-RESILIENCE, QA-GATE, SEC-FILE, BE-API, BE-ERR,
BE-ASYNC; D-024, D-031, D-036; contrato real en
`OrderTicketController::triggerOcr`/`photoOcrStatus`.
**Cambios:** `usePhotoOcr` reescrito — `effectiveOcrStatus` (timestamp
⇒ completado también en legado; sin timestamp, estado recibido o
pendiente; nunca desde `ocr_log`), estados `pendiente`/`encolado`/
`ejecutando`/`completado`/`fallido`, guarda de doble POST por sesión
(`postingRef`), seguimiento del 200 `already_queued` sin error ni
reintentos, terminal `fallido` recuperable con `canRetry`/`error`
saneado y `retryScan` que vuelve a la confirmación con la advertencia
de costo, límites D-024 conservados (2 s, 5 min, 5 errores) sin
declarar fallo en servidor, sesión incremental que descarta respuestas
tardías de fotos/sesiones reemplazadas y seguimiento de la rotación
vigente de `ocr_attempt_id`. `TicketSection`: badge de cinco estados,
contador de completadas por estado efectivo, acción de escaneo sólo
desde pendiente/fallido ("Reintentar" en fallido), `orderDone` oculta
la acción, completado con cero EANs como éxito neutro "Sin
coincidencias", y reconciliación de la foto en AddTicketModal con
`ocr_status`/`ocr_processed_at`/`ocr_error` del estado terminal.
`OrderDetail` pasa `orderDone` a `TicketCard` (prop estrictamente
necesaria para la restricción D-031).
**Decisiones:** no_aplica — el frontend aplica el contrato aprobado en
D-036 y los límites de D-024 sin trade-off nuevo.
**Evidencia ejecutada:** `npm ci`; `npm test` 124/124 (14 archivos);
`npm run lint` sin errores; `npm run build` OK; `verify-sw` OK;
`npm audit --audit-level=moderate` 0 vulnerabilidades; coherencia
11/11, verificador contra `0aafc99` y `git diff --check` OK tras crear
el registro. Tests nuevos: 10 casos de hook del modelo nuevo + 3 de
`effectiveOcrStatus` + 8 de componente (badges, contador, acciones,
`orderDone`, modal de confirmación, ambos flujos).
**Límites declarados:** API simulada en todos los tests — la
convergencia real con el backend queda para integración (PR #19 sigue
en borrador sin merge). Recorrido de teclado en navegador, lector de
pantalla real, zoom y verificación visual responsive NO ejecutados:
se declara no acreditado (sólo elementos nativos agregados). No se
repetirá verificación de CI remota: corresponde al futuro commit.
**Estado:** implementado y verificado localmente; sin commit, push, PR,
merge, deploy ni activación. H-054/H-055 siguen abiertos; D9 operativa
sin ejecutar.
**Pendientes:** revisión del diff por Codex y propuesta de publicación;
merge del backend (PR #19) y del frontend; gates remotos del futuro
SHA; integración real con `OCR_RECOVERY_ENABLED` y procedimiento D9
antes de cualquier activación.

### Seguimiento 2026-12-13 — corrección asíncrona y camino de consulta GET

**Pedido:** corregir en la misma rama/worktree el seguimiento
asíncrono de `usePhotoOcr` (consultas solapadas no deben retroceder la
generación vigente, sobrescribir terminales ni eliminar el reintento;
invalidar respuestas pendientes al terminar, cortar, cerrar,
desmontar o reemplazar; sin deducir antigüedad por UUID; conservar
límites D-024 y terminales únicos) y agregar un camino de consulta
para `encolado`/`ejecutando` en `TicketCard` y `AddTicketModal` —
retomar seguimiento tras cerrar, recargar o agotar el sondeo, sólo
GET, sin POST ni nueva intención; disparo manual sigue exclusivo de
pendiente/fallido y la restricción `done` se mantiene. Reproducciones
independientes en
`frontend-review/ocr-review.test.jsx` (4 casos). Entrega sin commit.
**Identidad reverificada:** rama `fix/ocr-recovery-frontend`, HEAD/base
`0aafc99f46a2bb879b8171db1db30ecca4a4a970`; los nueve archivos
pendientes del bloque se preservaron; sin rama nueva ni descarte.
**Hallazgo:** la sesión incremental descartaba respuestas tardías por
sesión, pero no ordenaba las consultas solapadas de la misma sesión:
un GET viejo podía resolver después que uno nuevo y retroceder el
estado, y una respuesta antigua `activo` podía pisar un terminal
reciente perdiendo `canRetry`/`error`. Además no existía camino para
retomar el seguimiento de una foto `encolado`/`ejecutando` tras
cerrar la vista o agotar el sondeo.
**Cambios:** `usePhotoOcr` — correlativo local por consulta + época de
invalidación (`invalidateRef`/`bumpEpoch`); toda respuesta o error se
aplica sólo si su correlativo es el vigente dentro de la época, así
que el orden de resolución no importa y ninguna pendiente sobrevive a
completado/fallido/5 min/5 errores/cierre/desmontaje/reemplazo; la
antigüedad nunca se deduce de UUIDs. Nuevo `resumeScan`: sólo
`GET ocr-status` (mismo endpoint de sondeo), sin POST ni
confirmación; abre el seguimiento directo en `scanning` y, si el
estado recibido es terminal, aplica la reconciliación normal; si
sigue no terminal continúa el sondeo con la época vigente.
`TicketSection` — botón "Ver estado" (GET) en `TicketCard` para
`encolado`/`ejecutando` y en `AddTicketModal` mientras el espejo de
estado no terminal está visible; al cerrar un seguimiento que terminó
sin estado terminal (corte local D-024) `TicketCard` refresca el
ticket vía `onUpdate` para que el badge refleje el estado real y
ofrezca el camino GET en lugar de una nueva intención manual.
**Decisiones:** no_aplica — mismo contrato D-036 y límites D-024;
`GET ocr-status` es lectura permitida incluso sobre pedidos `done`
(sólo el POST de escaneo queda vedado por D-031/D-036).
**Evidencia ejecutada:** reproducción independiente 4/4 en rojo
antes y 4/4 en verde después (copia temporal eliminada; escenarios
portados a los tests del repo); `npm test` 140/140 (14 archivos);
`npm run lint` sin errores; `npm run build` OK (salida en
`pallet-backend/public/app`, ignorada por Git); `verify-sw` OK;
`npm audit --audit-level=moderate` 0 vulnerabilidades; coherencia
11/11, verificador contra `0aafc99` y `git diff --check` OK tras
actualizar el registro.
**Límites declarados:** API simulada — integración real pendiente
(PR #19 en borrador). Recorrido de teclado en navegador, lector de
pantalla real, zoom y verificación visual responsive NO ejecutados:
limitación explícita, no acreditada por el markup. Checks remotos del
futuro commit no aplican aún.
**Estado:** implementado y verificado localmente; sin commit, push, PR,
merge, deploy ni activación. H-054/H-055 siguen abiertos; D9 operativa
sin ejecutar.
**Pendientes:** revisión del diff corregido por Codex y propuesta de
publicación; merge del backend (PR #19) y del frontend; gates remotos
del futuro SHA; integración real con `OCR_RECOVERY_ENABLED` y
procedimiento D9 antes de cualquier activación.

### Seguimiento 2026-12-13 (2) — corrección P2 D-031 en el modal de seguimiento

**Pedido:** corregir el hallazgo P2 de la revisión independiente de
Codex: `TicketSection.jsx` permitía reintentar OCR desde el modal de
seguimiento en pedidos `done` (orderDone → foto ejecutando → "Ver
estado" → GET `fallido` → "Reintentar" → "Sí, escanear" → POST
`trigger-ocr`). Alcance: conservar "Ver estado" como GET en done,
impedir toda intención manual OCR en done incluido el reintento del
modal, proteger la confirmación si el pedido pasa a done con el modal
abierto, mantener visible el resultado fallido y el cierre, preservar
el reintento legítimo en pedidos abiertos. Reproducción independiente
`frontend-review/done.test.jsx`. Entrega sin commit.
**Identidad reverificada:** rama `fix/ocr-recovery-frontend`, HEAD/base
`0aafc99f46a2bb879b8171db1db30ecca4a4a970`; los nueve archivos
pendientes preservados; sin rama nueva.
**Cambios:** `usePhotoOcr` acepta `orderDone` y lo refleja en
`orderDoneRef`; `confirmScan` no emite POST sobre pedido done y deja
un terminal local con mensaje "El pedido está finalizado…" — cubre
también la confirmación invocada con el modal ya abierto cuando el
pedido se finaliza (la UI oculta el botón y el hook es la última
línea de defensa). `resumeScan` no cambia: sigue siendo sólo GET.
`TicketCard`: pasa `orderDone` al hook; en el modal, paso
`confirm` muestra la nota de pedido finalizado sin "Sí, escanear" y
el terminal `fallido` conserva el mensaje de error y "Cerrar" pero no
ofrece "Reintentar". `AddTicketModal`: nuevo prop `orderDone` (la
vista ya no puede abrirse sobre done, pero el pedido puede finalizarse
con el modal abierto), mismo gateo en filas (`canScan`), confirmación
y reintento; `OrderDetail` le pasa `orderDone` igual que a
`TicketCard`.
**Decisiones:** no_aplica — aplica D-031/D-036 sin trade-off nuevo;
el backend ya responde 409, el frontend deja de ofrecer la intención.
**Evidencia ejecutada:** reproducciones independientes 5/5 en verde
(4 de `ocr-review.test.jsx` + 1 de `done.test.jsx` vía
`review.config.mjs`); `npm test` 147/147 (14 archivos); `npm run lint`
sin errores; `npm run build` OK; `verify-sw` OK;
`npm audit --audit-level=moderate` 0 vulnerabilidades; coherencia
11/11, verificador contra `0aafc99` y `git diff --check` OK tras
actualizar el registro. Regresiones nuevas: 4 de componente (fallido
por GET en done sin reintento ni POST, paso a done con confirmación
abierta, reintento legítimo en abierto, GET de activas en done) + 3 de
hook (guarda orderDone, activación con confirmación abierta, resumeScan
sólo GET en done).
**Límites declarados:** API simulada — integración real pendiente
(PR #19 en borrador). Recorrido de teclado en navegador, lector de
pantalla real, zoom y verificación visual responsive NO ejecutados:
limitación explícita, no acreditada por el markup. Checks remotos del
futuro commit no aplican aún.
**Estado:** implementado y verificado localmente; sin commit, push, PR,
merge, deploy ni activación. H-054/H-055 siguen abiertos; D9 operativa
sin ejecutar.
**Pendientes:** revisión del diff corregido por Codex y propuesta de
publicación; merge del backend (PR #19) y del frontend; gates remotos
del futuro SHA; integración real con `OCR_RECOVERY_ENABLED` y
procedimiento D9 antes de cualquier activación.
