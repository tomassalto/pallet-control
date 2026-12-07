# Informe de correcciones y validación — pallet-prod-backup-prep

Fecha: 2026-12-04 · Base repo: `88d7136adb054e00dff6953d2a545f56de47a051`
Alcance: sólo `C:/Users/tomis/Documents/pallet-prod-backup-prep/`.
Sin backups reales, sin DB/R2 remotos, sin cambios de servicios,
sin commits/push/merge/deploy. Evidencia previa conservada
(`evidence/`, `runs/smoke-*`, `runs-keys/smoke-*`).

Manifiesto SHA256 de scripts/procedimiento: `MANIFIESTO-SHA256.txt`.

## 1. Correcciones por requisito

### 1. Congelamiento (`writers-check.php` — reescrito)

- Separación explícita en el reporte: `connection_observations`
  (muestras de `pg_stat_activity`), `queue_state` (`jobs`,
  `failed_jobs`) y `freeze_evidence` (atestación operativa).
- Sin `--freeze-attestation` válida → `freeze_verdict=NO_VERIFICADO`,
  exit≠0. **Nunca** `frozen=true` sin evidencia de suspensión.
- `failed_jobs` documentado como filas inertes; no se borran jobs ni
  failed_jobs. Nota de que los snapshots READ ONLY no impiden
  reconexiones.

### 2. Integridad y restauración

- `pg-backup-encrypt.php`: la captura de verificación
  (`table_counts` + `table_fingerprints` SHA256 de filas vía
  `row_to_json` canónico + `sequence_states`) es **fatal-on-incomplete**;
  no continúa con arrays vacíos tras advertencia. Limpieza de
  intermedios en claro garantizada en éxito y fallo.
- `restore-rehearsal.php` (reescrito): exige `verification_snapshot`
  completo antes de comparar; compara esquema con **diff crudo
  conservado** (sólo equivalencias justificadas listadas pueden
  canonicalizar) y filas por fingerprint determinista, además de
  conteos y secuencias, **antes** de cualquier remapeo.
- Restauración técnica (`RESTORE_TECHNICO_OK`) separada de aceptación
  funcional: nuevo `functional-acceptance.php` (bootstrap Laravel en
  memoria, `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`, sin
  integraciones productivas) que emite `FUNCTIONAL_ACCREDITED`.
  Sólo ambos resultados acreditan recuperación funcional.

### 3. Archivos, claves y cifrado (`backup-common.php`)

- `assert_outputs_fresh`: ningún run, clave o respaldo se sobrescribe.
- `assert_key_dir_isolated`: keyDir resuelto, disjunto de workDir,
  fuera del repo y de raíces prohibidas (verificado con git worktree).
- `write_file_all`: escritura completa verificada por tamaño; modo
  exclusivo `x` para salidas que no deben existir.
- ACL obligatoria (`acl_restrict_or_fail`): icacls Windows con
  `(R,W,DE)` propagado — corregido un fallo real donde los
  intermedios no podían borrarse por falta del derecho DELETE.
- `decrypt_envelope_to_bytes`: valida formato `pallet-prod-backup-
  encryption-v1`, algoritmo AES-256-GCM, base64 canónico estricto,
  clave exactamente 32B, IV 12B, tag GCM 16B y AAD **antes** de
  descifrar.
- Intermedios en claro en `backup-work/` con ACL restringida y borrado
  en `finally` (éxito y fallo), preservando evidencia saneada.

### 4. Destinos de recuperación

- Registro explícito de destinos autorizados
  (`load_restore_targets_registry` / `select_restore_target`): sin
  `authorized:true` + `isolation_basis` no hay destino; `--target <id>`
  obligatorio si hay más de uno. Verificación de identidad/aislamiento
  antes de escribir; prohibidos `pallet-control` (producción) siempre.
- Staging `pallet-control-staging` **no** es destino por defecto
  (lectura pública acreditada en ensayos previos). Alternativa
  validada: destino `local` privado fuera del repo/workDir/keyDir.
  Sin integraciones productivas.

### 5. Procedimiento ejecutable

- Nuevo `run-window.php`: orquestador con **stop-on-first-failure**;
  secuencia writers-check(pre) → db-path-manifest → pg-backup →
  r2-object-backup → writers-check(post) → config-backup (opcional);
  `window-run-report.json` + `logs/events.jsonl` como evidencia.
- Nuevo `config-backup-encrypt.php`: respaldo **recuperable** de
  configuración (sobre cifrado con la misma custodia que los datos)
  vs. inventario de nombres. `APP_KEY` incluido: documentada su
  custodia en LEEME §Fase 3; el export se realiza el día de la
  ventana, no ahora.
- LEEME.md corregido: atestación obligatoria, orquestador, registro de
  destinos, aceptación funcional obligatoria, advertencia del
  entrypoint (`docker-entrypoint.sh` ejecuta `migrate --force` en cada
  arranque — imagen vieja ≠ inocua), y registro del Head/List staging
  que excedió el alcance (no repetir).

## 2. Validación local (datos ficticios / mocks)

Entorno: clúster PG17 desechable `127.0.0.1:55432`, bases
`val_src_01`→`val_dst_01`, 11 tablas ficticias + 3 tablas de fotos
con 4 objetos ficticios (`validation/`). Paquete de objetos generado
por `validation/make-object-run.php` (mismo formato de sobre que
`r2-object-backup.php`, sin tocar R2).

| Escenario | Resultado |
|---|---|
| Camino feliz `val-h05` | writers `CONGELAMIENTO_ATTESTED` → backup OK → `RESTORE_TECHNICO_OK` (esquema idéntico, 0 diffs conteo/contenido/secuencias, 4 objetos SHA256, remapeo OK) → `FUNCTIONAL_ACCREDITED` |
| Verificación ausente | FAIL "captura de verificación ausente" |
| Verificación incompleta (fingerprints vacíos) | FAIL "captura incompleta" |
| Fila alterada, mismo conteo | FAIL — fingerprint distinto detectado (3=3 filas, hash diferente) |
| Tag GCM truncado | FAIL — validación base64/longitud estricta antes de descifrar |
| Ciphertext sobre-modificado | FAIL — "tag inválido, IV/ciphertext alterado o clave incorrecta" |
| Fallo de escritura en destino | FAIL — "No se pudo crear directorio" |
| Reutilización de run | FAIL — "Salida ya existente (no se sobrescribe)" |
| Destino no autorizado (staging) | FAIL — "no está en el registro de autorizados" |
| Bucket productivo prohibido | FAIL — "bucket de restauración 'pallet-control' está prohibido" |
| Cero conexiones sin suspensión | `NO_VERIFICADO`, exit 1 — nunca `frozen=true` |
| Orquestador: fallo en paso 1 | `WINDOW_ABORTED` en `writers_check_pre`, exit 1 |
| Orquestador: skip_object_backup | `WINDOW_OK` con declaración de run no restaurable completo |

Defectos encontrados y corregidos durante la validación:

- `encrypt_bytes_to_envelope`: `unset($cipher)` prematuro → WARNING +
  fallo (corregido; detectado por el anti-sobrescritura en el reintento).
- ACL Windows sin derecho DELETE → intermedios imposibles de borrar
  (corregido: grant `(R,W,DE)`).
- Off-by-one en parseo de `--target` en `restore-rehearsal.php` y
  `functional-acceptance.php` (corregido).

## 3. Segunda revisión local (2026-12-05)

Correcciones adicionales sobre los problemas identificados en la
revisión local anterior:

### 3.1 Validación previa a restaurar (`restore-rehearsal.php`, `backup-common.php`)

- Nuevo `database_targets` en el registro de destinos: autorización
  explícita de host/puerto/base/rol + `isolation_basis`. Nueva función
  `select_restore_db_target()` que exige coincidencia nominal EXACTA
  antes de conectar — no basta excluir producción.
- `restore-rehearsal.php` reordenado: fase `destinations_validated`
  resuelve y verifica AMBOS destinos (DB y objetos) antes de
  `pg_restore` o cualquier escritura de datos restaurados. La
  preparación del destino de objetos (spec s3/local, identidad,
  aislamiento, prefijo vacío) se movió completa a esa fase; la fase de
  objetos sólo escribe. Verificado: destino no autorizado, bucket
  prohibido, DB no autorizada y root inválido → FAIL con **0 tablas**
  en la base destino.

### 3.2 Resultado completo vs. parcial (`run-window.php`)

- Nuevo campo `mode`: `production` (default) | `validation`.
- `production` rechaza omisiones de `r2_object_backup` y
  `config_backup_encrypt` antes de crear el run.
- Resultados inequívocos: `WINDOW_OK` (ventana productiva completa),
  `WINDOW_OK_VALIDACION` (todas las fases en modo validation),
  `WINDOW_PARTIAL` (validación parcial; `omitted_phases` +
  `complete:false` en JSON y stdout), `WINDOW_ABORTED` (fallo;
  sustituye al genérico `FAIL`).

### 3.3 Preservación del informe funcional (`functional-acceptance.php`)

- `$fail` ya no sobrescribe `functional-acceptance-report.json`:
  si existe, el rechazo se escribe en
  `functional-acceptance-report-failed-<ts>-<rand>.json`. Verificado:
  hash SHA256 del informe previo intacto tras reintento.
- `functional-acceptance.php` también exige la autorización DB
  nominal (`select_restore_db_target`).

### 3.4 Prueba de contenido real

- `val-n07`: fila ficticia `val_items` modificada de verdad
  (`note`/`qty`), mismo conteo (3=3), fingerprint ORIGINAL conservado
  en el manifiesto → restauración FAIL con diferencia de contenido
  detectada (`expected` vs `actual` rows_sha256 distintos). El
  negativo anterior `val-n02` (hash artificial) se conserva como
  evidencia; éste demuestra detección sobre datos reales alterados.

### 3.5 Validación focalizada ejecutada

| Escenario | Resultado |
|---|---|
| Destino no autorizado (staging) | FAIL pre-restore, 0 tablas en DB |
| Bucket productivo prohibido | FAIL pre-restore, 0 tablas en DB |
| DB distinta de la autorizada | FAIL pre-conexión, 0 tablas en DB |
| Root de objetos inválido (archivo) | FAIL pre-restore, 0 tablas en DB |
| `mode=production` con omisiones | Rechazo upfront, sin run dir |
| `mode=validation` parcial | `WINDOW_PARTIAL` + `omitted_phases` |
| Repetir aceptación funcional | Rechazo; informe previo intacto (mismo SHA256) |
| Fila modificada, mismo conteo | FAIL — diferencia de contenido detectada |
| Camino feliz `val-h06` | `RESTORE_TECHNICO_OK` + `FUNCTIONAL_ACCREDITED` |

Nota: `WINDOW_OK_VALIDACION` está implementado pero no se ejercitó
localmente (exigiría el paso R2 real); sí se verificaron los caminos
PARTIAL, ABORTED y el rechazo de production.

## 3.6 Ampliación conservadora al bucket completo (2026-12-05)

Motivación: inventario read-only **autorizado** de `pallet-control`
(evidencia saneada fuera del repo,
`C:/Users/tomis/Documents/pallet-prod-r2-inventory-20261205T002805Z`):
13 objetos / 10.663.806 bytes, 1 clave referenciada por las tres tablas
de fotos y 12 objetos sin referencia en esas tablas (no asumidos
descartables). Se añade un respaldo cifrado **independiente** del bucket
completo sin romper el camino de objetos referenciados ya acreditado.

Cambios:

- `backup-common.php`: validación estricta de claves de objeto
  (`validate_bucket_object_key`, `bucket_archive_path`,
  `bucket_preserved_relative_path`) y `format_utc_datetime`.
- `scripts/r2-bucket-backup.php` (nuevo): `ListObjectsV2` fresco dentro
  de la ventana + `HeadObject`/`GetObject` de cada objeto listado →
  `bucket-backup.encrypted.json` (AES-256-GCM, AAD
  `pallet-control-prod-bucket-backup-v1|<runId>`) y clave
  `bucket-backup-key-<runId>.bin` en keyDir aislado. Conserva clave,
  bytes, SHA256 y metadatos recuperables; clasifica `referenced` vs
  `preserved_only` desde `db-path-manifest.json`. Cualquier `Head`/`Get`
  fallido aborta antes de declarar completo. Endpoint: cloudflarestorage
  o mock local declarado (`R2_MOCK_LOCAL=1` + `http://127.0.0.1`/localhost)
  sólo para validación.
- `scripts/verify-bucket-backup.php` (nuevo): verificación local de
  preservación; escribe `<verifyRoot>/bucket-full/<runId>/<clave>` con
  SHA256 por objeto. Sin DB, sin aplicación, sin publicación y **sin
  crear referencias**; `preserved_only` queda sólo preservado.
- `run-window.php`: nueva fase `r2_bucket_backup` entre object-backup y
  writers-check post; `skip_bucket_backup` (default `false`). En
  `production` cualquier omisión se rechaza antes del run; si falta o
  falla el respaldo completo del bucket no se declara `WINDOW_OK`.
- `window-config.example.json` y configs de validación actualizados.

Validación ficticia/mock local (sin credenciales productivas ni red
remota):

| Escenario | Resultado |
|---|---|
| `val-b01` (mock: 7 objetos = 4 referenciados + 3 `preserved_only` anidados) | backup OK (7 objetos / 2.212 bytes); `verify-bucket-backup` → `BUCKET_PRESERVED_VERIFIED` (`referenced=4`, `preserved_only=3`, SHA256 exactos, rutas anidadas preservadas) |
| `val-n11` (`GetObject` 500 en un `preserved_only`) | exit 1; sólo `logs/`; sin sobre ni resultados (no declara completo) |
| `val-w12b` (`run-window`, `mode=validation`) | paso `r2_bucket_backup` exit 0 dentro de `WINDOW_PARTIAL` (object backup omitido) + `verify-bucket-backup` posterior `BUCKET_PRESERVED_VERIFIED` |
| `window-config-prod-bucket-bad.json` | `mode=production` rechaza `skip_bucket_backup=true` antes de crear run |
| `val-w12` (primer intento) | `WINDOW_ABORTED` en `writers_check_pre` porque el PG local de validación estaba detenido; repetido como `val-w12b` tras arrancar el clúster desechable |

Caminos **no** ensayados: ejecución real contra `pallet-control`
(`GetObject` productivo), ventana real con atestación, subida a Drive ni
custodia en el gestor de contraseñas (documentada en LEEME §Fase 3, no
ejecutada) y reintegración de `preserved_only` (por diseño no se hace).

## 4. Estado final

- `php -l` limpio en los PHP del paquete (scripts + harness/mocks de
  validación).
- Evidencia de validación en `runs/val-h0*`, `runs/val-n0*`,
  `runs/val-w0*`, `runs/val-h06`, `runs/val-n07`, `runs/val-n10*`,
  `runs/val-w10`, `runs/val-w11`, `runs/val-b01`, `runs/val-n11`,
  `runs/val-w12`, `runs/val-w12b`, `validation/bucket-verify/` y
  `../pallet-prod-backup-runs-keys/` (conservada, incluidos los runs
  previos).
- Pendiente para la ventana real: usar `pallet-prod-r2.env`
  (`R2_BUCKET=pallet-control`, ya verificado) sólo dentro del
  congelamiento, atestación real de suspensión, export de variables
  Render (`env_export_file`), registro de destinos con
  `database_targets` productivo-aislado, copia de sobres a la carpeta
  privada de Drive y custodia de claves `.bin` en el gestor de
  contraseñas del usuario (ambos documentados, no ejecutados aquí).
