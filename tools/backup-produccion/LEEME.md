# Respaldo productivo Pallet Control — preparación y procedimiento

Preparado el 2026-12-04 sobre la base `88d7136` (worktree
`documentacion-fundacional`, rama `codex/migration-preflight-plan`).
Nada de este directorio está versionado; no contiene secretos.

Este directorio contiene los scripts listos para ejecutar **durante la
ventana de mantenimiento autorizada**. No se ejecutó ningún dump, ni se
descargaron objetos, ni se generaron respaldos reales.

## Contenido

```
pallet-prod-backup-prep/
├── php-dr.ini                  # php.ini del laboratorio (CA bundle Git, ext php84)
├── scripts/
│   ├── backup-common.php       # utilidades compartidas (formato sobre v1, ACL, fingerprints)
│   ├── db-readonly-inventory.php   # inventario read-only (YA EJECUTADO)
│   ├── writers-check.php           # observaciones/conexiones/colas + veredicto de congelamiento
│   ├── db-path-manifest.php        # extrae paths de las 3 tablas de fotos
│   ├── pg-backup-encrypt.php       # pg_dump custom+schema → sobres AES-256-GCM
│   ├── r2-inventory.php            # List/Head del bucket (sólo lectura)
│   ├── r2-object-backup.php        # objetos referenciados → sobre cifrado
│   ├── r2-bucket-backup.php        # bucket completo → sobre cifrado independiente (NUEVO)
│   ├── verify-bucket-backup.php    # verificación local de preservación del bucket (NUEVO)
│   ├── restore-rehearsal.php       # restauración AISLADA verificada (RESTORE_TECHNICO_OK)
│   ├── functional-acceptance.php   # aceptación funcional Laravel/Storage (NUEVO)
│   ├── config-backup-encrypt.php   # respaldo recuperable de configuración (NUEVO)
│   ├── run-window.php              # orquestador stop-on-first-failure (NUEVO)
│   ├── psql-readonly.php           # runner psql read-only (diagnóstico)
│   └── r2-head-debug.php           # diagnóstico Head/List R2
├── freeze-attestation.example.json  # formato de la atestación de congelamiento
├── restore-targets.example.json     # registro de destinos de restauración autorizados
├── window-config.example.json       # configuración del orquestador run-window.php
├── evidence/                   # salidas de las comprobaciones ya hechas
├── validation/                 # harness y fixtures de la validación local (ficticios)
└── runs/<runId>/               # workDir de cada ejecución (se crea)
```

Herramientas (rutas reales de esta estación):

- PHP: `C:/php84/php.exe` — usar siempre `-n -c <este dir>/php-dr.ini`
  (provee curl/openssl/pgsql + CA bundle; sin él falla TLS de cURL).
- PostgreSQL 17: `C:/Users/tomis/tools/pgsql17/pgsql/bin`
  (`pg_dump.exe`/`pg_restore.exe` 17.11; servidor es 17.12 — mismo major,
  diferencia de patch aceptable; si se quiere paridad exacta descargar
  binarios 17.12 antes de la ventana).
- AWS SDK: `pallet-backend/vendor/autoload.php` del worktree.
- Credenciales DB: `PRODUCTION_DATABASE_URL` en
  `C:/Users/tomis/Documents/pallet-dr-lab.env` (verificado).

## Convención de directorios por ejecución

```
workDir = C:/Users/tomis/Documents/pallet-prod-backup-prep/runs/<runId>
keyDir  = C:/Users/tomis/Documents/pallet-prod-backup-runs-keys/<runId>
```

`keyDir` debe quedar **fuera** de `workDir`, fuera del repo y con ACL
restringida (los scripts lo hacen con icacls). Las claves son archivos
binarios de 32 bytes, uno por sobre, nombrados `*-<runId>.bin`.

`runId` formato: `YYYYMMDDTHHMMSSZ-xxxxxxxx` (UTC + 8 hex).

## Fase 0 — antes de la ventana (ya ejecutado)

Comprobaciones de sólo lectura realizadas el 2026-12-04 (evidencia en
`evidence/`):

| Comprobación | Resultado |
|---|---|
| Identidad DB | `neondb` / `neondb_owner` @ `ep-wandering-smoke-aqeojm0u...neon.tech`, PG `17.12 (82f091e)`, esquema `public`, 27 tablas, 31 migraciones (batch 1) |
| TLS | `sslmode=require` en DSN; `pg_stat_ssl.ssl=false` es el tramo proxy→cómputo de Neon (arquitectura serverless), el tramo cliente→proxy va cifrado por exigencia de libpq |
| Referencias de archivos | `pallet_photos`=1 (`pallets/1/a79aebdd-….webp`), `pallet_base_photos`=0, `order_ticket_photos`=0 — total **1 objeto referenciado** |
| Cola | `jobs`=0, `failed_jobs`=0 |
| Tamaño DB | 15 MB total; tabla mayor `products` ~6 MB / ~17k filas |
| Escritores | 0 conexiones cliente ajenas en ese instante, `jobs`=0, `failed_jobs`=0 — **observación puntual, NO congelamiento**: el script corregido reporta `NO_VERIFICADO` sin atestación operativa (ver Fase 1) |
| R2 prod | **SIN ACCESO**: credenciales de `pallet-dr-lab.env` son del bucket `pallet-control-staging`; `ListObjectsV2`/`HeadBucket` sobre `pallet-control` → 403 AccessDenied (control: mismo archivo funciona sobre staging) |

## Validación local de los scripts (2026-12-04)

Prueba de humo completa del camino DB sobre el clúster desechable del
laboratorio (`pallet-dr-lab/20261203T015349Z-fe9ccbf7/pgdata`, PG 17.11,
127.0.0.1:55432 — arrancado y vuelto a detener; bases `smoke_src`/`smoke_dst`
creadas y eliminadas):

- `pg-backup-encrypt.php` → dump custom 5.9 kB + schema → 2 sobres
  AES-256-GCM + llaves en directorio separado + manifiesto con
  `verification_snapshot` (conteos y secuencias).
- `restore-rehearsal.php` → `RESTORE_OK`: pg_restore en base vacía,
  esquema `raw_identical`, 3 tablas comparadas, secuencias OK, 0 objetos,
  0 remapeos, guards reportados. Evidencia en `runs/smoke-20261204-t02/`
  (`restore-report.json`, sobres cifrados de datos ficticios).
- Hallazgo corregido durante la prueba: pg_dump ≥17.6 emite token
  `\restrict`/`\unrestrict` aleatorio por ejecución — ambos dumps de
  schema usan `--restrict-key=palletprodbackupfixedkey17` para que la
  comparación sea determinista (mismo recurso que el ensayo).
- El camino de objetos R2 no se probó de nuevo (escribe en bucket);
  reutiliza las funciones ya acreditadas del ensayo `20261203T015349Z`.
- `r2-object-backup.php` y `r2-inventory.php` sólo se ejecutaron en modo
  List/Head; la descarga en producción queda para la ventana.

### Validación de los scripts corregidos (2026-12-04, datos ficticios)

Segunda pasada sobre el mismo clúster desechable (`val_src_01` →
`val_dst_01`, PG 17.11, 127.0.0.1:55432; objetos ficticios en
`validation/objects-src/`; paquete de objetos generado por el harness
`validation/make-object-run.php` que reproduce el formato exacto del
sobre de `r2-object-backup.php` sin tocar R2):

- **Camino feliz `val-h05`**: writers-check con atestación →
  `CONGELAMIENTO_ATTESTED`; pg-backup con `verification_snapshot`
  completo (11 tablas, fingerprints SHA256 de filas, 11 secuencias);
  restore → `RESTORE_TECHNICO_OK` (esquema raw idéntico, 0 diferencias
  de conteo/contenido/secuencias, 4 objetos verificados SHA256,
  remapeo transaccional); functional-acceptance →
  `FUNCTIONAL_ACCREDITED` (modelos Laravel + Storage disk local).
- **Negativos verificados** (todos FAIL/NO_VERIFICADO, exit≠0):
  verificación ausente e incompleta; fila alterada con mismo conteo
  (fingerprint distinto detectado); tag GCM truncado y ciphertext
  sobre-modificado (rechazo antes de descifrar / GCM inválido);
  fallo de escritura en destino; reutilización de run; destino no
  autorizado y bucket productivo prohibido; cero conexiones sin
  atestación → `NO_VERIFICADO` (nunca `frozen=true`).
- **Orquestador `run-window.php`**: aborta en el primer paso fallido
  (`WINDOW_ABORTED`, evidencia en `window-run-report.json`); con
  `skip_object_backup=true` completa la parte DB y lo declara.

### Segunda revisión local (2026-12-05, datos ficticios)

Correcciones adicionales verificadas sobre el mismo clúster:

- **Validación previa de destinos**: `restore-rehearsal.php` ahora
  resuelve y verifica DB (autorización nominal host/puerto/base/rol en
  `database_targets`) y objetos antes de `pg_restore`. Los negativos de
  destino no autorizado, bucket prohibido, DB no autorizada y root
  inválido fallan con **0 tablas** en la base destino (cero escrituras).
- **Resultado completo vs. parcial**: `run-window.php` distingue
  `WINDOW_OK` (production completa), `WINDOW_OK_VALIDACION`,
  `WINDOW_PARTIAL` (fases omitidas declaradas) y `WINDOW_ABORTED`.
  `mode=production` rechaza omisiones de objetos/config-backup antes de
  iniciar.
- **Informe funcional preservado**: repetir `functional-acceptance.php`
  rechaza sin tocar el informe previo (hash intacto); el rechazo queda
  en `functional-acceptance-report-failed-*.json`.
- **Contenido real alterado**: fila ficticia modificada (mismo conteo,
  fingerprint original en manifiesto) → diferencia de contenido
  detectada antes del remapeo.
- Camino feliz `val-h06`: `RESTORE_TECHNICO_OK` +
  `FUNCTIONAL_ACCREDITED` tras las correcciones.

### Ampliación bucket completo (2026-12-05, datos ficticios/mocks)

- Nuevo `r2-bucket-backup.php`: `ListObjectsV2` fresco dentro de la
  ventana + `HeadObject`/`GetObject` de **cada** objeto listado →
  `bucket-backup.encrypted.json` independiente, con el mismo
  `recovery_id` del run. Clasifica `referenced` vs `preserved_only`
  desde `db-path-manifest.json` (sólo para etiquetar; el inventario se
  repite en la ventana, no se usa la lista previa de 13 objetos). Si
  cualquier `Head`/`Get` falla, el run aborta antes de declarar el
  respaldo completo.
- Nuevo `verify-bucket-backup.php`: descifra el sobre y escribe una
  copia local privada `bucket-full/<runId>/<clave-original>` en un
  `verifyRoot` dedicado. No conecta DB ni aplicación, no publica
  objetos y **no crea referencias**; los `preserved_only` quedan sólo
  preservados (no se reincorporan automáticamente ni se borran del
  origen).
- Mock local `validation/mock-r2-s3.php` + `mock-r2-objects*.json`
  (7 objetos ficticios: 4 referenciados + 3 sólo preservados con rutas
  anidadas). `val-r2-mock*.env` declara `R2_MOCK_LOCAL=1` y sólo se
  acepta con endpoint `http://127.0.0.1`/`localhost`; nunca aplica a
  endpoints remotos.
- Resultados: `val-b01` backup de 7 objetos OK → `verify-bucket-backup`
  `BUCKET_PRESERVED_VERIFIED` (4 `referenced` + 3 `preserved_only`,
  SHA256/tamaños exactos, rutas anidadas preservadas). `val-n11` con
  `GetObject` fallido → exit 1 y **sin** sobre/resultados (no declara
  completo). `val-w12b` (`run-window`, mode=validation) → paso
  `r2_bucket_backup` exit 0 dentro de `WINDOW_PARTIAL` (object backup
  omitido). `window-config-prod-bucket-bad.json` → `mode=production`
  rechaza `skip_bucket_backup=true` antes de crear el run.
- Nota: el primer intento `val-w12` abortó en `writers_check_pre`
  porque el clúster PG local de validación estaba detenido; se arrancó
  y se repitió como `val-w12b`.

## Fase 1 — congelamiento (ventana)

1. **Render dashboard**: suspender el servicio `pallet-control`
   (misma cuenta donde ya se suspendió el bot de WhatsApp). Un solo
   contenedor ⇒ se detienen juntos `web`, `worker` y `file-cleanup`.
   Anotar hora UTC exacta.
2. **Crear la atestación de congelamiento**: archivo JSON (formato en
   `freeze-attestation.example.json`) que registre QUIÉN verificó la
   suspensión, CUÁNDO (UTC) y sobre QUÉ base (servicio suspendido en
   Render, workers detenidos, sin escritores conocidos). La atestación
   es la evidencia operativa; las observaciones SQL no la sustituyen.
3. **Verificar congelado**:

   ```
   C:/php84/php.exe -n -c php-dr.ini scripts/writers-check.php ^
     C:/Users/tomis/Documents/pallet-dr-lab.env --assert ^
     --freeze-attestation <ruta>/freeze-attestation-<runId>.json
   ```

   El veredicto es `CONGELAMIENTO_ATTESTED` sólo si la atestación es
   válida **y** las observaciones son coherentes. Si falta la
   atestación o es inválida → `NO_VERIFICADO` y exit≠0: **no continuar**.
   Cero conexiones + colas vacías sin atestación NO es congelamiento.
   `jobs`/`failed_jobs` se reportan como estado de colas; `failed_jobs`
   no implica escritor activo y **no se borran** para satisfacer la
   comprobación. Los snapshots READ ONLY no impiden reconexiones:
   la atestación debe cubrir toda la ventana de respaldo.
4. **Punto de retorno Neon** (consola Neon, proyecto `pallet_control`,
   rama `production`): crear **branch** `dr-pre-migration-<fecha>` o
   **snapshot manual** (Free: 1 snapshot, historia instantánea 6 h).
   Es complementario del dump, no sustituto (DO-DR: misma cuenta/proveedor).
5. Confirmar en Render que el servicio figura `Suspended` y que
   Auto-Deploy sigue `Off` (evita deploys durante la ventana).

## Fase 2 — backup (ventana, escritores congelados)

**Vía recomendada — orquestador `run-window.php`** (stop-on-first-failure:
cualquier paso con exit≠0 aborta la ventana y lo registra en
`window-run-report.json`; no continúa "por si acaso"):

```bat
set PHP=C:/php84/php.exe -n -c C:/Users/tomis/Documents/pallet-prod-backup-prep/php-dr.ini
copy window-config.example.json C:/Users/tomis/Documents/pallet-prod-backup-prep/window-config-<runId>.json
:: editar: freeze_attestation, run_id (null = autogenerar), env_export_file si aplica
%PHP% scripts/run-window.php C:/Users/tomis/Documents/pallet-prod-backup-prep/window-config-<runId>.json
```

Secuencia que ejecuta (en orden, abortando al primer fallo):

1. `writers-check.php --assert` (pre) — exige atestación válida.
2. `db-path-manifest.php` — referencias de archivos (read-only).
3. `pg-backup-encrypt.php` — dump+schema → sobres + fingerprints.
4. `r2-object-backup.php` — objetos referenciados → sobre (salvo
   `skip_object_backup=true`).
5. `r2-bucket-backup.php` — bucket completo → sobre independiente (salvo
   `skip_bucket_backup=true`).
6. `writers-check.php --assert` (post) — re-verifica que siguió
   congelado durante toda la ventana.
7. `config-backup-encrypt.php` — sólo si `env_export_file` está provisto.

**Modos (`mode` en window-config)**:

- `production` (default): exige `skip_object_backup=false`,
  `skip_bucket_backup=false` **y** `env_export_file` provisto.
  Cualquier omisión se rechaza antes de iniciar la ventana; si falta o
  falla el respaldo completo del bucket, la ventana aborta y **no** se
  declara `WINDOW_OK`. Sólo un run completo emite `WINDOW_OK`.
- `validation`: permite omisiones para probar el procedimiento. El
  resultado distingue `WINDOW_OK_VALIDACION` (todas las fases corridas;
  no es ventana productiva) de `WINDOW_PARTIAL` (fase(s) omitida(s),
  declarado en `omitted_phases`/`complete` del JSON). `WINDOW_ABORTED`
  ante cualquier fallo (stop-on-first-failure).

**Vía manual** (equivalente, mismo orden y mismos flags):

```bat
set PHP=C:/php84/php.exe -n -c C:/Users/tomis/Documents/pallet-prod-backup-prep/php-dr.ini
set SCR=C:/Users/tomis/Documents/pallet-prod-backup-prep/scripts
set ENV=C:/Users/tomis/Documents/pallet-dr-lab.env
set PGBIN=C:/Users/tomis/tools/pgsql17/pgsql/bin
set BACKEND=C:/Users/tomis/.codex/worktrees/documentacion-fundacional/pallet-control/pallet-backend
set RUNID=20261210T030000Z-a1b2c3d4
set WORK=C:/Users/tomis/Documents/pallet-prod-backup-prep/runs/%RUNID%
set KEYS=C:/Users/tomis/Documents/pallet-prod-backup-runs-keys/%RUNID%
set ATTEST=C:/Users/tomis/Documents/pallet-prod-backup-prep/freeze-attestation-%RUNID%.json

:: 0) writers-check --assert con atestación (pre)
%PHP% %SCR%/writers-check.php %ENV% --assert --freeze-attestation %ATTEST%

:: 1) Referencias de archivos (read-only)
%PHP% %SCR%/db-path-manifest.php %ENV% %WORK%/db-path-manifest.json

:: 2) Dump DB + schema, sobres AES-256-GCM
%PHP% %SCR%/pg-backup-encrypt.php %ENV% %PGBIN% %RUNID% %WORK% %KEYS%

:: 3) Objetos R2 referenciados, sobre AES-256-GCM + inventario List-only
%PHP% %SCR%/r2-object-backup.php C:/Users/tomis/Documents/pallet-prod-r2.env ^
  %WORK%/db-path-manifest.json %BACKEND% pallet-control %RUNID% %WORK% %KEYS%

:: 4) Bucket R2 completo, sobre AES-256-GCM independiente (mismo runId)
%PHP% %SCR%/r2-bucket-backup.php C:/Users/tomis/Documents/pallet-prod-r2.env ^
  %WORK%/db-path-manifest.json %BACKEND% pallet-control %RUNID% %WORK% %KEYS%

:: 5) Re-verificar congelamiento (post) — si falla, el run NO es consistente
%PHP% %SCR%/writers-check.php %ENV% --assert --freeze-attestation %ATTEST%
```

Notas:

- `pg-backup-encrypt.php` genera `postgresql-backup.encrypted.json`,
  `postgresql-schema-backup.encrypted.json`, `pg-backup-manifest.json`
  (con `verification_snapshot`: conteos + **fingerprints SHA256 de filas**
  + secuencias — captura fatal-on-incomplete) y borra los dumps en claro.
- `r2-object-backup.php` genera `object-backup.encrypted.json`,
  `object-manifest-plaintext-copy.json`, `bucket-inventory.json`,
  `object-backup-results.json`. Requiere credenciales R2 **productivas**.
- `r2-bucket-backup.php` genera `bucket-backup.encrypted.json`,
  `bucket-manifest-plaintext-copy.json`, `bucket-inventory-window.json`,
  `bucket-backup-results.json` y `bucket-backup-key-<runId>.bin`.
  Vuelve a listar el bucket dentro de la ventana (los 13 objetos del
  inventario previo son sólo una observación, no una lista fija) y
  etiqueta cada objeto como `referenced` o `preserved_only`. Los
  `preserved_only` se conservan cifrados pero **no** crean filas, **no**
  se reincorporan automáticamente a la aplicación y **no** se borran del
  bucket origen.
- Si el `writers-check` post reporta `NO_VERIFICADO` o detecta
  reconexiones, el run queda invalidado: la ventana de consistencia se
  rompió y hay que repetir backup completo con nueva atestación.
- Ningún paso sobrescribe: runs, claves y sobres existentes abortan
  (cada ejecución usa un `runId` nuevo).

## Fase 3 — copia externa y custodia de claves

Entregables del run: sobres `.encrypted.json` + manifiestos en `workDir`;
claves `.bin` en `keyDir`.

Separación real exigida por DO-DR (fuera de Neon **y** de la cuenta
Render):

- **Sobres → Google Drive (carpeta privada)**: copiar a
  `https://drive.google.com/drive/folders/1TAaKeiYnil3yRwvAdXozkpg0JMnC_oGz`
  sólo los entregables del run que no son claves ni exports en claro:
  - sobres: `postgresql-backup.encrypted.json`,
    `postgresql-schema-backup.encrypted.json`, `object-backup.encrypted.json`,
    `bucket-backup.encrypted.json` y `config-backup.encrypted.json` (si
    hubo `env_export_file`);
  - manifiestos/evidencia saneada: `pg-backup-manifest.json`,
    `object-manifest-plaintext-copy.json`,
    `bucket-manifest-plaintext-copy.json`, `config-backup-manifest.json`,
    `db-path-manifest.json`, `bucket-inventory.json`,
    `bucket-inventory-window.json`, `object-backup-results.json`,
    `bucket-backup-results.json`, `window-run-report.json` y
    `logs/events.jsonl`.
  Nunca en el mismo bucket `pallet-control` ni en Neon.
- **Claves → gestor de contraseñas del usuario (fuera de Drive)**:
  custodiar los `.bin` de `keyDir` (`postgresql-backup-key-<runId>.bin`,
  `postgresql-schema-key-<runId>.bin`, `object-backup-key-<runId>.bin`,
  `bucket-backup-key-<runId>.bin` y `config-backup-key-<runId>.bin` si
  aplica). Cada clave descifra sólo su sobre (AAD con `runId`); quien
  tenga sólo sobres no puede leerlos y quien tenga sólo claves no tiene
  datos.
- **Excluir de la copia a Drive**: claves `.bin`, el `env_export_file`
  fuente (export en claro), `backup-work/`, `object-inputs/`,
  `restore-input/`, dumps intermedios, la copia local de preservación
  `<verifyRoot>/bucket-full/` (bytes de objetos en claro) y cualquier
  archivo no listado.
- **Neon branch/snapshot**: punto de retorno intra-cuenta, ventana 6 h.
- **Configuración**: un **inventario de nombres** de variables no es un
  respaldo recuperable — sin los valores no se puede reconstruir el
  servicio. `config-backup-encrypt.php` produce un sobre cifrado
  recuperable a partir de un export de variables del entorno
  (`env_export_file`, línea `NOMBRE=valor` por variable; el archivo
  fuente se crea el día de la ventana desde el dashboard de Render y se
  custodia aparte, nunca en el repo). Incluye `APP_KEY` y demás secretos:
  el sobre viaja a la misma custodia externa que los demás sobres y su
  clave `.bin` a la custodia separada. **Custodia de APP_KEY**: la
  aplicación no arranca sin ella (sesiones/cifrado); si se pierde, las
  sesiones y datos cifrados son irrecuperables aunque DB y objetos
  estén intactos. El export NO se realiza ahora — queda documentado
  para la ventana.
- Registro de la ejecución en `window-run-report.json` (si se usó el
  orquestador) o en los `*-manifest.json`/`logs/events.jsonl` del run.

## Fase 4 — restauración aislada (ensayo, post-backup o post-incidente)

Requiere: `workDir`+`keyDir` del run, `RESTORE_DATABASE_URL` en un env
aparte (base vacía: clúster PG17 local desechable, branch Neon de
prueba u otro proyecto — **nunca** el host productivo) y un **registro
de destinos autorizados** (`restore-targets.example.json` como molde).

**Destinos de objetos — autorización explícita, no lista de prohibidos:**

- El ensayo exige un registro JSON que nombre los destinos autorizados
  con `authorized:true` + `isolation_basis`. `restore-rehearsal.php` y
  `functional-acceptance.php` rechazan cualquier destino no listado y
  verifican identidad/aislamiento antes de escribir.
- **Destino DB — autorización nominal**: el mismo registro lleva
  `database_targets` con `host`/`puerto`/`base`/`rol` exactos +
  `isolation_basis`. `RESTORE_DATABASE_URL` debe coincidir con una
  entrada autorizada; no basta con excluir producción. La verificación
  se hace **antes de conectar**.
- **Orden de validación**: `restore-rehearsal.php` resuelve y verifica
  AMBOS destinos (DB y objetos) antes de ejecutar `pg_restore` o
  escribir datos restaurados — un destino no autorizado produce **cero
  escrituras** en DB y objetos (fase `destinations_validated` del
  reporte).
- **Staging `pallet-control-staging` NO es destino por defecto**: los
  ensayos previos acreditaron **lectura pública** de objetos allí —
  subir fotos reales ahí las expondría. Sólo puede autorizarse si se
  crea un prefijo/bucket privado verificado o un bucket dedicado.
- **Alternativa recomendada — destino local privado**: disco local
  fuera del repo/workDir/keyDir con ACL de usuario (validado en
  `val-h05`). Para producción puede autorizarse después un bucket
  privado dedicado; no hay integración productiva en este paquete.
- El bucket `pallet-control` (producción/origen) está prohibido siempre.

```bat
set PHP=C:/php84/php.exe -n -c C:/Users/tomis/Documents/pallet-prod-backup-prep/php-dr.ini
set SCR=C:/Users/tomis/Documents/pallet-prod-backup-prep/scripts
set PGBIN=C:/Users/tomis/tools/pgsql17/pgsql/bin
set BACKEND=C:/Users/tomis/.codex/worktrees/documentacion-fundacional/pallet-control/pallet-backend
set WORK=C:/Users/tomis/Documents/pallet-prod-backup-prep/runs/%RUNID%
set KEYS=C:/Users/tomis/Documents/pallet-prod-backup-runs-keys/%RUNID%
set TARGETS=C:/Users/tomis/Documents/pallet-prod-backup-prep/restore-targets-<fecha>.json

:: 1) Restauración técnica (DB + objetos + remapeo)
%PHP% %SCR%/restore-rehearsal.php %WORK% %KEYS% %PGBIN% ^
  C:/Users/tomis/Documents/pallet-restore-target.env ^
  %TARGETS% %BACKEND% dr-restore/%RUNID% --target <id-autorizado>

:: 2) Aceptación funcional — OBLIGATORIA para declarar recuperación
::    funcional acreditada (Laravel/modelos/Storage; sin integraciones
::    productivas: cola sync, cache array, sin Telegram/OCR)
%PHP% %SCR%/functional-acceptance.php %WORK% %BACKEND% ^
  C:/Users/tomis/Documents/pallet-restore-target.env %TARGETS% --target <id-autorizado>
```

`pallet-restore-target.env` (crear el día del ensayo):

```
RESTORE_DATABASE_URL=postgresql://<user>:<pass>@<host-aislado>:5432/<db-vacia>?sslmode=require
```

`restore-rehearsal.php`: valida formato/algoritmo/base64 estricto/clave
32B/IV 12B/tag GCM 16B de cada sobre **antes** de descifrar →
**resuelve y verifica todos los destinos autorizados** (DB: coincidencia
exacta host/puerto/base/rol en `database_targets`; objetos: spec +
aislamiento/identidad del destino elegido) → `pg_restore` en base vacía
verificada → compara esquema conservando el **diff crudo** (sólo
equivalencias justificadas pueden canonicalizar) → compara conteos +
**fingerprints SHA256 de filas** + secuencias del
`verification_snapshot` (captura incompleta = FAIL) → escribe objetos
en el destino autorizado bajo `dr-restore/<runId>/` verificando SHA256 →
remapea `path` en las 3 tablas de fotos (transaccional) → escribe
`restore-report.json` y `path-map.json`.

`functional-acceptance.php` nunca sobrescribe un
`functional-acceptance-report.json` existente: un reintento rechazado se
guarda en `functional-acceptance-report-failed-<ts>-<rand>.json` y el
informe previo queda intacto.

**Copia de preservación del bucket completo (opcional, local)**:
`verify-bucket-backup.php` descifra `bucket-backup.encrypted.json` con
`bucket-backup-key-<runId>.bin` y escribe una copia privada en
`<verifyRoot>/bucket-full/<runId>/<clave-original>` (verificación SHA256
por objeto). No conecta DB ni aplicación, no publica nada y **no crea
referencias**: los objetos `preserved_only` quedan sólo preservados —
no se reincorporan automáticamente ni se borran del bucket origen.
`<verifyRoot>` debe ser un directorio local privado dedicado, fuera del
repo/workDir/keyDir y de cualquier worktree git.

**Semántica de resultados**:

- `RESTORE_TECHNICO_OK` = DB+esquema+filas+secuencias+objetos+remapeo
  verificados. **NO** acredita recuperación funcional.
- `FUNCTIONAL_ACCREDITED` (de `functional-acceptance.php`) = modelos
  Eloquent, Storage disk y coherencia de paths contra la base y destino
  restaurados. Sólo **ambos** acreditan recuperación funcional.

**Al reanudar el servicio — advertencia de entrypoint**: el
`docker-entrypoint.sh` de la imagen ejecuta `php artisan migrate --force`
en CADA arranque de contenedor (y `app:import-bulto` si
`IMPORT_BULTO=true`). Reanudar una **imagen vieja** no es inocuo: corre
las migraciones del código VIEJO contra la base restaurada/candidata.
Conservar la distinción código-viejo vs candidato: restaurar datos con
el código que corresponde a esos datos (o verificar que las migraciones
del entrypoint son compatibles) antes de reanudar. `RESET_ON_STARTUP=true`
borra todos los datos — nunca usarlo en la ventana.

**Integraciones**: la base y bucket restaurados NO deben conectarse a
Telegram productivo, OCR productivo ni credenciales productivas
(restricción explícita del encargo). `functional-acceptance.php` corre
Laravel en memoria con `QUEUE_CONNECTION=sync`, `CACHE_STORE=array` y el
destino autorizado — nunca con secretos productivos.

## Fase 5 — reapertura

Sólo tras backup verificado (sobres + `restore-report.json` OK en ensayo
previo) y decisión de migración: reanudar servicio en Render, confirmar
`/ready`/tráfico, `writers-check.php` report mode muestra conexiones
nuevas, cola drenando.

## Accesos faltantes (bloquean Fase 2 paso 3)

- **`pallet-control` (R2 producción)**: ya existe
  `C:/Users/tomis/Documents/pallet-prod-r2.env` con `R2_BUCKET=pallet-control`
  (verificado 2026-12-05; no imprimir secretos). El inventario read-only
  usó `ListObjectsV2` + `HeadObject`; el respaldo de la ventana añade
  `GetObject` sólo sobre los objetos listados, dentro del congelamiento.
- **Dónde están**: `pallet-prod-r2.env` (R2 prod) y `pallet-dr-lab.env`
  (DB). Nunca en el repo ni en tickets; `run-window.php` los referencia
  por ruta en `window-config`, no copia valores.
- **Restauración aislada**: el bucket `pallet-control-staging` ya NO es
  destino por defecto (lectura pública acreditada en ensayos previos —
  ver Fase 4). Se prefiere el destino local privado; si se autoriza un
  bucket S3 aislado debe ser privado y quedar en el registro de
  destinos. Se necesita `RESTORE_DATABASE_URL` apuntando a un PG vacío
  (local o branch Neon).
- **Registro de alcance**: durante la preparación se realizó una
  operación `Head`/`List` adicional sobre `pallet-control-staging` que
  **excedió el alcance autorizado** del bloque (sólo lectura, sin
  escritura ni descarga); se registra para trazabilidad y **no se
  repite**. El 2026-12-05 sí se ejecutó el inventario read-only
  **autorizado** de `pallet-control` (`ListObjectsV2` paginado +
  `HeadObject`; sin `GetObject`, descargas ni escrituras): 13 objetos /
  10.663.806 bytes, 1 clave referenciada por las tres tablas de fotos y
  12 objetos sin referencia en esas tablas (no asumidos descartables).
  Evidencia saneada fuera del repo en
  `C:/Users/tomis/Documents/pallet-prod-r2-inventory-20261205T002805Z`.
  La aplicación siguió activa: fue un snapshot puntual y **no**
  demuestra congelamiento ni consistencia de backup.

## Lo que NO cubre este paquete

- Copias programadas/automatizadas (DO-DR pide automatización — decisión
  de recurrencia pendiente,Runbook §8).
- Respaldos de `sessions`, `cache`, `jobs` sí están dentro del dump DB.
- El servicio whatsapp-bot está suspendido y fuera de alcance.
- No se verificó acceso a consola Neon/Render (acciones del usuario).
