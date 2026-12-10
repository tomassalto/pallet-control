# Relevamiento acotado — manejo de fallos y recuperación

**Versión:** 1.1 · **Fecha:** 2026-12-09 · **SHA examinado:** `04d442e05b35f8fb3a9819e50e93d9c252e1c24e`
(`codex/migration-preflight-plan`, merge del PR #7; verificado local y remoto con
`git ls-remote`).

**v1.1 (2026-12-09):** correcciones de precisión pedidas en revisión — HEAD del
PR #3 actualizado a `04d442e` (ver PLAN); timeouts de `TelegramBotClient`
aclarados con los defaults de Laravel; retirado el claim de que los mensajes de
`ConnectionException` no incluyen URL (el riesgo de token en logs queda
registrado sin afirmar exposición productiva); suavizadas las garantías no
probadas de reintento por cantidades absolutas bajo concurrencia y de ausencia
de corrupción OCR; P2 separa cambio de esquema de tratamiento de filas
históricas; P3 distingue `5xx` de ausencia de respuesta HTTP; sección C
separa cobertura leída de pruebas ejecutadas y justifica PHPUnit por alcance.
P1 quedó **implementada** en el bloque siguiente (ver EJECUCION y registro
`docs/bloques/`); el resto de propuestas sigue sin aprobar.

**Alcance:** diagnóstico documental. No se implementó ni propuso como aprobada
ninguna mejora; las propuestas de la sección D requieren decisión del usuario.
Sin cambios de runtime, dependencias, configuración ni tests. GitHub sólo
lectura; sin operaciones DB/R2/Render/Drive.

**Método:** lectura de código y tests existentes en el SHA indicado; ejecución
de tests frontend seleccionados (Vitest). Los tests backend citados se
**leyeron como evidencia, no se ejecutaron**: la no ejecución no es gate de
este diff documental (sin cambios backend), pero deja la evidencia backend
como "por lectura" — ver sección C. La ausencia de runtime PHP en el entorno
es una limitación ambiental declarada, no la razón de no aplicabilidad.

**Normas aplicadas:** BE-ERR, BE-API, BE-ASYNC, FE-DATA, FE-MUTATION, FE-FORM,
FE-SESSION, FE-UI, DO-OBS, SEC-LOG, SEC-SECRET, SEC-ABUSE, QA-CONTRACT,
QA-RESILIENCE, FE-PWA, SEC-FILE, SEC-IDENTITY, SEC-AUTHZ, BE-TX, QA-INVARIANT,
DO-CI, QA-GATE, QA-STATIC, SEC-DATA, DO-EDGE, QA-LEVELS. Decisiones
consultadas: D-008, D-017, D-018, D-019, D-022, D-024, D-025, D-030, D-034.
Hallazgos relacionados: H-018, H-019, H-024, H-043, H-045, H-049, H-050,
H-051, H-052 (sin reabrir cerrados).

---

## A. Matriz por recorrido

### Recorrido 1 — Arranque de sesión y lectura autenticada

| Aspecto | Comportamiento observable hoy |
|---|---|
| Disparador | Bootstrap con `token` en `localStorage` → `GET /auth/me` (`AuthContext.jsx:45-51`); o cualquier request autenticado que responda `401` (`client.js:52-66`). |
| Respuesta exitosa | `200` → `setUser(data.user)`, `booting=false`; la app monta con sesión. `appBootstrap.js:14-19` además espera `clearPrivateCaches()` antes de montar React. |
| `401` en `/auth/me` o en cualquier request | `apiFetch` detecta `401` + token presente y, sólo si el token almacenado sigue siendo el de la petición, invoca `onUnauthorized` → `endSession` (`client.js:52-66`, `AuthContext.jsx:23-29`): borra token, cancela y limpia React Query, `user=null`, purga `api-cache`/`photos-cache`. Redirect a `/login`. |
| `5xx` / timeout / red caída en `/auth/me` | `refreshMe` captura **cualquier** fallo y llama `endSession()` (`AuthContext.jsx:36-43`): un fallo transitorio destruye el token y obliga a re-login. **Hallazgo H-056.** |
| Mensaje mostrado | En todos los casos de cierre: pantalla de login sin distinción entre "token inválido", "backend caído" y "sin conexión". No hay toast de causa. |
| Estado en servidor | Sin cambios: `/auth/me` es lectura; `401` no revoca el token en servidor (sólo lo invalida el cliente). En `5xx` el token sigue siendo válido en servidor pero el cliente lo descarta. |
| Entrada/foto conservada | N/A en este recorrido. Las caches privadas se purgan por diseño (H-051, D-030). |
| Retomar | Re-login manual. No hay reintento automático ni "reintentar" visible. |
| Riesgo de duplicación | Nulo para lectura. `login`/`register` esperan la purga de caches antes de publicar identidad (verificado por `sessionBootstrap.test.jsx`). |
| Correlación | Un `5xx` lleva `error_id` + `X-Error-Id` (`bootstrap/app.php:47-60`) pero el frontend no lo muestra ni lo registra en ningún lado: el usuario no puede reportar una referencia útil. |
| Aislamiento | `endSession` es la única autoridad de cierre (D-024); 401s concurrentes no repiten la invalidación (`auth-flows.test.jsx` lo verifica). |
| Evidencia | `src/auth/AuthContext.jsx:23-51`, `src/api/client.js:45-69`, `src/appBootstrap.js`, `bootstrap/app.php:30-60`; tests `auth-flows.test.jsx`, `sessionBootstrap.test.jsx` (**ejecutados**, 33/33 OK junto a los demás seleccionados). Backend `AuthSecurityTest.php` existe (401 contract, revocación por cambio de rol/estado) — **no ejecutado localmente** (sin PHP). |

### Recorrido 2 — Escritura crítica: finalizar pedido/pallet y ajuste de stock

| Aspecto | Comportamiento observable hoy |
|---|---|
| Disparador | `POST /orders/{id}/finalize` y `/reopen` desde dos superficies distintas con manejo de error **diferente**; `PATCH .../adjust-item` + `PATCH /order-items/{id}` en resolución de conflicto de cantidades (`useItemAction.js:87-110`). |
| Backend — finalize/reopen | `FinalizationService` ejecuta estado + auditoría en una transacción con locks (`lockForUpdate`); `409` de dominio (sin requisitos, ya finalizado, finalizado→reabrir abierto) sin log ni Telegram; rollback completo si falla la auditoría (`FinalizationTransactionTest.php` — evidencia por lectura, no ejecutado). Telegram se envía **después** del commit (`OrderController.php:341-343`, `PalletController.php:245-247`). |
| Pallet — frontend correcto | `usePalletDetailPage.handleFinalize` usa `apiPost` directo dentro de `confirmModal.onConfirm`: `await` real, `catch` efectivo, `409` muestra `message` del backend en toast. Verificado por `palletFinalizeConflict.test.jsx` (**ejecutado**, OK). |
| Pedido — frontend defectuoso | `useOrderDetailPage.handleFinalize`/`handleReopen` hacen `await finalize()`/`await reopen()` donde `finalize`/`reopen` son `mutation.mutate` (`useOrderDetail.js:84-88`), que en React Query v5 **no devuelve promesa**: el `await` resuelve al instante, `toastSuccess` se muestra siempre y el `catch` es código muerto; las mutaciones no tienen `onError` (`useOrderDetail.js:43-65`). **Hallazgo H-053.** |
| Precheck de lista | `useMyOrdersPage.handleFinalize` consulta `can-finalize-batch`; si el precheck **falla por red/5xx**, el `catch {}` retorna en silencio sin toast (`useMyOrdersPage.js:85-87`): la acción parece no hacer nada. El `finalize` en sí sí usa `apiPost` con try/catch correcto (`:92-109`). |
| Ajuste de stock multi-request | `resolveConflictAndSave` ejecuta N `PATCH adjust-item` secuenciales y luego el PATCH del ítem (`useItemAction.js:94-103`). Cada request es su propia transacción en servidor: un fallo a mitad deja bases ya ajustadas sin actualizar el ítem — **estado parcial confirmado**, no atómico. El modal queda abierto con `saving=false` y el usuario puede reintentar; como las cantidades son absolutas (`qty: keepQty`), un reintento **secuencial del mismo actor** reescribe el mismo valor y converge — bajo escritores concurrentes no está verificado (valores absolutos = última escritura gana; un reintento con datos viejos podría pisar un ajuste ajeno más reciente). |
| Respuesta perdida tras commit | Reintento de finalize → `409` "ya finalizado" (idempotente por estado, no por clave). En la página de pedido el usuario ve "finalizado correctamente" aunque el request haya fallado (H-053). En adjust-item el reenvío escribe el mismo valor absoluto → converge para reintento secuencial del mismo actor; no se verificó bajo concurrencia. |
| Mensaje mostrado | `409`: `message` del backend. `422`: `message`/`errors`. `5xx`: `"Ocurrió un error inesperado."` (sin `error_id` visible). Red/timeout: mensaje crudo del navegador (`TypeError: Failed to fetch`, `AbortError`) en inglés — `client.js` no normaliza excepciones sin respuesta. |
| Estado confirmado en servidor | Finalize/reopen: `done`/`open` + `activity_logs` en la misma transacción. Adjust-item: cada PATCH confirma por separado. |
| Entrada/foto conservada | N/A (sin archivos en estas escrituras). |
| Retomar | Finalize rechazado → corregir distribución y reintentar; 409 post-commit → refrescar estado. Conflicto de cantidades → modal persiste, reintento manual. |
| Riesgo de duplicación | Doble clic en finalize: `window.confirm` + `isPending` no deshabilitan de forma concluyente en todas las superficies; un segundo finalize recibe `409` (seguro en servidor), pero en la página de pedido el error se traga y muestra éxito (H-053). Adjust-item converge por valor absoluto en reintento secuencial (sin clave de idempotencia; comportamiento bajo concurrencia no comprobado). |
| Correlación | `error_id` viaja en body+header+log para 5xx por excepción; no llega a la UI ni a logs del cliente. |
| Aislamiento | Locks y re-lectura de estado bajo transacción (`FinalizationService`, `OrderPalletAssociationService`); tests de concurrencia Postgres existen (`FinalizationConcurrencyTest.php`) — no ejecutados localmente. |
| Evidencia | `OrderController.php:333-367`, `PalletController.php:237-270`, `OrderPalletAssociationService.php:52-109`, `bootstrap/app.php:38-40`; frontend `useOrderDetail.js:43-88`, `useOrderDetailPage.js:128-165`, `usePalletDetailPage.js:78-135`, `useMyOrdersPage.js:74-109`, `useItemAction.js:87-110`, `useOrganize.js:146-166`, `useBaseMutations.js`, `useMigrate.js:98-125`. Tests: `FinalizationTransactionTest.php`, `palletFinalizeConflict.test.jsx` (ejecutado). |

### Recorrido 3 — Subida de foto de ticket y OCR

| Aspecto | Comportamiento observable hoy |
|---|---|
| Disparador | `POST /orders/{o}/tickets/{t}/photos` (multipart) → `201 {photo,url}`; OCR **manual**: `POST .../photos/{p}/trigger-ocr` → `ProcessTicketOcr` en cola → polling `GET .../ocr-status` cada 2 s (`usePhotoOcr.js:59-98`). |
| Validación upload | `StoreTicketPhotoRequest` (reglas/mensajes) + pertenencia ticket↔pedido `404` antes de validar (`OrderTicketController.php:70-84`); `422` con `message`+`errors`; foto >20 MB, no imagen, GIF → `422` (`PhotoUploadContractTest.php` — lectura, no ejecutado). |
| Persistencia + compensación | `PhotoPersistenceService::persist` convierte a WebP y ejecuta la escritura en transacción; si la auditoría/estado falla, el archivo se compensa (borrado) — `PhotoUploadConsistencyTest.php` lo prueba para los tres destinos y el bot (lectura, no ejecutado). Conflicto de dominio → `DomainConflictException` → `409` (`bootstrap/app.php:38-40`). |
| Estado "foto confirmada, OCR pendiente" | Tras `201` la foto existe con `ocr_processed_at=null`, `ocr_data=null`. `trigger-ocr` marca `ocr_log="[…​] Escaneo encolado…"` + auditoría en transacción y despacha **después del commit** (`OrderTicketController.php:372-402`). `photoOcrStatus` expone `ocr_processed_at`, `ocr_log`, `ocr_eans_count` (`:133-145`). |
| `trigger-ocr` — rechazos | `404` pertenencia; `409` si `ocr_processed_at !== null` ("ya fue escaneada"); `409` si el pedido está finalizado (lock bajo transacción); `429` por `throttle:10,1` (`routes/api.php:94-95`). El chequeo de "ya escaneada" está **fuera** de la transacción y sin lock (`:368-370`). |
| Doble disparo | Dos requests concurrentes pasan el chequeo → dos transacciones → **dos `ProcessTicketOcr`** sobre la misma foto: doble costo de proveedor (Azure) y `ocr_log`/`ocr_data` con última-escritura-gana. **Hallazgo H-055.** El frontend no tiene guarda de "en curso" en `confirmScan` (`usePhotoOcr.js:40-54`). |
| Job OCR | `tries=2`, `backoff=[30]`, `timeout=110` (< `retry_after=150` de la cola y < `--timeout=120` del worker — coherente con D-019); `failed()` loguea sólo la clase de la excepción + `photo_id` (`ProcessTicketOcr.php:21-50`). Si el job agota reintentos, la foto queda sin procesar y **re-disparable** (recuperación manual). |
| OCR fallido ≠ sin resultados | `extractEans` devuelve `null` ante proveedor no configurado, error cURL/HTTP o JSON inválido (`TicketOcrService.php:399-468`). `processPhoto` **persiste igual** `ocr_data=null` + `ocr_processed_at=now()` y cierra el log con `"Listo."` (`:106-155`). Resultado: `trigger-ocr` responderá `409` para siempre y la UI muestra `done` + `eansCount=0`, indistinguible de "0 EANs" — la única recuperación es borrar y resubir la foto. **Hallazgo H-054.** Excepción no controlada (p.ej. `Storage::get` en R2) sigue otro camino: job reintenta y la foto queda re-disparable — comportamiento inconsistente según el tipo de fallo. |
| Imagen faltante en disco | También marca `ocr_processed_at` (`:88-101`) → mismo estado terminal que fallo de proveedor. |
| Pedido finalizado durante el OCR | `writePhotoWhileOrderOpen` relee bajo lock en cada escritura; si finalizó, descarta resultado y devuelve `false` (`:41-70`, `:135-154`, `:183-203`). La foto queda inmutable con el pedido (correcto por diseño). |
| `ocr_log` | Append por línea con timestamp; se expone completo por `ocr-status` y se muestra en `OcrTerminal`. Incluye **ruta absoluta del servidor** (`TicketOcrService.php:85`), tamaño, proveedor, salida de errores HTTP del proveedor truncada a 400 chars (`:458`) — observación de exposición menor (path + detalle de proveedor visibles al usuario). |
| Polling frontend | `setInterval` 2 s; límites 5 min totales y 5 errores consecutivos con mensajes recuperables en español; éxito reinicia el contador (`usePhotoOcr.js:19-20,56-98`). Verificado por `usePhotoOcr.test.jsx` (**ejecutado**, OK). Un `401` durante el polling cuenta como error genérico (la sesión ya se cerró por la autoridad única). |
| Mensaje mostrado | Fallo de `trigger-ocr`: `[ERROR] {message}` + `done`. Fallo de polling: mensaje genérico tras 5 errores o timeout de 5 min. OCR "completado" (incluso fallido en servidor): `done` + conteo. |
| Retomar | Foto + OCR pendiente: reabrir modal y disparar. OCR agotado/fallido por excepción: re-disparable. OCR "procesado" (incl. fallo de proveedor): **no retomar** — borrar y resubir (H-054). |
| Evidencia | `OrderTicketController.php:70-145,360-403`, `ProcessTicketOcr.php`, `TicketOcrService.php:30-203,354-544`, `routes/api.php:92-95`, `config/queue.php:46`, `supervisord.conf`; frontend `usePhotoOcr.js`, `usePhotoOcr.test.jsx`, `TicketSection.jsx:480-510,749-810`. Tests backend de contrato/rutas/consistencia/storage: lectura, no ejecutados. |

### Recorrido 4 — Notificación Telegram posterior a operación confirmada

| Aspecto | Comportamiento observable hoy |
|---|---|
| Disparador | `TelegramNotifier::send` tras commit en finalize/reopen de pedido y pallet, attach/detach, creación de pedido/pallet (`OrderController.php:126,267,343,361,378`; `PalletController.php:76,196-198,247,264,318`). |
| Respuesta observable | La operación ya confirmó; la notificación es **fire-and-forget**: `Http::timeout(8)->post(...)` y la `Response` **no se inspecciona** (`TelegramNotifier.php:23-31`). La petición HTTP del usuario no se ve afectada más que por hasta 8 s de espera síncrona. |
| Fallo de la notificación | Excepción (timeout/conexión) → `Log::warning` con `getMessage()` (`:32-34`). Respuesta `4xx/5xx` de la API de Telegram (bot bloqueado, `chat_id` inválido, Markdown inválido, flood) → **silencio total, sin log**: la notificación se pierde de forma invisible. Sin reintento ni outbox. |
| Estado en servidor | Correcto e independiente: la transacción confirma antes de notificar (verificado por nombre de tests `..._sale_con_la_transaccion_confirmada` en `FinalizationTransactionTest.php`). |
| Saneamiento de logs | Sólo se loguea `getMessage()` de la excepción (`TelegramNotifier.php:33`). **Riesgo sustentado por lectura:** el token viaja en el path de la URL (`bot{token}`) y el mensaje de error cURL de Guzzle incluye la URI — `CurlFactory::createRejection` agrega ` for <uri>` (`vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php:1124-1136`) y `redactUserInfo` sólo oculta userinfo, no el path; Laravel preserva ese mensaje al envolver en `ConnectionException` (`vendor/laravel/framework/src/Illuminate/Http/Client/PendingRequest.php:1207-1208`, framework v12.74.0 según `composer.lock`). Un timeout/fallo de conexión podría escribir el token en el log de aplicación. **No se examinó ningún log real: riesgo registrado, exposición productiva no acreditada.** `parse_mode=Markdown` con códigos de pedido/pallet: si un código rompiera Markdown, Telegram respondería `400` → pérdida silenciosa (ver arriba). |
| Bot interactivo (webhook) | `TelegramBotClient` usa `Http::post/get` **sin timeout explícito** (`:22,42,47,55,68`): hereda los defaults del HTTP client de Laravel `timeout=30`/`connect_timeout=10` (`PendingRequest.php:265-270`), es decir cada llamada puede bloquear hasta ~30 s (no es infinito, pero es largo para un webhook); `sendMessage`/`editMessageText`/`answerCallbackQuery` ignoran la respuesta; `downloadPhoto` valida `ok()` del `getFile` pero **no** el HTTP ni el cuerpo de la descarga del archivo (`:63-72`) — un error podría guardarse como `.jpg` y fallar después con mensaje confuso. El webhook responde `ok:true` aunque la respuesta al usuario falle → Telegram no reintenta. Observaciones, fuera de los cuatro recorridos principales pero del mismo dominio de fallo. |
| Compensación de uploads (bot) | `PhotoUploadService` + `PhotoPersistenceService` aplican la misma compensación de archivo que los endpoints REST; `TelegramBotController` captura `DomainConflictException`/`ModelNotFoundException`/`Throwable`, edita el mensaje con causa y borra el temporal en `finally` (`TelegramBotController.php:405-447`). `PhotoUploadConsistencyTest` cubre el camino del bot (lectura, no ejecutado). |
| Retomar | Notificación perdida: no hay retomar — el usuario debe mirar la app. El bot sí permite reenviar la foto (flujo interactivo con TTL de 5 min en `Cache`, `TelegramBotController.php:24,115`). |
| Evidencia | `app/Helpers/TelegramNotifier.php`, `app/Services/TelegramBotClient.php`, `app/Services/PhotoUploadService.php`, `app/Http/Controllers/Api/TelegramBotController.php:405-547`, llamadas en `OrderController.php`/`PalletController.php`; `StorageCleanupService.php` (intenciones durables de borrado, lease, backoff, `MAX_ATTEMPTS=10`, alertas `Log::critical`, errores saneados a clase — D-018/D-019, tests extensos por lectura). |

---

## B. Escenarios por tipo de fallo

Leyenda: ✅ comportamiento identificado y sustentado · 🟡 parcial · ❌ no
comprobado/no aplica · ⚠️ defecto registrado.

| Escenario | Infra común | Rec. 1 sesión | Rec. 2 escritura | Rec. 3 foto+OCR | Rec. 4 Telegram |
|---|---|---|---|---|---|
| Validación `422` | `message`+`errors` sin `error_id` (`ApiErrorContractTest` — lectura) | N/A (GET) | ✅ `message` del backend al toast; 422 de validación igual | ✅ validación multipart unificada (D-022), `422` en español | N/A |
| Conflicto `409` | `DomainConflictException`→`{message}` 409 (`bootstrap/app.php:38-40`); D-025 | N/A | ✅ finalize/reopen/detach/attach; **⚠️ en página de pedido el `409` se muestra como éxito por H-053** | ✅ `409` "ya escaneada" / pedido finalizado | N/A |
| Sesión/permisos | `401`→`endSession` único; `403` `has.role`; binding `404` antes de `403` (`TicketPhotoRouteBindingContractTest`) | ✅ pero ⚠️ **5xx/red en `/auth/me` también cierra sesión (H-056)** | ✅ 401/403 propagan; sesión cerrada a mitad de flujo | ✅ bindings + `user.active` | N/A (secreto propio, fail-closed) |
| `429` rate limit | `throttle` en login/register/trigger-ocr/rutas públicas | ✅ login throttled | ⚠️ sin throttle propio en writes; `429` mostraría `message` si existiera | ✅ `throttle:10,1` en trigger-ocr; frontend muestra `[ERROR] message` (test OK) | N/A |
| Excepción `5xx` | `respond` reescribe `api/*` ≥500 con `message` común + `error_id` + `X-Error-Id` y contexto en log (`bootstrap/app.php:43-60`). **Matiz:** sólo corre para respuestas renderizadas por excepción; un `return response()->json(...,500)` directo de un controlador no pasaría por `respond` — no se relevó si existe alguno (**no comprobado**). | ✅ en requests; ⚠️ `/auth/me` 5xx → logout (H-056) | ✅ `5xx`→mensaje genérico; `error_id` no visible en UI | ✅ job fallido → reintento acotado → foto re-disparable; foto "procesada-fallida" → H-054 | ✅ notificación silenciosa |
| Conexión perdida / timeout sin HTTP | Abort 15 s/30 s (`client.js:28-30`); excepciones de red **no se normalizan** → mensaje del navegador en inglés en toast | ⚠️ timeout de `/auth/me` → `endSession` (H-056) | ⚠️ toast con "Failed to fetch"/"The operation was aborted"; **resultado desconocido**: la escritura pudo confirmar | ⚠️ polling lo cuenta como error (corte a los 5); trigger-ocr abortado → foto queda "encolada" sin job si el dispatch no llegó — re-disparable | ✅ timeout 8 s → warning log; sin impacto en la operación |
| Respuesta inválida / no JSON | `res.json().catch(()=>null)` (`client.js:45`) → error `HTTP {status}` sin `data`; éxito con cuerpo no-JSON devuelve `null` | ✅ `null` no rompe bootstrap (sin `user`) | ⚠️ `data=null` en éxito → posible crash downstream según consumidor (**no comprobado** por endpoint) | ✅ `ocr-status` siempre JSON de campos | N/A |
| Dependencia no disponible | — | Backend caído → H-056 (sesión destruida) | Backend caído → toast crudo; nada confirmó | ⚠️ proveedor OCR caído → foto "procesada" sin datos (H-054); storage/R2 caído → `500` con compensación de archivo; cola caída → `500` tras commit de "encolado" (re-disparable) | ✅ Telegram caído → warning o silencio total; operación intacta |
| Respuesta perdida tras commit | — | N/A | ✅ finalize→`409` al reintentar (estado, no clave); ⚠️ UI miente éxito (H-053); adjust-item converge por valor absoluto en reintento secuencial (concurrencia no comprobada) | ⚠️ re-disparo de trigger-ocr concurrente → jobs duplicados (H-055); re-upload de foto → duplicado de foto (sin idempotencia de contenido) | N/A |

**No aplicables:** subidas de archivo fuera de los endpoints de fotos (no hay
otros uploads); webhooks entrantes salvo Telegram (cubierto en Rec. 4 como
observación); PWA/offline — `GAP-OFFLINE` sigue abierto y D-030 prohíbe caches
privadas, por lo que no existe escenario offline-first que relevar.

---

## C. Separación de evidencia

### Implementado en código (leído en `04d442e`)

- Handler de excepciones con `error_id` correlacionado en log/body/header para
  `api/*` ≥500 y contrato `409` de dominio (`bootstrap/app.php:30-60`).
- Timeouts de cliente 15 s/30 s, `401`→`endSession` con guard de token vigente,
  purga de caches privadas en bootstrap/login/logout/`401` (D-024/D-030/H-051).
- Transacciones con locks y re-lectura de estado en escrituras críticas;
  auditoría atómica con la operación; Telegram post-commit.
- Compensación de archivos en uploads y cadena durable de borrados
  (`PendingFileDeletion` + job + barrido, D-017/D-018/D-019).
- OCR: cola con `tries=2`/`timeout=110`, escritura condicionada a pedido
  abierto bajo lock, logging saneado en `failed()`, polling acotado en
  frontend.
- Telegram notifier post-commit con timeout y captura de excepciones.

### Observado por lectura (sin prueba ejecutada en este bloque)

- **H-053** — `await` sobre `mutate` en finalize/reopen de pedido:
  `useOrderDetail.js:84-88` + `useOrderDetailPage.js:141,157` (en `04d442e`;
  **ya corregido en worktree** el mismo día — ver P1 y AUDITORIA). En React Query
  v5 `mutate` devuelve `void`; el `await` no espera la mutación, el toast de
  éxito es incondicional y el `catch` nunca captura errores de la mutación
  (que además no tienen `onError`). Confianza alta por semántica documentada
  de la API; pendiente de prueba de runtime.
- **H-054** — fallo de proveedor OCR persiste `ocr_processed_at` con
  `ocr_data=null` y log cerrado en "Listo." (`TicketOcrService.php:106-155`);
  `triggerOcr` responde `409` permanente (`OrderTicketController.php:368-370`).
- **H-055** — `trigger-ocr` sin guarda de "en curso"/idempotencia: chequeo de
  `ocr_processed_at` fuera de transacción y sin lock; job no reverifica
  (`OrderTicketController.php:362-402`, `ProcessTicketOcr.php:30-40`).
- **H-056** — `refreshMe` trata todo fallo de `/auth/me` como sesión inválida
  (`AuthContext.jsx:36-43`).
- Observaciones menores: `ocr_log` expone ruta absoluta del servidor y extracto
  de errores del proveedor (`TicketOcrService.php:85,458`); `TelegramNotifier`
  no valida respuestas no-2xx ni reintenta (`TelegramNotifier.php:23-34`);
  `TelegramBotClient` sin timeouts ni validación de descargas
  (`TelegramBotClient.php:22-72`); `resolveConflictAndSave` multi-request no
  atómico (`useItemAction.js:94-103`); `useMyOrdersPage` precheck falla en
  silencio (`useMyOrdersPage.js:85-87`); mensajes de red/timeout sin
  normalizar ni `error_id` visible en UI.

### Verificado mediante prueba en este bloque

- `npx vitest run` sobre `src/api/client.test.js`, `src/hooks/usePhotoOcr.test.jsx`,
  `src/auth/auth-flows.test.jsx`, `src/auth/sessionBootstrap.test.jsx`,
  `src/hooks/palletFinalizeConflict.test.jsx`: **33/33 tests OK** (Vitest 5.0.5,
  Node 24). Acredita: contrato del cliente HTTP, ciclo de vida de sesión y
  purgas, polling OCR con límites, `409` de finalize de pallet mostrado al
  usuario.

### Cobertura leída (tests existentes examinados, no ejecutados)

- PHPUnit no se ejecutó: **no aplica por alcance** a un diff exclusivamente
  documental (sin cambios backend), y además PHP no está instalado en este
  entorno. Los archivos citados (`ApiErrorContractTest`, `AuthSecurityTest`,
  `TicketPhotoRouteBindingContractTest` + variante Postgres,
  `PhotoUploadContractTest`, `PhotoUploadConsistencyTest`,
  `PhotoDeletionRecoveryTest`, `StorageCleanupLifecycleTest`,
  `StorageCleanupOperabilityTest`, `FinalizationTransactionTest`,
  `PalletBaseStockMovementTest`, `FinalizedEntityImmutabilityTest`,
  `FinalizationConcurrencyTest`) existen en el SHA y su contenido se leyó;
  constituyen evidencia de **diseño declarado por los tests**, no de
  comportamiento observado. Si un bloque futuro toca backend, su ejecución
  (CI o entorno con PHP) será gate obligatorio — queda como **limitación
  pendiente**, no como resultado.

### Pendiente / no comprobado

- Si existe algún `return response()->json(..., 5xx)` directo en controladores
  que evada el `respond` de excepciones (afectaría la cobertura de `error_id`).
- Comportamiento real del service worker y Cache API (jsdom no ejecuta SW;
  limitación ya declarada en H-051).
- Comportamiento del OCR con proveedor real (Azure/Tesseract/Paddle): los
  caminos de `null` se infieren del código, no de una corrida.
- Captura de foto real en dispositivo (cámara → `input` → compresión → upload):
  depende de hardware; nada en el código garantiza persistencia previa al
  submit más allá del formulario.
- `GAP-OFFLINE`: sin persistencia offline por diseño; cualquier escenario
  "sin conexión prolongada" termina en mensajes de error, no en cola local.

### Distinción de estados pedida

- **Operación rechazada:** `4xx` con `message`/`errors` — la UI lo muestra
  (salvo H-053 donde un rechazo se presenta como éxito).
- **Operación confirmada:** `2xx` tras commit — toast + invalidación/refetch.
- **Resultado desconocido para el cliente:** timeout/corte después de que el
  servidor pudo confirmar (finalize→`409` al reintentar; adjust-item converge
  en reintento secuencial — concurrencia no comprobada; upload de foto puede
  duplicarse).
- **Foto confirmada con OCR pendiente:** `ocr_processed_at=null` tras `201` +
  "encolado" — estado legítimo y visible vía polling.
- **Foto confirmada con OCR fallido:** hoy se confunde con "procesado sin
  resultados" (H-054); por excepción de job queda "pendiente" re-disparable.
  No existe un estado "fallido" distinguible para el usuario.

---

## D. Propuestas priorizadas (no implementadas)

### P1 — Finalizar/reabrir pedido: corregir el `await` sobre `mutate` *(implementada 2026-12-09)*

- **Problema concreto:** H-053. La página de detalle de pedido muestra
  "Pedido finalizado/reabierto correctamente" aunque el POST falle (409, 500,
  red), y los errores reales nunca llegan a la UI. Es una escritura crítica
  de negocio con feedback falso.
- **Compatibilidad:** sólo frontend; no toca contratos ni D-008. Patrón ya
  usado y probado en `usePalletDetailPage` (`apiPost` directo) y
  `useMyOrdersPage`.
- **Archivos afectados:** `pallet-frontend/src/hooks/useOrderDetail.js`
  (exponer `mutateAsync` o mover el `apiPost` al page hook),
  `pallet-frontend/src/hooks/useOrderDetailPage.js` (handleFinalize/
  handleReopen), test nuevo en `src/hooks/`.
- **Criterio de aceptación:** con POST que rechaza (409/500/red), no hay
  `toastSuccess` y sí `toastError` con `message` del backend o fallback;
  con `200`, el toast y el refetch ocurren **después** de la respuesta;
  `isPending` deshabilita el botón durante la mutación.
- **Prueba futura:** test Vitest de hook/página con `fetch` mockeado en 409,
  500 y rechazo de red; verificar ausencia de toast de éxito y presencia del
  error.
- **Riesgo:** bajo. Cambio acotado, patrón existente, sin efecto en servidor.
- **Decisiones pendientes:** ninguna de fondo; cumple FE-MUTATION/FE-UI.

### P2 — OCR: distinguir "falló" de "sin resultados" y permitir reintento

- **Problema concreto:** H-054 (+ H-055 como endurecimiento opcional del mismo
  ciclo de vida). Un proveedor caído marca la foto como procesada sin datos y
  la hace irreversible sin borrar la foto.
- **Compatibilidad:** requiere decisión sobre representación — opciones:
  (a) `ocr_processed_at` sólo en finalización real + nuevo `ocr_error`/estado;
  (b) mantener `ocr_processed_at` y agregar flag de fallo que habilite
  re-disparo; (c) `ocr_status` enum. Cualquier opción cambia el contrato de
  `ocr-status`/`trigger-ocr` (`ocr_processed_at !== null` hoy significa
  "terminal").
- **Archivos afectados:** `TicketOcrService.php` (no marcar processed ante
  `null`/excepción de proveedor), `OrderTicketController.php` (condición del
  `409` y/o guarda bajo lock para H-055), `usePhotoOcr.js`/`TicketSection.jsx`
  (mostrar "OCR falló — reintentar"), tests feature + vitest.
- **Criterio de aceptación:** proveedor no disponible → foto queda
  re-disparable y la UI muestra fallo recuperable; OCR exitoso sin EANs →
  estado "procesado" sin error; doble `trigger-ocr` concurrente no produce
  dos jobs (si se incluye H-055: chequeo bajo lock o marca "encolado" única).
- **Prueba futura:** feature test con proveedor simulado que devuelve
  `null`/lanza; test de dos triggers concurrentes; vitest del estado fallido.
- **Riesgo:** medio — toca semántica persistida y contrato frontend. Dos
  componentes separados: (a) **cambio de esquema** — un campo nullable nuevo
  (`ocr_error`, `ocr_status`, etc.) requiere migración aunque sea aditiva;
  (b) **tratamiento de filas históricas** — decidir qué hacer con fotos ya
  persistidas como "procesadas-fallidas" (`ocr_processed_at` + `ocr_data=null`),
  que no son distinguibles de "0 EANs" salvo por heurística sobre `ocr_log`.
  Ninguno está resuelto; (a) es requisito técnico, (b) es decisión de datos.
- **Decisiones pendientes:** D nueva para la representación del estado
  fallido; alcance (¿incluye H-055?); política para filas históricas.

### P3 — Sesión: no destruir la sesión por fallos transitorios de `/auth/me`

- **Problema concreto:** H-056. `refreshMe` no distingue dos clases de fallo:
  **con respuesta HTTP** (`5xx`: hay respuesta, sin acreditar su origen ni
  el estado del token) y **sin respuesta HTTP** (timeout, corte de red,
  DNS: no hay evidencia sobre el estado del token). Ambas destruyen la sesión
  y obligan a re-login aunque el token siga válido; el usuario no distingue
  "sesión vencida" de "backend caído".
- **Compatibilidad:** frontend; no crea persistencia offline (GAP-OFFLINE
  intacto: sin datos nuevos cacheados, sólo se conserva la sesión lógica).
- **Archivos afectados:** `src/auth/AuthContext.jsx` (`refreshMe`:
  distinguir `401`/`403` de otros fallos; opcionalmente un reintento corto),
  test en `src/auth/`.
- **Criterio de aceptación:** `/auth/me` `401` → `endSession` como hoy;
  `5xx` (con respuesta) y timeout/red (sin respuesta) → sesión conservada,
  `booting=false`, usuario ve estado degradado o reintento manual sin perder
  el token. La decisión de diseño debe tratar por separado ambos grupos: un
  `5xx` puede provenir de la aplicación o de un intermediario; no demuestra
  la validez ni la revocación del token. La ausencia de respuesta tampoco.
- **Prueba futura:** vitest con `fetch` mockeado en `500` (con respuesta),
  rechazo de red (sin respuesta) y `401`; verificar token conservado en los
  dos primeros casos y `endSession` sólo en `401`/`403`.
- **Riesgo:** bajo-medio — conservar el token ante un fallo técnico se
  justificaría por falta de evidencia de invalidación, sin publicar identidad
  ni datos privados hasta confirmar sesión. La propuesta debe distinguir
  `5xx` con respuesta de timeout/red sin respuesta. Un `5xx` puede proceder
  de un intermediario y no demuestra que el token siga válido ni que haya
  llegado a ejecutarse la autenticación. La semántica actual de `401` se
  conserva; el tratamiento de `403` requiere revisar su contrato específico.
- **Decisiones pendientes:** UX del estado degradado (¿mensaje global, banner
  o reintento automático?); confirmar que ninguna norma de sesión exige
  cierre ante fallo indeterminado.

### Evaluado y no propuesto (queda como observación)

- Validar respuestas no-2xx de `TelegramNotifier` y agregar reintento/outbox:
  impacto acotado (notificación best-effort declarada "silencio absoluto" por
  diseño), pero la pérdida hoy es invisible; requiere decisión sobre si la
  notificación es contractual.
- Mostrar `error_id` en la UI ante `5xx`: transversal y útil para soporte,
  pero exige decisión de UX/diseño (¿toast, ¿detalle, ¿copiar referencia?).
- Endpoint batch atómico para `resolveConflictAndSave` y/o clave de
  idempotencia para uploads de foto: cambios de contrato mayores; conviene
  tratarlos en un bloque de diseño, no como parche.

### Siguiente bloque recomendado

**P1 — implementada** en el bloque posterior del mismo día (H-053 resuelto en
`useOrderDetail`/`useOrderDetailPage` con `mutateAsync` + guardia de envío en
vuelo; tests de regresión en `src/hooks/orderDetailFinalize.test.jsx`).
Candidatos siguientes sin aprobar: **P2** (estado fallido de OCR; requiere D
nueva y migración) y **P3** (sesión resiliente). El riesgo de token de Telegram
en logs (Recorrido 4) queda como observación registrada, candidata a bloque
de endurecimiento si el usuario lo prioriza.

---

## Anexo — checks ejecutados en este bloque

| Check | Resultado |
|---|---|
| `node tools/contexto-proyecto.mjs` (+ `--ids`) | OK — apertura con normas seleccionadas |
| `git status` / `git log` / `git ls-remote origin codex/migration-preflight-plan` | OK — HEAD `04d442e` = remoto; `nul` (archivo vacío residual preexistente) eliminado para poder cerrar el gate de coherencia |
| `npx vitest run` (5 archivos seleccionados) | OK — 33/33 tests |
| Tests PHPUnit | **No ejecutados — no aplica por alcance** (diff documental, sin cambios backend); PHP tampoco está instalado en el entorno. Los tests citados se leyeron como evidencia de diseño; ejecución pendiente como limitación para bloques que toquen backend |
| `node --test tools/tests/coherencia.test.mjs` | OK — 11/11 tests |
| `node tools/verificar-coherencia.mjs --base 04d442e05b35f8fb3a9819e50e93d9c252e1c24e` | OK — coherencia mecánica sin errores |
| `git diff --check` | OK — sin errores de whitespace |
