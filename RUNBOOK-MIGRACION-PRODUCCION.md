# Runbook — migración `e9af8ab` → candidato en producción

**Consolidación 2026-12-07:** confirmaciones posteriores y pendientes actuales
en PLAN y la última entrada de EJECUCION. Herramientas preparadas:
[paquete versionado](tools/backup-produccion/INTEGRACION.md). Sus ejemplos
conservan rutas históricas; requieren adaptación. No hay backup ni recuperación
productivos acreditados por incorporarlos a Git.

**Revisión 2026-12-10:** reconciliado con la candidata real
`6e2c126b973d2fcc84efb5edbbddc7929bf9b80e`
(`release/migration-preflight-plan`, merge del PR #11). Los hechos de código de
§1 y §4 se re-verificaron contra ese SHA: Dockerfile en la raíz del repo,
`docker-entrypoint.sh` con `migrate --force`, `supervisord.conf` con tres
programas, `routes/console.php` sin scheduler, `/ready` como ping a DB y las
8 migraciones candidatas (39 archivos en total). Los cuatro checks del PR #11
y el probe 8/8 dentro de la imagen son evidencia externa de Codex
([captura](docs/evidencia/2026-12-10-pr11-merge-codex.json)), no ejecución
propia; CI verde no acredita migración ni recuperación productiva.

**Corrección 2026-12-11 (revisión Codex):** §2 — el orden de
propagación de la candidata hacia `hardening/remove-dead-email-verification`
es **PR #3 → #2 → #1** por la pila entonces existente (reemplazada
por #16 → #15 → #14 el 2026-12-11, ver §2), con re-verificación de
checks en cada etapa, declarado como propuesta pendiente de autorización.
§1 y §7 — el entrypoint desplegado `e9af8ab` difiere del candidato:
conserva `RESET_ON_STARTUP=true` → `app:reset --confirm` (borrado) e
`IMPORT_BULTO=true` → `app:import-bulto`, la imagen vieja corre sin
`USER www-data` ni `HEALTHCHECK` y con supervisord de dos programas; se
agrega la lectura de variables del servicio como precondición de
cualquier rollback. §5 paso 3 — se separa el ensayo previo del
procedimiento de restauración de la verificación del artefacto concreto
elegido como punto de recuperación.

**Actualización de integración 2026-12-11:** candidata vigente
`24f85c0fb0a4c4586d34fdf7111e0c335a5f70ed` (merge PR #13; incluye
CommonMark de PR #12 y sesión resiliente/foco de H-056, D-035 aprobada).
Los cuatro checks y el probe 8/8 de ese merge están acreditados por
[la captura externa de Codex](docs/evidencia/2026-12-11-pr13-integracion-codex.json),
SHA-256 `abe59c38…eaba`. El diff `6e2c126..24f85c0` es vacío para
Dockerfile, entrypoint, supervisord, rutas console/web, configuración de
cola y migraciones: se conservan los hechos de runtime/esquema leídos
en la revisión original. Las fechas y capturas de PR #11 de arriba son
históricas; no se presentan como verificación del SHA nuevo. H-062
permanece abierto y la cobertura completa de accesibilidad no está acreditada.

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
| Deploy del **candidato** `24f85c0`: Dockerfile multi-stage PHP 8.4, `USER www-data`, `HEALTHCHECK /ready`; entrypoint ejecuta `php artisan migrate --force` en **cada** arranque del contenedor. El artefacto desplegado `e9af8ab` difiere — ver tabla comparativa abajo | `Dockerfile`, `docker-entrypoint.sh` |
| Runtime del contenedor: `supervisord` con tres programas — `web` (`artisan serve`), `worker` (`queue:work`, driver database), `file-cleanup` (`storage:retry-pending-deletions --watch --interval=600`) | `supervisord.conf` |
| No hay scheduler Laravel: `routes/console.php` no programa tareas; `pallet:archive` es inventario de sólo lectura (D-028) | `routes/console.php`, D-028 |
| `whatsapp-bot/` es legado inactivo, fuera de gates y deploy | `AGENTS.md`, `PLAN.md` |
| Las 8 migraciones candidatas son aditivas: columna `public_token` **nullable** + backfill + unique, tabla `pending_file_deletions`, índices, FK `nullOnDelete`, 7 CHECK agregados `NOT VALID` y **validados en la misma migración** (`VALIDATE CONSTRAINT`), funciones y triggers de guarda, columnas de lease | `database/migrations/2026_10_2[9-31]*.php`; `2026_10_30_000002_add_row_integrity_constraints.php` |

**Re-verificación de código contra `6e2c126` (2026-12-10, lectura local):**

- `Dockerfile` está en la **raíz** del repo (no en `pallet-backend/`):
  multi-stage Node 22 → PHP 8.4-cli-alpine con digests, `USER www-data`,
  `HEALTHCHECK` contra `/ready`, `CMD /docker-entrypoint.sh`.
- `docker-entrypoint.sh`: `package:discover`, `config:clear`/`config:cache`,
  `route:cache`, **`php artisan migrate --force`**, `storage:link`, import
  opcional `IMPORT_BULTO` y `exec supervisord` — migra en **cada** arranque.
- `supervisord.conf`: `web` (`artisan serve`), `worker`
  (`queue:work --sleep=3 --tries=2 --timeout=120 --max-jobs=50`, **sin
  `--force`**) y `file-cleanup`
  (`storage:retry-pending-deletions --watch --interval=600`), todos
  `user=www-data`.
- `routes/console.php` no programa tareas; `pallet:archive` es inventario
  de sólo lectura (D-028). No hay scheduler Laravel.
- `/ready` (`routes/web.php`) ejecuta `select 1` y responde 200/503 —
  readiness mínimo de DB, no verificación de esquema ni de colas.
- `QUEUE_CONNECTION` default `database` (`config/queue.php`,
  `.env.example`); la tabla `jobs`/`failed_jobs` vive en la misma base.
- Migraciones: 39 archivos en el candidato = 31 históricas + las 8
  `2026_10_29_000001`…`2026_10_31_000001`, todas con `down()` implementado.
  `git diff e06dda6…6e2c126 -- pallet-backend/database/migrations` está
  **vacío** al 2026-12-10. Las migraciones históricas difieren de `e9af8ab`
  sólo en formato (Pint) dentro de la pila ya integrada; están registradas
  en producción y no se reejecutan.
- `nixpacks.toml` sigue presente en la raíz junto al `Dockerfile`
  (H-038 abierto); `whatsapp-bot/` permanece fuera de build/deploy.

### Artefacto desplegado `e9af8ab` vs candidato `6e2c126`

Diff verificado por lectura local (`git show`/`git diff
e9af8ab…6e2c126`) el 2026-12-11. La imagen que corre hoy en producción
**no es** el candidato y su arranque tiene efectos que el candidato ya
no tiene:

| Elemento | `e9af8ab` (desplegado) | `24f85c0` (candidato) |
|---|---|---|
| `docker-entrypoint.sh` | `package:discover`, `config:clear`/`config:cache`, `route:cache`, **`migrate --force`**, `storage:link`, `IMPORT_BULTO=true` → `php artisan app:import-bulto`, **`RESET_ON_STARTUP=true` → `php artisan app:reset --confirm`** (borrado destructivo); sin `. /deploy-env.sh` | mismos pasos base + `. /deploy-env.sh` (guarda de depuración productiva); `IMPORT_BULTO` conservado; **`RESET_ON_STARTUP` eliminado** (D-011) |
| `deploy-env.sh` | no existe en ese SHA | presente en raíz, sourced por el entrypoint |
| `Dockerfile` | sin directiva `USER` (procesos como root), sin `HEALTHCHECK` | `USER www-data`, `HEALTHCHECK` contra `/ready` |
| `supervisord.conf` | 2 programas (`web`, `worker`), sin `user=`, sin `file-cleanup` | 3 programas con `user=www-data`, incluido `file-cleanup --watch` |

Consecuencia para rollback (ver §7): un redeploy del SHA anterior
arranca **ese** entrypoint — si `RESET_ON_STARTUP=true` estuviera
definido en el entorno del servicio, el contenedor ejecutaría
`app:reset --confirm` y **borraría la base al iniciar**; si
`IMPORT_BULTO=true`, dispararía una importación no planificada. El
usuario confirmó "reset false e IMPORT_BULTO ausente" (2026-12-07), pero
eso **no es** inspección de la configuración productiva vigente: la
lectura de ambas variables en el servicio Render es precondición
obligatoria antes de cualquier rollback (acción remota de lectura,
§8).

### Verificaciones pendientes (antes o durante la ventana)

- **SHA exacto desplegado** en Render `pallet-control` (dashboard →
  Events/Deploys o logs del contenedor). No asumir que es `e9af8ab`
  sólo porque el esquema coincide.
- **Ref que trackea el servicio** Render productivo y si el deploy es
  automático por push o manual.
- **Origen efectivo de la imagen**: confirmar en Render si se construye
  desde el Dockerfile del repo o se consume una imagen preconstruida,
  junto con sus rutas/overrides. La documentación de Render describe
  esas opciones Docker para PHP; no acredita un selector Nixpacks.
  `nixpacks.toml` declara PHP 8.3 y su consumidor externo sigue sin
  confirmar: H-038 permanece abierto, sin decidir retirarlo ni mantenerlo.
  [Docker en Render](https://render.com/docs/docker).
- **`FILESYSTEM_DISK`/`R2_BUCKET` en producción** (`H-029` pendiente
  productivo).
- **`RESET_ON_STARTUP` e `IMPORT_BULTO` en el entorno del servicio**:
  el usuario confirmó "reset false e IMPORT_BULTO ausente"
  (2026-12-07), pero eso no es inspección de la configuración vigente.
  Verificar ambas variables por nombre en Render antes de cualquier
  deploy o rollback: con la imagen `e9af8ab`, un `RESET_ON_STARTUP=true`
  ejecuta `app:reset --confirm` al arrancar y un `IMPORT_BULTO=true`
  dispara `app:import-bulto` (tabla comparativa de §1).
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
- **SHA candidato a promover**: hoy `24f85c0` en
  `release/migration-preflight-plan` (PR #13 mergeado). La rama que
  despliega producción (`master` u otra) y el camino desde los PR draft
  siguen sin decidirse — es el ítem §8.1 y condiciona todo lo demás.

## 2. Orden de integración de los PR apilados y controles del SHA final

Estado observado el 2026-12-11: candidata `release/migration-preflight-plan`
en `24f85c0` (merge PR #13;
[captura](docs/evidencia/2026-12-11-pr13-integracion-codex.json)). Después,
el usuario autorizó nombres descriptivos sin referencias a agentes y el
reemplazo de la pila: GitHub cerró los PR #1–#3 al renombrar sus ramas
de origen. Se conservan los commits y la historia de esos PRs. Pila actual:

1. **PR #14** (reemplaza #1): `docs/staging-operational-evidence` →
   `hardening/remove-dead-email-verification`, HEAD `3de6e2e`, draft.
2. **PR #15** (reemplaza #2): `security/frontend-dependency-security` →
   `docs/staging-operational-evidence`, HEAD `e06dda6`, draft.
3. **PR #16** (reemplaza #3): `release/migration-preflight-plan` →
   `security/frontend-dependency-security`, HEAD `24f85c0`, draft.

El ruleset `pallet-control-stack-ci` conserva reglas y checks, con el destino
renombrado a `release/migration-preflight-plan`. No se mergeó ninguno de
estos tres PRs ni se desplegó nada. Los nombres actuales son alias de las
ramas históricas; las capturas originales conservan los nombres de su fecha.
Ver [registro](docs/bloques/2026-12-11-branch-naming.json).

**Orden de propagación propuesto (pendiente de autorización, NO
ejecutado):** para llevar la candidata `24f85c0` hacia
`hardening/remove-dead-email-verification` por la pila existente, el
orden es **PR #16 → PR #15 → PR #14** — primero mergear la rama candidata
sobre `security/frontend-dependency-security`, luego el resultado sobre
`docs/staging-operational-evidence` y por último sobre
`hardening/remove-dead-email-verification`. Cada merge produce un HEAD
nuevo en la rama destino: los cuatro checks deben repetirse en verde
sobre el SHA resultante de **cada etapa** antes de avanzar a la
siguiente; no se reutiliza verde de SHAs anteriores ni se asume que un
check verde en la base se traslada al merge. Este orden es una propuesta
documental: este bloque no ejecuta merges ni modifica los PRs, y cada
etapa requiere autorización expresa.

`hardening/remove-dead-email-verification` (`9a1dbd9`) contiene toda la
modernización de hardening; `master` sigue en `e9af8ab` (verificado por
`git ls-remote` el 2026-12-11). La integración completa hacia la ref que
despliega producción (master u otra rama de release) es un paso adicional
no cubierto por estos tres PRs — su camino exacto es decisión pendiente
(§8).

**Controles sobre el SHA final que se despliegue** (acreditar antes de
autorizar la ventana y confirmar en ella que el SHA no cambió):

- **Cuatro checks** en verde sobre **ese SHA exacto**: `ci`,
  `postgres-concurrency` y `container-security` (workflow `Backend CI`;
  `container-security` incluye el paso `Verify Guzzle transport in
  production image`, que corre el probe dentro de la imagen) más
  `project-consistency` (workflow `Project consistency`, sólo
  `pull_request`: control estructural/documental D-034 — no es evidencia
  de runtime, migración ni recuperación). Sobre el candidato actual
  `24f85c0` los cuatro figuran en verde en la evidencia externa del
  PR #13; cualquier HEAD nuevo exige repetirlos — no reutilizar verde de
  SHAs anteriores. CI verde ≠ recuperación productiva.
- `git diff e06dda6…<SHA> -- pallet-backend/database/migrations` sigue
  sin cambios: si el candidato incorpora migraciones nuevas, el paquete
  `preflight.sql` quedó congelado y **debe regenerarse** (GUIA.md §3.2)
  y revalidarse antes de usarlo. Verificado vacío para `6e2c126` el
  2026-12-10 y para `24f85c0` el 2026-12-11; las migraciones históricas difieren de `e9af8ab` sólo en
  formato dentro de la pila ya integrada (ver §1).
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

**Estado de custodia (2026-12-10):** el usuario eligió KeePassXC como
gestor; el instalador fue descargado y verificado, pero la bóveda y el
procedimiento de recuperación **no están acreditados** y no hay
pendrive/disco externo disponible — la ubicación alternativa está
pendiente y el usuario pausó esta dependencia. Sin custodia recuperable
acreditada no hay go para la ventana (ver §8).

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
- El entrypoint del candidato ejecuta `migrate --force` **antes** de
  iniciar la web y poder responder `/ready`. En el flujo zero-downtime
  documentado por Render, la instancia anterior continúa recibiendo
  tráfico mientras inicia la nueva; si ese flujo aplica al servicio,
  puede servir código viejo sobre el esquema en migración. Su
  configuración efectiva no fue inspeccionada. Un fallo puede dejar
  la instancia anterior activa y escribiendo: controlar escritores
  antes de restaurar (§7). Ver
  [secuencia de despliegue](https://render.com/docs/deploys#zero-downtime-deploys)
  y [health checks](https://render.com/docs/health-checks).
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

**Re-verificado contra `6e2c126` el 2026-12-10:** sin cambios — mismos
tres programas supervisord, `queue:work` sin `--force`, `file-cleanup`
en `--watch`, `routes/console.php` sin scheduler y `pallet:archive` de
sólo lectura (D-028).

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
3. **Comprobar recuperación del respaldo concreto elegido**: separar
   dos cosas que no se sustituyen entre sí — (a) el **ensayo previo del
   procedimiento** de restauración, que puede acreditarse antes de la
   ventana en laboratorio o destino aislado, y (b) la **verificación del
   artefacto concreto** que se usará como punto de retorno: hay que
   identificar el snapshot/run y el punto de recuperación exactos (p.ej.
   el dump cifrado producido en el paso 2 con su timestamp e inventario,
   o el branch/point-in-time de Neon con su hora de retorno), restaurar
   **ese** artefacto en un destino aislado y verificar integridad y
   funcionamiento según §3. Un ensayo anterior del procedimiento **no
   prueba por sí solo** que el backup final sea restaurable: la
   verificación debe ejecutarse sobre el artefacto concreto o quedar
   acreditada antes como criterio go/no-go (§8) con evidencia
   específica de ese punto de recuperación. Cualquier alternativa
   (p.ej. confiar sólo en el PITR/branch de Neon sin restaurar el dump
   elegido, o dar por buena una restauración ensayada con datos
   ficticios) queda sujeta al RPO aprobado y a evidencia específica de
   ese punto de recuperación; sin RPO aprobado no hay alternativa
   válida.
4. **Preflight final**: `preflight.sql` con los `esperado_*`
   verificados; salida `global=LIMPIO`, exit 0.
5. **Migración**: `php artisan migrate --force` del nuevo contenedor
   (o migración manual autorizada — decisión §8).
6. **Validación**: verificación inmediata post-deploy (lista de abajo)
   — 8 `aplicada`, 0 `pendiente`, 0 `parcial_o_inconsistente`, 39
   registros en `migrations`.
7. **Reapertura**: sólo tras la validación, reanudar escritores y
   tráfico; si algo falló, mantener congelado hasta la decisión de
   recuperación (§7).

**Procedimiento detallado de los pasos 4 a 6** (los pasos 1–3 se ejecutan
antes según §3–§4):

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

### Límites concretos del rollback (aclaración 2026-12-10)

Volver a una imagen anterior **no revierte por sí solo** esquema, datos ni
efectos externos: sólo cambia el código en ejecución. En concreto, un
redeploy del SHA anterior:

- **Arranque de la imagen anterior con efectos propios:** el entrypoint
  de `e9af8ab` no es el del candidato — conserva `IMPORT_BULTO=true` →
  `php artisan app:import-bulto` y `RESET_ON_STARTUP=true` →
  `php artisan app:reset --confirm` (borrado destructivo), además de
  `migrate --force`, `config:cache`/`route:cache` y `storage:link` en
  cada arranque (diff completo en §1). Antes de autorizar cualquier
  redeploy del SHA anterior es **obligatorio** releer las variables del
  servicio en Render: si `RESET_ON_STARTUP` estuviera en `true`, el
  rollback destruye la base al iniciar el contenedor; si `IMPORT_BULTO`
  estuviera activo, dispara una importación no planificada. La
  confirmación del usuario ("reset false e IMPORT_BULTO ausente",
  2026-12-07) no sustituye esa lectura — la configuración productiva
  no fue inspeccionada. Además la imagen vieja corre sin `USER
  www-data` (root), sin `HEALTHCHECK /ready` y con un supervisord de
  dos programas sin `file-cleanup`: el rollback cambia también el
  posture de runtime, no sólo el código.
- **Esquema:** las 8 migraciones quedan registradas en `migrations` y sus
  objetos persisten — columna `public_token` con backfill y unique,
  índices, FK, los 7 CHECK ya validados, las 2 funciones y 2 triggers, y
  la tabla `pending_file_deletions` con sus columnas de lease. Las 8
  migraciones tienen `down()` implementado en el candidato, pero la
  reversión por `migrate:rollback` **no está ensayada en producción** y con
  la imagen anterior los archivos de esas migraciones no existen: el
  entrypoint viejo ejecuta `migrate --force` pero sólo aplica archivos
  presentes, así que no revierte nada por esa vía. No tratar
  `migrate:rollback` como rollback disponible.
- **Datos:** todo lo escrito después de la migración se conserva.
  Pedidos creados por el código viejo quedan con `public_token` NULL (la
  columna es nullable y el modelo anterior no la genera): sus enlaces
  públicos por token no resuelven, y la vista pública vuelve a aceptar el
  `code` comercial — revertir de facto la protección de D-006.
  `pending_file_deletions` conserva filas que el código viejo no consume.
- **Código viejo sobre esquema nuevo:** los CHECK y triggers ya validados
  rechazan con error escrituras que el código anterior permitiría (p.ej.
  import que reduzca `qty` por debajo de lo asignado → `23514` → 5xx), y
  el código viejo no tiene la disciplina de locks de D-020.
- **Efectos externos:** mensajes de Telegram ya enviados, objetos
  subidos a R2 y jobs de cola no se deshacen; una restauración de backup
  además pierde las escrituras posteriores a su punto y exige reconciliar
  DB y objetos al mismo punto (§3).
- **Conclusión operativa:** el rollback de código es una decisión de
  riesgo que exige ventana y autorización propias —el forward-fix
  compatible suele ser preferible—, nunca un "revert" automático.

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

1. **SHA/ref de release y camino de integración** — la candidata concreta
   hoy es `24f85c0` en `release/migration-preflight-plan` (PR #13 mergeado,
   cuatro checks verdes según evidencia externa); los PR #14–#16 draft y la
   promoción de la pila hacia la ref que despliega producción siguen sin
   decidirse. Condiciona §2 y todo lo demás: sin SHA final no hay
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
9. **Custodia de claves y destinos privados** — KeePassXC elegido por el
   usuario (instalador descargado y verificado); bóveda, procedimiento de
   recuperación y ubicación alternativa (sin pendrive/disco externo
   disponible) pendientes, con el trabajo pausado por el usuario.
   Condiciona §3 y es criterio go/no-go explícito.

### Estado de preparación y clasificación de acciones (actualización 2026-12-11)

**Preparación local (sin acceso remoto):**

- Hecho en este bloque: runbook reconciliado con `24f85c0`, orden de
  ventana con comprobación de recuperación del artefacto concreto
  explícita, límites concretos de rollback (incluida la precondición de
  lectura de `RESET_ON_STARTUP`/`IMPORT_BULTO` en el servicio antes de
  cualquier redeploy del SHA anterior), evidencia histórica del PR #11
  y captura del merge PR #13 incorporadas saneadas.
- Pendiente local: adaptar los ejemplos de `tools/backup-produccion` a
  rutas reales (sin ejecutar), completar el inventario de
  configuración/secretos por nombre (nunca valores), preparar sobre de
  cifrado y destinos privados una vez acreditada la custodia.

**Acciones remotas de lectura (no modifican estado; requieren sesión y
pueden pedir autorización de lectura):**

- Dashboard Render: SHA desplegado exacto, ref que trackea el servicio,
  plan y mecanismos de congelamiento disponibles, `healthCheckPath`
  efectivo, variables de entorno por nombre.
- Consola Neon: retención de Point-in-Time Restore y si el proyecto
  admite branching/snapshots.
- Consola R2: bucket productivo, inventario de objetos y capacidades de
  recuperación/versionado efectivamente disponibles, pendientes de confirmar.
- `gh pr view` / API de GitHub: estado y HEAD de PRs #14–#16 y checks del
  SHA final cuando exista.

La evidencia externa de GitHub del merge PR #13 acredita la candidata,
checks y estado observado de los PR originales #1–#3 en su fecha; el
renombrado posterior queda en su propio registro. No acredita la futura
ref final de release. No se inspeccionaron Render, Neon, R2 ni secretos
en esta integración: sus verificaciones de §1 siguen pendientes.

**Operaciones productivas (autorización expresa independiente por
alcance; ninguna autorizada por este documento):**

- Detener/congelar escritores del servicio.
- Ejecutar backup real (dump cifrado, objetos R2, registro de
  configuración/secretos) y su restauración de prueba en aislado.
- Ejecutar `preflight.sql` final dentro de la ventana.
- Deploy/migración (`migrate --force` del entrypoint o migración manual
  autorizada), validación post-deploy y reapertura.
- Rollback de código o restauración completa (§7) si la validación lo
  exige.

**Criterios go/no-go visibles:**

- **GO requiere todo:** SHA final decidido con los cuatro checks en
  verde sobre ese SHA exacto; custodia de claves recuperable acreditada;
  backup real ejecutado y **el artefacto concreto elegido** (snapshot/run
  y punto de recuperación identificados) restaurado y verificado en
  destino aislado;
  RPO/RTO y retención definidos (ítem 2), ventana y responsables
  definidos (ítem 3); estrategia de escritores elegida (ítem 4); `preflight.sql`
  `LIMPIO` dentro de la ventana.
- **NO-GO automático:** `HALLAZGOS`, `NO EVALUABLE` o `DETENIDO` del
  preflight; lote de migraciones incompleto o inconsistente; backup sin
  restauración verificada; custodia sin acreditar; checks rojos o
  ausentes sobre el SHA exacto; datos bloqueantes B01–B11 sin corregir y
  re-verificar.
