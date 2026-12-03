# Guía operativa — preflight de migración (paquete de diagnóstico)

Estado: **preparado para revisión, no autorizado para ejecución sobre datos
reales**. Este paquete entrega consultas y un procedimiento reproducible de
diagnóstico previo a la migración del esquema histórico `e9af8ab` al candidato.
La validación se hizo únicamente en PostgreSQL local descartable con datos
ficticios; ningún resultado de fixture equivale a un preflight sobre datos
reales.

## 1. Contenido del paquete

| Archivo | Rol |
|---|---|
| `preflight.sql` | Diagnóstico de sólo lectura: identidad, estado de migraciones, objetos de esquema esperados y 11 chequeos de datos bloqueantes. |
| `fixtures/fixture-valido.sql` | Datos ficticios que no violan ninguna regla (control negativo). |
| `fixtures/fixture-ean-duplicado.sql` | EAN repetido dentro de un mismo pedido (control positivo B01). |
| `fixtures/fixture-sobreasignacion.sql` | Asignado agregado 11 > qty 10 (control positivo B02, guarda D-020). |
| `fixtures/fixture-violaciones.sql` | Una fila por regla violada: huérfanos y cantidades/estados inválidos (B03–B11). |
| `fixtures/alterar-estado-parcial.sql` | Simula deriva de esquema: objetos borrados con registro vivo y viceversa. |
| `fixtures/snapshot-verificacion.sql` | Conteos de filas, catálogo y secuencias para demostrar que el preflight no modifica nada. |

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

Además, la sección 4 del script verifica el **estado de esquema**: los 31
objetos que las 8 migraciones crearían (índices, constraints, tabla, funciones,
triggers, columnas) contra el registro en `migrations`, detectando estados
parciales o deriva. La sección 3 lista las migraciones registradas que no
pertenecen al inventario conocido (31 históricas + 8 candidatas = 39).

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

### 3.1 Entorno y base a autorizar

- Base objetivo: la que aloje el esquema histórico `e9af8ab` y esté candidata
  a recibir la migración (staging o réplica autorizada; nunca producción sin
  ventana explícita).
- Identidad a comprobar en la sección 0 del informe: `base`, `usuario`,
  `host`, `puerto`, `esquema_activo` y `version_servidor`. La referencia
  observada de staging es **PostgreSQL 18.7**: si el servidor difiere, la
  acreditación en la versión objetivo queda pendiente aunque el diagnóstico
  sea correcto (ver §6).
- Sección 2: las 8 tablas base deben figurar `presente = t`. Si alguna falta,
  la base no es la esperada: detenerse.

### 3.2 SHAs a revalidar

- Origen (esquema aplicado en la base): `e9af8abc32e1c78c312978101d903c0209d78cd1`.
- Candidato (código que se promoverá): el HEAD de la rama de release vigente
  al momento de la ventana. Este paquete congeló sus listas `VALUES` al SHA
  `e06dda60da5feb01d5d8d719f42587c0aff2e6bd` (31 históricas + 8 candidatas).
  **Si el candidato cambia, regenerar `preflight.sql`** (secciones 3 y 4) y
  repetir la validación con fixtures antes de usarlo.

### 3.3 Credenciales y permisos

- Credenciales por canal seguro (gestor de secretos / `.pgpass` / variable de
  entorno). Nunca en el repositorio, tickets, chats ni línea de comandos
  visibles en historial compartido.
- Permisos necesarios: `SELECT` sobre `order_items`,
  `pallet_base_order_items`, `activity_logs`, `pallets`, `users`,
  `pending_items`, `missing_item_requests`, `migrations` y lectura de
  catálogos (`pg_indexes`, `pg_constraint`, `pg_trigger`, `pg_proc`,
  `pg_class`, `pg_namespace`, `information_schema.columns`, `pg_sequences`).
  Idealmente un rol de sólo lectura; el script no necesita ningún permiso de
  escritura porque la transacción es `READ ONLY`.
- Límites ya incorporados: `statement_timeout = 60s`,
  `lock_timeout = 5s`, transacción `REPEATABLE READ READ ONLY` (snapshot
  coherente; no escribe filas, esquema ni secuencias).

### 3.4 Comandos exactos

```bash
# Diagnóstico (sólo lectura):
psql "host=<host> port=<puerto> dbname=<base> user=<usuario> sslmode=require" \
  -v ON_ERROR_STOP=1 -f pallet-backend/database/preflight/preflight.sql \
  | tee preflight-<fecha>-<base>.txt

# Opcional, para demostrar no-escritura en una réplica:
psql "<misma cadena>" -f pallet-backend/database/preflight/fixtures/snapshot-verificacion.sql > snap-antes.txt
# ... ejecutar preflight.sql ...
psql "<misma cadena>" -f pallet-backend/database/preflight/fixtures/snapshot-verificacion.sql > snap-despues.txt
diff snap-antes.txt snap-despues.txt   # no debe mostrar diferencias
```

### 3.5 Interpretación y puntos de parada

1. **Sección 0**: verificar que `base`/`host`/`puerto`/`version_servidor`
   corresponden al entorno autorizado antes de seguir.
2. **Sección 1**: `solo_lectura = on`, `aislamiento = repeatable read`.
3. **Sección 2**: `esquema_ok` implícito — si alguna tabla falta, el script
   imprime el mensaje de parada y no consulta negocio.
4. **Sección 3**: las 8 migraciones candidatas deben figurar `registrada = f`
   (salvo reintento de una corrida previa). La consulta de "desconocidas"
   debe devolver 0 filas; cualquier fila es deriva y frena la revisión.
5. **Sección 4**: cada migración debe estar `pendiente` (o `aplicada` sólo si
   la ventana es un reintento documentado). `parcial_o_inconsistente` frena:
   la migración fallaría o quedaría a medias; resolver manualmente antes.
6. **Sección 5**: cualquier `ocurrencias > 0` bloquea la migración indicada.
   Los `muestra` dan los IDs mínimos para localizar los datos a corregir
   (esa corrección es otro bloque de trabajo, no parte de este paquete).

**Dónde detenerse**: en el primer hallazgo bloqueante. El preflight no
corrige datos ni esquema; su salida es un diagnóstico que habilita (o no) la
ventana de migración.

### 3.6 Evidencia mínima que devolverá el operador

- Salida completa de `preflight.sql` (las 5 secciones), sin recortes.
- Identidad de la sección 0 (base, usuario, host, puerto, versión, fecha).
- `git rev-parse HEAD` del candidato validado y confirmación de que las
  listas `VALUES` del script corresponden a ese SHA.
- Si se usó el snapshot: los dos archivos y el resultado del `diff`.
- Versión real del motor consultado (para contrastar con el objetivo 18.7).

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
| Verificación de identidad/versión/esquema | Confirmación de versión objetivo PostgreSQL |
| Conteos y detección de bloqueos | Definición de RPO/RTO y plan de rollback |
| Evidencia del diagnóstico | Coordinación de tráfico, cola de jobs y limpieza |
| | Transición de enlaces públicos (D-006) |

Nada de la columna derecha está resuelto aquí ni debe asumirse.

## 5. Validación local con fixtures

Entorno de validación (descartable, fuera del repositorio):

- Motor: **PostgreSQL 17.12** local (`tools/pgsql17` del laboratorio temporal).
  La referencia observada de staging es **PostgreSQL 18.7**: la versión local
  difiere, por lo que **la acreditación en la versión objetivo queda
  pendiente**; los fixtures no son preflights sobre datos reales.
- PHP 8.4.27 + Laravel del worktree histórico `e9af8ab` (12.42.0) para crear
  el esquema base, y del candidato `9a1dbd9` (12.74.0) para el escenario de
  estado parcial.
- Bases desechables: `preflight_valido`, `preflight_ean`, `preflight_over`,
  `preflight_viol`, `preflight_parcial`, `preflight_vacio` (todas `DROP`/`CREATE`
  en el clúster local).

Comandos reproducibles (paths relativos al laboratorio):

```bash
# Esquema histórico + fixture (repetir por base):
cd worktrees/old-e9af8ab/pallet-backend
DB_DATABASE=<base> php -c ../tools/php-lab.ini artisan migrate --force
psql -h 127.0.0.1 -p 55432 -U postgres -d <base> \
  -v ON_ERROR_STOP=1 -f <repo>/pallet-backend/database/preflight/fixtures/<fixture>.sql

# Diagnóstico:
psql -h 127.0.0.1 -p 55432 -U postgres -d <base> -v ON_ERROR_STOP=1 \
  -f <repo>/pallet-backend/database/preflight/preflight.sql
```

Resultados observados (salidas completas en el laboratorio, fuera del repo):

| Escenario | Base | Resultado |
|---|---|---|
| Fixture válido | `preflight_valido` | B01–B11 en `0`; las 8 migraciones `pendiente`; snapshot antes/después idéntico; exit 0 |
| EAN duplicado | `preflight_ean` | B01 = 1 (`pedido 1 ean 7795550001112 ×2`); el mismo EAN en otro pedido no se marca; resto en 0 |
| Sobreasignación 11/10 | `preflight_over` | B02 = 1 (`item 1 qty 10 asignado 11`); resto en 0 |
| Violaciones múltiples | `preflight_viol` | B03–B11 cada una = 1 con su `muestra` (pallet_id 999, created_by 999, ids 1/2 por CHECK); B01/B02 en 0 |
| Estado parcial conocido | `preflight_parcial` | Migración completa + `alterar-estado-parcial.sql`: 4 `aplicada`, `2026_10_30_000004` `pendiente`, `000003`/`000005`/`2026_10_31` `parcial_o_inconsistente`; checks de datos en 0 |
| Esquema vacío | `preflight_vacio` | Las 8 tablas `presente = f`; mensaje de parada; exit 0 sin consultar negocio |

En los cinco escenarios con datos, `snapshot-verificacion.sql` antes y después
de `preflight.sql` produjo salidas idénticas (conteos de filas, catálogo de
índices/constraints/triggers/funciones y `last_value` de secuencias): el
paquete no modifica filas, esquema ni secuencias.

## 6. Limitaciones

- No ejecuta `migrate`, no corrige datos y no propone normalizaciones.
- No mide duración ni locks de la migración real; el backfill de
  `public_token` y los `CREATE INDEX` sobre tablas grandes pueden ser lentos
  en producción — evaluar por separado en la ventana.
- Los fixtures son sintéticos y pequeños: demuestran detección, no
  rendimiento ni cobertura de datos reales.
- La versión local (17.12) difiere de la referencia de staging (18.7):
  revalidar en la versión objetivo antes de confiar en el preflight final.
- `REPEATABLE READ` sostiene un snapshot durante toda la ejecución; en bases
  grandes conviene correrlo en horario de bajo impacto.
