# Runbook — migración `e9af8ab` → candidato en producción

**Consolidación 2026-12-07:** confirmaciones posteriores y pendientes actuales
en PLAN y la última entrada de EJECUCION. Herramientas preparadas:
[paquete versionado](tools/backup-produccion/INTEGRACION.md). Sus ejemplos
conservan rutas históricas; requieren adaptación. No hay backup ni recuperación
productivos acreditados por incorporarlos a Git.

**Estado:** preparado, **no autorizado**. Ningún paso se ejecuta sin
autorización expresa del usuario para la fase correspondiente. Este
documento ordena el procedimiento; no define RPO/RTO, responsables,
retención, horarios ni decisiones de producto — esos puntos están
concentrados en §8 y bloquean la ventana hasta tener respuesta.

**Base de evidencia:** diagnóstico real de sólo lectura ejecutado el
2026-12-04 sobre `neondb` (Neon `pallet_control`/`production`,
PostgreSQL `17.12 (82f091e)`, esquema `public`) con resultado
`global=LIMPIO`, más las acreditaciones de laboratorio (PostgreSQL
17.x/18.7 con datos ficticios) registradas en `EJECUCION.md` y
`pallet-backend/database/preflight/GUIA.md` §5. Informe:
`C:/Users/tomis/AppData/Local/Temp/pallet-migration-lab/evidence-preflight-prod/INFORME-PROD.md`,
SHA256 `958134aa33240a0c9566157b5bd61b6aa6cb0c985f21da04482d770877a95a3e`.

**Alcance de la evidencia:** el `LIMPIO` describe un snapshot puntual
(`REPEATABLE READ` del 2026-12-04 20:54 UTC) con la aplicación activa;
la comprobación de objetos es nominal de catálogo (no compara
definiciones completas); no se acreditó recuperación productiva ni
autorización para migrar. La IP observada de `inet_server_addr()`
(`169.254.254.254`, proxy Neon) **no identifica por sí sola una rama
Neon**: la referencia al endpoint confirmado es el hostname de
conexión `ep-wandering-smoke-aqeojm0u.c-8.us-east-1.aws.neon.tech`
(rama `production` del proyecto `pallet_control`).

---

## 1. Identificación del código desplegado y del candidato

### Hechos comprobados

| Hecho | Evidencia |
|---|---|
| Base de producción: `neondb`, usuario `neondb_owner`, PG `17.12 (82f091e)`, esquema `public` | Diagnóstico 2026-12-04, sección 0 del log |
| Historial: 31 migraciones = inventario `e9af8ab`; última `2026_05_13_000001_create_missing_item_requests_table`; 0 anomalías | Sección 2–3 del diagnóstico |
| Las 8 migraciones candidatas no están registradas ni sus objetos existen | Secciones 3–4 del diagnóstico |
| Datos: B01–B11 sin ocurrencias → `global=LIMPIO` | Sección 5–6 del diagnóstico |
| `origin/master` = `e9af8ab` (esquema histórico) | `git log origin/master` |
| La modernización completa (hardening/* → `9a1dbd9`) no está mergeada a `master` | `git merge-base origin/master HEAD` = `e9af8ab` |
| Deploy: Dockerfile multi-stage PHP 8.4, `USER www-data`, `HEALTHCHECK /ready`; entrypoint ejecuta `php artisan migrate --force` en **cada** arranque del contenedor | `Dockerfile`, `docker-entrypoint.sh` |
| Runtime del contenedor: `supervisord` con tres programas — `web` (`artisan serve`), `worker` (`queue:work`, driver database), `file-cleanup` (`storage:retry-pending-deletions --watch --interval=600`) | `supervisord.conf` |
| No hay scheduler Laravel: `routes/console.php` no programa tareas; `pallet:archive` es inventario de sólo lectura (D-028) | `routes/console.php`, D-028 |
| `whatsapp-bot/` es legado inactivo, fuera de gates y deploy | `AGENTS.md`, `PLAN.md` |
| Las 8 migraciones candidatas son aditivas: columna `public_token` **nullable** + backfill + unique, tabla `pending_file_deletions`, índices, FK `nullOnDelete`, 7 CHECK agregados `NOT VALID` y **validados en la misma migración** (`VALIDATE CONSTRAINT`), funciones y triggers de guarda, columnas de lease | `database/migrations/2026_10_2[9-31]*.php`; `2026_10_30_000002_add_row_integrity_constraints.php` |

### Verificaciones pendientes (antes o durante la ventana)

- **SHA exacto desplegado** en Render `pallet-control` (dashboard →
  Events/Deploys o logs del contenedor). No asumir que es `e9af8ab`
  sólo porque el esquema coincide.
- **Ref que trackea el servicio** Render productivo y si el deploy es
  automático por push o manual.
- **Runtime de build efectivo**: conviven `Dockerfile` (PHP 8.4) y
  `nixpacks.toml` (PHP 8.3, vigencia ambigua — `H-038` abierto).
  Confirmar en el dashboard qué builder usa el servicio.
- **`FILESYSTEM_DISK`/`R2_BUCKET` en producción** (`H-029` pendiente
  productivo) y estado de `RESET_ON_STARTUP` (sólo comando manual
  confirmado; verificar que la variable no esté definida).
- **Retención/historial de Neon**: ventana de Point-in-Time Restore y
  si el proyecto admite branching/snapshots.
- **Cola al momento de la ventana**: jobs pendientes y `failed_jobs`
  (driver database, tabla `jobs` en la misma base).
- **`healthCheckPath` efectivo del servicio Render**: el `HEALTHCHECK`
  del `Dockerfile` (`/ready`) es una comprobación a nivel contenedor y
  **no** configura por sí solo el health check de Render. Render decide
  el corte de tráfico según el `healthCheckPath` del servicio
  (dashboard → Settings → Health Checks, o `render.yaml` si existiera);
  sin él configurado, la preparación se sondea a nivel TCP y no por
  `/ready`. La configuración productiva no fue inspeccionada: verificar
  el valor real antes de la ventana.
- **Mecanismos de congelamiento del servicio**: Render documenta
  suspender el servicio y el escalado manual de instancias, pero su
  disponibilidad y efecto sobre **este** servicio (plan y
  configuración vigente) no están verificados. La secuencia
  zero-downtime documentada por Render (instancia nueva → health check
  → cambio de tráfico → `SIGTERM` al anterior) tampoco se ha observado
  en este servicio: ambos puntos quedan pendientes de confirmación en
  dashboard/docs del plan vigente, no como hechos.

## 2. Orden de integración de los PR apilados y controles del SHA final

PRs abiertos (los tres **draft**), en orden de integración:

1. **PR #1** `codex/staging-operational-evidence` →
   `hardening/remove-dead-email-verification` — documentación de
   evidencia staging/DR.
2. **PR #2** `codex/frontend-dependency-security` →
   `codex/staging-operational-evidence` — remediación `npm audit`
   frontend.
3. **PR #3** `codex/migration-preflight-plan` →
   `codex/frontend-dependency-security` — paquete preflight +
   documentación (incluye este runbook y el registro del diagnóstico).

`hardening/remove-dead-email-verification` (`9a1dbd9`) contiene toda la
modernización de hardening; `master` sigue en `e9af8ab`. La integración
completa hacia la ref que despliega producción (master u otra rama de
release) es un paso adicional no cubierto por estos tres PRs — su camino
exacto es decisión pendiente (§8).

**Controles sobre el SHA final que se despliegue** (verificar en ventana,
no antes):

- CI verde de los tres jobs (`ci`, `postgres-concurrency`,
  `container-security`) sobre **ese SHA exacto** — no sobre un commit
  anterior de la rama.
- `git diff e06dda6…<SHA> -- pallet-backend/database/migrations` sigue
  sin cambios: si el candidato incorpora migraciones nuevas, el paquete
  `preflight.sql` quedó congelado y **debe regenerarse** (GUIA.md §3.2)
  y revalidarse antes de usarlo.
- El inventario `VALUES` de `preflight.sql` corresponde a 31 históricas
  + 8 candidatas; cualquier otra combinación produce `NO EVALUABLE`.
- `git status` del worktree de despliegue limpio; la imagen se construye
  desde el commit, no desde archivos locales.

## 3. Backup previo de DB, objetos y configuración

Requisitos `DO-DR`/`SEC-DATA`/`SEC-SECRET` aplicables; los valores
concretos (RPO/RTO, retención, responsable, custodia) son decisión
pendiente (§8) y deben fijarse antes de ejecutar.

**Base de datos (Neon `neondb`):**

- Opción A — **Point-in-Time Restore / branching de Neon** (sólo
  complementaria): cubre la base dentro de la ventana de retención del
  proyecto Neon, en la misma cuenta y proveedor. **No sustituye** las
  copias separadas del fallo principal que exige `DO-DR` ni cubre los
  objetos R2 ni la configuración/secretos del servicio — esos elementos
  requieren su propio respaldo (abajo). Verificar en consola la
  retención disponible y crear el punto de retorno previo a la ventana;
  el restore nunca fue ensayado en producción.
- Opción B — **dump lógico cifrado + copia externa**: `pg_dump` formato
  custom, con la copia resultante fuera del fallo principal (no sólo en
  Neon ni en la cuenta Render que aloja la app). Aclaración de
  evidencia: el informe PostgreSQL del 2026-12-02
  (`INFORME-DR-POSTGRESQL-2026-12-02`, restauración verificada en PG
  17.12 — no en 18.7 ni contra producción real) cifró con **CBC**; el
  sobre **AES-256-GCM** está acreditado por el ensayo conjunto
  autoritativo PostgreSQL+R2 (`INFORME-DR-JOINT-LAB`, run
  `20261203T015349Z-fe9ccbf7`: PostgreSQL **17.11** local, bucket
  `pallet-control-staging`, escrituras congeladas, fixture ficticio
  mínimo — alcance y versión de motor limitados, no recuperación
  productiva). Clave de cifrado en custodia separada de los datos (no
  en el mismo gestor que la DB ni en el repo).
- **Ubicación separada del fallo principal**: fuera de Neon y de la
  cuenta Render que aloja la app; documentar ruta y responsable.
- **Verificación de recuperación**: restaurar el backup en una base
  vacía aislada (branch Neon de prueba o Postgres desechable) y
  contrastar datos, secuencias, constraints y triggers. Los conteos y
  secuencias de `snapshot-verificacion.sql` son **controles parciales**:
  la aceptación del backup exige además integridad del esquema y
  funcionamiento de la aplicación restaurada (como hizo el ensayo
  conjunto: comparación canonicalizada + verificación
  Laravel/Storage). La evidencia de laboratorio no cubre este paso
  contra el dump productivo.

**Objetos (fotos R2):**

- La DB no cubre los objetos. Verificar estado real del bucket
  productivo (`H-029` pendiente): disco `r2`, bucket, credenciales.
  **Capacidades del proveedor (contrastadas con la documentación
  oficial de compatibilidad S3 de R2)**: el versionado de bucket y la
  replicación S3 (`GetBucketVersioning`/`PutBucketVersioning`/
  `GetBucketReplication`/`PutBucketReplication`) figuran como **no
  implementadas** — no ofrecerlas como opciones disponibles. El
  respaldo disponible es el procedimiento de exportación cifrada ya
  ensayado (`backup.encrypted.json`, sobres AES-256-GCM del ensayo
  conjunto); su programación, alcance y destino son decisión pendiente
  (§8).
- Las fotos referenciadas por `pallet_photos`/`order_ticket_photos`
  deben poder restaurarse junto a la DB **en el mismo punto de
  recuperación**: la evidencia conjunta PG+R2 existe en laboratorio
  (PostgreSQL 17.11, fixture mínimo, escrituras congeladas), no en
  producción. Restaurar la DB a un punto y dejar objetos de otro deja
  referencias rotas o archivos huérfanos.

**Configuración y secretos:**

- Exportar las variables de entorno del servicio Render (nombres y
  valores no sensibles documentados; los secretos no se copian al
  repo ni a tickets — sólo se registra que existen y dónde se
  recuperan: dashboard Render / gestor de secretos).
- Inventario de credenciales que la app usa (DB, R2, Telegram, OCR)
  con su canal de rotación (`SEC-SECRET`).

## 4. Coordinación de todos los escritores

Escritores identificados (verificado en código):

| Escritor | Qué escribe | Cómo se detiene |
|---|---|---|
| `web` (`artisan serve`) | API, pedidos públicos, webhook Telegram | Sólo con el contenedor |
| `worker` (`queue:work`, DB) | jobs OCR y demás colas | Sólo con el contenedor |
| `file-cleanup` (`storage:retry-pending-deletions --watch`) | borrados diferidos de storage | Sólo con el contenedor |
| Comandos artisan manuales | imports, `storage:cleanup-status`, `pallet:archive` (sólo lectura), `ResetForProduction` | No corren solos; no invocar durante la ventana |
| `whatsapp-bot` | — | Inactivo, fuera de deploy |

**Hechos que condicionan la coordinación:**

- **`php artisan down` no congela todos los escritores**: el
  maintenance mode hace que el proceso web responda `503`, y el worker
  `queue:work` —que corre **sin `--force`** en `supervisord.conf`—
  **deja de tomar jobs nuevos** al detectar mantenimiento (verificado
  en el framework: `daemonShouldRun` devuelve falso y el loop duerme
  antes de reservar). Eso **no** garantiza terminar los trabajos ya en
  curso ni detener `file-cleanup`
  (`storage:retry-pending-deletions --watch` no consulta el estado de
  mantenimiento y sigue su ciclo). `artisan down` por sí solo no es un
  mecanismo de congelamiento.
- Los tres programas viven en **un solo contenedor**. Render documenta
  suspender el servicio y el escalado manual de instancias, pero su
  disponibilidad efectiva para **este** servicio no está verificada
  (plan y configuración productiva sin inspeccionar — pendiente en
  §1): si se confirma, suspender detendría los tres a la vez; un deploy
  los reemplaza juntos.
- **No hay scheduler**: ninguna tarea cron escribe por su cuenta.
- Durante el deploy, el nuevo contenedor ejecuta `migrate --force`
  **antes** de pasar el healthcheck `/ready`: mientras tanto el
  contenedor anterior sigue sirviendo código viejo sobre el esquema que
  se está migrando (ventana de coexistencia — ver riesgos abajo). Si el
  deploy falla (build, `migrate` o health check), el contenedor anterior
  puede quedar activo y escribiendo — relevante para §7.
- Cola: verificar jobs pendientes/`failed_jobs` antes de la ventana;
  los jobs en curso del worker viejo terminan o fallan con el corte.
- Webhook Telegram y enlaces públicos siguen recibiendo tráfico externo
  aunque el servicio esté sano: la coordinación real es a nivel de
  servicio Render, no de HTTP.

**Ventana de coexistencia (hechos de las migraciones):**

- `public_token` es `nullable`: un pedido creado por el código viejo
  durante la coexistencia queda **sin token** (la unique admite NULLs).
  Verificación post-deploy obligatoria: conteo de `orders` con
  `public_token IS NULL` y backfill correctivo si aparece alguno.
- Los 7 CHECK se agregan `NOT VALID` y se **validan en la misma
  migración** (`VALIDATE CONSTRAINT` dentro de
  `2026_10_30_000002`): al quedar la migración aplicada están plenamente
  validados y se aplican a toda escritura. El código viejo no tiene la
  disciplina de locks de D-020: un import que reduzca `qty` por debajo
  de lo asignado, o cualquier escritura que viole la invariante, será
  rechazada por el CHECK o el trigger con `23514` → error 5xx para el
  usuario durante la coexistencia.
- Minimizar la ventana y, si se decide congelar escritores, hacerlo a
  nivel de servicio (no maintenance mode) para que no queden workers
  ni limpieza activos.

## 5. Preflight final, aplicación de las ocho migraciones y verificación

**Secuencia ordenada de la ventana** — los pasos no se reordenan ni se
saltan; el detalle de cada uno está en la sección indicada:

1. **Congelar y comprobar escritores** (§4): detener o aislar web,
   worker y file-cleanup de forma verificable — `artisan down` no basta
   — y confirmar el estado de la cola. Si la estrategia elegida en §8
   es convivencia breve, este paso se sustituye por la aceptación
   explícita de los riesgos de coexistencia de §4.
2. **Backup consistente** (§3): con los escritores congelados, dump de
   DB + respaldo de objetos + registro de configuración/secretos, en
   ubicación separada del fallo principal.
3. **Preflight final**: `preflight.sql` con los `esperado_*`
   verificados; salida `global=LIMPIO`, exit 0.
4. **Migración**: `php artisan migrate --force` del nuevo contenedor
   (o migración manual autorizada — decisión §8).
5. **Validación**: verificación inmediata post-deploy (lista de abajo)
   — 8 `aplicada`, 0 `pendiente`, 0 `parcial_o_inconsistente`, 39
   registros en `migrations`.
6. **Reapertura**: sólo tras la validación, reanudar escritores y
   tráfico; si algo falló, mantener congelado hasta la decisión de
   recuperación (§7).

Procedimiento detallado:

1. **Preflight final** (inmediatamente antes del deploy, dentro de la
   ventana): re-ejecutar `preflight.sql` con los mismos `esperado_*`
   del diagnóstico (re-verificar `inet_server_addr()` por si la sonda
   cambia; la IP del proxy no identifica la rama — usar el hostname
   confirmado). Requisito de salida: `global=LIMPIO`, exit 0.
   `HALLAZGOS`/`NO EVALUABLE`/`DETENIDO` ⇒ parar, no migrar.
   `HALLAZGOS` no admite excepción: la corrección del dato bloqueante y
   su re-verificación requieren la decisión §8.8 antes de reintentar.
2. **Aplicación**: el entrypoint del nuevo contenedor corre
   `php artisan migrate --force` sobre las 8 pendientes
   (`2026_10_29_000001` … `2026_10_31_000001`, en orden de nombre).
   Alternativa de migración manual previa al deploy es decisión
   pendiente (§8); si se elige, debe documentarse quién la ejecuta y
   con qué credencial, sin pasar la URL por línea de comandos ni logs.
3. **Verificación inmediata post-deploy**:
   - `GET /ready` → 200 (healthcheck del contenedor).
   - Re-ejecutar `preflight.sql`: las 8 candidatas `aplicada`, **0
     `pendiente`, 0 `parcial_o_inconsistente`**,
     `datos/esquema/global=LIMPIO`, exit 0. (Antes de la primera
     promoción el estado esperado era 0 `aplicada` + 8 `pendiente`; toda
     mezcla intermedia exige diagnóstico — ver §7.)
   - `migrations` = 39 registros; `batch` coherente con una sola corrida.
   - Tokens: `orders.public_token` no nulo y único en todos los
     pedidos; conteo de NULLs = 0 (o backfill aplicado y re-verificado).
   - Guardas: las 2 funciones `pallet_guard_*` y los 2 triggers
     `trg_*` presentes y `tgenabled='O'`; los 7 CHECK y las FK
     presentes.
   - Fotos/archivos: `storage:link` correcto, una foto existente
     servida por la app (sin exponer URLs en evidencia).
   - Funcionamiento: login, detalle de pedido autenticado (expone el
     token para link/QR), `GET /public/orders/{token}` → 200,
     `GET /public/orders/{code}` → 404 (comportamiento D-006 esperado),
     cola procesando (`failed_jobs` sin crecimiento anómalo),
     file-cleanup corriendo.
   - Smoke de escritura controlado: una operación de negocio de bajo
     riesgo que ejercite un guard (p.ej. ajuste de ítem) si el plan de
     prueba lo autoriza — no inventar datos de negocio sin autorización.

## 6. Transición de enlaces antiguos según D-006

Hechos de D-006 ya decididos:

- La migración `2026_10_29_000002` genera `public_token` opaco (48
  caracteres) para todos los pedidos existentes; los nuevos los crea
  el modelo.
- El código comercial (`orders.code`) **deja de resolver** la vista
  pública: `GET /public/orders/{code}` → 404 tras el deploy.
- El enlace/QR nuevo se construye desde el detalle autenticado del
  pedido, que entrega el token.

**Lo que la ventana debe cubrir (sin inventar):**

- Comunicar a los usuarios **antes** del deploy que los enlaces
  compartidos por código dejan de funcionar y deben regenerarse desde
  la app (canal y texto: decisión pendiente §8).
- No existe tooling de reenvío masivo de enlaces: si se requiere,
  es trabajo adicional a definir, no parte de este runbook.
- Verificación funcional: un token real responde 200 y un código
  responde 404 (ambos comprobables sin datos sensibles en evidencia).
- Los enlaces ya compartidos no se "rescatan": D-006 los invalida
  deliberadamente; quien tenga el enlace nuevo accede hasta rotación
  administrativa (riesgo residual aceptado en D-006).

## 7. Criterios de parada y recuperación según el punto alcanzado

**Tres condiciones distintas (no confundir):**

- **Lote incompleto**: `migrate` se interrumpió o falló a mitad. Cada
  archivo corre en su propia transacción, así que el resultado es una
  mezcla de migraciones `aplicada` (registrada + objetos presentes) y
  `pendiente` (sin registro ni objetos), **sin** necesariamente ninguna
  `parcial_o_inconsistente`. El preflight puede informar
  `esquema=LIMPIO`/`global=LIMPIO` en ese estado, porque `pendiente` es
  también el estado previo esperado — **un lote incompleto no es un
  `LIMPIO` aceptable tras el deploy**: exige diagnóstico y decisión de
  recuperación aunque el veredicto global sea limpio.
- **Incoherencia registro/catálogo de una migración**:
  `parcial_o_inconsistente` (registrada sin objetos, objetos sin
  registro, o trigger inactivo) ⇒ `esquema=HALLAZGOS` ⇒ `global≠LIMPIO`.
- **Datos bloqueantes**: B01–B11 con `ocurrencias > 0` ⇒
  `datos=HALLAZGOS` ⇒ `global≠LIMPIO`.

**Estados de referencia del lote** (resumen de la sección 4 del
preflight): antes de la primera promoción, 0 candidatas `aplicada` y 8
`pendiente` (31 registros históricos en `migrations`); al terminar
correctamente, 8 `aplicada`, 0 `pendiente`, 0 `parcial_o_inconsistente`
y 39 registros en `migrations`. Todo lo demás es un estado intermedio.

| Punto | Condición de parada | Estado de la DB | Recuperación |
|---|---|---|---|
| Pre-ventana (backup, integración, preflight) | Cualquier verificación falla o falta decisión §8 | Intacta (31 migraciones) | Ninguna necesaria; abortar |
| Deploy en curso, `migrate` falla o se interrumpe | Entry point no llega a supervisord/healthcheck; `migrate` aborta o el contenedor muere | **Lote incompleto probable**: mezcla `aplicada`+`pendiente`, posiblemente con `global=LIMPIO`; si además hay deriva, `parcial_o_inconsistente` | Diagnosticar con `preflight.sql` y decidir: (a) forward-fix + reintentar `migrate` (evidencia caso C, PG 17.12 ficticio); (b) restaurar backup y redeploy del SHA anterior. **Controlar los escritores antes de restaurar**: un deploy fallido puede dejar el contenedor anterior activo y escribiendo |
| Deploy OK pero verificación §5 falla | `global≠LIMPIO`, lote incompleto, tokens NULL sin corregir, guardas inactivas, `/ready`≠200 | Esquema migrado total o parcialmente | forward-fix si es acotado; si no, restaurar backup. Código viejo sobre esquema nuevo: los CHECK/triggers nuevos pueden rechazar escrituras del código viejo (ver §4) — evaluar antes de quedarse en viejo |
| Post-verificación OK | — | 8 `aplicada`, 0 `pendiente`, 0 inconsistentes, 39 registros, global LIMPIO | Rollback de código = redeploy del SHA anterior; el esquema es aditivo pero NO simétrico: los triggers/CHECK quedan y pueden rechazar escrituras del código viejo → rollback de código sin rollback de esquema es una decisión de riesgo, no un revert gratis |
| Necesidad de restauración completa | Pérdida/corrupción detectada | — | **Primero controlar los escritores** (el contenedor anterior puede seguir activo tras un deploy fallido). Restaurar backup verificado (§3) + redeploy del SHA anterior; RPO/RTO según decisión §8 — **no ensayado en producción**. Restaurar un backup puede **perder las escrituras posteriores a su punto** y exige reconciliar DB y objetos al mismo punto de recuperación: objetos subidos después del backup quedarían sin fila, y filas restauradas pueden apuntar a objetos nunca subidos |

**Lote incompleto (explícito):** si `migrate` se detuvo a mitad —por
error de una migración o por corte del contenedor— el estado esperado
es `aplicada`+`pendiente` mezcladas, no `parcial_o_inconsistente`. La
evidencia de laboratorio (`INFORME-RECUPERACION-MIGRACION-PARCIAL-CASO-C`,
PG 17.12 ficticio) cubre las dos rutas — completar hacia adelante con
corrección explícita o restaurar el backup previo — pero la elección
depende del punto exacto y del RPO/RTO aprobados; **no reintentar a
ciegas ni borrar objetos a mano**. `parcial_o_inconsistente` sí indica
deriva registro/objeto (o trigger inactivo) y se trata como
`esquema=HALLAZGOS`, nunca como lote incompleto normal.

## 8. Decisiones que requieren respuesta del usuario

Breve; cada una condiciona pasos concretos del runbook:

1. **SHA/ref de release y camino de integración** — los 3 PRs son
   draft y la pila completa aún no llega a la ref que despliega
   producción. Condiciona §2 y todo lo demás: sin SHA final no hay
   preflight válido ni imagen identificable.
2. **RPO/RTO por dato y retención de backups** — condiciona §3 (qué
   backup basta, cuántas restauraciones de prueba, cuánto backup
   conservar) y §7 (qué tan rápido hay que volver).
3. **Autorización de la ventana** (fecha/hora, responsables, canal de
   comunicación a usuarios) — condiciona §4–§6; D-006 obliga a avisar
   el corte de enlaces públicos.
4. **Estrategia de escritores**: ¿ventana con servicio suspendido o
   convivencia breve aceptando 500s acotados por las guardas nuevas?
   Condiciona §4 y la duración real de la ventana.
5. **Backup**: PITR/branch de Neon sólo cubre la DB dentro de su
   retención y en la misma cuenta — no sustituye las copias separadas
   del fallo ni el respaldo de objetos/configuración que exige
   `DO-DR`. Decidir la combinación concreta (dump cifrado externo,
   respaldo de objetos R2, registro de configuración) y su verificación.
   Condiciona §3 y el punto de retorno real de §7.
6. **Migración manual vs. `migrate --force` del entrypoint** — el
   entrypoint migra en cualquier arranque, no sólo en deploy.
   Condiciona §5 y el comportamiento ante reinicios no planificados.
7. **Enlaces públicos**: ¿comunicación manual por usuario o se
   necesita tooling de reenvío masivo? Condiciona §6.
8. **`HALLAZGOS` del preflight final es siempre no-go**: la decisión
   pendiente no es si se ignora la guarda sino **quién investiga el
   dato bloqueante, quién autoriza la corrección y quién verifica el
   reintento** antes de volver a la ventana. Condiciona §5.1.
