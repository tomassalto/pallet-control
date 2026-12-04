# Guía operativa — preflight de migración (paquete de diagnóstico)

Estado: **preparado para revisión, no autorizado para ejecución sobre datos
reales**. Este paquete entrega consultas y un procedimiento reproducible de
diagnóstico previo a la migración del esquema histórico `e9af8ab` al candidato.
La validación se hizo únicamente en PostgreSQL local descartable con datos
ficticios — PostgreSQL 17.12 y, desde el 2026-12-03, también PostgreSQL
18.7, la versión observada en staging (§5, cuarta pasada); ningún resultado
de fixture equivale a un preflight sobre datos reales.

## 1. Contenido del paquete

| Archivo | Rol |
|---|---|
| `preflight.sql` | Diagnóstico de sólo lectura: identidad verificada, completitud de esquema e historial, estado de migraciones/objetos y 11 chequeos de datos bloqueantes, con resultado global separado (datos/esquema/global) en la sección 6. |
| `run-preflight.sh` | Envoltorio bash reproducible: conserva stdout+stderr en el log y propaga el código de salida real de `psql`, de `tee` y de la anotación final. |
| `fixtures/fixture-valido.sql` | Datos ficticios que no violan ninguna regla (control negativo). |
| `fixtures/fixture-ean-duplicado.sql` | EAN repetido dentro de un mismo pedido (control positivo B01). |
| `fixtures/fixture-sobreasignacion.sql` | Asignado agregado 11 > qty 10 (control positivo B02, guarda D-020). |
| `fixtures/fixture-violaciones.sql` | Una fila por regla violada: huérfanos y cantidades/estados inválidos (B03–B11). |
| `fixtures/alterar-estado-parcial.sql` | Simula deriva de esquema: objetos borrados con registro vivo y viceversa. |
| `fixtures/snapshot-verificacion.sql` | Conteos de filas, catálogo y secuencias para demostrar que el preflight no modifica nada. |
| `fixtures/fixture-faltante-migracion.sql` | Borra el registro de una migración histórica (historial incompleto → NO_EVALUABLE). |
| `fixtures/fixture-migracion-duplicada.sql` | Duplica un registro en `migrations` (duplicada → NO_EVALUABLE). |
| `fixtures/fixture-sin-orders.sql` | Renombra `orders` (tabla requerida ausente → NO_EVALUABLE; reversible). |
| `fixtures/fixture-sin-order-tickets.sql` | Renombra `order_tickets` (ídem para la tabla adicional que exige `2026_10_30_000001`). |
| `fixtures/fixture-rol-acotado.sql` | Crea el rol `pf_sin_lectura` con permisos insuficientes (fallo técnico de ejecución). |
| `fixtures/fixture-trigger-deshabilitado.sql` | Deshabilita `trg_pboi_assigned_le_ordered` tras migrar el candidato (trigger inactivo → migración `parcial_o_inconsistente` → global no limpio). |

## 2. Cobertura: de dónde sale cada chequeo

Las reglas no son inventadas: cada una espeja literalmente el preflight o la
restricción de una de las 8 migraciones nuevas del candidato
(`git diff e9af8ab..<candidato> -- pallet-backend/database/migrations`).

| Check | Regla | Migración que bloquearía | Fuente en la migración |
|---|---|---|---|
| B01 | `UNIQUE(order_items.order_id, ean)` | `2026_10_29_000001_add_order_ean_unique_to_order_items` | `GROUP BY order_id, ean HAVING COUNT(*)>1` previo al `unique()` |
| B02 | `SUM(pboi.qty) <= order_items.qty` por ítem | `2026_10_30_000004_add_aggregate_allocation_guard` | Preflight agregado + triggers `pallet_guard_*` |
| B03 | `activity_logs.pallet_id` referencia `pallets.id` | `2026_10_30_000001_add_missing_foreign_indexes_and_activity_pallet_fk` | Preflight de huérfanos previo a `foreignId->nullOnDelete` |
| B04 | `pallets.created_by` referencia `users.id` | `2026_10_30_000005_add_created_by_foreign_to_pallets` | Preflight de huérfanos previo a `foreignId->nullOnDelete` |
| B05 | `order_items.qty > 0` | `2026_10_30_000002_add_row_integrity_constraints` | CHECK `order_items_qty_positive_check` |
| B06 | `order_items.done_qty` entre 0 y `qty` | ídem | CHECK `order_items_done_qty_range_check` |
| B07 | `pallet_base_order_items.qty > 0` | ídem | CHECK `pallet_base_order_items_qty_positive_check` |
| B08 | `pending_items.qty_missing > 0` | ídem | CHECK `pending_items_qty_missing_positive_check` |
| B09 | `pending_items.status IN ('pending','resolved')` | ídem | CHECK `pending_items_status_check` |
| B10 | `missing_item_requests.qty_missing > 0` | ídem | CHECK `missing_item_requests_qty_missing_positive_check` |
| B11 | `missing_item_requests.status IN ('pending_review','approved','rejected')` | ídem | CHECK `missing_item_requests_status_check` |

Además, el script verifica tres compuertas antes de los datos:

- **Identidad (sección 0)**: los seis parámetros `-v esperado_*` se comparan
  campo por campo contra la sesión real. Si falta alguno o difiere, el
  script se detiene con `DETENIDO` + `ERROR: preflight: ...` y exit ≠ 0,
  sin abrir la transacción ni consultar tablas de negocio.
- **Esquema e historial (sección 2)**: las **11 tablas** que las 8
  migraciones candidatas consultan o crean sobre —incluidas `orders`,
  `order_tickets` y `order_ticket_photos`, además de `order_items`,
  `pallet_base_order_items`, `activity_logs`, `pallets`, `users`,
  `pending_items`, `missing_item_requests` y `migrations`— deben existir;
  las **31 migraciones históricas** de `e9af8ab` deben estar registradas;
  no puede haber **registros duplicados** ni **migraciones desconocidas**
  en `migrations`. Cualquier desvío produce `NO EVALUABLE` + exit ≠ 0 y
  los chequeos B01–B11 no se ejecutan: "sin migraciones desconocidas" **no**
  equivale a historial completo, y un esquema incompleto nunca produce una
  conclusión favorable de los chequeos de datos.
- **Estado de objetos (sección 4)**: los 31 objetos que las 8 migraciones
  crearían (índices, constraints, tabla, funciones, triggers, columnas)
  contra el registro en `migrations`, detectando estados parciales o
  deriva (`pendiente`/`aplicada`/`parcial_o_inconsistente`). Los triggers
  además informan `activo` (`tgenabled` en `'O'`/`'A'`): un trigger
  deshabilitado cuenta como no activo y deja la migración en
  `parcial_o_inconsistente`.

**Limitación documentada de la sección 4**: `existe`/`activo` son
comprobaciones **nominales** de catálogo. Que un objeto exista (o un
trigger esté habilitado) no demuestra igualdad completa de su definición:
columnas de índices, expresiones de constraints y funciones, acciones
`ON DELETE`, estado `convalidated` de los CHECK, etc. quedan fuera del
alcance del diagnóstico.

**Resultado global (sección 6)**: el diagnóstico completo emite tres
resultados separados y explícitos — `datos` (B01–B11 de la sección 5),
`esquema` (estados de migración de la sección 4) y `global` (el peor de
ambos). Cada uno vale `LIMPIO` o `HALLAZGOS`; el `global` **nunca** es
`LIMPIO` si hay migraciones `parcial_o_inconsistente` (lo que incluye
triggers esperados inactivos) o chequeos de datos con `ocurrencias > 0`.
Las secciones 4 y 5 duplican deliberadamente su cadena de evaluación en
una segunda consulta agregada de una fila porque la transacción `READ
ONLY` no admite tablas temporales y `\gset` exige una sola fila: si se
corrige una copia, hay que corregir la otra.

### Comprobaciones previas vs. posteriores

`preflight.sql` sólo consulta objetos que **ya existen** en el esquema
histórico (tablas de negocio, `migrations` y catálogos `pg_*` /
`information_schema`). Los objetos nuevos (`public_token`,
`pending_file_deletions`, funciones y triggers de guarda, índices y CHECK)
se verifican por catálogo, nunca se consultan como si existieran: el script
no falla por su ausencia. La distinción previas/posteriores queda así:

- **Previas (sección 5)**: todo lo que las migraciones verifican antes de
  crear objetos — duplicados, sobreasignación, huérfanos, valores que los
  CHECK nuevos rechazarían.
- **Posteriores (sección 4)**: coherencia registro↔catálogo para detectar
  migraciones aplicadas a medias o ejecutadas por fuera de banda.

## 3. Ejecución futura (requiere autorización expresa)

Este procedimiento describe lo que un operador autorizado debería hacer.
**Nada de esto está autorizado todavía**: este bloque no ejecuta el paquete
sobre staging, producción ni ninguna base real.

### 3.1 Entorno, identidad y esquema a autorizar

- Base objetivo: la que aloje el esquema histórico `e9af8ab` y esté candidata
  a recibir la migración (staging o réplica autorizada; nunca producción sin
  ventana explícita).
- **Identidad**: la sección 0 no imprime y sigue de largo: **compara** los
  seis parámetros `-v esperado_*` contra la sesión real y se detiene si
  falta alguno o difiere. Campos comparados:

  | Parámetro `-v` | Valor real comparado | Qué demuestra |
  |---|---|---|
  | `esperado_base` | `current_database()` | que la conexión apunta a la base autorizada, no a otra |
  | `esperado_usuario` | `current_user` | que el rol efectivo es el autorizado (privilegios y atribución) |
  | `esperado_host` | `host(inet_server_addr())` | que el endpoint del servidor es el autorizado (sólo la IP, sin máscara `/32`; en sockets UNIX es NULL y la comparación falla — conectar por TCP) |
  | `esperado_puerto` | `inet_server_port()` | que el puerto del servidor es el autorizado |
  | `esperado_esquema` | existencia en `pg_namespace` | que el esquema donde deben vivir los objetos existe; el script fija `search_path` a ese esquema dentro de la transacción, por lo que ninguna referencia sin calificar puede resolver en otro esquema |
  | `esperado_version` | `current_setting('server_version')` | que la versión del motor es exactamente la autorizada, formato `mayor.menor` (p.ej. `17.12`, `18.7`) |

  En conjunto demuestran **a qué** se conectó la sesión: el destino exacto
del diagnóstico. No demuestran nada sobre corrección de los datos — eso lo
cubren las secciones 2–5. La referencia observada de staging es
**PostgreSQL 18.7**, versión ya acreditada con este paquete el 2026-12-03
en laboratorio desechable con datos ficticios (§5, cuarta pasada). Si el
servidor difiere de una versión acreditada, la acreditación en esa versión
queda pendiente aunque el diagnóstico sea correcto (ver §6).
- **Esquema**: se espera `public` (o el que se declare en `esperado_esquema`).
  El script fija `SET LOCAL search_path` a ese esquema: todas las tablas e
  índices consultados resuelven ahí y sólo ahí, sin mezclas por un
  `search_path` de sesión ajeno.
- Sección 2: las 11 tablas base deben figurar `presente = t`, las 31
  migraciones históricas registradas, sin duplicados ni desconocidas. Si
  algo falta, el script imprime `NO EVALUABLE` y termina con exit ≠ 0:
  los chequeos de datos no se ejecutan.

### 3.2 SHAs a revalidar

- Origen (esquema aplicado en la base): `e9af8abc32e1c78c312978101d903c0209d78cd1`.
- Candidato (código que se promoverá): el HEAD de la rama de release vigente
  al momento de la ventana. Este paquete congeló sus listas `VALUES` al SHA
  `e06dda60da5feb01d5d8d719f42587c0aff2e6bd` (31 históricas + 8 candidatas);
  las migraciones no cambiaron desde entonces, por lo que la revisión del
  paquete no altera el inventario.
  **Si el candidato cambia, regenerar `preflight.sql`** (secciones 2, 3 y 4)
  y repetir la validación con fixtures antes de usarlo.

### 3.3 Credenciales y permisos

- Credenciales por canal seguro (gestor de secretos / `.pgpass` / variable de
  entorno). Nunca en el repositorio, tickets, chats ni línea de comandos
  visibles en historial compartido.
- Permisos necesarios: `SELECT` sobre `order_items`, `orders`,
  `order_tickets`, `order_ticket_photos`, `pallet_base_order_items`,
  `activity_logs`, `pallets`, `users`, `pending_items`,
  `missing_item_requests`, `migrations` y lectura de catálogos
  (`pg_indexes`, `pg_constraint`, `pg_trigger`, `pg_proc`, `pg_class`,
  `pg_namespace`, `information_schema.columns`, `pg_sequences`).
  Idealmente un rol de sólo lectura; el script no necesita ningún permiso de
  escritura porque la transacción es `READ ONLY`.
- Límites ya incorporados: `statement_timeout = 60s`,
  `lock_timeout = 5s`, transacción `REPEATABLE READ READ ONLY` (snapshot
  coherente; no escribe filas, esquema ni secuencias).

### 3.4 Comandos exactos (reproducibles)

Reglas que el comando debe cumplir siempre:

- `psql -X`: ignora `~/.psqlrc`, así ninguna configuración implícita del
  puesto de trabajo altera la ejecución.
- `-v ON_ERROR_STOP=1` y el `\set ON_ERROR_STOP on` interno: el script
  **termina en el primer error** (técnico o deliberado de detención).
- stdout **y** stderr se conservan juntos (`2>&1`) en el archivo de
  evidencia vía `tee`, para no perder ni el informe ni el `ERROR:`.
- El código de salida real se propaga con `run-preflight.sh` (envoltorio
  incluido en el paquete): captura `PIPESTATUS` **inmediatamente**
  después del pipeline — antes de cualquier otro comando, porque un
  comando intermedio (incluso una asignación o un `echo|tee`) pisa
  `PIPESTATUS` — anota `exit_cmd=`/`exit_tee=` al final del log y
  **devuelve al invocador el primer código ≠ 0** encontrado entre `psql`,
  `tee` y la propia anotación. Así un fallo de `psql` o de la captura
  del log nunca queda oculto por comandos posteriores de logging.

```bash
# Diagnóstico (sólo lectura). Bash — variante validada: run-preflight.sh
EV="preflight-$(date +%Y%m%d-%H%M%S)-<base>.log"
./pallet-backend/database/preflight/run-preflight.sh "$EV" -- \
  psql -X -v ON_ERROR_STOP=1 \
    -v esperado_base=<base> \
    -v esperado_usuario=<rol> \
    -v esperado_host=<ip> \
    -v esperado_puerto=<puerto> \
    -v esperado_esquema=<esquema> \
    -v esperado_version=<mayor.menor> \
    "host=<host> port=<puerto> dbname=<base> user=<usuario> sslmode=require" \
    -f pallet-backend/database/preflight/preflight.sql
# $? = código real del primer fallo (psql, tee o anotación); 0 = éxito.
```

Notas de reproducción:

- Los seis `-v esperado_*` son **obligatorios**: sin ellos el script lista
  cada `FALTA parámetro obligatorio` y se detiene (`DETENIDO`, exit ≠ 0).
  Deben corresponder al entorno autorizado (§3.1).
- La variante **validada** es bash (Git Bash) con `run-preflight.sh`
  (resultados en §5). En PowerShell el equivalente conceptual es
  `Tee-Object` + `$LASTEXITCODE`, pero este paquete no lo ha validado:
  `psql -X ... 2>&1 | Tee-Object $EV; "exit=$LASTEXITCODE" | Out-File -Append $EV`.
- Opcional, para demostrar no-escritura en una réplica:

```bash
PSQL_SNAP="psql -X -v ON_ERROR_STOP=1 \"host=<host> port=<puerto> dbname=<base> user=<usuario>\""
eval "$PSQL_SNAP -f pallet-backend/database/preflight/fixtures/snapshot-verificacion.sql" > snap-antes.txt
# ... ejecutar el diagnóstico del §3.4 ...
eval "$PSQL_SNAP -f pallet-backend/database/preflight/fixtures/snapshot-verificacion.sql" > snap-despues.txt
diff snap-antes.txt snap-despues.txt   # no debe mostrar diferencias
```

### 3.5 Interpretación y puntos de parada

El resultado es uno de **tres** (más el fallo técnico), distinguible por
exit code y por las marcas del informe:

1. **Fallo técnico de ejecución** — exit ≠ 0 y la salida contiene un
   `ERROR:` de psql/servidor que **no** es `preflight: ...` deliberado:
   conexión imposible, permisos insuficientes (`permission denied`), error
   SQL interno. La evidencia es el log completo con el error; no hay
   diagnóstico que interpretar.
2. **Detenido / NO_EVALUABLE** — exit ≠ 0 y la salida contiene `DETENIDO`
   (identidad: parámetros ausentes o distintos) o `NO EVALUABLE` (esquema
   base incompleto o historial inconsistente), seguido del
   `ERROR: preflight: ...` deliberado. Significa que **ningún chequeo de
   datos se ejecutó** y no hay conclusión favorable posible: verificar
   parámetros `-v`, identidad del destino y completitud del historial
   antes de reintentar.
3. **Diagnóstico completo** — exit 0 y las 6 secciones impresas:
   - Sección 0: los seis campos en `ok`.
   - Sección 1: `solo_lectura = on`, `aislamiento = repeatable read`,
     `esquema_fijado` = esquema esperado.
   - Sección 2: 11 tablas `presente = t` y 0 anomalías de historial.
   - Sección 3: las 8 migraciones candidatas `registrada = f` (salvo
     reintento documentado de una corrida previa).
   - Sección 4: cada migración `pendiente` (o `aplicada` sólo si la ventana
     es un reintento documentado). `parcial_o_inconsistente` frena:
     la migración fallaría o quedaría a medias; resolver manualmente antes.
   - Sección 5: `bloquea = t` exactamente en los chequeos con
     `ocurrencias > 0`; la columna `resultado_datos` resume `LIMPIO`
     (ninguna violación) o `HALLAZGOS` (al menos una). Los `muestra` dan
     los IDs mínimos para localizar los datos a corregir (esa corrección
     es otro bloque de trabajo, no parte de este paquete).
   - Sección 6: **tres resultados separados** — `datos` (sección 5),
     `esquema` (estados de la sección 4) y `global` (el peor de ambos).
     Cada uno `LIMPIO` o `HALLAZGOS`; el `global` **nunca** es `LIMPIO`
     si hay migraciones `parcial_o_inconsistente` —lo que incluye
     triggers esperados inactivos— o datos en infracción.

**Dónde detenerse**: en el primer `HALLAZGOS` (datos o esquema), en
cualquier migración `parcial_o_inconsistente` o en cualquier resultado
que no sea el diagnóstico completo. El preflight no corrige datos ni
esquema; **ningún resultado —ni siquiera `global LIMPIO`— autoriza
migrar**: su salida es el insumo del diagnóstico previo a la ventana.

### 3.6 Evidencia mínima que devolverá el operador

- Log completo de la ejecución documentada en §3.4 (stdout+stderr juntos)
  con las líneas `exit_cmd=<código real>` y `exit_tee=<código de tee>` al
  final, más el código devuelto por `run-preflight.sh` al invocador.
- Identidad de la sección 0 (base, usuario, host, puerto, versión, fecha).
- `git rev-parse HEAD` del candidato validado y confirmación de que las
  listas `VALUES` del script corresponden a ese SHA.
- Si se usó el snapshot: los dos archivos y el resultado del `diff`.
- `version_postgres` de la sección 0 (para contrastar con el objetivo
  18.7 y dejar la acreditación en esa versión como pendiente si difiere).

### 3.7 Snapshot diagnóstico vs. preflight final en ventana

Este paquete es el **diagnóstico**: puede correrse con anticipación sobre una
réplica o staging para dimensionar el trabajo. **No sustituye al preflight
final**: entre el diagnóstico y la ventana los datos cambian (nuevos pedidos,
asignaciones, logs de actividad), por lo que `preflight.sql` debe re-ejecutarse
inmediatamente antes de `php artisan migrate` dentro de la ventana coordinada,
y su resultado limpio es condición de salida de esa ventana. La ventana en sí
(backup, versión objetivo, RPO/RTO, tráfico, cola de jobs, limpieza y
transición de enlaces públicos según D-006) es materia de `DO-RELEASE` /
`DO-DR` y **no está resuelta por este paquete**.

## 4. Consultar vs. promover

| Consultar (este paquete) | Promover (fuera de alcance, requiere autorización) |
|---|---|
| `preflight.sql` + fixtures, sólo `SELECT` | Backup recuperable verificado antes de migrar |
| Verificación de identidad/versión/esquema/historial | Confirmación de versión objetivo PostgreSQL |
| Conteos y detección de bloqueos | Definición de RPO/RTO y plan de rollback |
| Evidencia del diagnóstico | Coordinación de tráfico, cola de jobs y limpieza |
| | Transición de enlaces públicos (D-006) |

Nada de la columna derecha está resuelto aquí ni debe asumirse.

## 5. Validación local con fixtures

Entorno de validación (descartable, fuera del repositorio):

- Motor: **PostgreSQL 17.12** local (`tools/pgsql17` del laboratorio temporal).
  La referencia observada de staging es **PostgreSQL 18.7**: la versión local
  difiere, por lo que esa ronda quedó pendiente de revalidación en la versión
  objetivo — resuelta en la cuarta pasada (§5, más abajo). Los fixtures no
  son preflights sobre datos reales.
- PHP 8.4.27 + Laravel del worktree histórico `e9af8ab` (12.42.0) para crear
  el esquema base, y del candidato `9a1dbd9` (12.74.0) para el escenario de
  estado parcial.
- Bases desechables `pf2_*` (todas `DROP`/`CREATE` en el clúster local).
  La ronda anterior usó bases `preflight_*`; su evidencia se conserva en el
  mismo directorio del laboratorio, fuera del repo.

Comandos reproducibles (paths relativos al laboratorio; `PSQL` es la ruta al
`psql.exe` del motor local):

```bash
# Esquema histórico + fixture de datos (repetir por base):
cd worktrees/old-e9af8ab/pallet-backend
DB_DATABASE=<base> php -c ../tools/php-lab.ini artisan migrate --force
psql -X -h 127.0.0.1 -p 55432 -U postgres -d <base> \
  -v ON_ERROR_STOP=1 -f <repo>/pallet-backend/database/preflight/fixtures/<fixture>.sql

# Diagnóstico con identidad declarada (parámetros del entorno local),
# a través del envoltorio validado (stdout+stderr al log, exit real):
<repo>/pallet-backend/database/preflight/run-preflight.sh diag.log -- \
  psql -X -h 127.0.0.1 -p 55432 -U postgres -d <base> -v ON_ERROR_STOP=1 \
    -v esperado_base=<base> -v esperado_usuario=postgres \
    -v esperado_host=127.0.0.1 -v esperado_puerto=55432 \
    -v esperado_esquema=public -v esperado_version=17.12 \
    -f <repo>/pallet-backend/database/preflight/preflight.sql
# exit del envoltorio = código real del primer fallo (0 = éxito).
```

Resultados observados en la ronda `pf2_*` (salidas completas en
`pallet-control-migration-preflight-evidence/r2/`, fuera del repo):

| Escenario | Base / variante | Resultado |
|---|---|---|
| Fixture válido | `pf2_valido` | exit 0; B01–B11 `bloquea=f`, `veredicto=LIMPIO`; 8 migraciones `pendiente`; snapshots antes/después idénticos; `version_postgres=17.12` |
| Fixture inválido | `pf2_viol` (`fixture-violaciones`) | exit 0; `veredicto=HALLAZGOS`; `bloquea=t` **sólo** en B03–B11 (B01/B02 en `f`) con su `muestra` |
| Migración histórica faltante | `pf2_faltante` (`fixture-faltante-migracion`) | `historica_faltante` = `0003_create_orders_table`; `NO EVALUABLE`, exit 3, sin chequeos de datos |
| Migración duplicada | `pf2_duplicada` (`fixture-migracion-duplicada`) | `duplicada` = `0003_create_orders_table veces=2 batches={1,1}`; `NO EVALUABLE`, exit 3 |
| `orders` ausente | `pf2_sinorders` (`fixture-sin-orders`) | `orders presente=f` en sección 2; `NO EVALUABLE`, exit 3 |
| Tabla adicional requerida ausente | `pf2_sintickets` (`fixture-sin-order-tickets`) | `order_tickets presente=f`; `NO EVALUABLE`, exit 3 |
| Esquema vacío | `pf2_vacio` (sin migrar) | 11 tablas `f` + `migrations` ausente (`historial no verificable`); `NO EVALUABLE`, exit 3 |
| Estado parcial conocido | `pf2_parcial` (`fixture-valido` + migrate candidato + `alterar-estado-parcial`) | 4 `aplicada`, `2026_10_30_000004` `pendiente`, `000003`/`000005`/`2026_10_31` `parcial_o_inconsistente`; detección preservada con la nueva columna `activo` |
| Identidad incorrecta | `pf2_valido` con `-v esperado_base=pf2_otro` | sección 0 muestra `base FALLA`; `DETENIDO` antes de abrir la transacción; exit 3; ninguna sección de negocio |
| Parámetros ausentes | `pf2_valido` sin `-v esperado_*` | seis líneas `FALTA parámetro obligatorio`; `DETENIDO`; exit 3 |
| Permisos insuficientes | `pf2_valido` conectando como `pf_sin_lectura` (`fixture-rol-acotado.sql`, `-v esperado_usuario=pf_sin_lectura`) | `ERROR: permission denied for table order_items` en sección 3; exit 3; el error queda conservado en la evidencia |

En `pf2_valido` y `pf2_parcial`, `snapshot-verificacion.sql` antes y después
de `preflight.sql` produjo salidas idénticas (conteos de filas, catálogo de
índices/constraints/triggers/funciones y `last_value` de secuencias): el
paquete no modifica filas, esquema ni secuencias. La versión del motor
(`17.12`) quedó registrada en la sección 0 de cada informe; la acreditación
en **18.7** sigue pendiente.

Distinción de resultados verificada: `LIMPIO`/`HALLAZGOS` (exit 0),
`NO EVALUABLE`/`DETENIDO` (exit 3 con marca deliberada) y fallo técnico
(exit 3 con `ERROR:` de permisos/servidor) son distinguibles en la
evidencia.

Tercera pasada de validación (misma base `pf2_*` del laboratorio
desechable, evidencia en `pallet-control-migration-preflight-evidence/r3/`,
fuera del repo) — resultado global separado y propagación de exit por
`run-preflight.sh`:

| Escenario | Base / variante | Resultado |
|---|---|---|
| Fixture válido | `pf2_valido` | envoltorio exit 0; `datos=LIMPIO`, `esquema=LIMPIO`, `global=LIMPIO`; snapshots antes/después idénticos |
| Fixture inválido | `pf2_viol` | exit 0; `datos=HALLAZGOS` (9 checks: B03–B11), `esquema=LIMPIO`, `global=HALLAZGOS` |
| Estado parcial con datos válidos | `pf2_parcial` | exit 0; `datos=LIMPIO`, `esquema=HALLAZGOS` (4 `aplicada`, 1 `pendiente`, 3 `parcial_o_inconsistente`), **`global=HALLAZGOS`** — el veredicto global ya no lo decide sólo la ventana de datos |
| Trigger esperado deshabilitado | `pf2_trigger` (esquema `e9af8ab` + `fixture-valido` + migrate candidato 8/8 + `fixture-trigger-deshabilitado.sql`) | `trg_pboi_assigned_le_ordered` `activo=f` → `2026_10_30_000004` `parcial_o_inconsistente`; `datos=LIMPIO`, `esquema=HALLAZGOS`, `global=HALLAZGOS` |
| Identidad incorrecta | `pf2_valido` con `-v esperado_base=pf2_otro` | envoltorio exit 3; `DETENIDO` antes de negocio; `exit_cmd=3` en el log |
| Permisos insuficientes | `pf2_valido` como `pf_sin_lectura` | envoltorio exit 3; `ERROR: permission denied for table order_items` conservado en el log; `exit_cmd=3` |
| Fallo de captura del log | ruta de log en directorio inexistente | envoltorio exit 1 aunque `psql` terminó en 0: evidencia incompleta cuenta como fallo |
| Parámetros ausentes / historial incompleto | `pf2_valido` sin `-v esperado_*`; `pf2_faltante` | envoltorio exit 3; `DETENIDO` / `NO EVALUABLE` con `exit_cmd=3` en el log |

El snapshot antes/después en `pf2_valido` volvió a ser idéntico con la
versión de seis secciones: el paquete sigue sin escribir filas, esquema
ni secuencias. La variante de shell **efectivamente validada** es bash
(Git Bash) + `run-preflight.sh` + `psql -X` sobre PostgreSQL 17.12;
PowerShell queda como nota conceptual no validada.

Cuarta pasada de validación — **PostgreSQL 18.7** (2026-12-03, paquete del
SHA `613e194d1f0c3021370ac3e5aa5e95b3b3a96712`, la versión observada en
staging). Datos 100% ficticios; clúster desechable propio con directorio y
puerto exclusivos (`pgdata18`, puerto 55433, `trust` local) sin tocar el
clúster 17.12 del laboratorio anterior ni ningún servicio externo. Binarios
oficiales EDB `postgresql-18.7-1-windows-x64-binaries.zip`; la sección 0 de
cada informe registra `version_postgres = 18.7`. Bases `pf18_*` (esquema
`e9af8ab` migrado una vez en `pf18_tpl_schema` y clonado con
`createdb -T`; `pf18_vacio` sin migrar). Los 16 escenarios, todos a través
de `run-preflight.sh`, coincidieron con lo esperado:

| Escenario | Base / variante | Resultado |
|---|---|---|
| Fixture válido | `pf18_valido` | `datos/esquema/global=LIMPIO`, exit 0; 8 candidatas `pendiente` |
| EAN duplicado | `pf18_ean` | B01 `bloquea=t` → `global=HALLAZGOS`, exit 0 |
| Sobreasignación | `pf18_over` | B02 `bloquea=t` (`qty 10 asignado 11`) → `HALLAZGOS`, exit 0 |
| Violaciones B03–B11 | `pf18_viol` | los 9 checks `bloquea=t` con su `muestra`; B01/B02 en `f` → `HALLAZGOS`, exit 0 |
| Estado parcial | `pf18_parcial` (+ migrate candidato + `alterar-estado-parcial`) | 4 `aplicada`, 1 `pendiente`, 3 `parcial_o_inconsistente`; `datos=LIMPIO`, `esquema=HALLAZGOS`, `global=HALLAZGOS` |
| Trigger deshabilitado | `pf18_trigger` (+ migrate candidato + `fixture-trigger-deshabilitado`) | `trg_pboi_assigned_le_ordered` `activo=f` → `2026_10_30_000004` `parcial_o_inconsistente`; `global=HALLAZGOS` |
| Historial faltante | `pf18_faltante` | `historica_faltante = 0003_create_orders_table` → `NO EVALUABLE`, exit 3 |
| Historial duplicado | `pf18_duplicada` | `duplicada = 0003_create_orders_table veces=2 batches={1,1}` → `NO EVALUABLE`, exit 3 |
| `orders` ausente | `pf18_sinorders` | `orders presente=f` → `NO EVALUABLE`, exit 3 |
| `order_tickets` ausente | `pf18_sintickets` | `order_tickets presente=f` → `NO EVALUABLE`, exit 3 |
| Esquema vacío | `pf18_vacio` | 11 tablas `f` + `migrations` ausente → `NO EVALUABLE`, exit 3 |
| Identidad incorrecta | `pf18_valido` con `esperado_base=pf18_otro` | `base FALLA` → `DETENIDO` antes de negocio, exit 3 |
| Parámetros ausentes | `pf18_valido` sin `-v esperado_*` | seis líneas `FALTA` → `DETENIDO`, exit 3 |
| Permisos insuficientes | `pf18_valido` como `pf_sin_lectura` | `ERROR: permission denied for table order_items`, `exit_cmd=3` |
| Fallo al escribir el log | ruta en directorio inexistente | `psql`=0 pero `tee`=1 → envoltorio exit **1** |
| Base válida migrada | `pf18_migrada` (+ migrate candidato 8/8) | `migrations`=39 registros, las 8 candidatas `aplicada`; `datos/esquema/global=LIMPIO`, exit 0 |

Los snapshots `snapshot-verificacion.sql` (conteos de filas, catálogo de
índices/constraints/triggers/funciones y `last_value` de secuencias),
comparados antes/después **sólo** de la ejecución de `preflight.sql` —
separados de la preparación de fixtures—, fueron idénticos en las tres
bases medidas (`pf18_valido`, `pf18_migrada`, `pf18_parcial`): el paquete
no escribe filas, esquema ni secuencias en 18.7.

Informe consolidado y evidencia cruda fuera del repositorio en
`C:/Users/tomis/AppData/Local/Temp/pallet-migration-lab/evidence-preflight-pg18/`
(`INFORME-PG18.md`, SHA256
`31a9081217cdb625867bbecbc118ba23232f698759fc11d9af3ae58c2930c590`;
`COMANDOS.md` con los comandos sin secretos). El clúster propio
`pgdata18` (puerto 55433) se detuvo al finalizar; el clúster 17.12 del
laboratorio anterior quedó intacto. Esta ronda acredita el diagnóstico en
la versión observada en staging; **no** acredita recuperación integral en
18.7, no hubo diagnóstico sobre datos reales y ningún resultado autoriza
migrar.

Primera ejecución sobre datos reales — **diagnóstico de producción**
(2026-12-04, paquete del SHA `1768d099edf23043edde883f788395bf8179717b`,
autorización expresa de sólo lectura). Destino confirmado: Render
`pallet-control`, Neon `pallet_control` rama `production`, base
`neondb`, PostgreSQL `17.12 (82f091e)` — el valor completo de
`server_version` **con el sufijo que devuelve Neon** se conservó
verbatim como `esperado_version`. Conexión `psql -X` + TLS
(`sslmode=require`), `default_transaction_read_only=on` desde el
inicio, `statement_timeout`/`lock_timeout` acotados, una sola corrida
vía `run-preflight.sh` con exit 0 (`exit_cmd=0`, `exit_tee=0`).

- **Identidad**: los seis `esperado_*` en `ok`. `esperado_host` se fijó
  a `host(inet_server_addr())` = `169.254.254.254` (dirección del proxy
  Neon), **distinta** del hostname de conexión
  `ep-wandering-smoke-aqeojm0u.c-8.us-east-1.aws.neon.tech`: la IP del
  proxy no identifica por sí sola una rama Neon; la referencia al
  endpoint confirmado es el hostname.
- **Resultado**: 11/11 tablas presentes, 31 migraciones históricas
  registradas sin anomalías, las 8 candidatas `pendiente` con sus 31
  objetos ausentes, B01–B11 sin ocurrencias →
  `datos=LIMPIO`, `esquema=LIMPIO`, `global=LIMPIO`.
- **Límites del resultado**: snapshot puntual con la aplicación activa
  (no se pausó nada); comprobación nominal de catálogo; no se
  ejecutaron fixtures ni `snapshot-verificacion.sql` (fuera del
  alcance autorizado); **no** es recuperación productiva acreditada ni
  autorización para migrar — sigue siendo insumo del preflight final
  de ventana (ver `RUNBOOK-MIGRACION-PRODUCCION.md`).
- **Evidencia**: `C:/Users/tomis/AppData/Local/Temp/pallet-migration-lab/evidence-preflight-prod/`
  (`INFORME-PROD.md`, SHA256
  `958134aa33240a0c9566157b5bd61b6aa6cb0c985f21da04482d770877a95a3e`;
  logs y `COMANDOS.md` sin secretos; escaneo sin hallazgos).

## 6. Limitaciones

- No ejecuta `migrate`, no corrige datos y no propone normalizaciones.
- No mide duración ni locks de la migración real; el backfill de
  `public_token` y los `CREATE INDEX` sobre tablas grandes pueden ser lentos
  en producción — evaluar por separado en la ventana.
- Los fixtures son sintéticos y pequeños: demuestran detección, no
  rendimiento ni cobertura de datos reales.
- La acreditación en PostgreSQL 18.7 (versión observada en staging) quedó
  cubierta el 2026-12-03 con datos ficticios en laboratorio desechable
  (§5, cuarta pasada), y el primer diagnóstico sobre datos reales se
  ejecutó el 2026-12-04 sobre producción Neon 17.12 con resultado
  `global=LIMPIO` (§5, quinta entrada). Sigue sin haber acreditación de
  recuperación integral en ninguna versión ni autorización de migración:
  el `LIMPIO` productivo es un snapshot puntual y no sustituye el
  preflight final de la ventana (`RUNBOOK-MIGRACION-PRODUCCION.md` §5);
  si el servidor difiere de una versión acreditada, revalidar antes de
  confiar en el preflight final.
- La comprobación de identidad demuestra el destino de la sesión (base,
  rol, host, puerto, esquema, versión); no autentica al operador ni prueba
  que la base sea "la correcta" más allá de esos campos declarados.
- La sección 4 verifica existencia nominal de objetos y habilitación de
  triggers; no compara definiciones completas (columnas de índices,
  expresiones, `convalidated`, acciones `ON DELETE`).
- `REPEATABLE READ` sostiene un snapshot durante toda la ejecución; en bases
  grandes conviene correrlo en horario de bajo impacto.
