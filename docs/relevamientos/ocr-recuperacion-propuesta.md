# Propuesta técnica — recuperación de OCR de tickets (H-054/H-055)

**Versión:** 1.2 · **Fecha:** 2026-12-11 · **SHA examinado:**
`6e2c126b973d2fcc84efb5edbbddc7929bf9b80e` (merge del PR #11; worktree
`ocr-recovery-design`, rama `codex/ocr-recovery-design`, sin commit).
v1.1 corrigió la revisión de Codex: elegibilidad unificada con el estado
efectivo y el tratamiento histórico (§3, §5, §7), especificación completa
de la recuperación de `ejecutando` stale con presupuesto durable (§6),
compatibilidad legado rehecha sin supuestos de despliegue (§8) y
simulador rehecho como modelo determinista por pasos (§Anexo).
v1.2 corrige una contradicción detectada por Codex: `processed_at`
informado es **terminal de sólo lectura** para todo el modelo nuevo —
ninguna escritura (terminal, release, `failed()`, barrido) puede sacar
la fila de `completado` efectivo (§3, §6, §8, regresión S18).

**Consolidación 2026-12-11:** v1.2 trasladada a `docs/ocr-recovery-integration`
sobre `214eedc4cc16cedc6ce42f62e2062715264037b2` (PR #18), sin implementar
ni publicar. La rama de origen se llama hoy `docs/ocr-recovery-design`; el
nombre del encabezado anterior identifica la entrega histórica. El recorrido
OCR examinado no cambió entre ambas bases. Registro original y simulador
conservados; ajustes de redacción/contrato documentados al final. Las
[decisiones concretas y recomendaciones](ocr-decisiones-propuestas.md)
están **pendientes de aprobación**; D1–D10 son etiquetas de esta propuesta,
no decisiones vigentes de DECISIONES.md.

**Alcance:** diseño y evidencia local. **No implementa** cambios de esquema,
comportamiento productivo, migraciones, backfills ni llamadas OCR reales.
Los experimentos citados son simulaciones aisladas con datos ficticios; la
lectura de código es la evidencia primaria. Continúa la propuesta **P2** de
[docs/relevamientos/manejo-fallos.md](manejo-fallos.md) (v1.1, sección D) y
los hallazgos **H-054**/**H-055** de `AUDITORIA.md`, que permanecen abiertos.

**Método:** lectura del recorrido completo real (trigger → dispatch → job →
proveedor → persistencia → `ocr-status` → UI/polling), decisiones D-017 a
D-034 pertinentes y una simulación Node determinista del modelo de estados
propuesto por pasos claim/proveedor/escritura (54/54 checks, sección
Anexo y `tools/ocr-state-sim/`). En el relevamiento original no había PHP;
los tests backend citados se leyeron, no se ejecutaron. Esta consolidación
es documental: tampoco ejecuta PHPUnit ni implementa esos tests.

**Normas aplicadas:** SEC-FILE, BE-ASYNC, BE-TX, BE-DATA, DO-RELEASE,
QA-RESILIENCE, FE-DATA, FE-MUTATION, BE-API, BE-ERR, QA-CONTRACT, SEC-AUTHZ,
DO-INFRA, FE-RESPONSIVE, SEC-SECRET, QA-DATA, QA-LEVELS, QA-STATIC,
DO-CI, QA-GATE. Decisiones consultadas: D-017, D-018, D-019, D-024, D-025,
D-026, D-027, D-030, D-031, D-034.

---

## 1. Mapa actual del recorrido OCR

| Etapa | Archivo / método | Comportamiento observado |
|---|---|---|
| Disparo manual | `POST /orders/{o}/tickets/{t}/photos/{p}/trigger-ocr` → `OrderTicketController::triggerOcr` (`app/Http/Controllers/Api/OrderTicketController.php:362-403`), ruta con `throttle:10,1` (`routes/api.php:94-95`) | `404` pertenencia ticket↔pedido↔foto; `409` si `ocr_processed_at !== null` **fuera de transacción y sin lock** (`:368-370`); transacción: `lockOrderForWrite` (FOR SHARE, `FinalizationService.php:284-299`) → escribe `ocr_log="[…] Escaneo encolado…"` con `saveQuietly` + activity log; `ProcessTicketOcr::dispatch($photo->id)` **después** del retorno de `DB::transaction` (`:400`); responde `200 {message:'OCR iniciado', photo}` |
| Consulta | `GET .../ocr-status` → `photoOcrStatus` (`:133-145`) | Devuelve `id`, `ocr_processed_at`, `ocr_log`, `ocr_eans_count` (calculado de `ocr_data['eans']`). Sin estado de fallo ni de "en curso" explícito |
| Job | `app/Jobs/ProcessTicketOcr.php` | `ShouldQueue`, `tries=2`, `backoff=[30]`, `timeout=110`; `handle` hace `OrderTicketPhoto::find` y llama `TicketOcrService::processPhoto` **sin reverificar estado ni intento**; `failed()` sólo loguea clase de excepción + `photo_id` (`:42-50`) |
| Servicio | `TicketOcrService::processPhoto` (`app/Services/TicketOcrService.php:30-163`) | Salida temprana si pedido finalizado (`:35-39`); resuelve imagen local o descarga de R2 a temporal (`:74-82`); cada línea de log se persiste vía `writePhotoWhileOrderOpen` (`:41-70`); **imagen faltante en disco → `ocr_processed_at=now()`** (`:88-101`); `extractEans` devuelve `null` ante proveedor no configurado, error cURL/HTTP o JSON inválido (`:354-468`, `:546+`); **`$result === null` también persiste `ocr_data=null` + `ocr_processed_at=now()`** y cierra con `"Listo."` (`:135-155`); retorna `bool` que el job ignora |
| Escritura condicionada | `writePhotoWhileOrderOpen` (`:183-203`) | Única vía de escritura: transacción → pedido `FOR SHARE` + relectura → foto `FOR UPDATE` → callback → `false` si pedido finalizado/foto inexistente. La llamada al proveedor **nunca** ocurre con transacción abierta (D-031) |
| Proveedores | `extractEans` → Azure (`:399-544`, cURL `CURLOPT_TIMEOUT=30`), PaddleOCR (proceso Python), Tesseract (CLI + variantes GD, `:245-352`) | `null` = fallo; array (posiblemente `eans:[]`) = éxito. La distinción existe en código pero **no se persiste** |
| Persistencia | `order_ticket_photos`: `ocr_data` json nullable, `ocr_processed_at` timestamp nullable (migración `2026_04_29_185753`), `ocr_log` text nullable (`2026_05_04_123233`); casts en `OrderTicketPhoto.php:27-33` | `ocr_processed_at !== null` significa hoy "terminal" (éxito **o** fallo de proveedor indistinguibles) |
| Consumidores del estado | `photoOcrStatus`, `photoHighlights` (`:153-313`, exige `ocr_data`), `PublicOrderController.php:126-145` (vista pública filtra `ocr_processed_at !== null`), `ArchiveOldData`/`Admin/StorageController` (inventario de sólo lectura, D-028) | La vista pública sólo muestra fotos "procesadas"; las fallidas-en-proveedor aparecen como procesadas con 0 highlights |
| UI/polling | `pallet-frontend/src/hooks/usePhotoOcr.js` + `src/features/tickets/TicketSection.jsx` | `confirmScan` sin guarda de "en curso" (`usePhotoOcr.js:40-54`); polling `ocr-status` cada 2 s, corte a 5 min o 5 errores (D-024); `OcrBadge` (`TicketSection.jsx:18-38`): `ocr_processed_at`→"✓ Escaneado", `ocr_log`→"Procesando…", si no→"Sin escanear"; `isUnscanned = !processed_at && !ocr_log` (`:253`) decide el botón "Escanear"; `scannedCount` cuenta `ocr_processed_at` (`:196-197`); `OcrTerminal` muestra `done`+`eansCount` (`:42-101`); texto "Una vez escaneada, una foto no puede volver a escanearse" (`:474`, `:779`) |
| Otros productores de fotos | `storePhoto` web (`:70-129`, sin OCR automático), `PhotoUploadService::toTicket` (bot Telegram, `app/Services/PhotoUploadService.php:167-209`) | Ambos crean `OrderTicketPhoto` sin campos OCR; elegibles a trigger manual. **Ningún otro punto despacha `ProcessTicketOcr`** (grep verificado) |
| Operación cola | `config/queue.php:38-46` (`retry_after=150`), `supervisord.conf:18-27` (worker `--timeout=120 --tries=2 --max-jobs=50`, programa `file-cleanup` cada 600 s) | Coherente con D-019: `job timeout 110 < worker 120 < retry_after 150`. No existe barrido de OCR |

**Cadena de fallo actual (confirmada por lectura):**

- **H-054:** proveedor cae / no configurado / imagen ausente → `processPhoto`
  persiste `ocr_processed_at` + `ocr_data=null` + log "Listo." → `trigger-ocr`
  responde `409` permanente → UI muestra "✓ Escaneado" + "Sin coincidencias",
  indistinguible de "0 EANs". Recuperación real: borrar y resubir la foto.
- **H-055:** dos `trigger-ocr` concurrentes pasan el chequeo sin lock → dos
  jobs → doble costo de proveedor + última-escritura-gana en `ocr_log`/
  `ocr_data`. Sin idempotencia en ningún punto.
- **Secundarios:** `ocr_log` incluye ruta absoluta del servidor
  (`TicketOcrService.php:85`) y extracto de error HTTP del proveedor
  (`:458`), visibles en UI; si `ProcessTicketOcr::dispatch` falla tras el
  commit, la foto queda con `ocr_log` "encolado" sin job y **sin botón de
  reintento** (`isUnscanned=false`) — estado "Procesando…" eterno;
  excepción no controlada en el job deja la foto re-disparable pero sin
  estado "fallido" visible.

---

## 2. Representaciones posibles del estado OCR

| Opción | Descripción | A favor | En contra |
|---|---|---|---|
| **A. Flag de error incremental** | Mantener `ocr_processed_at` como "terminal" (éxito o fallo) y agregar `ocr_error`/`ocr_failed_at` nullable | Migración mínima; `processed_at` sigue significando "terminal" para polling y consumidores actuales | No distingue `encolado`/`ejecutando`/`pendiente` — H-055 sigue sin estado "en curso" durable; la semántica "processed_at = falló también" queda ambigua para futuros consumidores |
| **B. `ocr_status` enum + `ocr_attempt_id`** (recomendada) | Columna `ocr_status` string nullable (`pendiente`/`encolado`/`ejecutando`/`completado`/`fallido`), `ocr_attempt_id` uuid nullable por intento/generación, `ocr_error` text nullable saneado y `ocr_recovery_count` entero (presupuesto durable del barrido). `ocr_processed_at` pasa a significar **sólo finalización exitosa** | Máquina de estados explícita y auditable; `attempt_id` habilita guarda anti-intentos-viejos (sección 6); `fallido` recuperable por contrato; aditivo y compatible (sección 8); alineado con BE-ASYNC ("estado fallido" explícito) | Toca semántica de `ocr_processed_at` (deja de marcar fallos); requiere decisión D nueva y coordinación frontend |
| **C. `ocr_processed_at` sólo en éxito real, sin columna de estado** | No marcar processed ante `null`; re-disparo libre | Cero esquema | Vuelve indistinguible "encolado" de "pendiente" (ambos `processed_at=null`, sólo difieren en `ocr_log` texto); no resuelve H-055 nijobs duplicados; fragilidad por parseo de log |
| **D. Tabla `ocr_runs` separada** | Una fila por intento con estado propio | Auditoría completa por intento | Sobredimensionado: un intento activo por foto, sin valor de negocio adicional hoy; duplica locks y complejidad de join para un único consumidor |

**Recomendación: opción B.** Es la única que da un punto de exclusión durable
para H-055, distingue los cinco estados persistidos, soporta el intento-vigente
contra jobs zombies y mantiene `ocr_processed_at` con semántica honesta
("finalizó bien"). El costo es una migración aditiva de cuatro columnas
(§7). Las opciones A y C se
descartan porque no cierran H-055 o dejan la ambigüedad "encolado vs
pendiente"; D se descarta por sobre-ingeniería para un solo intento activo.

---

## 3. Máquina de estados propuesta

Estados persistidos en `order_ticket_photos`: `ocr_status` (string nullable),
`ocr_attempt_id` (uuid nullable, intento vigente), `ocr_error` (texto nullable,
código saneado), `ocr_recovery_count` (entero, presupuesto durable de
recuperaciones automáticas — §6) y `ocr_processed_at` (timestamp nullable,
**sólo** finalización exitosa).

### Estado efectivo — regla única

Toda decisión (trigger, claim del job, escritura terminal, barrido y
`ocr-status`) usa la misma derivación, sin excepciones:

```
efectivo = 'completado'   si ocr_processed_at IS NOT NULL
efectivo = ocr_status     si no y ocr_status IS NOT NULL
efectivo = 'pendiente'    en cualquier otro caso
```

`processed_at` informado implica `completado` **siempre**: el código viejo
sólo lo escribía al finalizar (aunque el proveedor hubiera fallado — H-054)
y el nuevo sólo lo escribe en la transición a `completado` (y lo limpia al
entrar en `fallido`). Consecuencias:

- Las filas históricas completadas —incluidas las ambiguas
  `processed_at` + `ocr_data=null`— se leen como `completado` sin backfill
  ni inferencia (§7).
- Una escritura tardía del código viejo durante la ventana de mezcla
  (§8) también produce un estado terminal coherente.

### Elegibilidad de un intento nuevo — predicado único

```
ocr_processed_at IS NULL
AND (ocr_status IS NULL OR ocr_status IN ('pendiente','fallido'))
```

Equivale exactamente a "estado efectivo ∈ {`pendiente`,`fallido`}". El predicado de elegibilidad gobierna los intentos manuales del trigger
(§5). El barrido selecciona otros estados (`encolado`/`ejecutando`, §6);
ambos comparten la guarda terminal `ocr_processed_at IS NULL`.
`ocr_status NULL` ya cubre `pendiente`: no requiere backfill ni default.

### Estados y significado

| Estado | Significado | `ocr_processed_at` | `ocr_data` | Re-disparable |
|---|---|---|---|---|
| `pendiente` (`NULL` o explícito) | Foto nunca disparada (o legacy sin señal) | `null` | `null` | Sí (única vía de entrada) |
| `encolado` | Trigger confirmado; job despachado o por despachar | `null` | `null` | No (idempotente, §4) |
| `ejecutando` | Job reclamó el intento; proveedor en curso | `null` | `null` | No (idempotente) |
| `completado` | Proveedor respondió; `ocr_data` persistido (con o sin EANs) | `timestamp` | array (posiblemente `eans:[]`) | **No** — terminal, igual que hoy |
| `fallido` | Intento agotado, fallo recuperable o presupuesto de recuperación agotado | `null` (limpiado) | `null` | **Sí** — nuevo `attempt_id`, `recovery_count` a 0 |

"Exitoso sin EANs" y "exitoso con datos" **no son estados separados**: son el
mismo `completado` distinguido por `ocr_eans_count` (`0` vs `>0`). Separarlos
no aporta: ambos son terminales, no re-disparables y consumen el mismo
contrato. La UI ya distingue visualmente por conteo.

### Tabla de transiciones

| Desde (efectivo) | Evento | Condición | Hacia | Efectos |
|---|---|---|---|---|
| `pendiente`/`fallido` | `POST trigger-ocr` | pedido no `done`; `UPDATE` condicional afecta 1 fila (predicado de elegibilidad, §3) | `encolado` (+`attempt_id` nuevo, `recovery_count`=0, `ocr_error`=NULL) | `ocr_log` append "Escaneo encolado"; activity log; dispatch post-commit del job con `attempt_id` |
| `encolado`/`ejecutando` | `POST trigger-ocr` | — | sin cambio de estado | Respuesta idempotente 200; **no** nuevo job ni `attempt_id` |
| `completado` (incl. legacy con `processed_at`) | `POST trigger-ocr` | — | sin cambio | `409` "ya fue escaneada" (contrato actual preservado) |
| cualquier abierto | pedido pasa a `done` | finalize/reopen confirman | sin cambio de `ocr_status` | Escrituras de negocio descartadas por `writePhotoWhileOrderOpen` (D-031); ver riesgo residual §10 |
| `encolado` | job `handle` | claim `UPDATE … WHERE attempt_id=? AND ocr_status='encolado' AND ocr_processed_at IS NULL` afecta 1 | `ejecutando` | Sólo un ejecutor por intento; duplicados no-op |
| `ejecutando` | proveedor OK (`eans` o `[]`) | attempt vigente **y** `processed_at IS NULL` dentro del lock de escritura | `completado` | `ocr_data`, `ocr_processed_at`, `ocr_log` final "Listo." |
| `ejecutando` | proveedor `null`/fallo recuperable | attempt vigente **y** `processed_at IS NULL` | `fallido` | `ocr_error` saneado (código/clase, no mensaje crudo); `ocr_processed_at`=NULL; `ocr_log` registra causa sin datos del proveedor |
| `ejecutando` | excepción no controlada (intento < `tries`) | attempt vigente **y** `processed_at IS NULL` | `encolado` | Catch del job devuelve a `encolado`; la cola reintenta con backoff (mismo `attempt_id`) |
| `ejecutando`/`encolado` | `failed()` del job (intentos agotados) | attempt vigente **y** `processed_at IS NULL` | `fallido` | `ocr_error` = clase de excepción |
| `encolado` stale (`updated_at` > umbral) | barrido `ocr:recover-stale` | `recovery_count` < `MAX_RECOVERIES` | `encolado` (mismo `attempt_id`) | `UPDATE` atómico refresca `updated_at` y `recovery_count`+1; re-dispatch del mismo intento — no puede haber ejecutor (el claim es la única vía a `ejecutando`) |
| `ejecutando` stale (`updated_at` > umbral) | barrido `ocr:recover-stale` | `recovery_count` < `MAX_RECOVERIES` | `encolado` + **`attempt_id` nuevo** + `recovery_count`+1 | `UPDATE` atómico único (estado+intento+contador); re-dispatch con el intento nuevo — el ejecutor viejo, si sigue vivo, queda invalidado por la guarda de intento (§6) |
| `encolado`/`ejecutando` stale | barrido, `recovery_count` ≥ `MAX_RECOVERIES` | — | `fallido` (`ocr_error='recovery_exhausted'`) | `UPDATE` condicional; requiere re-disparo manual |
| `encolado`/`ejecutando` | `queue:retry` de job viejo tras nuevo intento | `attempt_id` ya no coincide | sin cambio | Claim/guardias rechazan: no-op (§6) |
| `encolado`/`ejecutando` | foto o ticket eliminado | `destroyPhoto`/`destroy` confirman | fila inexistente | Job posterior `find` → `null` → no-op con log (ya implementado) |

**Invariantes de la máquina:**

1. `ocr_processed_at` se escribe **sólo** en la transición a `completado`;
   cualquier transición a `fallido` lo deja en `NULL`.
2. **`ocr_processed_at IS NOT NULL` es terminal de sólo lectura para el
   modelo nuevo**: una vez informado —por el código nuevo o por un
   worker viejo durante la ventana de mezcla— ninguna escritura del
   modelo nuevo puede mover la fila fuera del `completado` efectivo. Por
   eso **toda** escritura del modelo nuevo (claim, escritura terminal,
   release a `encolado`, `failed()`, transiciones del barrido) incluye
   `ocr_processed_at IS NULL` en su condición. El primer resultado
   terminal gana; un intento que pierde esa carrera se descarta entero —
   su resultado, éxito o fallo, nunca se persiste (regresión S18, §8).
3. Todo cambio de `ocr_status`/`ocr_attempt_id`/`ocr_recovery_count`
   ocurre dentro de una transacción o `UPDATE` condicional atómico,
   nunca suelto.
4. La escritura de resultados (`ocr_data`, `ocr_log` final,
   `ocr_processed_at`, `ocr_status`) exige `attempt_id` vigente,
   `ocr_status='ejecutando'` **y** `ocr_processed_at IS NULL` dentro del
   lock `FOR UPDATE` de `writePhotoWhileOrderOpen`.
5. `ocr_attempt_id` identifica una **generación de ejecución**, no sólo
   una intención: la recuperación de un `ejecutando` stale mintea un
   `attempt_id` nuevo precisamente para que un ejecutor viejo todavía
   vivo no pueda escribir.
6. `fallido` nunca es terminal para el usuario: siempre existe
   `trigger-ocr` como reintento manual (reinicia `recovery_count`); no
   hay auto-reintento del estado `fallido` (costo de proveedor, §10).
7. Tres contadores distintos, no confundir: reintentos de cola
   (`tries=2`, acotados por el job, mismo `attempt_id`), intentos
   manuales (`trigger-ocr`, ilimitados salvo throttle) y recuperaciones
   automáticas del barrido (`ocr_recovery_count`, con tope).

---

## 4. Contrato HTTP propuesto

La forma agrega campos, pero el comportamiento cambia deliberadamente:
los fallos nuevos dejan de fijar `ocr_processed_at` y el duplicado en
curso pasa a ser idempotente según D2. El rollout requiere coordinación
de productor/consumidor y tests de compatibilidad (§8); agregar campos
no demuestra compatibilidad semántica. Las filas históricas conservan
su interpretación anterior, incluso cuando su éxito no sea acreditable.

### `GET .../photos/{photo}/ocr-status` — consulta (polling)

```json
{
  "id": 123,
  "ocr_status": "ejecutando",        // NUEVO: estado efectivo; nunca null en la respuesta nueva
  "ocr_attempt_id": "<uuid>",       // NUEVO propuesto: generación vigente, no contador de reintentos
  "ocr_error": null,                 // NUEVO: código saneado cuando fallido (p.ej. "provider_unavailable")
  "ocr_processed_at": null,
  "ocr_log": "[19:03:11] …",
  "ocr_eans_count": 0
}
```

- `ocr_status` expone el **estado efectivo** de §3 (regla única:
  `processed_at` ⇒ `completado`; si no, `ocr_status ?? 'pendiente'`), así
  las filas legadas —incluidas las ambiguas— se reportan como `completado`
  sin backfill. Los campos nuevos son aditivos: clientes viejos los
  ignoran. `ocr_recovery_count` puede exponerse opcionalmente para
  observabilidad; no es necesario para el contrato.
- El frontend nuevo deja de sondear sólo por `ocr_processed_at`: termina
  cuando `ocr_status ∈ {completado, fallido}`.

### `POST .../photos/{photo}/trigger-ocr` — disparo y reintento

| Caso | Status | Cuerpo propuesto |
|---|---|---|
| Acepta intento nuevo (desde `pendiente` o `fallido`) | `200` | `{ "message": "OCR iniciado", "photo": {…}, "ocr_status": "encolado" }` |
| Ya hay intento en curso (`encolado`/`ejecutando`) — duplicado | `200` | `{ "message": "OCR ya en curso", "photo": {…}, "ocr_status": "encolado", "already_queued": true }` — **idempotente** |
| `completado` | `409` | `{ "message": "Esta foto ya fue escaneada anteriormente.", "ocr_status": "completado" }` |
| Pedido `done` | `409` | sin cambios (D-031) |
| Pertenencia inválida | `404` | sin cambios |
| Rate limit | `429` | sin cambios (`throttle:10,1`) |

**Decisión de contrato a aprobar:** para el duplicado en curso se propone
`200` idempotente (la intención del usuario —"que el escaneo esté
corriendo"— ya está satisfecha) en lugar de `409`. Alternativa: `409` con
`ocr_status` en el cuerpo para que el cliente distinga "en curso" de
"conflicto real". La opción `200` evita que un doble clic o un reintento
tras timeout muestren error espurio (FE-MUTATION: reconciliar con la
autoridad del servidor). Ambas son compatibles con D-025 si se registra la
excepción: el `409` queda reservado a estados terminales/autoridad.

**Reintento:** no se crea endpoint nuevo; `trigger-ocr` sobre `fallido`
es el reintento (nuevo `attempt_id`). Un `POST .../retry-ocr` separado se
evalúa y se descarta: duplicaría la ruta, el throttle y la lógica de locks
sin ganancia semántica.

### Compatibilidad de la forma

- `photo` en la respuesta del `200` puede seguir siendo el modelo fresco;
  `ocr_status`/`ocr_error` viajan también en `ocr-status`, por lo que no es
  obligatorio anidarlos en `photo` (pero es aditivo permitido).
- `ocr_eans_count` se mantiene calculado de `ocr_data` (0 cuando
  `fallido`/`pendiente`).

---

## 5. Resolución de H-055 bajo concurrencia PostgreSQL

**Punto de exclusión:** la fila `order_ticket_photos`, dentro de una única
transacción, con este orden (consistente con D-020/D-031: `orders` antes que
sus descendientes):

1. `lockOrderForWrite($order->id)` → `FOR SHARE` (inalterado; serializa
   contra finalize/reopen y rechaza pedido `done`).
2. **UPDATE condicional atómico** (el punto de exclusión real) — el
   predicado es exactamente la elegibilidad única de §3, por lo que una
   fila histórica con `ocr_processed_at` informado **nunca** es elegible
   (se lee `completado` y responde `409`, igual que §7 promete):

   ```sql
   UPDATE order_ticket_photos
      SET ocr_status = 'encolado',
          ocr_attempt_id = :uuid,
          ocr_error = NULL,
          ocr_recovery_count = 0,
          updated_at = now()
    WHERE id = :photoId
      AND ticket_id = :ticketId
      AND ocr_processed_at IS NULL
      AND (ocr_status IS NULL OR ocr_status IN ('pendiente','fallido'))
   ```

   `rowCount = 1` → este request es dueño del intento. `rowCount = 0` →
   releer la fila (ya sin lock necesario para decidir la respuesta, o con
   `FOR UPDATE` breve si se quiere estado consistente) y aplicar la regla
   de estado efectivo de §3: foto inexistente → `404`; efectivo
   `completado` (incluye toda fila con `ocr_processed_at`, histórica o
   mixta) → `409`; efectivo `encolado`/`ejecutando` → `200` idempotente.
   No suponer que un estado leído después describe el instante del UPDATE:
   otro ejecutor puede transicionar entre ambas consultas. La implementación
   debe clasificar bajo lectura consistente/lock, definir una resolución
   acotada si el estado volvió a ser elegible y probar esta carrera en
   PostgreSQL; no devolver un éxito con un job que no existe. Es una
   condición de aceptación técnica, no una carrera probada por el simulador.

   El `UPDATE` toma el lock de fila de PostgreSQL de forma atómica: dos
   requests concurrentes serializan en la fila — el segundo espera al
   commit del primero y su `WHERE` ya no matchea (`ocr_status='encolado'`).
   No hay ventana check-then-act como la actual (`:368-370`).

   *Alternativa evaluada:* `SELECT … FOR UPDATE` + chequeo en PHP +
   `UPDATE`. Equivalente en serialización pero más verboso y depende de que
   ningún camino futuro escriba la fila sin el lock; el `UPDATE` condicional protege la transición que contiene. Sigue siendo
   necesario que todos los escritores respeten las guardas de intento,
   estado, terminal y pedido; no sustituye esa disciplina global. Se recomienda el `UPDATE` condicional.

3. `ocr_log` append + activity log (dentro de la misma transacción).
4. Commit → **dispatch después del commit**: registrar
   `DB::afterCommit(fn () => ProcessTicketOcr::dispatch($photo->id, $attemptId))`
   dentro de la transacción — mismo patrón que
   `StorageCleanupService::scheduleDeletion` (`StorageCleanupService.php:60-71`).
   Envuelto en `try/catch`: si el enqueue falla, log warning con
   `attempt_id`/`photo_id` (sólo clases, SEC-LOG) y el estado queda
   `encolado` para el barrido de §6/§10.

**Si falla el encolado** (excepción del `dispatch`/`afterCommit`, cola
caída, crash entre commit y enqueue):

- La fila queda `encolado` con `attempt_id` y `updated_at` del trigger —
  estado durable y visible en `ocr-status` (el polling muestra "en curso"
  hasta el umbral del frontend, D-024).
- Recuperación: (a) el comando supervisado `ocr:recover-stale` detecta
  `encolado` con `updated_at` > umbral y re-despacha el job con el
  **mismo** `attempt_id` (no puede haber ejecutor: el claim es la única
  vía a `ejecutando`); el caso `ejecutando` stale se recupera con un
  `attempt_id` **nuevo** — detalle completo en §6; (b) un `trigger-ocr`
  posterior recibe `200` idempotente — **no** re-despacha (la respuesta
  idempotente no tiene efectos laterales; la recuperación es del barrido,
  decisión §10).
- Nada queda en `failed_jobs` ni requiere intervención manual para el
  caso común; el `409` de "ya escaneada" no aplica porque `completado`
  nunca se alcanzó.

**Prueba de la exclusión:** dos `POST trigger-ocr` en paralelo sobre la
misma foto deben producir exactamente un `attempt_id`, un job encolado
(una fila en `jobs` o un `Queue::assertPushed` equivalente) y respuestas
`200`+`200`-idempotente (o `200`+`409` si se aprueba la alternativa).
Verificable con `tests/Integration/Postgres` + `RunsConcurrentRequests`
(compuerta determinista, `tests/Integration/Postgres/Concerns/`).

---

## 6. Jobs duplicados, atrasados, reintentos, proceso muerto y recuperación stale

Componentes: `attempt_id` (uuid por **generación de ejecución**), claim
condicional en el job, escritura terminal guardada por intento,
`ocr_recovery_count` (presupuesto durable) y barrido `ocr:recover-stale`.
El modelo determinista del Anexo verifica la lógica por pasos
claim/proveedor/escritura: **54/54 checks** — no prueba locks PostgreSQL,
concurrencia real ni exactly-once en el proveedor.

| Escenario | Comportamiento propuesto |
|---|---|
| Doble dispatch del **mismo** `attempt_id` (bug, retry manual de `jobs`, dos workers) | Claim `UPDATE … SET ocr_status='ejecutando' WHERE id=? AND ocr_attempt_id=? AND ocr_status='encolado' AND ocr_processed_at IS NULL` afecta 1 fila sólo para el primero; el segundo ve `rowCount=0` → no-op con log. **Una llamada al proveedor por claim** |
| Doble `trigger-ocr` (H-055) | Serializados por el `UPDATE` condicional de §5: segundo no crea intento ni job |
| Reintento del worker (`tries=2`, backoff 30 s) | El job captura excepción, devuelve `ocr_status` a `encolado` (mismo `attempt_id`) y relanza → la cola reintenta → el siguiente `handle` reclama de nuevo. Coste: hasta 2 llamadas al proveedor — **ya es el comportamiento vigente** (D-019), no se empeora |
| `failed()` (intentos agotados) | Marca `fallido` + `ocr_error`=clase (sólo si el `attempt_id` sigue vigente). La foto queda re-disparable por `trigger-ocr` |
| Job atrasado/zombie de un intento **superado** (usuario re-disparó tras `fallido`, o `queue:retry` de `failed_jobs` viejo) | `attempt_id` del job ≠ `ocr_attempt_id` actual → claim `rowCount=0` → no-op **antes** de llamar al proveedor; aunque llegara a escribir, la escritura terminal exige intento vigente **y** `ejecutando` dentro del lock → descartada. **Un intento viejo nunca sobrescribe uno nuevo** |
| Proceso muerto a mitad de ejecución (kill, deploy, OOM) | `ocr_status` queda `encolado`/`ejecutando` con `updated_at` congelado → recuperación por barrido (abajo) |
| Dispatch perdido (fallo post-commit) | `encolado` huérfano → mismo barrido |
| Foto/ticket borrado con job encolado | `find` → `null` → no-op con `Log::warning` (ya implementado, `ProcessTicketOcr.php:33-36`) |
| Pedido finalizado durante el OCR | `processPhoto` retorna `false` temprano (`TicketOcrService.php:35-39`); las escrituras de log/resultado se descartan por `writePhotoWhileOrderOpen`. **Borde:** el estado `ocr_status` también queda sin transicionar (toda escritura de la foto pasa por el mismo guard de D-031) → la fila puede quedar `encolado`/`ejecutando` en un pedido `done`. El barrido excluye pedidos `done`; decisión §10-D6 |

### `processed_at` informado = terminal de sólo lectura

Regla única (§3): **toda** escritura del modelo nuevo exige
`ocr_processed_at IS NULL` en su condición — claim, escritura terminal
(`completado` y `fallido`), release a `encolado` por excepción, `failed()`
y las transiciones del barrido. Consecuencia: si un worker viejo informa
`processed_at` mientras un intento nuevo está en vuelo, **todas** las
escrituras posteriores del intento nuevo se descartan — no sólo las de
fallo. El resultado del código viejo se conserva íntegro y la fila queda
`completado` efectivo de forma permanente (la columna `ocr_status` puede
quedar en `encolado`/`ejecutando` como residuo cosmético que ninguna
lectura expone, porque `ocr-status` devuelve el estado efectivo). No hay
"convergencia" que corregir: un `fallido` nuevo **nunca** equivale a
conservar el resultado anterior porque nunca llega a escribirse. La única
ventana que el modelo nuevo no puede cerrar es un worker viejo que
escribe **después** de que el intento nuevo ya completó — eso sí pisa
`ocr_data`/`ocr_processed_at`, y sólo se mitiga con el procedimiento de
despliegue (§8, D9). Regresión: S18 del Anexo.

### Recuperación de `encolado`/`ejecutando` stale — especificación

El barrido es el comando `ocr:recover-stale` (runner único — lock de
comando o `withoutOverlapping`; la atomicidad real la dan los `UPDATE`
condicionales, no el orden de lectura). Umbral `T_STALE` ≥ peor caso de
un intento: `timeout 110` + `backoff 30` + `timeout 110` ≈ 250 s + holgura
de cola → **propuesta 360 s** (decisión §10-D4). Detección: `updated_at`
> `T_STALE` sobre filas con `ocr_status IN ('encolado','ejecutando')` **y**
`ocr_processed_at IS NULL` (filas legadas `NULL` no son rastreables por
`attempt_id` y quedan fuera; ver §8).

**`encolado` stale** (dispatch perdido, worker nunca tomó el job, job
borrado de `jobs`):

```sql
UPDATE order_ticket_photos
   SET updated_at = now(),
       ocr_recovery_count = ocr_recovery_count + 1
 WHERE id = ? AND ocr_status = 'encolado'
   AND ocr_attempt_id = :current
   AND ocr_processed_at IS NULL
   AND updated_at < now() - interval '360 seconds'
```

`rowCount=1` → re-dispatch del job con el **mismo** `attempt_id`. Es
seguro reutilizarlo: el claim es la única transición a `ejecutando`, así
que `encolado` garantiza que **ningún ejecutor existe** — no hay
ejecuciones solapadas que distinguir. Si el job original sigue en
`jobs` (sólo atrasado), habrá dos filas de job con el mismo attempt: el
claim las serializa y la segunda es no-op.

**`ejecutando` stale** (ejecutor posiblemente vivo: worker colgado más
allá del timeout, proceso partido, `queue:retry` tardío):

```sql
UPDATE order_ticket_photos
   SET ocr_status = 'encolado',
       ocr_attempt_id = :new_uuid,
       ocr_recovery_count = ocr_recovery_count + 1,
       updated_at = now()
 WHERE id = ? AND ocr_status = 'ejecutando'
   AND ocr_attempt_id = :current
   AND ocr_processed_at IS NULL
   AND updated_at < now() - interval '360 seconds'
```

`rowCount=1` → dispatch con el **`attempt_id` nuevo**. La razón de mintear
un intento nuevo en lugar de reusar el actual: el `attempt_id` debe
distinguir *generaciones de ejecución*, no sólo intenciones. Con el mismo
`attempt_id`, un ejecutor viejo todavía vivo pasaría la guarda de intento
en su escritura terminal y podría pisar el resultado del nuevo; con
`attempt_id` nuevo, su escritura se descarta (`rowCount=0` en la guarda)
aunque haya llegado tarde. Coste aceptado y acotado: si el ejecutor viejo
estaba realmente vivo, su llamada al proveedor se desperdicia — una
llamada extra por recuperación, nunca escrituras corruptas. Si el
`UPDATE` afecta 0 filas (el ejecutor terminó entre la lectura y el
`UPDATE`), no hay dispatch.

**Presupuesto durable de recuperación** — `ocr_recovery_count` (columna de
la migración §7, `default 0`, sin backfill):

| Tipo de repetición | Dónde vive | ¿Cuenta en `recovery_count`? |
|---|---|---|
| Reintentos de cola del job (`tries=2`, backoff) | config del job, fila `jobs` | **No** — acotados por `tries`, mismo `attempt_id` |
| Recuperaciones automáticas del barrido | `ocr_recovery_count` en la foto | **Sí** — +1 por cada re-dispatch/`regenerate` |
| Reintentos manuales (`trigger-ocr` sobre `fallido`) | throttle `10,1` vigente | **No** — cada uno es un intento nuevo que **reinicia** `recovery_count` a 0 |

Regla: si `recovery_count >= MAX_RECOVERIES` (propuesta **3**, decisión
§10-D4) el barrido no recupera sino que transiciona a `fallido` con
`ocr_error='recovery_exhausted'` — una foto cuyas recuperaciones
automáticas no logran completarla queda visible como fallida y espera
intervención manual, en lugar de reintentar para siempre. El contador se reinicia sólo en cada `trigger-ocr` manual aceptado;
una regeneración automática de `attempt_id` conserva el contador y suma
uno. El presupuesto es por intención manual, no por UUID ni de por vida.

### Jobs legados (payload sin `attempt_id`, encolados antes del cambio)

Un worker **nuevo** que procese un job encolado por código viejo recibe
`attemptId=null`. En vez de ejecutarlo sin guardas (como haría un worker
viejo), la ruta legada propuesta exige una condición adicional dentro de
`writePhotoWhileOrderOpen`: **sólo escribe si `ocr_status IS NULL` Y
`ocr_processed_at IS NULL`** — es decir, si la fila sigue virgen para
tanto el modelo nuevo como el viejo. Si el trigger nuevo ya reclamó la
foto (`encolado`/`ejecutando`/…) o cualquier código ya informó
`processed_at`, el job legado no-op antes de escribir. Así un payload
viejo nunca puede pisar un estado nuevo ni una fila terminal. Detalle y
escenarios: §8 y Anexo (S6/S7).

**`ocr_error`:** código corto y saneado (`provider_not_configured`,
`provider_unavailable`, `image_missing`, `job_exhausted`,
`attempt_superseded`, `recovery_exhausted`), nunca mensaje crudo del
proveedor ni path — complementa el saneamiento ya vigente en `failed()` y
SEC-LOG.

---

## 7. Migración aditiva vs. filas históricas ambiguas

**Migración (aditiva, una sola):**

```php
Schema::table('order_ticket_photos', function (Blueprint $table) {
    $table->string('ocr_status', 20)->nullable()->after('ocr_log');
    $table->uuid('ocr_attempt_id')->nullable()->after('ocr_status');
    $table->text('ocr_error')->nullable()->after('ocr_attempt_id');
    $table->unsignedSmallInteger('ocr_recovery_count')->default(0)
          ->after('ocr_error');
});
```

- `ocr_status`/`ocr_attempt_id`/`ocr_error` nullable sin default;
  `ocr_recovery_count` con `default 0` — en PostgreSQL ≥11 agregar una
  columna con default constante permite evitar actualizar cada fila al
  ejecutar ALTER TABLE. No implica ausencia de locks ni acredita duración
  en esta base. Validar DDL emitido por Laravel y recuperación en
  PostgreSQL/SQLite; el default no requiere UPDATE de negocio explícito.
- Sin índice requerido (las consultas son por PK de foto; un índice
  parcial sobre `ocr_status` sólo se justifica si el barrido crece —
  medir antes, BE-DATA).
- `down()` elimina las cuatro columnas: funcional.
- **Sin backfill de negocio, sin `UPDATE` de datos, sin inferencia.** Se
  agregan columnas/defaults; no se reclasifican ni borran datos existentes.

**Filas históricas — tratamiento en lectura, no en datos:**

| Firma histórica | Estado efectivo (§3) | `trigger-ocr` | Acción sobre la fila |
|---|---|---|---|
| `ocr_processed_at NOT NULL` (con o sin `ocr_data`) | `completado` | `409` | **Ninguna.** Incluye las ambiguas "falló-en-proveedor" (`processed_at` + `ocr_data=null`): no son distinguibles de "0 EANs" salvo heurística sobre `ocr_log`, y **no se infiere `fallido` automáticamente**. La elegibilidad de §5 (`processed_at IS NULL` obligatorio) garantiza que nunca reciban un intento nuevo |
| `ocr_processed_at NULL`, `ocr_log` con "encolado" | `pendiente` | `200` (nuevo intento) | Ninguna; si era un encolado real quedó así por crash pre-cambio y el usuario puede re-disparar |
| Todo `NULL` | `pendiente` | `200` (nuevo intento) | Ninguna |

- La derivación vive en el modelo/recurso (`ocr_status` efectivo = regla
  única de §3), no en la base: una fila legacy nunca se "migra" a un
  estado que el sistema no observó. El predicado de elegibilidad del
  trigger y el del barrido no son el mismo: comparten la guarda terminal
  `processed_at IS NULL`, y el barrido sólo recupera estados activos.
  S3/S4 modelan la interpretación histórica, no prueban SQL real.
- **Inventario de sólo lectura (opcional, decisión §10):** un comando tipo
  `ocr:inventory-legacy` que cuente candidatos ambiguos
  (`processed_at NOT NULL AND ocr_data IS NULL`), sólo conteos e IDs, sin
  extractos crudos de `ocr_log` — mismo alcance de inventario que `pallet:archive`
  post-D-028. Nunca propone `UPDATE`; cualquier corrección de una fila
  histórica sería una acción manual y auditada posterior, con política
  propia (posiblemente `GAP-RETENTION` si implicara purga — no es el caso).
- Consecuencia aceptada: una foto históricamente "procesada-fallida"
  seguirá viéndose como `completado` con 0 EANs y **no será re-disparable**
  por `trigger-ocr` (responde `409`, igual que hoy). El usuario que la
  necesite puede borrar y resubir la foto (vía actual) o, si se aprueba,
  un re-disparo administrativo explícito — **no** automático.

---

## 8. Compatibilidad de despliegue, workers antiguos y rollback

Esta sección separa tres planos que no deben confundirse: **(a)
compatibilidad de esquema**, **(b) seguridad del procesamiento** y **(c)
costo de llamadas externas**. La evidencia disponible es el código
leído; la topología real del despliegue (¿web y worker comparten
contenedor/ciclo de vida? ¿rolling o recreate?) **no está verificada** y
es una decisión operativa pendiente (§10-D9), por lo que nada de lo que
sigue afirma ventanas medidas — sólo cotas derivadas del código.

### (a) Compatibilidad de esquema — segura por construcción

Las cuatro columnas son aditivas y nullable (o `default 0`). El código
viejo no las referencia: ignora `ocr_status`/`ocr_attempt_id`/`ocr_error`/
`ocr_recovery_count` por completo. `migrate --force` en el entrypoint hace
que existan antes de que el código nuevo las use. **Rollback de esquema:**
las columnas quedan huérfanas e inocuas; `down()` existe pero no es
necesario para volver atrás.

### (b) Seguridad del procesamiento — ventana mixta real, acotada pero no nula

Durante el despliegue conviven dos clases de `ProcessTicketOcr` (vieja y
nueva) y dos formatos de payload. Los casos:

| Combinación | Qué puede pasar | Evaluación honesta |
|---|---|---|
| **Worker nuevo + payload viejo** (`attemptId=null`, encolado pre-deploy) | La ruta legada propuesta **sólo escribe si `ocr_status IS NULL`** (§6): si el trigger nuevo ya reclamó la foto, el job legado no-op; si no, completa como hoy y `processed_at` la marca `completado`. | **Seguro por diseño**, siempre que la guarda legada se implemente (requisito explícito, no opcional) |
| **Worker viejo + payload nuevo** (job con `attemptId`, deserializado por clase vieja) | La clase vieja ignora la propiedad extra → ejecuta el flujo sin guardas: llama al proveedor y escribe `ocr_data`/`ocr_processed_at`/`ocr_log` incondicionalmente. El resultado depende del **orden** de las escrituras (regla terminal §3/§6): **(i)** si el viejo escribe `processed_at` **antes** del claim del intento nuevo → el claim falla (`processed_at IS NULL` exigido) → el job nuevo no-op **sin llamar al proveedor**; el resultado viejo queda `completado` para siempre. **(ii)** Si escribe **después** del claim pero **antes** de la escritura terminal del nuevo → el nuevo ya llamó al proveedor (costo desperdiciado) pero **todas** sus escrituras se descartan (terminal, release, `failed()`) → el resultado viejo se conserva íntegro; el intento nuevo nunca llega a `fallido` ni borra `processed_at`. **(iii)** Si el viejo escribe **después** de que el nuevo completó → el viejo pisa `ocr_data`/`ocr_processed_at` sin guardas (puede dejar `ocr_data=null`): **este caso no lo puede cerrar el código nuevo** — sólo el procedimiento de despliegue (D9) | (i) y (ii) están garantizados por las guardas del modelo nuevo — el primer resultado terminal gana, sin excepciones; (iii) es el único residuo real y requiere mitigación operativa efectiva (drenaje/parada), no una "ventana de baja actividad" |
| **Trigger nuevo sobre fila procesada por job viejo en vuelo** | El `UPDATE` ve `processed_at NULL` + `ocr_status NULL` → acepta intento nuevo; el job viejo puede escribir `processed_at` en cualquier momento del vuelo. | Queda cubierto por los tres órdenes de la fila anterior: si el viejo escribe antes del claim → job nuevo no-op; durante el vuelo → todas las escrituras nuevas descartadas; después del completado nuevo → pisado por el viejo (D9). En ningún caso una escritura **nueva** puede mover la fila fuera de `completado` |
| **`ocr-status` con código viejo** | Devuelve los campos de siempre; `processed_at`/`ocr_data`/`ocr_log` los sigue escribiendo el código nuevo con la misma semántica externa. | Compatible: el frontend viejo no ve campos nuevos y `processed_at` conserva su significado observable ("hay resultado OCR") |

**Lo que NO puede garantizarse sin evidencia de despliegue:** que la
ventana mixta dure segundos u horas depende de cómo se reinicien web y
worker. Si comparten contenedor (supervisord los aloja juntos,
`supervisord.conf`), la ventana es la del reinicio del contenedor; si son
servicios separados con rolling deploy, puede ser mayor. **Decisión
pendiente §10-D9:** verificar la topología y definir un procedimiento
**efectivo**, no cosmético: una "ventana de baja actividad" no impide la
carrera del caso (iii) — sólo la elimina un **drenaje/parada real**
(drenar `jobs` + detener workers viejos antes de despachar payloads
nuevos, o desplegar en orden que garantice que ningún worker viejo procese
payloads nuevos), más query de verificación post-deploy (`ocr_status`
abierto + `processed_at` informado) y monitoreo de duplicados de
proveedor. Cualquier procedimiento queda **pendiente de autorización
operativa** — este documento no lo ejecuta ni lo presume aprobado.

### (c) Costo de llamadas externas

En el escenario modelado con un ejecutor viejo y uno nuevo, el orden
(ii) puede desperdiciar la llamada del nuevo. Eso no es un máximo global:
varios jobs legados, reintentos, recuperaciones y requests manuales
pueden sumar llamadas. Las guardas nuevas descartan escrituras del
intento superado; no deshacen costos ni acciones del proveedor. El orden
(iii) permite al código viejo pisar resultados nuevos y requiere D9.
No prometer una única llamada extra ni seguridad global de escrituras.

### Frontend

| Combinación | Comportamiento |
|---|---|
| Frontend viejo + backend nuevo | `ocr-status` devuelve campos extra ignorados; una foto `fallido` nunca fija `processed_at` → el polling viejo corta a los 5 min con "demorado" (degradado acotado; el deploy es coordinado por release) |
| Frontend nuevo + backend viejo (rollback) | `ocr_status` puede faltar: derivar primero de `ocr_processed_at` (`completado` si informado); sólo sin ese timestamp usar el estado recibido o `pendiente`. No tratar una foto ya procesada como virgen. Incluir ambos casos en §9 |

### Rollback — honesto, no "seguro" incondicional

Volver al código anterior conserva las columnas, pero no recupera estados
ni datos por sí solo; compatibilidad a comprobar, con estos límites:

- Filas `fallido`: `processed_at=NULL` hace que el trigger viejo acepte
  un reintento. La UI vieja puede ocultar el botón si queda `ocr_log`;
  no hay autocuración garantizada. La recuperación de UI/API requiere
  un procedimiento aprobado, sin borrar evidencia automáticamente.
- Filas `encolado`/`ejecutando` huérfanas: `processed_at=NULL` +
  `ocr_log` con "encolado" → el código viejo las trata como en-colado sin
  job — **reproduce la trampa de UI ya existente** (botón oculto por
  `isUnscanned`, polling que corta a 5 min). Recuperación: borrar y
  resubir la foto, o re-disparo manual por SQL/`trigger-ocr` si el
  `ocr_log` no bloquea (el trigger viejo sólo mira `processed_at` →
  acepta; el bloqueo es sólo de UI). Acotado pero requiere acción manual.
- Jobs nuevos encolados al momento del rollback: el worker viejo los
  puede procesar con el flujo anterior (ignora `attemptId`), sujeto a
  sus fallos y a la inmutabilidad del pedido. Si persiste processed_at
  queda completado efectivo; no hay convergencia garantizada ni exclusión
  por intento en el worker viejo. El retorno también exige controlar workers.

**Conclusión §8:** el cambio de esquema busca compatibilidad aditiva, a
probar en ambos motores; las guardas protegen las escrituras de la ruta legada del worker nuevo
(`ocr_status IS NULL` y `processed_at IS NULL`) y las transiciones del
modelo nuevo. No prueban exclusión global de llamadas de payloads legados
ni un límite global de gasto. Existe riesgo de sobrescritura en el caso
(iii): un worker viejo que escribe después del completado nuevo — que
ningún código nuevo puede impedir y que exige drenaje/parada efectiva
(D9). La matriz de rollback y su procedimiento siguen pendientes de prueba. Nada
de esto está probado en runtime — la evidencia es lectura de código y el
modelo determinista; la verificación real queda para los tests de §9 y
para las decisiones operativas de §10-D9.

---

## 9. Matriz de pruebas y archivos que cambiarían

### Backend — feature SQLite (`php artisan test`, `QUEUE_CONNECTION=sync`)

| Test | Verifica |
|---|---|
| `trigger-ocr` desde `pendiente` | `200`, `ocr_status='encolado'`, `attempt_id` set, activity log, `Queue::assertPushed(ProcessTicketOcr)` con `attemptId` |
| `trigger-ocr` repetido sobre `encolado`/`ejecutando` | `200` idempotente, **un solo** job despachado, `attempt_id` sin cambios |
| `trigger-ocr` sobre `completado` | `409` (contrato actual preservado) |
| `trigger-ocr` sobre `fallido` | `200`, `attempt_id` nuevo ≠ anterior, intento viejo superseded |
| `trigger-ocr` con pedido `done` | `409` (extiende `FinalizedEntityImmutabilityTest.php:553`) |
| `ocr-status` con los cinco estados | Forma completa; derivación única: `processed_at`⇒`completado`; si no, estado persistido o `pendiente` |
| Job con proveedor OK (fake de `TicketOcrService` bindeado en container) | `completado` + `ocr_data` + `processed_at` + `ocr_status` |
| Job con proveedor `null` | `fallido` + `ocr_error` saneado; foto re-disparable |
| Job con excepción, `tries` no agotado | Estado vuelve a `encolado`; al agotar → `fallido` |
| Job duplicado mismo `attempt_id` | Segunda ejecución no-op; proveedor llamado una vez |
| Job con `attempt_id` superado | No-op antes del proveedor; escrituras descartadas |
| Job legado (`attemptId=null`) sobre fila virgen (`ocr_status NULL`) | Flujo actual: escribe `processed_at`/`ocr_data` como hoy |
| Job legado (`attemptId=null`) sobre fila ya reclamada por el modelo nuevo | **No escribe** (guarda `ocr_status IS NULL`); intento nuevo prosigue |
| Claim con `processed_at` ya informado (escritura vieja en ventana de mezcla) | Claim rechazado; proveedor no llamado; efectivo `completado` → trigger posterior `409` |
| **Regresión terminal (Codex v1.2):** `processed_at` informado por worker viejo **después** del claim del intento nuevo y antes de su escritura terminal | `writeTerminal` (tanto `completed` como `failed`) descartada — `processed_at`/`ocr_data` viejos intactos, efectivo `completado` permanente; `releaseForRetry` y `failed()` también no-op; trigger posterior `409`; barrido no toca la fila |
| **Regresión histórica:** `trigger-ocr` sobre fila con `ocr_processed_at` + `ocr_status NULL` (completada y ambigua `ocr_data=null`) | `409` en ambos casos; nunca `200`+job (elegibilidad §5) |
| `trigger-ocr` sobre fila histórica virgen | `200`, ciclo completo hasta `completado` |
| `ocr:recover-stale`: `encolado` stale | Re-dispatch mismo `attempt_id`, `recovery_count`+1 |
| `ocr:recover-stale`: `ejecutando` stale | `UPDATE` atómico → `encolado` + `attempt_id` **nuevo**; escritura tardía del ejecutor viejo descartada |
| `ocr:recover-stale`: presupuesto | `recovery_count >= MAX` → `fallido`/`recovery_exhausted`; `trigger-ocr` manual reinicia contador |
| `ocr:recover-stale`: filas legadas (`ocr_status NULL`) | No las toca (sin `attempt_id` rastreable) |
| Enqueue fallido post-commit | Fila queda `encolado` durable; barrido la recupera |
| Migración | `up`/`down` funcionales; filas existentes intactas (sin backfill) |

### Backend — integración PostgreSQL (`tests/Integration/Postgres`, group `postgres`, CI `postgres-concurrency`)

| Test | Verifica |
|---|---|
| `OcrTriggerConcurrencyTest` (nuevo, `RunsConcurrentRequests` + compuerta) | Dos `POST trigger-ocr` paralelos → un solo `attempt_id`, un solo job (contando filas `jobs` o estado final), sin deadlock ni `500`; respuestas `200`+`200`-idempotente (o `200`+`409` según decisión §4) |
| Carrera claim de job (dos procesos artisan sobre misma foto) | Una sola llamada al proveedor; la segunda ejecución no-op (puede bastar test unitario del `UPDATE` condicional sobre dos conexiones PDO) |
| `ejecutando` stale con ejecutor solapado real | Proceso A reclama y queda colgado; barrido regenera `attempt_id`; escritura tardía de A descartada por guarda de intento; proceso B completa — **prueba real de la regeneración que el modelo sólo simula** |
| Doble `trigger-ocr` sobre fila histórica completada | `409`+`409`, sin jobs (regresión H-054/H-055 conjunto) |

### Frontend — Vitest (`usePhotoOcr.test.jsx`, `TicketSection` tests)

| Test | Verifica |
|---|---|
| Polling termina en `ocr_status='fallido'` | No espera `processed_at`; muestra "OCR falló" + opción reintentar |
| `ocr_status='completado'` con `eans_count=0` | "Sin coincidencias" (sin error) — éxito sin EANs |
| `ocr_status='encolado'/'ejecutando'` prolongado | Segue sondeando hasta corte D-024 (5 min/5 errores) |
| `trigger-ocr` → `200` idempotente en curso | Continúa polling, no muestra error |
| `trigger-ocr` → `409` completado | `[ERROR]` + done (existente, se conserva) |
| Doble clic en "Sí, escanear" | Una sola request (guarda `isPending`/`sending` — FE-MUTATION) |
| `OcrBadge`/`isUnscanned`/`scannedCount` | `fallido` → badge de error + botón "Escanear" disponible; `scannedCount` no cuenta fallidos; `ocr_status` ausente/null con timestamp → `completado`; sin timestamp → `pendiente` |
| Reintento desde `fallido` | `trigger-ocr` → nuevo polling; `attempt` reflejado si se expone |

### Archivos que cambiarían en la implementación

| Archivo | Cambio |
|---|---|
| `pallet-backend/database/migrations/<nuevo>_add_ocr_state_to_order_ticket_photos_table.php` | **Nuevo** — 4 columnas: `ocr_status`, `ocr_attempt_id`, `ocr_error` nullable + `ocr_recovery_count` default 0 (§7) |
| `pallet-backend/app/Models/OrderTicketPhoto.php` | fillable/casts nuevos + **estado efectivo** de §3 (regla única `processed_at`⇒`completado`) + constantes de estado |
| `pallet-backend/app/Http/Controllers/Api/OrderTicketController.php` | `triggerOcr`: UPDATE condicional con predicado unificado (§5) + `DB::afterCommit` dispatch con `attemptId` + respuestas idempotente/409; `photoOcrStatus`: campos nuevos |
| `pallet-backend/app/Jobs/ProcessTicketOcr.php` | `attemptId` en constructor; claim condicional (`attempt_id`+`encolado`+`processed_at IS NULL`); release/`failed()` con guarda terminal; **ruta legada `attemptId=null` con guarda `ocr_status IS NULL` + `processed_at IS NULL`** |
| `pallet-backend/app/Services/TicketOcrService.php` | `processPhoto`: fallo de proveedor/imagen → `fallido` (no `processed_at`, limpiado); escritura terminal con guarda de intento + `ejecutando` + `processed_at IS NULL` (terminal de sólo lectura); `ocr_error` saneado; conservar early-return de pedido `done` |
| `pallet-backend/app/Console/Commands/OcrRecoverStale.php` | **Nuevo (si se aprueba §10-D4)** — barrido con umbral: `encolado`→mismo attempt, `ejecutando`→attempt nuevo, presupuesto `ocr_recovery_count`/`MAX_RECOVERIES`→`recovery_exhausted`; runner único |
| `pallet-backend/app/Console/Commands/OcrInventoryLegacy.php` | **Nuevo (opcional, §10-D5)** — inventario de sólo lectura |
| `supervisord.conf` | Programa `ocr-cleanup` periódico — **sólo si** se aprueba automatización del barrido |
| `pallet-frontend/src/hooks/usePhotoOcr.js` | Polling consciente de `ocr_status`; estado `fallido` con reintento; guarda de envío único |
| `pallet-frontend/src/features/tickets/TicketSection.jsx` | `OcrBadge`/`isUnscanned`/`scannedCount` por `ocr_status`; `OcrTerminal` muestra fallo recuperable; textos del modal ("puede reintentarse si falla") |
| Tests | Los listados arriba: feature nuevo `tests/Feature/Ocr/`, integración `tests/Integration/Postgres/OcrTriggerConcurrencyTest.php`, updates `usePhotoOcr.test.jsx` + tests de `TicketSection` |
| Docs del bloque | `DECISIONES.md` (D nueva), `AUDITORIA.md` (cierre H-054/H-055 con evidencia), `PLAN.md`, `EJECUCION.md`, `docs/bloques/` |

---

## 10. Decisiones pendientes, riesgos residuales y alcance recomendado

### Decisiones que necesitan aprobación (ninguna registrada como vigente)

| # | Decisión | Recomendación | Alternativa |
|---|---|---|---|
| D1 | Representación del estado | **B:** `ocr_status` + UUID `ocr_attempt_id` + `ocr_error` + `ocr_recovery_count` (§2); cinco estados | A (flag error) / C (sin columna) / D (tabla runs) |
| D2 | Respuesta a `trigger-ocr` sobre intento en curso | **`200` idempotente** con `already_queued` (§4) | `409` con `ocr_status` en cuerpo (excepción a D-025 documentada) |
| D3 | `completado` con 0 EANs | **No re-disparable** (igual que hoy; el usuario borra y resube si la foto estaba mal) | Permitir re-disparo de "sin EANs" — cambia producto y costo Azure |
| D4 | Recuperación de `encolado`/`ejecutando` stale | **`ocr:recover-stale` supervisado** con la especificación de §6: `encolado`→mismo `attempt_id`, `ejecutando`→`attempt_id` nuevo, presupuesto `ocr_recovery_count`/`MAX_RECOVERIES` (propuesta 3) → `recovery_exhausted`. Aprobar `T_STALE=360 s` y periodicidad `60 s` como valores iniciales propuestos, sin garantía de latencia | Sólo comando manual; o re-disparo dentro de `trigger-ocr` idempotente (no cubre dispatch perdido sin acción del usuario) |
| D5 | Filas históricas ambiguas | **Sin mutación automática** + inventario de sólo lectura opcional (§7); quedan `completado` → `409`, re-disparo sólo borrando/resubiendo o vía administrativa aprobada | Backfill heurístico sobre `ocr_log` — **no recomendado**: inferir "falló" es inseguro |
| D6 | Pedido `done` con intento en vuelo | **Propuesto:** preservar D-031, excluir pedidos `done` del barrido, explicar el bloqueo en UI y reconciliar tras reapertura auditada; puede quedar estado activo sin escritura | Permitir escritura de `ocr_status`/`ocr_error` como metadato operativo exento del guard — requiere enmienda explícita de D-031 |
| D7 | Saneamiento de `ocr_log` (observación H-054) | **Obligatorio en campos/eventos nuevos**; saneamiento integral de los textos existentes en bloque separado. Inventario sin extractos crudos | Incluir: reemplazar path absoluto por basename y truncar errores ya hecho parcialmente (`:458`) |
| D8 | Intentos máximos de re-disparo manual (no contador ordinal `ocr_attempt`) | Sin límite adicional (throttle `10,1` vigente + confirmación con costo Azure en UI); `recovery_count` se reinicia por intento manual | Tope de reintentos manuales por foto |
| D9 | Ventana de despliegue mixta (§8) | **Verificar topología antes de implementar** (¿web+worker comparten contenedor/ciclo de vida? ¿rolling?) y definir un procedimiento **efectivo**: drenaje/parada real de workers viejos (drenar `jobs` + detener workers antes de que existan payloads nuevos, o orden de deploy que lo garantice), query de verificación post-deploy (`ocr_status` abierto + `processed_at` informado) y monitoreo de llamadas duplicadas. Una "ventana de baja actividad" **no** es mitigación suficiente para el caso (iii). Todo procedimiento operativo queda pendiente de autorización | Aceptar el riesgo residual del caso (iii) sin mitigación — **no recomendado**: es el único escenario que el código nuevo no puede cerrar |
| D10 | Guarda legada (`attemptId=null`: escribe sólo si `ocr_status IS NULL` y `processed_at IS NULL`, pedido abierto) | **Obligatoria** en la implementación (§6): sin ella un payload viejo puede pisar estados nuevos durante la ventana de mezcla | Ejecutar legado sin guarda (comportamiento actual) — deja la ventana de mezcla sin protección del lado del worker nuevo |

### Riesgos residuales

- **Ventana de despliegue mixta** (§8): real y no medida — depende de la
  topología de despliegue no verificada (D9). Los órdenes (i) y (ii)
  están garantizados por las guardas del modelo nuevo (regla terminal
  `processed_at`: el primer resultado terminal gana, sin excepciones);
  el único residuo es el orden (iii): un worker viejo que escribe
  `processed_at`/`ocr_data` **después** de que el intento nuevo completó
  — pisa el resultado nuevo, potencialmente con `ocr_data=null`. Sólo lo
  cierra un drenaje/parada efectiva de workers viejos (D9), no una
  ventana de baja actividad. No afirmar "recreate" ni "riesgo nulo" sin
  evidencia.
- **Umbral de stale**: si es menor que el peor caso legítimo
  (`timeout 110` + `backoff 30` + `timeout 110` ≈ 250 s + holgura de
  cola), el barrido podría regenerar un intento vivo → el ejecutor viejo
  queda invalidado por `attempt_id` nuevo (escritura descartada, no
  corrupta) pero su llamada al proveedor se desperdicia. Umbral propuesto
  360 s y test que lo proteja (como el de `retry_after`/`supervisord`
  de D-019).
- **`ejecutando` stale con ejecutor realmente vivo**: la regeneración
  garantiza corrección de estado pero no exactly-once — el proveedor
  puede ver 2 llamadas por recuperación. Acotado por `MAX_RECOVERIES`;
  documentado, no oculto.
- **Runner único del barrido**: si dos instancias corrieran a la vez,
  los `UPDATE` condicionales impiden corrupción pero podrían duplicar
  dispatches (colapsan en el claim) e inflar `recovery_count` levemente.
  El comando debe garantizar instancia única (lock/`withoutOverlapping`).
- **`fallido` por proveedor vs. por imagen faltante**: ambos comparten
  estado; el `ocr_error` los distingue. Si R2 está caído, reintentar es
  inútil hasta que vuelva — el mensaje al usuario debe ser genérico
  ("no se pudo procesar, reintentá") sin prometer causa.
- **`ocr_log` sigue siendo texto append** con datos de proveedor; el
  endurecimiento queda en D7 separado.
- **Costo Azure**: cada reintento manual consume un request; el modal ya
  advierte; no se propone cargo extra ni contador.
- **Fotos de bot Telegram**: elegibles al mismo flujo; sin cambios.

### Alcance recomendado para el siguiente bloque

Un único bloque de implementación **`ocr-recovery-impl`** (o dividir en
`ocr-recovery-backend` + `ocr-recovery-frontend` si Codex prefiere diffs
menores), con:

1. Migración aditiva + modelo + derivación legada (sin tocar filas).
2. `triggerOcr` con UPDATE condicional + `afterCommit` + respuestas §4.
3. `ProcessTicketOcr` con `attemptId`, claim, `failed()`→`fallido`.
4. `TicketOcrService` con transiciones de estado y `ocr_error` saneado.
5. `ocr:recover-stale` (si D4 lo aprueba) + test de umbral vs.
   `supervisord.conf`/`config/queue.php`.
6. Frontend: polling por `ocr_status`, badge/error/reintento, guarda de
   doble envío.
7. Tests: matriz §9 completa; el gate PostgreSQL corre en CI
   (`postgres-concurrency` ya existe).
8. Docs: D nueva en `DECISIONES.md`, cierre de H-054/H-055 en
   `AUDITORIA.md` con evidencia, `PLAN`/`EJECUCION`/`docs/bloques/`.

**Fuera de alcance recomendado:** backfill de filas históricas,
saneamiento profundo de `ocr_log`, cambios en highlights/vista pública,
auto-reintentos de `fallido`, GAP-RETENTION.

---

## Anexo — experimento aislado ejecutado

Simulación Node versionada en
[`tools/ocr-state-sim/sim.mjs`](../../tools/ocr-state-sim/sim.mjs)
(ver [`LEEME.md`](../../tools/ocr-state-sim/LEEME.md)), datos ficticios,
sin PHP ni servicios. **Resultado: 54/54 checks OK** (`node
tools/ocr-state-sim/sim.mjs`, exit 0).

### Qué es y qué no es

Es un **modelo determinista de la lógica de diseño**, no una prueba de
implementación. El job se modela en pasos explícitos —`claim` →
`provider` → `writeTerminal`, más `releaseForRetry`/`markJobFailed`/
`legacyRun`/`sweep`— para poder intercalar escenarios: ejecutor viejo
todavía vivo durante una recuperación stale, escrituras tardías,
dispatch perdido y filas legadas. Los `UPDATE` condicionales se modelan
como operaciones atómicas sobre objetos en memoria.

**No prueba:** locks ni atomicidad real de PostgreSQL (eso lo verifica la
matriz §9 en `tests/Integration/Postgres`), concurrencia real (los
escenarios corren en secuencia determinista), ni exactly-once en el
proveedor — el modelo **cuenta** llamadas y muestra duplicación acotada
(p.ej. S12: recuperación de `ejecutando` stale con ejecutor vivo ⇒ 2
llamadas), que es el costo documentado del diseño.

### Cobertura (escenarios S1–S18)

- **H-055:** doble trigger → un solo `attempt_id`, segundo `200`
  idempotente; dispatch duplicado mismo intento → un solo claim y una
  llamada al proveedor (S1, S2).
- **H-054 / elegibilidad unificada:** fila histórica completada → `409`;
  histórica ambigua (`processed_at`+`ocr_data=null`) → `409` sin
  inferencia; histórica virgen → ciclo completo (S3–S5). *Regresión
  pedida por la revisión: la versión anterior aceptaba `ocr_status NULL`
  incondicionalmente y reproducía `200`+job sobre una foto completada.*
- **Legado:** job sin `attemptId` escribe sólo en fila virgen; sobre fila
  reclamada por el modelo nuevo su escritura se descarta; trigger
  posterior a completado legado → `409` (S6, S7).
- **Fallos y reintentos:** proveedor `null` → `fallido`+`ocr_error`
  saneado y re-disparo con attempt nuevo; zombie y `queue:retry` de
  attempt superado → no-op sin llamar al proveedor; excepción → release a
  `encolado` mismo attempt y retry completa (2 llamadas = `tries=2`);
  `failed()` → `job_exhausted` (S8–S10, S15).
- **Recuperación stale:** dispatch perdido → barrido re-despacha **mismo**
  `attempt_id` (S11); `ejecutando` stale con ejecutor vivo → barrido
  **regenera** `attempt_id`, escritura tardía del viejo descartada, nuevo
  ejecutor completa con 2 llamadas contadas (S12); ejecutor que termina
  antes del barrido → `completado` y sweep no-op (S13); presupuesto
  `ocr_recovery_count`/`MAX_RECOVERIES` → `recovery_exhausted` y re-disparo
  manual que reinicia el contador (S14); barrido ignora filas legadas
  `ocr_status NULL` (S17).
- **Ventana de mezcla:** worker viejo escribe `processed_at` antes del
  claim → claim rechazado, proveedor no llamado, `409` (S16); worker
  viejo escribe `processed_at` **después** del claim y antes de la
  escritura terminal → `writeTerminal` (éxito y fallo), `releaseForRetry`
  y `markJobFailed` **todos** descartados: `processed_at`/`ocr_data`
  viejos intactos, efectivo `completado` permanente (S18 — regresión de
  la revisión v1.2: un `fallido` nuevo nunca puede borrar un
  `processed_at` ya informado).

La simulación valida la **lógica** de diseño; la verificación real de
locks, concurrencia y tratamiento de duplicados queda para los tests de la matriz §9. No se
promete exactly-once de un proveedor externo.

## Consolidación sobre la candidata — precisiones sin implementación

- Recorrido OCR y autoridades D-019/D-025/D-031 sin cambios entre 6e2c126 y
  214eedc; se preservan CommonMark, sesión resiliente, H-020 clientes y runbook.
- Cinco estados persistidos, sin número de intento alternativo: se recomienda
  UUID `ocr_attempt_id`; `ocr_recovery_count` es un contador distinto.
- T_STALE=300 del simulador original no acredita el valor recomendado 360 s,
  su periodicidad de 60 s ni tiempos productivos. El modelo no representa
  locks SQL, pedidos done, persistencia real ni topología de despliegue.
- Los ejemplos SQL del barrido son incompletos como implementación: exigir
  contador < máximo en el mismo UPDATE, antigüedad, intento/estado vigentes,
  processed_at NULL y autoridad de pedido abierto. La transición a agotado
  también debe ser condicional. Preservar el orden de locks vigente; tomar
  cada pedido antes de su foto no redefine todo el orden global de D-020.
- El contador no se reinicia al regenerar un UUID. Ninguna cifra del modelo
  limita por sí sola el gasto agregado entre fotos, reintentos manuales,
  reentregas de cola y workers legados. La garantía objetivo es exclusión
  de claims concurrentes del intento nuevo, no exactly-once externo.
- Los casos de fallback de UI y rollback requieren processed_at como primera
  señal; NULL/ausencia de ocr_status no significa siempre pendiente.
- Matriz adicional obligatoria al implementar: estado cambia después del
  UPDATE fallido y antes de releer; recuperación simultánea con presupuesto
  2/3 y 3/3; job nuevo/legado contra todos los escritores de log, no sólo
  resultado terminal; pedido done/reapertura; UI vieja con ocr_log fallido;
  polling de 5 min frente a barrido 360 s/60 s; alerta y visibilidad de
  recovery_exhausted. Nada de esto se da por ejecutado por los 54 checks.
- No se afirman locks cero de una migración ni rollback inocuo de datos:
  validar DDL real en SQLite/PostgreSQL representativos y el retorno de
  código sin eliminar columnas/datos automáticamente. No se ejecutó DDL.
- D1–D10 y cualquier posterior D-036 siguen pendientes. Ver
  [recomendaciones concretas](ocr-decisiones-propuestas.md).

### Fuentes primarias contrastadas en esta consolidación

Consulta pública 2026-12-11, sin acceso a cuentas o producción. Se aplican
BE-TX/BE-DATA/BE-ASYNC; estas referencias sustentan precisiones, sin
introducir una autoridad normativa nueva ni acreditar el SQL del producto:

- [PostgreSQL 17: aislamiento Read Committed](https://www.postgresql.org/docs/17/transaction-iso.html#XACT-READ-COMMITTED): sentencias sucesivas pueden observar estados distintos; un UPDATE puede esperar/revaluar una fila concurrente.
- [PostgreSQL 17: agregar columnas](https://www.postgresql.org/docs/17/ddl-alter.html#DDL-ALTER-ADDING-A-COLUMN) y [ALTER TABLE](https://www.postgresql.org/docs/17/sql-altertable.html): el default constante evita actualizar todas las filas al agregar la columna; no elimina el análisis de locks.
- [Laravel 12: jobs y transacciones](https://laravel.com/php/docs/12.x/queues#jobs-and-database-transactions): diferir dispatch hasta el commit no constituye por sí solo entrega durable si el proceso cae antes de encolar; la recuperación propuesta debe cubrirla.
