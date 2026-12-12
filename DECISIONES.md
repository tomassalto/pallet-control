# 🧠 DECISIONES — Pallet Control

> **Qué es esto:** por qué el proyecto es como es. Un ADR (Architecture Decision Record) liviano.
> **Por qué importa:** permite reconstruir el contexto y evita que una sesión futura revierta una decisión pensada.
> **Se agrega:** cada vez que se toma una decisión con trade-offs. Nunca se borra — se marca como superada.

---

## Plantilla D-XXX

**Fecha:** _(fecha)_
**Estado:** ✅ vigente / ⚠️ superada por D-0XX

**Contexto**
_(Cuál era el problema o la situación que obligó a decidir.)_

**Opciones evaluadas**
| Opción | A favor | En contra |
|---|---|---|
| A | | |
| B | | |

**Decisión**
_(Qué se eligió.)_

**Por qué**
_(La razón concreta, atada a este proyecto.)_

**Trade-off aceptado**
_(Qué se resigna a cambio. Toda decisión resigna algo — si no encontrás qué, no la pensaste bien.)_

**Referencia normativa:** `BE-*` / `FE-*` / `DO-*` / `SEC-*` / `QA-*`

---

## Decisiones típicas que van a aparecer acá

```
□ Mecanismo de autenticación (sesión vs Sanctum vs JWT) y por qué
□ Enfoque de audit log (tabla propia vs paquete vs events)
□ "Pendiente" calculado vs almacenado
□ Estrategia de locking (pesimista con lockForUpdate vs optimista con versión)
□ Soft delete vs borrado físico en movimientos
□ Render vs VPS propio
□ Postgres vs MySQL
□ Dónde vive la lógica de negocio (controlador vs service vs action)
```

---

## D-001 — No forzar `protobufjs` dentro de Baileys 6

**Fecha:** 2026-08-24
**Estado:** ⚠️ superada parcialmente por la decisión operativa del 2026-08-24: WhatsApp es legado inactivo

**Contexto**
El audit del WhatsApp bot conserva una cadena crítica en
`Baileys 6.7.24 → libsignal 2.0.1 → protobufjs 6.8.8`. El registry no ofrece una
versión corregida de ese `libsignal`; Baileys 7 reemplaza la cadena, pero es una
versión mayor con cambios incompatibles y todavía se distribuye como release candidate.

**Opciones evaluadas**
| Opción | A favor | En contra |
|---|---|---|
| Override de `protobufjs` 6→7 | Audit potencialmente verde | Fuerza una versión mayor no declarada por libsignal; riesgo criptográfico y de sesión |
| Migrar Baileys 6→7 | Elimina la dependencia vulnerable y usa la línea soportada | Requiere migración, pruebas con sesión real y rollout separado |

**Decisión**
No usar `overrides` ni `npm audit fix --force`. El usuario confirmó que el bot de
WhatsApp fue descartado: queda fuera de runtime, deploy y gates activos. Si alguna vez
se reactiva, antes deberá migrarse a una versión soportada y obtener audit 0.

**Por qué**
`DO-SUPPLY` exige no forzar versiones mayores transitivas y validar cada
ecosistema de forma aislada. La cadena maneja cifrado y estado de WhatsApp, por lo
que una falsa corrección del lockfile es más peligrosa que un bloqueo explícito.

**Trade-off aceptado**
El código legado permanece en el repositorio con avisos conocidos, claramente marcado
como inactivo; a cambio no se desvía la modernización activa hacia un componente descartado.

**Referencia:** `DO-SUPPLY`, `SEC-SUPPLY`

---

## D-002 — Autoridades normativas por propiedad canónica

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto**
Las biblias originales mezclaban backend, seguridad, testing, frontend, operación y consejos no normativos. Las referencias por número de sección se volvían frágiles al editar los documentos.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Una biblia única | Un solo archivo | Contexto enorme, duplicación y ownership ambiguo |
| Una biblia por tecnología concreta | Búsqueda directa | Fragmentación y reglas repetidas |
| Cinco autoridades por responsabilidad | Contexto enrutable, propiedad estable | Requiere gobierno y referencias cruzadas |

**Decisión**
Mantener cinco autoridades: Backend (`BE-*`), Frontend (`FE-*`), DevOps (`DO-*`), Security (`SEC-*`) y Quality (`QA-*`). `ROUTER.md` combina rutas por tarea y los IDs estables sustituyen referencias por línea o numeración editorial.

`DOMINIO.md` y `PRODUCTO.md` describen Pallet Control sin convertirse en biblias técnicas. La teoría nueva entra únicamente por `GAP-XXX`.

**Por qué**
Separa responsabilidades sin impedir rutas transversales y permite cargar sólo el contexto necesario en cada sesión.

**Trade-off aceptado**
Una tarea puede requerir varias secciones de distintos documentos; a cambio cada regla tiene una única autoridad y evidencia definida.

**Referencia:** `BIBLIAS-GOBERNANZA.md`, `ROUTER.md`

---

## D-003 — Serializar ajustes de stock por `order_item`

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto**
`adjust-item` podía asignar más unidades que las pedidas y dejar el cambio aplicado si fallaba su auditoría. La cantidad de un item puede estar distribuida entre bases de distintos pallets, por lo que bloquear sólo la fila pivot actual no protege la invariante global.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Lock de la asignación actual | Menor contención | No existe al crear y no coordina otros pallets |
| Lock pesimista de `order_items` | Un punto común por item; implementación directa | Serializa los ajustes concurrentes del mismo producto |
| Versión optimista | Menos espera | Requiere versión, reintentos y cambio de contrato |

**Decisión**
En R-01 se bloquea `order_items` con `lockForUpdate()` y, dentro de la misma transacción, se leen en orden de `base_id` todas sus asignaciones, se valida `SUM(asignado) ≤ pedido`, se escribe y se crea el activity log. Un exceso o una pertenencia inválida devuelven `409`.

R-02 reutiliza ese coordinador para crear y actualizar bases. R-03 agrega recursos de contexto antes del coordinador con un orden único: pallets por ID, bases por ID, `order_items` por ID y pivots por `order_item_id/base_id`. Así, migraciones opuestas bloquean los mismos recursos en el mismo orden y cada conflicto se reevalúa después de esperar.

R-05 reutiliza el mismo coordinador al reducir la cantidad pedida: bloquea el `order_item`, lee y bloquea sus pivots por `base_id`, y rechaza con `409` cualquier nuevo total menor que la suma ya asignada. La actualización y su activity log confirman en la misma transacción.

**Por qué**
La fila de `order_items` existe antes de cualquier asignación y es compartida por todas las bases y pallets. Esto evita el hueco de bloquear filas pivot inexistentes y define un orden reproducible.

**Trade-off aceptado**
Dos ajustes del mismo item se ejecutan en serie. SQLite verifica comportamiento, rollback y presupuesto de queries; la garantía del lock se acredita separadamente en CI mediante dos procesos Laravel contra PostgreSQL.

**Referencia normativa:** `BE-VALID`, `BE-ERR`, `BE-TX`, `SEC-LOG`, `QA-INVARIANT`

---

## D-004 — Excepción temporal para `deepmerge` transitivo de Workbox

**Fecha:** 2026-10-29
**Estado:** ✅ vigente hasta 2027-01-29

**Contexto**
Tras actualizar el lockfile frontend sin saltos mayores, `npm audit` conserva cuatro hallazgos bajos del mismo advisory `GHSA-gcqx-w48m-w2h4`. La dependencia `deepmerge` llega por `vite-plugin-pwa → workbox-build → @rollup/plugin-node-resolve`. npm sólo propone bajar `vite-plugin-pwa` de 1.3.0 a 0.2.1 mediante `--force`.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| `npm audit fix --force` | Audit numéricamente vacío | Downgrade mayor incompatible y no revisado |
| Excluir todos los dev advisories | Pipeline simple | Oculta hallazgos altos del tooling |
| Bloquear desde moderado y revisar el bajo | Mantiene visibles los bajos y bloquea severidades relevantes | Requiere vencimiento y seguimiento |

**Decisión**
CI ejecuta `npm audit --audit-level=moderate` para frontend. Los cuatro bajos permanecen visibles. No se fuerza el downgrade. Responsable: mantenedor de Pallet Control. Vencimiento: 2027-01-29 o antes si Workbox publica una cadena corregida.

**Por qué**
La cadena afectada se usa al construir el service worker con fuentes controladas del repositorio y no forma parte del JavaScript servido en runtime. Los advisories altos y moderados sí fueron corregidos; backend npm y Composer quedan en cero.

**Trade-off aceptado**
El audit frontend informa cuatro bajos durante la excepción. A cambio se evita introducir una versión PWA incompatible y se siguen bloqueando hallazgos moderados, altos y críticos.

**Referencia normativa:** `DO-SUPPLY`, `SEC-SUPPLY`, `QA-SEC`

---

## D-005 — EAN único por pedido con lock y constraint

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto**
`OrderItemController::store` hacía check-then-insert sin coordinación. Dos requests podían crear el mismo EAN en un pedido y duplicar la cantidad pedida.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Sólo comprobar en PHP | Mensaje simple | No protege concurrencia ni escritores alternativos |
| Sólo índice único | Integridad durable | El conflicto depende de capturar una excepción de DB |
| Lock del pedido + índice único | Respuesta estable y defensa durable | Serializa las altas dentro del mismo pedido |

**Decisión**
Bloquear la fila `orders` durante el alta, comprobar el EAN y confirmar item + activity log en una transacción. Agregar `UNIQUE(order_id, ean)` como defensa final. La migración hace preflight y falla si hay duplicados históricos; no elimina ni fusiona información automáticamente.

**Por qué**
La fila del pedido existe antes que sus items y coordina todas las altas del mismo agregado. El índice protege además imports, consola o código futuro que no use el servicio.

**Trade-off aceptado**
Las altas de un mismo pedido se ejecutan en serie y un deploy con datos históricos inconsistentes requiere remediación explícita antes de aplicar la migración.

**Referencia normativa:** `BE-VALID`, `BE-DATA`, `BE-TX`, `BE-ERR`, `SEC-LOG`, `QA-INVARIANT`

---

## D-006 — Token opaco para acceso público a pedidos

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto y amenaza**
La vista pública exponía cliente, EAN, cantidades, precios, fotos, pallets y OCR mediante el código comercial del pedido, que suele ser numérico y enumerable. Los actores considerados son el destinatario legítimo del enlace, un tercero que recibe el enlace y un atacante anónimo que prueba códigos o genera tráfico. El activo es información operativa compartida: no es pública por defecto, aunque el producto permita entregarla a quien posea el enlace.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Sólo rate limit sobre el código | Cambio pequeño | La enumeración sigue siendo viable y distribuible |
| Login obligatorio | Máxima atribución | Rompe la experiencia de compartir con clientes sin cuenta |
| Token opaco + límites por IP/recurso | Conserva el enlace público y evita enumeración práctica | El enlace funciona como credencial y debe protegerse |

**Decisión**
Separar `orders.code` de un `public_token` aleatorio de 48 caracteres, único y oculto en la serialización general. La API autenticada de detalle entrega el token exclusivamente para construir el link y QR. GET público y solicitud de faltantes resuelven sólo por token; el código comercial deja de ser un localizador válido. La lectura limita 60 requests por IP y 20 por combinación IP/recurso por minuto; la escritura limita 20 y 5 respectivamente, con `429` y `Retry-After`.

La migración asigna tokens a pedidos existentes y los nuevos los generan desde el modelo. Los enlaces históricos basados en `code` se invalidan deliberadamente: sostener compatibilidad mantendría H-001. La aplicación debe regenerar y volver a compartir esos enlaces.

**Riesgo residual y operación**
Quien obtenga el enlace puede consultar la vista hasta que el token sea rotado por operación administrativa; no se registra cada lectura para evitar ruido y datos innecesarios. La detección se basa en patrones de rate limiting. Una interfaz de rotación y expiración temporal podrá evaluarse si el piloto demuestra esa necesidad.

**Referencia normativa:** `SEC-THREAT`, `SEC-AUTHZ`, `SEC-DATA`, `SEC-ABUSE`, `BE-API`, `QA-CONTRACT`, `QA-SEC`

---

## D-007 — Ciclo de vida de sesiones Sanctum

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto**
La PWA usa tokens bearer de Laravel Sanctum. El token se almacena hoy en `localStorage`, se envía en `Authorization` y se persiste hasheado por Sanctum. El riesgo inmediato era que desactivar una cuenta no revocaba credenciales y que los cambios de rol conservaban el mismo identificador de sesión.

**Decisión**
Mantener Sanctum bearer para el cliente actual, con emisión sólo tras login válido, revocación del token actual en logout y revocación de todos los tokens al desactivar una cuenta o cambiar su rol. Toda ruta autenticada verifica además `is_active`, de modo que una credencial residual no habilita operación. Login inexistente, password incorrecto y cuenta inactiva comparten el mismo `401` genérico y el límite de intentos existente.

Los cambios de estado y privilegio se bloquean por usuario, confirman junto con la revocación y el activity log, y obligan a iniciar una sesión nueva. Telegram conserva una credencial independiente y falla cerrado cuando su secreto no está configurado.

**Trade-off y riesgo residual**
Un cambio administrativo expulsa al usuario de todos sus dispositivos. `localStorage` mantiene exposición ante XSS; migrar a cookies `HttpOnly` requiere una decisión coordinada de dominios, CSRF y despliegue y no se improvisa dentro de R-07.

**Referencia normativa:** `BE-AUTH`, `BE-ERR`, `SEC-IDENTITY`, `SEC-SECRET`, `SEC-LOG`, `QA-SEC`, `QA-CONTRACT`

---

## D-008 — Contrato de errores inesperados de API

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto**
La API combinaba respuestas esperadas de dominio con excepciones internas renderizadas por Laravel y varios controladores devolvían mensajes crudos. El frontend consume principalmente `message`; cambiar todos los errores a una envoltura nueva habría roto contratos 401/403/404/409/422 sin aportar valor al fallo interno.

**Decisión**
Conservar los contratos esperados actuales y normalizar en el handler global toda excepción que termine en 5xx bajo `/api/*`. La respuesta contiene sólo `message` genérico y un UUID `error_id`; la misma referencia se agrega al contexto del log y al header `X-Error-Id`. La normalización se aplica incluso con debug habilitado.

Los controladores no capturan una excepción inesperada para convertirla en 422 ni exponen su texto. Las excepciones de dominio diseñadas para usuario mantienen su status y `message`. Telegram muestra un texto recuperable genérico y conserva el detalle únicamente en el log técnico. El endpoint legado de carga del bot queda sin desarrollo funcional, pero tampoco puede filtrar una excepción si recibe tráfico residual.

**Trade-off aceptado**
El contrato común mínimo es `message`; `errors`, campos de conflicto y `error_id` son extensiones según la categoría. No se fuerza una envoltura idéntica para todos los 4xx porque son contratos activos del frontend y requieren una migración separada si se desea cambiarlos.

**Referencia normativa:** `BE-ERR`, `BE-API`, `SEC-LOG`, `QA-CONTRACT`, `QA-SEC`, `FE-DATA`

---

## D-009 — Guard productivo común y runtime no root

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto**
El repositorio mantiene dos caminos de despliegue, Docker y Nixpacks. Docker ejecutaba supervisor como root y ninguno de los dos caminos garantizaba que una variable externa no activara debug en producción.

**Decisión**
Centralizar la normalización productiva en `deploy-env.sh`, consumido por ambos caminos. Cuando `APP_ENV=production` o no está definido, el script fuerza `APP_DEBUG=false` antes de cachear configuración o iniciar la aplicación. Docker declara `USER www-data`, asigna sólo los directorios de escritura necesarios y ejecuta web y worker con ese usuario.

El `.env` local del frontend deja de ser un artefacto versionado; `.env.example` documenta exclusivamente el valor público esperado y Git/Docker excluyen los archivos reales. CI construye la imagen y prueba tanto UID no root como el guard de debug.

**Trade-off aceptado**
Una intención de depurar producción se ignora deliberadamente y debe reproducirse en un entorno controlado. La imagen tarda más en CI porque el gate compila el artefacto real; esa evidencia es necesaria para no declarar seguridad sólo por inspección del Dockerfile.

**Referencia normativa:** `DO-ENV`, `DO-CONTAINER`, `DO-RELEASE`, `DO-SUPPLY`, `SEC-SECRET`, `SEC-SUPPLY`, `QA-SEC`, `QA-RESILIENCE`

---

## D-010 — Imagen reproducible y readiness mínimo

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto**
La imagen productiva incluía Composer, dependía de tags mutables y sólo exponía `/up`, que acredita proceso vivo pero no capacidad de consultar la base de datos. El contexto de build enviaba tests, documentación y componentes inactivos innecesarios.

**Decisión**
Separar cuatro etapas: frontend, base PHP, resolución de vendor y runtime. Composer existe únicamente en `vendor-build`; runtime recibe `vendor/` ya resuelto. Node 22 Alpine, PHP 8.4 CLI Alpine y Composer 2 conservan tags legibles y quedan fijados además al digest oficial consultado el 2026-10-29.

`/up` permanece como liveness y `/ready` comprueba una consulta mínima a la base. Readiness responde sólo estado y servicio, con 503 genérico ante fallo. El `HEALTHCHECK` de Docker consume `/ready`. `.dockerignore` excluye secretos, VCS, tests, logs, documentación, caches y el bot legado.

CI construye la imagen real y verifica que no contenga Composer, tests ni documentación backend, que el healthcheck apunte a `/ready`, que runtime no sea root y que el guard productivo siga vigente.

**Trade-off aceptado**
Los digests aportan reproducibilidad pero no reciben actualizaciones implícitas. Deben renovarse mediante cambio revisado cuando exista parche de seguridad o actualización planificada, ejecutando nuevamente build, audits y gates. Readiness sólo acredita la dependencia crítica inmediata —base de datos— y no convierte R2, OCR o Telegram en requisitos para servir tráfico general.

**Referencia normativa:** `DO-CONTAINER`, `DO-SUPPLY`, `DO-RELEASE`, `SEC-SUPPLY`, `QA-SEC`, `QA-RESILIENCE`

---

## D-011 — Reset productivo exclusivamente manual

**Fecha:** 2026-10-29
**Estado:** ✅ vigente

**Contexto**
El entrypoint ejecutaba un borrado irreversible cuando `RESET_ON_STARTUP=true`. Una variable olvidada podía repetir el reset en cada deploy y el comando continuaba aunque una tabla no existiera o un `DELETE` fallara.

**Decisión**
Eliminar por completo el reset automático del arranque. El único camino admitido es ejecutar `php artisan app:reset --confirm` desde una sesión de mantenimiento explícitamente autorizada y después de verificar un backup.

El comando hace preflight de todas las tablas esperadas antes de modificar datos, incluye tablas operativas vigentes y ya no referencia `movements`. Los `DELETE` se ejecutan dentro de una transacción y sólo después del commit se eliminan archivos de pallets y pedidos. Productos permanecen fuera del reset por definición funcional.

**Trade-off aceptado**
El reset deja de poder automatizarse con una variable de Render y requiere acceso operativo consciente. Base de datos y object storage no comparten transacción: si falla la limpieza de archivos después del commit, el comando falla y puede dejar objetos huérfanos, pero nunca borra archivos antes de saber que la base confirmó.

**Referencia normativa:** `DO-ENV`, `DO-RELEASE`, `DO-DR`, `SEC-SECRET`, `QA-SEC`, `QA-RESILIENCE`

---

## D-012 — Listados de pendientes paginados por estado

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
`GET /pending-items` cargaba y serializaba todo el historial, y el frontend descargaba el conjunto completo para separar pendientes y resueltos. El costo crecía con datos que la pantalla no mostraba y los contadores visibles dependían sólo de lo descargado.

**Decisión**
El contrato acepta `status`, `page` y `per_page`; valida el estado, usa 25 filas por defecto y limita cada página a 100. La respuesta estable es `{ data, meta }`, con página actual, última página, tamaño y total. El orden agrega `id` como desempate determinista.

El frontend mantiene paginación independiente para pendientes y resueltos, utiliza los totales del servidor e invalida ambas consultas después de mutaciones. Backend y único consumidor versionado migran juntos; no se conserva temporalmente la respuesta plana porque no existe otro consumidor activo acreditado.

**Trade-off aceptado**
Cambiar de pestaña puede requerir una consulta adicional, a cambio de acotar transferencia, serialización y memoria. La medición SQLite permite comparar el cambio en un entorno controlado, pero no sustituye observabilidad ni un baseline productivo.

**Referencia normativa:** `BE-API`, `BE-PERF`, `FE-DATA`, `QA-CONTRACT`, `QA-PERF`, `DO-OBS`

---

## D-013 — Cobertura explícita de FK y conservación del audit log

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
Varias claves foráneas carecían de un índice cuyo primer campo fuera la propia FK en PostgreSQL. `activity_logs.pallet_id` tenía índice compuesto, pero no constraint, por lo que podía conservar referencias imposibles.

**Decisión**
Agregar índices nombrados únicamente a las nueve FK sin cobertura existente. No duplicar índices cuando una clave única o compuesta ya comienza por la misma columna.

Antes de agregar `activity_logs.pallet_id → pallets.id`, la migración busca huérfanos y falla sin modificar el esquema si encuentra uno. Al eliminar un pallet, la referencia del log pasa a `null`: la evidencia histórica se conserva y no bloquea el borrado de la entidad operativa.

**Trade-off aceptado**
Cada índice aumenta almacenamiento y costo de escritura; se limita el cambio a FK concretas usadas en joins o acciones referenciales. `nullOnDelete` pierde el enlace navegable al pallet eliminado, pero evita borrar el registro de auditoría. La política general de borrado histórico sigue abierta en H-009.

**Referencia normativa:** `BE-DATA`, `DO-RELEASE`, `QA-DATA`, `QA-RESILIENCE`

---

## D-014 — Constraints por fila equivalentes en PostgreSQL y SQLite

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
Cantidades y estados dependían de validación HTTP. Escrituras internas o directas podían crear cantidades nulas o negativas, completar más unidades que las pedidas o introducir estados fuera del contrato.

**Decisión**
Proteger en base las siete reglas por fila acreditadas en H-015. PostgreSQL recibe constraints `CHECK` nombrados, agregados primero como `NOT VALID` y validados después del preflight. SQLite, que no permite agregar checks a tablas existentes, usa triggers `BEFORE INSERT/UPDATE` con la misma expresión y nombres estables.

La migración admite sólo los dos motores soportados, aborta ante datos incompatibles antes de crear reglas y su `down()` elimina constraints o triggers. La aplicación conserva validación de entrada y devuelve `409` para el conflicto `done_qty > qty` antes de depender del error de persistencia.

**Trade-off aceptado**
SQLite y PostgreSQL usan mecanismos distintos, pero comparten comportamiento probado. Los triggers SQLite no se presentan como arquitectura productiva. La suma global asignada entre bases queda fuera: H-006 requiere coordinación transaccional o una defensa agregada, no un `CHECK` simple.

**Referencia normativa:** `BE-DATA`, `BE-VALID`, `BE-TX`, `DO-RELEASE`, `QA-DATA`, `QA-INVARIANT`, `QA-RESILIENCE`

---

## D-015 — Revisión única y atómica de solicitudes faltantes

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
La aprobación actualizaba primero la solicitud y luego creaba un pendiente y su audit log. Un fallo intermedio dejaba una aprobación sin pendiente; dos administradores simultáneos podían crear efectos duplicados.

**Decisión**
Bloquear la fila `missing_item_requests` dentro de una transacción y reevaluar su estado después de adquirir el lock. Sólo `pending_review` puede transicionar a `approved` o `rejected`. Estado, metadatos de revisión, pendiente derivado y audit log confirman o revierten juntos.

Una revisión posterior o concurrente devuelve `409` y no cambia la decisión previa. No se reintenta automáticamente una operación que ya pudo esperar por el lock.

**Trade-off aceptado**
La revisión queda serializada por solicitud, no globalmente. Un administrador que intenta cambiar una decisión ya confirmada debe usar un flujo futuro explícito de corrección; reutilizar el endpoint de revisión ocultaría historia y podría duplicar pendientes.

**Referencia normativa:** `BE-TX`, `BE-VALID`, `BE-ERR`, `SEC-LOG`, `QA-INVARIANT`, `QA-RESILIENCE`

---

## D-016 — Asociación pedido/pallet única y atómica

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
Dos endpoints asociaban la misma relación con implementaciones distintas. `syncWithoutDetaching` ocultaba duplicados, pero cada repetición emitía un nuevo audit log y Telegram. La creación por código tampoco confirmaba junto a pivot y auditoría.

**Decisión**
Centralizar ambos recorridos en un servicio. Toda operación bloquea primero el pallet y luego el pedido, comprueba la fila pivot, inserta la relación y registra auditoría dentro de una transacción. Una asociación existente devuelve `409` sin efectos secundarios.

Cuando el recorrido por código crea un pedido, creación, log de alta, pivot y log de asociación confirman juntos. Telegram se envía únicamente después de que la transacción termina y nunca mientras se mantienen locks.

**Trade-off aceptado**
Repetir la misma asociación deja de ser un éxito idempotente silencioso y pasa a ser conflicto explícito, evitando evidencia duplicada. La notificación Telegram es best-effort posterior al commit: su fallo no revierte una asociación durable ni mantiene abierta la transacción.

**Referencia normativa:** `BE-ARCH`, `BE-TX`, `BE-VALID`, `BE-ERR`, `SEC-LOG`, `QA-INVARIANT`, `QA-RESILIENCE`

---

## D-017 — Subidas de fotos con compensación explícita

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
Las subidas escribían primero el object storage y luego la fila de foto y el audit log sin una unidad de confirmación. Una falla de base dejaba archivos huérfanos; el alta de tickets por bot además creaba el ticket antes de convertir la imagen. El driver de storage puede devolver `false` sin lanzar una excepción.

**Decisión**
Guardar y convertir el objeto antes de abrir la transacción de base. Después, confirmar fila de negocio y auditoría en una única transacción. Ante cualquier excepción de esa transacción, intentar eliminar el objeto recién creado y relanzar el error original. Si la compensación falla y el objeto continúa presente, registrar un evento crítico con disco y ruta, sin filtrar esa información al cliente.

Aplicar el mismo servicio a los endpoints web y al servicio activo usado por Telegram. Para tickets creados por el bot, usar una ruta que no dependa del identificador del ticket y crear ticket, foto y auditoría juntos después de almacenar el objeto. Tratar un `put()` con resultado `false` como fallo de almacenamiento.

**Trade-off aceptado**
La compensación no convierte DB y object storage en una transacción distribuida: una caída durante el cleanup aún puede dejar un objeto huérfano, que queda señalado críticamente para reconciliación. El patrón sirve para altas; los borrados requieren intención durable y reintento, y se resuelven por separado.

**Referencia normativa:** `BE-ARCH`, `BE-TX`, `BE-ERR`, `SEC-FILE`, `SEC-LOG`, `DO-INFRA`, `QA-INVARIANT`, `QA-RESILIENCE`

---

## D-018 — Borrado de archivos mediante intención durable (outbox)

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
Los borrados de fotos de pallet, base y ticket, y de tickets completos, eliminaban primero el objeto y después la fila y el audit log, sin transacción. Un fallo de base dejaba filas apuntando a archivos inexistentes o borrados sin auditoría; un fallo de storage —`delete()` puede devolver `false` o lanzar— dejaba objetos huérfanos sin rastro. Borrar un pallet o una base eliminaba las fotos por cascada sin limpiar sus objetos. DB y object storage no comparten transacción.

La cola de producción usa el driver `database` con un worker supervisado; los tests usan `sync`. Un job despachado entre el commit y el `dispatch` se pierde si el proceso cae, y no existe scheduler activo en el runtime: `schedule:work` no corre y activarlo encendería además `pallet:archive`, cuya política de retención depende de H-009.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Borrar objeto dentro de la transacción | Simple | Llamada remota con transacción abierta; si la DB revierte, el archivo ya no existe |
| Job after-commit sin registro | Sin tabla nueva | Un crash entre commit y dispatch pierde la intención; sin estado visible |
| Intención en tabla propia + job after-commit + barrido | Durable, visible, reintentable e idempotente | Tabla y proceso adicionales; limpieza eventual, no inmediata |

**Decisión**
La base de datos es la fuente autoritativa. Cada borrado bloquea y relee las filas afectadas, elimina la entidad, crea el audit log y registra una intención por objeto en `pending_file_deletions` (disco y ruta, únicos) dentro de la misma transacción. Si cualquiera falla, no queda entidad borrada, auditoría ni intención.

Después del commit se despacha `DeleteStoredFile` con el identificador de la intención. El borrado físico se considera satisfecho si `delete()` confirma o si el objeto ya no existe. Un `false` con objeto presente o una excepción incrementa intentos, registra la clase del error, programa backoff acotado y deja la intención pendiente. Reintentar una intención completada no tiene efecto.

`storage:retry-pending-deletions` procesa intenciones vencidas sin depender de la cola y recupera trabajos perdidos por crash. Corre como programa supervisado propio cada diez minutos, sin activar el scheduler. Tras diez intentos la intención queda agotada: se excluye del barrido automático, se alerta como crítica y sólo se reprocesa con `--include-exhausted` después de diagnosticar el storage.

El mismo mecanismo cubre borrado de pallet y de base, cuyas fotos se eliminaban por cascada sin limpiar objetos. `pallet:archive` y el reset manual de D-011 quedan fuera de este cambio.

**Trade-off aceptado**
El borrado físico es eventual: durante una caída de R2 el objeto sigue existiendo, inaccesible desde la aplicación porque ninguna fila operativa lo referencia, hasta que un reintento confirme su eliminación. El usuario recibe éxito cuando la base confirmó. Las intenciones completadas se conservan como evidencia; su depuración requiere una política de retención posterior. Nixpacks no ejecuta worker ni barrido, por lo que en ese camino la limpieza queda pendiente hasta resolver H-038.

**Referencia normativa:** `BE-TX`, `BE-ASYNC`, `BE-ERR`, `BE-DATA`, `SEC-FILE`, `SEC-LOG`, `DO-INFRA`, `QA-INVARIANT`, `QA-RESILIENCE`

**Revisión 2026-10-31:** la política de retención de completadas y el procesamiento concurrente de una misma intención quedan definidos por D-027.

---

## D-019 — Operabilidad de colas y limpieza de archivos

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
D-018 dejó intenciones durables de borrado, un job y un barrido supervisado, pero la operación no era verificable: el worker productivo corre con `--timeout=120` mientras la conexión `database` reserva trabajos por `retry_after=90`, de modo que un OCR largo podía ejecutarse dos veces. `ProcessTicketOcr` no declaraba intentos, backoff ni timeout. El job de borrado relanzaba la excepción original, cuyo texto termina en `failed_jobs`. Una intención agotada no dejaba auditoría y no existía un conteo operativo ni un criterio de antigüedad para detectar worker o barrido detenidos.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Hacer fallar `/ready` si hay pendientes viejos | Señal automática de plataforma | Un R2 caído o un barrido detenido dejaría sin servicio a toda la aplicación |
| Job único con lock de cache | Evita duplicados en cola | Depende del cache store y no reemplaza la idempotencia ya existente |
| Comando de estado con umbral + auditoría de fallos terminales | Señal accionable, no afecta servicio, verificable en tests | Requiere un chequeo externo que lo invoque |

**Decisión**
- `retry_after` de la conexión `database` pasa a 150 segundos por defecto, mayor que el timeout del worker (120) y de cada job. Un test protege esa relación leyendo `supervisord.conf`.
- `ProcessTicketOcr` declara explícitamente el comportamiento efectivo vigente: dos intentos, backoff de 30 segundos y timeout de 110; su fallo terminal se registra sin mensaje interno.
- El borrado de objetos relanza una excepción saneada con la clase original y el identificador de la intención, sin mensaje ni excepción encadenada.
- Cuando una intención alcanza el máximo de intentos, el cambio de estado y un activity log `file_deletion_exhausted` confirman juntos. Reprocesar agotadas con `--include-exhausted` deja un activity log `file_deletion_exhausted_retried`.
- `storage:cleanup-status` informa pendientes, antigüedad del más viejo, agotadas, completadas en 24 horas y jobs fallidos de borrado. Sale con error si existe alguna agotada o si el pendiente más antiguo supera `STORAGE_CLEANUP_ALERT_MINUTES` (60 por defecto). El barrido emite un log crítico con el mismo criterio.
- Se reutiliza `storage:retry-pending-deletions` como comando de reconciliación; no se crea un segundo comando equivalente. Duplicados en cola se resuelven por idempotencia, sin `ShouldBeUnique`.
- `/ready` conserva el alcance de D-010: la limpieza es eventual y no condiciona servir tráfico.

**Recuperación operativa**
1. Ejecutar `php artisan storage:cleanup-status`.
2. Si hay pendientes viejos, verificar que los programas `worker` y `file-cleanup` estén vivos y ejecutar `php artisan storage:retry-pending-deletions`.
3. Si hay agotadas, diagnosticar el storage y luego ejecutar `php artisan storage:retry-pending-deletions --include-exhausted`.
4. Los jobs de borrado en `failed_jobs` pueden reintentarse con `php artisan queue:retry` o descartarse: la intención en base sigue siendo la fuente autoritativa.
5. Después de un crash no hace falta acción manual: el barrido retoma intenciones cuyo job nunca se encoló o cuyo resultado no llegó a registrarse.

**Trade-off aceptado**
La alerta existe como comando y log crítico; conectarla a un monitor externo depende de la plataforma y queda pendiente con H-029/H-038. Un worker caído no vuelve no-ready la aplicación. El OCR conserva el reintento ya vigente y su costo potencial en el proveedor.

**Referencia normativa:** `BE-ASYNC`, `BE-ERR`, `DO-CONTAINER`, `DO-RELEASE`, `DO-OBS`, `DO-DR`, `SEC-LOG`, `QA-RESILIENCE`

**Revisión 2026-10-31:** D-027 agrega a `storage:cleanup-status` las métricas de leases y retención sin cambiar el criterio de alerta. Suma al procedimiento la recuperación de leases vencidos y la purga manual de completadas. "Duplicados en cola se resuelven por idempotencia" pasa a ser también exclusión: un reclamo por lease impide que job y barrido llamen al storage a la vez.

---

## D-020 — Invariante agregada asignado ≤ pedido en base de datos

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
D-003 protege la invariante en los recorridos R-01 a R-05 mediante el lock del `order_item`, y D-014 dejó fuera la suma entre filas por no ser un `CHECK` por fila. El inventario de escritores de `pallet_base_order_items` y de `order_items.qty` encontró dos recorridos fuera de esa regla: el import de pedidos reescribe `qty` sin locks ni comparación con lo asignado, y la desvinculación de pallet borra asignaciones, pivot y auditoría sin transacción, de modo que una asignación concurrente puede quedar huérfana. Cualquier escritor directo o futuro también puede violar la invariante.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Sólo validación en cada servicio | Sin cambios de esquema | Depende de que cada escritor futuro recuerde la regla |
| Vista materializada o columna de total | Lectura rápida | Duplica estado y exige mantenerlo consistente |
| Trigger que bloquea el `order_item` y recalcula la suma | Defensa única para todo escritor; serializa por ítem; reutiliza el lock que los servicios ya toman | Lógica en base y en dos dialectos |

**Decisión**
- **Orden global de locks:** `pallets` → `bases` → `order_items` (por id) → `orders` (por id) → asignaciones (por `order_item_id`, `base_id`). Los recorridos existentes ya son subsecuencias de este orden.
- **Trigger en PostgreSQL:** después de insertar o actualizar una asignación, y después de actualizar `order_items.qty`, un trigger bloquea la fila del `order_item` con `FOR UPDATE`, recalcula la suma y rechaza con `SQLSTATE 23514` si la suma supera la cantidad pedida. Los recorridos de aplicación ya poseen ese lock, por lo que el trigger no agrega esperas ni ciclos. Para escritores directos, el lock del ítem serializa la comprobación y evita que dos transacciones lean sumas obsoletas.
- **Triggers en SQLite:** `AFTER INSERT/UPDATE` con `RAISE(ABORT)` aplican la misma expresión. SQLite serializa escrituras y no acredita concurrencia.
- **Trigger inmediato, no diferido:** ningún recorrido sobreasigna transitoriamente. Migrar debita el origen antes de acreditar el destino, y una base tiene una sola fila por ítem.
- **Migración:** un preflight aborta antes de crear los triggers si existen ítems sobreasignados. No corrige datos automáticamente.
- **Import de pedidos:** bloquea los ítems existentes del pedido por id y luego el pedido, compara cada nueva cantidad con lo asignado y responde `409` con `conflicts` (`ean`, `assigned`, `requested`) sin aplicar ningún cambio. Ítems, productos y un activity log `order_imported` confirman en una transacción.
- **Desvincular un pallet:** bloquea pallet, bases, ítems del pedido y pedido en ese orden. Asignaciones, pivot y auditoría confirman juntos, y Telegram se envía después del commit.
- **Respuesta ante el trigger:** si el trigger rechaza una escritura que pasó la validación de aplicación, el error es interno (`5xx`), porque revela un escritor que no respeta la regla.

**Trade-off aceptado**
Las escrituras de asignaciones ejecutan una suma por fila afectada. El import se vuelve todo-o-nada ante conflictos. Un ítem nuevo creado por R-04 durante un import puede quedar fuera del primer lock; ese caso extremo puede terminar en un deadlock detectado por PostgreSQL y en un `5xx` reintentable, nunca en sobreasignación. El import conserva la eliminación de ítems ausentes con sus asignaciones; la política de conservación sigue abierta en H-009.

**Corrección tras CI (misma rama)**
PostgreSQL toma `FOR KEY SHARE` sobre la fila padre al insertar o actualizar una fila con FK. Un recorrido que primero bloqueaba el `order_item` y después insertaba asignaciones o activity logs esperaba implícitamente `pallets`/`pallet_bases`/`orders`. Eso invertía el orden global frente a quien bloquea esos padres `FOR UPDATE`, y produjo un deadlock intermitente entre desvinculación y adjust-item. La regla se completa así: todo recorrido adquiere `FOR SHARE` sobre los padres que sus FKs referencian antes del primer lock posterior en el orden. Se aplica en adjust-item, crear, actualizar y eliminar base, actualizar ítem y agregar ítem. El costo es una o dos consultas de lock por operación.

**Revisión 2026-10-30 — ítems ausentes del import (H-044)**
La eliminación de ítems ausentes con sus asignaciones contradecía la invariante "reducir la cantidad pedida no puede dejar asignaciones por encima del nuevo total" de `DOMINIO.md`: borrar un ítem es reducirlo a cero, y la cascada ocultaba la pérdida. Se corrige dentro de esta misma decisión, sin política nueva:
- Un ítem bloqueado ausente del archivo con cantidad asignada mayor que cero es un conflicto `{ean, assigned, requested: 0, reason: "removed"}`. Las reducciones de EAN presentes llevan `reason: "reduced"`. Todos se devuelven juntos en el `409` existente, con el mismo `message`, y no se escribe ningún ítem, asignación, producto ni activity log. `reason` es un campo aditivo.
- Los ítems ausentes sin asignaciones se siguen eliminando, como antes. El borrado se limita a los ítems bloqueados por el import: un ítem creado por R-04 después del primer lock ya no se borra a ciegas.
- El orden de locks no cambia. La comprobación usa las asignaciones ya bloqueadas `FOR UPDATE` dentro de la transacción. El trigger agregado sigue siendo la última defensa.
- Un archivo vacío o ininterpretable sigue respondiendo `422` antes de abrir la transacción, por lo que nunca vacía el pedido.

El trade-off "el import conserva la eliminación de ítems ausentes con sus asignaciones" queda reemplazado: ahora sólo se eliminan ítems ausentes sin asignaciones. La conservación histórica de ítems eliminados sigue abierta en H-009.

**Referencia normativa:** `BE-TX`, `BE-DATA`, `BE-VALID`, `BE-ERR`, `SEC-LOG`, `DO-RELEASE`, `QA-INVARIANT`, `QA-DATA`, `DOMINIO.md`

---

## D-021 — Atribución de creación de pallets y diagnóstico del índice de auditoría

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
`pallets.created_by` existe desde la creación de la tabla con la intención declarada de asociarlo a un usuario, pero toda alta lo escribe en `null`, no tiene FK ni índice y nadie lo lee (H-014). `DOMINIO.md` exige que una acción significativa sea atribuible, y el modelo multiempresa sigue sin decidir (`GAP-TENANCY`). H-016 reportaba un índice duplicado en `activity_logs.order_id`. La inspección de SQLite y PostgreSQL 17 muestra un único índice `activity_logs_order_id_index`: la segunda migración usa `CREATE INDEX IF NOT EXISTS` con el mismo nombre y no crea nada, pero su `down()` elimina el índice que pertenece a la primera.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Eliminar `created_by` | Esquema mínimo | Descarta una intención de atribución vigente y obliga a recrearla |
| Conservar sin cambios | Sin riesgo de migración | Columna engañosa y siempre vacía |
| Poblar con el usuario autenticado + FK `nullOnDelete` + índice | Atribución durable y consultable | No recupera historia previa |

**Decisión**
Las altas de pallet registran el usuario autenticado en `created_by`. Esto incluye el destino creado al migrar una base; las altas sin usuario quedan en `null`. Una migración agrega FK a `users` con `nullOnDelete` e índice, con preflight que aborta si existe una referencia a un usuario inexistente. No hay backfill: los pallets históricos conservan `null`. `created_by` es atribución, no autorización ni propiedad; ninguna regla de acceso lo consulta hasta resolver `GAP-TENANCY`.

H-016 se cierra sin migración, porque no existe índice duplicado en ningún motor. La asimetría del `down()` histórico no se corrige editando una migración aplicada: un rollback aislado de `2026_04_21_000001` deja `activity_logs.order_id` sin índice y debe evitarse o seguirse de un `migrate`. Un test fija que exista exactamente un índice cuyo primer campo sea `order_id`.

**Trade-off aceptado**
La atribución empieza con esta release. El rollback histórico conserva su riesgo documentado en lugar de reescribir una migración aplicada.

**Referencia normativa:** `BE-DATA`, `DO-RELEASE`, `SEC-LOG`, `QA-DATA`, `QA-RESILIENCE`, `DOMINIO.md`

---

## D-022 — Contrato único de validación para subidas de fotos

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
Las subidas web de fotos de pallet, de base y de ticket validaban inline con reglas distintas. Pallet usaba `image`, que admite jpg, png, gif, bmp y webp. Base y ticket admitían jpeg, png y webp. Base además buscaba el primer archivo de cualquier campo cuando faltaba `photo`. Ese fallback nunca permitía una subida exitosa, porque luego se exigía `photo`, pero producía mensajes y campos de error propios (`error_code`). El frontend envía siempre `photo` y consume `message`.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Form Request por endpoint conservando diferencias | Sin cambio de contrato | Tres fuentes de verdad para el mismo riesgo |
| Form Request común con allowlist amplia (`image`) | Ningún formato rechazado nuevo | Amplía base y ticket a gif/bmp sin necesidad |
| Form Request común con jpeg/png/webp y 20 MB | Una allowlist acotada y verificada por contenido | Pallet deja de aceptar gif y bmp |

**Decisión**
Una clase base de Form Request define una vez el contrato de `photo`: requerido, archivo subido correctamente, contenido jpeg/png/webp detectado por Laravel desde el contenido y máximo 20 MB. `note` es opcional, de hasta 1000 caracteres. Pallet la usa como Form Request, porque su recurso se resuelve por route-model binding. Base y ticket comprueban pertenencia dentro del controlador y hoy responden `404` antes de validar; para conservar ese orden aplican las mismas reglas y mensajes estáticos de la clase después de esa comprobación. Los mensajes están en español y son iguales para los tres recursos.

Los errores siguen el contrato estándar `422` con `message` y `errors.photo`. Desaparece el fallback de base y su `error_code`; antes del cambio, tests de caracterización acreditan que ese fallback nunca producía un alta. La autorización, el contrato de éxito `201`, el procesamiento en `PhotoPersistenceService` y la re-codificación a WebP no cambian. Telegram y el endpoint legado del bot quedan fuera.

**Trade-off aceptado**
Una foto de pallet en gif o bmp pasa a recibir `422`. El mensaje de error de base cambia de texto aunque conserva status y campo `message`.

**Referencia normativa:** `BE-API`, `BE-VALID`, `BE-ERR`, `SEC-FILE`, `SEC-INPUT`, `QA-CONTRACT`

---

## D-023 — Runner de tests frontend

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
`FE-GATE` exige ejecutar las pruebas definidas por Quality, pero el frontend no tenía runner. La única verificación automatizada era el build dentro del job backend; CI no ejecutaba ESLint frontend. `BIBLIAS-GOBERNANZA.md` deja la herramienta concreta a una decisión del proyecto. `QA-LEVELS`, `QA-CONTRACT`, `QA-DATA` y `QA-FLAKY` definen niveles, aislamiento de red, determinismo y contratos; `QUALITY-BIBLIA.md` cita los principios de Testing Library como fuente oficial. No existe hueco teórico.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Jest + transformador | Ecosistema amplio | Segunda cadena de transformación distinta de Vite; configuración ESM adicional |
| Vitest + jsdom + Testing Library | Reutiliza la configuración de Vite, ESM nativo, API compatible con Jest, consultas orientadas al usuario | Dependencias de desarrollo nuevas |
| Sólo E2E con navegador | Prueba recorridos completos | Lento y contrario a `QA-LEVELS` para contratos de componente |

**Decisión**
Adoptar Vitest con entorno jsdom y `@testing-library/react`, más `@testing-library/user-event` para interacción. Las versiones son estables, compatibles con Vite 7 y React 19, publicadas hace al menos siete días y fijadas por lockfile. No se agregan librerías de mock de red: los tests reemplazan `fetch` en el límite del cliente API. Un setup común limpia DOM, `localStorage`, mocks y temporizadores entre tests. Cada test crea su propio `QueryClient` sin reintentos.

`npm test` ejecuta la suite una vez, sin modo watch. CI ejecuta ESLint, tests y build del frontend en el job `ci`. El audit frontend conserva el umbral moderado y las excepciones de `D-004`; cualquier hallazgo nuevo introducido por estas dependencias se registra, no se oculta.

**Trade-off aceptado**
jsdom no reproduce layout, cámara ni service worker; esos riesgos siguen en revisión manual y en E2E futuros. El job `ci` tarda más por el paso frontend.

**Referencia normativa:** `FE-GATE`, `FE-DATA`, `FE-STATE`, `QA-LEVELS`, `QA-CONTRACT`, `QA-DATA`, `QA-FLAKY`, `QA-GATE`, `DO-CI`, `DO-SUPPLY`, `SEC-SUPPLY`

---

## D-024 — Correcciones acotadas reveladas por los flujos críticos frontend

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
Al caracterizar los recorridos críticos del frontend aparecieron tres desvíos frente a `FE-DATA` y `QA-RESILIENCE`:
- El polling del OCR consulta cada dos segundos sin límite y silencia todo error. Un job que falla definitivamente sólo deja log en el backend (D-019), así que la pantalla queda escaneando para siempre.
- Logout y una respuesta `401` eliminan el token pero conservan la cache de React Query con datos privados de la sesión anterior.
- `MyClients.jsx` declara callbacks `onError` que React Query v5 ya no ejecuta.

**Decisión**
- El polling OCR termina al confirmarse el resultado, al superar cinco minutos desde el inicio (más que dos intentos de 110 segundos con backoff de 30) o tras cinco errores consecutivos de consulta. En ambos cortes muestra un mensaje recuperable y permite cerrar. No se cambia el contrato backend.
- Logout y `401` cancelan y limpian la cache de queries mediante un callback registrado en el cliente API, igual que la navegación ya existente.
- `MyClients.jsx` emite sus toasts de error desde efectos sobre el estado de la query.
- No hay rediseño visual: los mensajes reutilizan componentes y estilos existentes.

**Trade-off aceptado**
Un OCR legítimo que tarde más de cinco minutos se muestra como demorado aunque luego termine. El resultado sigue disponible al reabrir la foto. Limpiar la cache obliga a recargar datos tras volver a iniciar sesión.

**Revisión 2026-10-30 — cierre de sesión con una única autoridad (H-043)**
El callback registrado en `main.jsx` limpiaba la cache, pero no podía actualizar el estado de `AuthProvider`: tras un `401`, `user` seguía en memoria sin token. Se reemplaza el segundo punto de la decisión:
- `AuthProvider` define `endSession`, idempotente: borra el token, cancela y vacía las queries y pone `user` en `null`. Lo usan logout, el arranque con `/auth/me` fallido y el `401` autenticado.
- El provider registra `endSession` en el cliente API al montarse y lo retira al desmontarse. `main.jsx` ya no registra callbacks.
- El cliente invalida sólo si el token almacenado sigue siendo el que llevaba la petición. Dos `401` concurrentes ejecutan una sola invalidación, y un `401` tardío de un token anterior no cierra una sesión obtenida después.
- El cliente ya no navega: `RequireAuth` redirige a `/login` al ver `user = null`, lo que evita navegaciones duplicadas.
- Un `401` sin token, como el login con contraseña incorrecta, conserva el mensaje del backend y no ejecuta el cierre.

**Revisión aprobada 2026-12-11 — `/auth/me` fallido y `endSession` (H-056)**
En la implementación aprobada, el disparador «arranque con `/auth/me` fallido» queda acotado: `401`, `403`
y cualquier otro error HTTP no previsto cierran sesión; sólo los fallos
transitorios —`5xx` con respuesta, timeout, corte de red sin respuesta y
`200` con identidad inválida según el contrato— conservan el token y
muestran un estado recuperable con reintento manual. La autoridad única,
la limpieza de cache y la protección ante respuestas de un token anterior
no cambian. Ver D-035 (aprobada por el usuario el 2026-12-11).

**Referencia normativa:** `FE-DATA`, `FE-STATE`, `FE-SESSION`, `SEC-IDENTITY`, `BE-ASYNC`, `QA-RESILIENCE`, `QA-CONTRACT`, `QA-LEVELS`

---

## D-025 — Conflictos de estado con `409`

**Fecha:** 2026-10-30
**Estado:** ✅ vigente

**Contexto**
El inventario de respuestas `4xx` de los controladores encontró conflictos de estado expresados con otros códigos:
- finalizar y reabrir un pallet devuelven `400` (H-027);
- finalizar un pedido devuelve `422` (H-027);
- ajustar un ítem en un pallet finalizado devuelve `422` (resto de H-023);
- repetir una solicitud de faltante dentro de la ventana anti-duplicado devuelve `422`.

Los servicios transaccionales ya usan `409`. El frontend no ramifica por esos status: consume `message` y, donde existen, los campos de detalle.

**Decisión**
Esos cinco casos devuelven `409` y conservan el cuerpo actual (`message` y, en finalizar pallet, los detalles de `canFinalize`). Siguen en `422` las entradas semánticamente inválidas: un ítem de otro pedido en el cuerpo, una cantidad faltante mayor a la pedida, un import que no se puede interpretar o la ausencia de `ean`/`last4`. No hay reemplazo global: cada cambio tiene un test de status y forma, y el frontend se verifica mostrando el `message` del `409`.

**Trade-off aceptado**
Un consumidor externo que ramifique por `400`/`422` en esos endpoints debe adaptarse; no existe ninguno conocido además de la PWA. Finalizar y reabrir siguen sin lock ni transacción: el código de estado se corrige, pero la carrera entre dos finalizaciones queda para una rebanada transaccional propia.

**Referencia normativa:** `BE-API`, `BE-ERR`, `BE-VALID`, `FE-DATA`, `QA-CONTRACT`, `SEC-LOG`

**Revisión 2026-10-31:** el riesgo residual "finalizar y reabrir siguen sin lock ni transacción" queda resuelto por D-026.

---

## D-026 — Autoridad transaccional de finalización y reapertura

**Fecha:** 2026-10-31
**Estado:** ✅ vigente

**Contexto**
Finalizar pallet, reabrir pallet y finalizar pedido verificaban requisitos sobre el modelo resuelto por la ruta y después escribían estado y auditoría sin transacción ni lock (H-045). Una base, foto, asignación, cantidad o asociación podía cambiar entre la verificación y la escritura; dos requests podían finalizar o reabrir sobre información obsoleta; un fallo de auditoría dejaba el estado aplicado; Telegram se enviaba aunque la auditoría luego fallara. Repetir finalizar sobre un pedido o pallet ya finalizado volvía a responder éxito y duplicaba evidencia.

El inventario de escritores relevantes:
- Estado: los tres endpoints, más `PATCH /pallets/{pallet}` y `PATCH /orders/{order}`, que escriben `status` sin reglas (H-046, fuera de alcance).
- Requisitos del pallet (bases, fotos de base, asignaciones de sus bases): crear, actualizar y eliminar base, adjust-item, migrar, desvincular pedido, eliminar pallet, subir y eliminar foto de base.
- Requisitos del pedido (ítems, cantidades, pallets asociados, asignaciones): agregar ítem (R-04), actualizar ítem (R-05), import, asociar/desasociar, y los escritores de asignaciones citados arriba, incluida la cascada al eliminar una base.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Sólo transacción alrededor del código actual | Atomicidad de estado y auditoría | Sigue decidiendo con datos leídos sin lock |
| Lock de la entidad y re-evaluación sin locks de dependencias | Serializa transiciones repetidas | Un escritor que no toma el lock de la entidad, como la cascada de base o el borrado de foto, sigue invalidando la decisión |
| Versión optimista | Sin esperas | Requiere columna, reintentos y cambio de contrato en todos los escritores |
| Lock de la entidad y de sus dependencias en orden D-020, con re-evaluación dentro | Reutiliza la estrategia vigente y la acredita en PostgreSQL | Serializa la transición con los escritores de esos recursos |

**Decisión**
- `FinalizationService` es la única autoridad para las tres transiciones. Los controladores traducen HTTP y notifican.
- **Orden global de locks:** D-020 se extiende con las fotos de base como hijas de `bases`: `pallets → bases → fotos de base → order_items → orders → asignaciones`.
- **Finalizar pallet:** pallet `FOR UPDATE` → bases `FOR SHARE` por id → fotos de base `FOR SHARE` por id → asignaciones de esas bases `FOR SHARE` por (`order_item_id`, `base_id`). Los conteos se calculan en PHP porque PostgreSQL no permite `FOR SHARE` con agregados.
- **Reabrir pallet:** pallet `FOR UPDATE`; no depende de otros recursos.
- **Finalizar pedido:** ítems del pedido `FOR SHARE` por id → pedido `FOR UPDATE` → asignaciones de esos ítems `FOR SHARE`. Pallets asociados y bases válidas se leen sin lock: asociar y desasociar bloquean el pedido, y la cascada de una base compite por las asignaciones. La consulta con lock no usa joins para no bloquear filas fuera de orden. Si el conjunto de ítems cambió entre el primer lock y el del pedido, la transición responde `409` ("El pedido cambió mientras se finalizaba. Volvé a intentarlo."), porque evaluar un ítem sin lock o bloquearlo tarde invertiría el orden.
- **Re-evaluación:** estado y requisitos se evalúan dentro de la transacción, con los mismos evaluadores puros que usan los endpoints `can-finalize`. Las reglas y los mensajes no cambian.
- **Transiciones repetidas:** finalizar algo ya finalizado responde `409` ("El pallet ya está finalizado." / "El pedido ya está finalizado."); reabrir un pallet no finalizado conserva su `409`. Ninguno escribe auditoría. Finalizar desde `paused` sigue permitido, y la auditoría registra el estado real anterior en lugar del `open` fijo del pedido.
- **Atomicidad:** estado y activity log confirman o revierten juntos.
- **Efectos post-commit:** Telegram se envía después de que la transacción confirmó y las relaciones de la respuesta se cargan fuera del lock. Es best-effort, como en D-016: su fallo no revierte la transición.
- **Escritores ajustados:** adjust-item re-evalúa `status` sobre el pallet ya bloqueado `FOR SHARE`, no sobre el modelo de la ruta. Eliminar una foto de base toma `FOR SHARE` sobre pallet y base antes del lock de la foto, según la regla de padres de D-020. Así evita competir con la finalización por la foto y dejarla obsoleta, y evita el deadlock con el `FOR KEY SHARE` del activity log.

**Trade-off aceptado**
Finalizar espera a los escritores en curso del mismo pallet o de los mismos ítems, y viceversa. Un alta concurrente de ítem puede rechazar una finalización que se puede reintentar. Las reglas existentes no cambian: crear, actualizar o eliminar bases y subir o eliminar fotos siguen permitidos sobre un pallet finalizado, y actualizar ítems o asignar en otras bases sobre un pedido finalizado, por lo que un cambio posterior al commit puede dejar una entidad finalizada que ya no cumpliría los requisitos. Cerrar esos recorridos es una decisión de dominio pendiente (`DOMINIO.md`, ciclo de transiciones). `PATCH /pallets/{pallet}` y `PATCH /orders/{order}` todavía pueden escribir `done` sin reglas (H-046).

**Referencia normativa:** `BE-ARCH`, `BE-TX`, `BE-VALID`, `BE-ERR`, `BE-ASYNC`, `SEC-LOG`, `QA-INVARIANT`, `QA-RESILIENCE`, `DOMINIO.md`

---

## D-027 — Ciclo de vida completo de las intenciones de borrado

**Fecha:** 2026-10-31
**Estado:** ✅ vigente

**Contexto**
D-018 conserva las intenciones completadas como evidencia y difiere su depuración a una política posterior. Sin esa política la tabla crece sin límite (H-047). `DO-DR` exige definir retención por dato y señala la retención infinita como antipatrón; `SEC-LOG` exige retención definida para la evidencia. Además, el job post-commit y el barrido podían procesar la misma intención al mismo tiempo y llamar dos veces al storage. Ante dos fallos simultáneos, cada uno guardaba `attempts` desde su copia en memoria y uno de los incrementos se perdía. Con eso el agotamiento y su auditoría podían retrasarse.

No hubo GAP teórico: `BE-TX` (sin llamadas de red dentro del lock, reintentos sólo idempotentes), `BE-ASYNC` (idempotencia y estado fallido), `DO-DR`/`SEC-LOG` (retención definida) y `QA-DATA`/`QA-RESILIENCE` (reloj controlado, proceso interrumpido) cubren el problema. El plazo concreto y el mecanismo de reclamo son decisiones de proyecto.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| `SELECT … FOR UPDATE` durante la llamada al storage | Exclusión simple | Mantiene una transacción abierta durante una llamada remota (`BE-TX`); un R2 lento retiene la fila |
| Lock de cache o `ShouldBeUnique` | Sin columnas nuevas | Depende del cache store, no cubre el barrido y no sobrevive a un worker muerto |
| Reclamo con lease en la fila + incremento bajo lock corto | Sin transacción durante el storage, recuperable al vencer, verificable con reloj controlado | Dos columnas; un worker colgado más allá del lease puede solaparse y se apoya en la idempotencia |
| Purga automática dentro del barrido supervisado | Crecimiento acotado sin intervención | Borra evidencia sin decisión operativa; el usuario eligió comando explícito |
| Comando manual de purga con dry-run y auditoría | Explícito, revisable y auditado | El crecimiento sólo se acota si alguien lo ejecuta |

**Decisión**
- **Estados derivados, sin columna de estado.** Pendiente (`completed_at` nulo, `attempts = 0`); reintentando (`0 < attempts < 10`); procesando (`claimed_until` futuro); agotada (`attempts ≥ 10`, sin completar); completada y retenida (`completed_at` presente); purgada (fila eliminada, contada en un activity log `file_deletions_pruned`).
- **Reclamo.** Antes de llamar al storage, un único `UPDATE` condicional fija `claim_token` (UUID) y `claimed_until = ahora + 300 s`, sólo si la intención no está completada y no tiene un lease vigente. El job excluye agotadas. El barrido exige además `available_at` vencido y sólo incluye agotadas con `--include-exhausted`. Si no afecta exactamente una fila, el proceso devuelve "omitida" sin tocar el storage. Ni el job ni el barrido lo tratan como error.
- **Lease de 300 s.** Es mayor que el timeout de `DeleteStoredFile` (60 s) y menor que el intervalo del barrido (600 s), así que el barrido siguiente ya puede retomar la intención de un worker muerto. Un test protege ambas relaciones leyendo `supervisord.conf`. Retomar un lease vencido emite un warning.
- **Sin transacción durante el storage.** El reclamo y la confirmación son sentencias sueltas; la llamada a `delete()`/`exists()` ocurre sin transacción abierta.
- **Completar.** Un `UPDATE … WHERE completed_at IS NULL` marca la completitud y libera el lease sin exigir el token: el objeto ausente es un hecho. Si un worker pierde el lease y aun así borra, su confirmación tardía no tiene efecto. `attempts` y `last_error` se conservan como evidencia.
- **Fallar.** En una transacción corta, la fila se bloquea, `attempts` se incrementa siempre (el intento ocurrió) y `last_error` guarda sólo la clase del error. Sólo si el token sigue siendo el propio se reprograma el backoff y se libera el lease; si no, el reclamo del dueño vigente queda intacto. La transición a agotada y su auditoría siguen confirmando juntas (D-019).
- **Retención.** Las completadas se conservan 30 días (`STORAGE_CLEANUP_RETENTION_DAYS`), con un mínimo de 2. El mínimo garantiza que una purga nunca afecte la métrica de completadas en 24 horas. Treinta días cubren una revisión mensual de incidentes y la reconciliación de objetos después de restaurar la base a un punto anterior: las completadas posteriores a ese punto indican qué objetos ya no existen aunque sus filas reaparezcan. La auditoría de negocio de cada borrado vive en `activity_logs`, que se conserva (D-013); la intención es evidencia operativa.
- **Purga.** `storage:prune-deletions [--days=N] [--dry-run]` es manual y no está conectada a supervisor, scheduler ni entrypoint. Elimina sólo filas con `completed_at` anterior al corte, y la misma condición se reevalúa en el `DELETE`. Pendientes, reintentando, procesando y agotadas tienen `completed_at` nulo y nunca entran. Cada corrida real, incluso sin filas, deja en la misma transacción un `file_deletions_pruned` con cantidad, corte y retención, sin discos ni rutas. El dry-run informa los elegibles sin escribir nada. Una retención menor al mínimo falla sin borrar.
- **Estado.** `storage:cleanup-status` agrega procesando, leases vencidos, completadas retenidas, purgables y retención configurada. Pendientes, agotadas, completadas en 24 horas, jobs fallidos y el criterio de alerta de D-019 no cambian.

**Recuperación operativa**
1. Worker o barrido muertos con lease tomado: no hace falta acción. Al vencer el lease, el barrido siguiente reclama la intención. Si el objeto ya se había borrado, la intención se completa sin sumar intentos.
2. `Leases vencidos > 0` de forma persistente indica que el barrido no corre: verificar el programa `file-cleanup` (D-019).
3. Purga periódica, mensual o cuando `Purgables` crezca: `php artisan storage:prune-deletions --dry-run`, revisar el conteo y luego ejecutar `php artisan storage:prune-deletions`.

**Trade-off aceptado**
Un worker que siga vivo más allá del lease, por ejemplo con una llamada al storage colgada sin timeout del cliente, puede solaparse con el siguiente dueño. En ese caso la exclusión se degrada a idempotencia: borrar un objeto inexistente satisface la intención, la completitud no se duplica y los intentos de ambos se cuentan. La purga depende de un operador o de un cron externo de la plataforma (H-029/H-038); sin él, el crecimiento sigue acotado sólo por el volumen de borrados. El reclamo agrega una escritura por intento.

**Referencia normativa:** `BE-TX`, `BE-ASYNC`, `BE-DATA`, `DO-OBS`, `DO-DR`, `SEC-LOG`, `QA-RESILIENCE`, `QA-DATA`

---

## D-028 — Contención de `pallet:archive` hasta definir la retención

**Fecha:** 2026-10-31
**Estado:** ✅ vigente

**Contexto**
`pallet:archive` borraba objetos de fotos de ticket antes que sus filas, sin transacción, intención durable, auditoría ni confirmación. Además vaciaba `ocr_log` y purgaba todo `activity_logs` de más de seis meses (H-048). Estaba programado mensualmente en `routes/console.php`. No corría sólo porque ninguno de los runtimes versionados ejecuta el scheduler, y D-018 ya había evitado activarlo por este motivo.

La teoría alcanza para diseñar un borrado seguro. `BE-TX` y `BE-ASYNC` piden base primero y efecto externo después del commit; D-018 y D-027 aportan el mecanismo durable. Lo que falta es la política de negocio: qué datos pueden descartarse, después de qué hecho, por cuánto tiempo se conservan, si "archivar" significa mover o borrar, qué pasa con los backups, y quién autoriza. `DOMINIO.md` la lista como pregunta abierta, H-009 sigue abierto y D-013/D-027 conservan el audit log. `ROADMAP.md` expresa un deseo, no una decisión.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Rediseñar el borrado con los plazos actuales (3/6 meses) | Cumple los requisitos técnicos | Convierte plazos sin dueño en política; borra evidencia y audit log en contra de D-013/D-027; el corte por `updated_at` es incorrecto |
| Eliminar el comando | Sin superficie destructiva | Pierde el inventario que necesita la decisión de retención |
| Quitar la programación y dejar un inventario de sólo lectura | Sin efecto automático ni manual; dimensiona la decisión pendiente | Los datos siguen creciendo hasta resolver la política |

**Decisión**
- Se elimina la programación de `pallet:archive`. Activar el scheduler en el futuro no lo ejecuta, y aunque se lo invocara, el comando no modifica nada. Un test acredita que no está programado, sin restringir otras tareas futuras.
- El comando pasa a ser un inventario de sólo lectura con el criterio legado, para dimensionar `GAP-RETENTION`: `ocr_log` elegibles, pedidos, fotos, objetos, tickets que quedarían vacíos y audit logs anteriores al corte. Aclara en la salida que `updated_at` no es una fecha de finalización.
- Con `--dry-run` informa y termina con éxito. Sin esa opción informa, falla con código 1 y deja un warning técnico con conteos, sin rutas. En ningún caso escribe en la base, llama al storage ni despacha jobs. No existe opción, configuración ni variable de entorno que habilite el borrado.
- La parte destructiva queda bloqueada por `GAP-RETENTION`. Cuando la política exista, el rediseño debe cumplir como mínimo: confirmación explícita; dry-run con conteos; preflight; corte basado en un hecho de negocio estable; lotes acotados con transacción por lote; filas, auditoría e intención en la misma transacción y objetos sólo mediante D-018/D-027; reanudación segura tras un lote parcial; ejecución repetida idempotente; audit log conservado según la política; y nunca programarse como efecto colateral.

**Por qué**
Un borrado irreversible de evidencia no puede derivar plazos de un comentario de código. Lo único que este bloque puede decidir sin política es que nada se borre por accidente.

**Trade-off aceptado**
Las fotos de ticket, `ocr_log` y `activity_logs` siguen creciendo sin límite hasta resolver `GAP-RETENTION`, en tensión con el antipatrón de retención infinita de `DO-DR`. El inventario permite medir ese crecimiento. Un operador que ejecutaba el comando a mano ahora recibe un error explícito en vez de un borrado.

**Referencia normativa:** `BE-TX`, `BE-DATA`, `BE-ASYNC`, `SEC-FILE`, `SEC-LOG`, `SEC-DATA`, `DO-DR`, `DO-RELEASE`, `QA-RESILIENCE`

---

## D-029 — Overrides acotados `glob@14`/`minimatch@11` para el toolchain frontend

**Fecha:** 2026-11-03
**Estado:** ✅ vigente — retirar cuando los consumidores fijen rangos parcheados

**Contexto**
Los advisories `GHSA-3g3m-2fjr-6pw4` (glob `>=9.0.0 <=14.0.1`, parcheado sólo en `14.0.2`) y `GHSA-g3hv-75wg-m249` (minimatch `<11.0.1`, parcheado sólo en `11.0.1`), publicados el 2026-10-27, dejaron `npm audit --audit-level=moderate` del frontend en rojo: 13 moderados. Ningún consumidor tiene rango corregido: `eslint@9`, `@eslint/config-array@0.21.1` y `@eslint/eslintrc@3.3.3` requieren `minimatch@^3.1.2`, `filelist@1.0.6` requiere `minimatch@^5.0.1`, la cadena de `glob@11` usaba `minimatch@^10` y `workbox-build@7.4.1` (última versión) requiere `glob@^11`. Tampoco existe `vite-plugin-pwa` que lo evite: la 2.0.0 sigue usando `workbox-build@^7.4.1`.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Esperar rangos corregidos upstream | Sin riesgo de compatibilidad | CI rojo por tiempo indeterminado |
| `npm audit fix --force` (vite-plugin-pwa@1.1.0) | Audit vacío | Downgrade mayor incompatible y no revisado |
| Overrides a las versiones parcheadas | Elimina los moderados hoy | Dependencia de la compatibilidad real entre majors |

**Decisión**
`package.json` fija `"overrides": { "glob": "14.0.7", "minimatch": "11.0.10" }`.

**Compatibilidad acreditada para el uso actual**
Los overrides quedan fuera de los rangos declarados por los consumidores. La compatibilidad está acreditada sólo para el uso actual, no garantizada por semver:
- Compatibilidad verificada por consumo real: `workbox-build` sólo invoca `globSync`, presente en la exportación CJS de glob 14; `eslint`, `@eslint/config-array`, `@eslint/eslintrc` y `filelist` usan únicamente `Minimatch`/`minimatch.match`, presentes en minimatch 11. Ninguno llama al default callable de la línea 3.x.
- Gates ejecutados contra el resultado: `npm ci`, `npm ls --all` sin inválidos ni extraneous, ESLint, 59 tests Vitest, build con `generateSW` (49 entradas de precache, `sw.js` + `workbox-*.js` generados), `node scripts/verify-sw.mjs` y `npm audit --audit-level=moderate` en exit 0 con 0 vulnerabilidades reportadas.
- No alcanza el runtime: ambas cadenas son tooling de build/lint; además el código vulnerable requiere patrones controlados por un atacante, y el consumo es sobre fuentes propias del repositorio.

**Trade-off aceptado**
Los overrides quedan fuera del rango declarado por los consumidores; un cambio de API futuro se detectaría en lint/build, no en `npm ls`. Condición de retiro: cuando `workbox-build` declare `glob@^14` y `eslint`/`filelist` declaren `minimatch@^11` (o los advisories publiquen backports), los overrides se eliminan y el lockfile se regenera. Los cuatro bajos de `deepmerge` siguen gobernados por `D-004`.

**Revisión 2026-12-03 — overrides actualizados por nueva ola npm**
La ola que dejó rojo el CI documental (`3de6e2e`, run `47174517767`) incluyó `GHSA-qxr8-q827-836c` (glob `>=13.0.5 <=14.0.5`) y tres advisories de minimatch (`GHSA-cf2h-pxjq-68xw`, `GHSA-c859-jr93-m5j4`, `GHSA-hqmv-qgp3-jx75`, rangos hasta `11.0.7` según advisory). Los consumidores seguían sin rangos corregidos (`workbox-build@7.4.1` requiere `glob@^11`; `eslint`/`filelist` siguen fuera de `minimatch@11`), así que se mantuvieron los overrides y se subieron a las versiones parcheadas actuales `glob@14.0.7` y `minimatch@11.0.10`. La condición de retiro no cambió.

**Referencia normativa:** `DO-SUPPLY`, `SEC-SUPPLY`, `QA-SEC`, `QA-STATIC`, `FE-GATE`

---

## D-030 — Sin persistencia de datos privados en caches de la PWA mientras `GAP-OFFLINE` esté abierto

**Fecha:** 2026-11-03
**Estado:** ✅ vigente — se revisa al aprobar `GAP-OFFLINE`

**Contexto**
El service worker generado persistía respuestas autenticadas de `/api/v1/*` en `api-cache` (`NetworkFirst`, 10 s de timeout, 24 h) y fotos/tickets de `/storage/*.webp` en `photos-cache` (`CacheFirst`, 7 días), con claves que sólo distinguen URL (H-051). `FE-PWA` exige runtime cache por clasificación de dato y prohíbe mezclar usuarios; `FE-DATA` prohíbe persistir respuestas autenticadas como sustituto de un diseño offline; `SEC-DATA` hace heredar la clasificación al cache y `DOMINIO.md` clasifica fotos y tickets como evidencia documental. `GAP-OFFLINE` sigue abierto, así que no existe política aprobada de identidad, cifrado, expiración y eliminación para esos datos.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Mantener `NetworkFirst`/`CacheFirst` | Fallback de lectura ante cortes | Mezcla usuarios en dispositivos compartidos; persiste evidencia sin política; antipatrón explícito de `FE-PWA` |
| Cache runtime por usuario/token | Conserva fallback | Cache Storage no se clavea por bearer; exige el diseño de `GAP-OFFLINE` que no existe |
| Sólo quitar `runtimeCaching` | Cambio mínimo | Las caches ya instaladas sobreviven: `cleanupOutdatedCaches` no toca caches no-precache |
| Precache del shell + borrado por nombre de caches legacy | Instalable, sin datos privados, verificable | Sin fallback offline de datos de negocio |

**Decisión**
- `runtimeCaching` queda retirado. Permitido: precache del shell estático y assets públicos del build, `navigateFallback` con denylist de `/api` y `/storage`. Prohibido: cualquier cache runtime de `/api/v1/*`, fotos, tickets u otra evidencia, y cualquier mecanismo nuevo que almacene tokens, respuestas API o datos sensibles.
- `clearPrivateCaches()` (`src/auth/privateCaches.js`) es la autoridad de eliminación: lista cerrada `api-cache`/`photos-cache`, idempotente, tolerante a la ausencia de Cache API. Corre al arrancar la app (instalaciones que actualizan desde el SW viejo), dentro de `endSession` (misma autoridad de cierre de D-024: logout, `401` autenticado, `/auth/me` fallido) y al iniciar sesión o auto-registrarse (cambio de usuario).
- La retirada se verifica en dos niveles: tests sobre `pwa-workbox.config.js`/`vite.config.js` y `scripts/verify-sw.mjs` sobre el `sw.js` generado, ejecutado en CI tras el build.

**Trade-off aceptado**
Sin conexión, la app muestra estados de error recuperables en lugar de datos: no hay lectura offline de negocio hasta que `GAP-OFFLINE` defina identidad, cifrado, expiración y eliminación. La primera visita a una imagen ya vista exige red. jsdom no ejecuta service workers: la purga en dispositivos reales se acredita por la llamada de arranque y la inspección del artefacto, y queda recomendada una verificación manual DevTools en el próximo deploy.

**Revisión 2026-11-03 — barrera de purga y limpieza en `activate`**
La revisión encontró una carrera: la purga era fire-and-forget, así que el montaje, `login()` y el auto-registro podían publicar identidad antes de terminarla, y la eliminación de caches legacy dependía sólo del JS de la página mientras un worker viejo aún controlaba la carga. Se corrige sin cambiar la política:
- El arranque pasa a `bootstrapApp`: React no monta hasta que `clearPrivateCaches()` termina, y un fallo inesperado de Cache API no bloquea el arranque.
- `login()` y el auto-login de `register()` esperan la purga antes de guardar el token o publicar `user`.
- `endSession` queda fire-and-forget por decisión: borrar es inherentemente asíncrono (la OS no ofrece commit transaccional de Cache Storage) y la garantía exigible es que ninguna **nueva** identidad se publique antes de la purga — eso lo dan bootstrap y login, que sí esperan. Esperar en el cierre no añade seguridad y podría demorar un logout.
- Las instalaciones que actualizan dejan de depender del JS de la página: `public/sw-cleanup.js` se importa vía `importScripts` de `generateSW` y borra exactamente `api-cache`/`photos-cache` en `activate`, preservando precaches y caches ajenas. `injectManifest` quedó descartado: `importScripts` alcanza y conserva el build mínimo.
- `verify-sw.mjs` exige ahora el `importScripts` de `sw-cleanup.js` en el artefacto y el archivo con `activate` y ambos nombres.

**Revisión aprobada 2026-12-11 — `/auth/me` fallido transitorio (H-056)**
En la implementación aprobada, el disparador «`/auth/me` fallido» queda acotado:
`401`/`403` y el resto de errores HTTP no previstos siguen cerrando sesión;
sólo los fallos transitorios (`5xx` con respuesta, timeout, corte de red sin
respuesta y `200` con identidad inválida) conservan token y caches (no hay
cierre, luego no hay purga). La lista cerrada de caches, la barrera de purga
y el resto de disparadores no cambian. Ver D-035 (aprobada por el usuario el 2026-12-11).

**Referencia normativa:** `FE-PWA`, `FE-DATA`, `FE-SESSION`, `SEC-DATA`, `SEC-BROWSER`, `SEC-IDENTITY`, `DO-EDGE`, `QA-SEC`, `QA-COMPAT`, `QA-GATE`

---

## D-031 — Inmutabilidad global de pedidos y pallets finalizados

**Fecha:** 2026-11-03
**Estado:** ✅ vigente

**Contexto**
D-026 dejó como trade-off explícito que crear, actualizar o eliminar bases y fotos seguía permitido sobre un pallet `done`, y que actualizar ítems o asignar sobre un pedido `done` también: una entidad finalizada podía quedar incumpliendo los requisitos que la cerraron. H-046 documentó además que `PATCH /pallets/{pallet}` y `PATCH /orders/{order}` escribían `status` (incluido `done` y reapertura) sin reglas, lock ni auditoría, un segundo camino de transición que eludía la autoridad de D-026. El usuario aprobó la decisión de negocio: `done` es inmutable, toda modificación exige reapertura explícita y auditada, `paused` conserva su comportamiento y los endpoints genéricos no pueden finalizar ni reabrir.

**Decisión**
- Invariante de dominio (`DOMINIO.md`): `status = done` ⇒ ningún escritor confirma cambios sin una reapertura auditada anterior. Aplica a estado, datos, relaciones e invariantes del pedido/pallet y de sus descendientes (bases, fotos, asignaciones, ítems, tickets, pendientes, anotaciones, solicitudes de faltantes).
- `FinalizationService` expone `lockPalletForWrite`/`lockOrderForWrite`: el escritor toma `FOR SHARE` sobre la autoridad dentro de su transacción, relee el estado y rechaza `done` con `409`. `FOR SHARE` serializa contra el `FOR UPDATE` de finalize/reopen: quien espera ve el estado ya confirmado. El orden de locks respeta D-020 (`orders` después de `order_items`).
- `POST /orders/{order}/reopen` completa la simetría: antes no existía reapertura auditada de pedidos (el PATCH era el único camino).
- `PATCH` genérico: transacción + `FOR UPDATE` sobre la entidad. Entidad `done` → `409`; `status` destino `done` → `409` indicando el endpoint dedicado. Transiciones `open`↔`paused` se conservan y ahora dejan activity log `order_status_changed`/`pallet_status_changed` (cierra la falta de evidencia de H-046).
- Subidas con archivo: la re-evaluación ocurre dentro de la transacción de `PhotoPersistenceService`; el conflicto lanza `DomainConflictException`, renderizada como `409` en el handler global, que además dispara la compensación del objeto almacenado.
- OCR: `ProcessTicketOcr`/`TicketOcrService` escribe sólo mediante `writePhotoWhileOrderOpen`, que en una única transacción bloquea el pedido `FOR SHARE`, relee el estado, bloquea la foto `FOR UPDATE` y escribe antes de liberar los locks; si el pedido finalizó, devuelve `false` y la línea de log incremental o el resultado final se descartan sin error. La llamada externa al proveedor OCR nunca ocurre con transacción abierta.
- Escritores cubiertos: PATCH de estado/nota, attach/detach (ambos lados), import, alta y edición de ítems, crear/actualizar/eliminar/migrar bases, adjust-item (también pedido `done`), subir/borrar fotos de pallet, base y ticket, anotaciones, alta/borrado de tickets, trigger-ocr, pendientes (alta/resolución/borrado), solicitudes públicas de faltante y su revisión, borrados de admin storage, uploads del bot/Telegram (incluida la creación de base que eludía el servicio) y eliminación de la entidad.

**Trade-off aceptado**
Todo escritor de una entidad potencialmente finalizada ejecuta una consulta de lock adicional y serializa contra una transición en vuelo. Una revisión de faltante sobre un pedido `done` queda en `pending_review` hasta reabrir. El OCR iniciado antes de la finalización pierde su resultado (queda sólo log técnico). La mutación `updateStatus` del frontend apuntaba a una ruta inexistente y se corrige a `/orders/{id}` y `/pallets/{id}`.

**Referencia normativa:** `BE-TX`, `BE-VALID`, `BE-ERR`, `BE-API`, `BE-ARCH`, `SEC-LOG`, `SEC-AUTHZ`, `QA-INVARIANT`, `QA-CONTRACT`, `QA-RESILIENCE`, `DOMINIO.md`, `FE-MUTATION`

---

## D-032 — Los filtros con allowlist rechazan valores desconocidos con `422`

**Fecha:** 2026-11-03
**Estado:** ✅ vigente

**Contexto**
`GET /admin/missing-item-requests` leía `status` sin validar: un valor desconocido respondía `200` con una lista vacía, indistinguible de "no hay solicitudes" y capaz de ocultar un error del consumidor (typo, estado nuevo no contemplado).

**Opciones evaluadas**
| Opción | A favor | En contra |
|---|---|---|
| A — conservar lectura cruda | Cero cambio de contrato | Un filtro inválido simula una colección vacía; contradice `BE-VALID` |
| B — allowlist con `422` | El error se ve como error; consistente con `IndexPendingItemsRequest` | Cambio deliberado de contrato (`200 []` → `422 validation.in`) |

**Decisión**
Los filtros con allowlist rechazan valores desconocidos con `422`. Alcance actual: `status` de `GET /admin/missing-item-requests` (`in:pending_review,approved,rejected`).

**Por qué**
Un `422` distingue entrada inválida de vacío real y reproduce el criterio ya aplicado al listado de pendientes, el único consumidor registrado.

**Trade-off aceptado**
Un consumidor que enviara un `status` fuera del allowlist pasaría de lista vacía a `422`. Evidencia: el único consumidor, `usePendingItemsPage`, no envía `status` en absoluto (consulta el listado completo) y trata cualquier `4xx` como error con toast, nunca como lista vacía; `RequestCard` sólo emite `approved`/`rejected` en el PATCH. Rollback trivial: retirar `in:` si apareciera un consumidor incompatible.

**Referencia normativa:** `BE-VALID`, `BE-API`, `QA-CONTRACT`, `H-020`

---

## D-033 — Trait de modelo para rechazar bindings implícitos no enteros sobre PK bigint

**Fecha:** 2026-11-05
**Estado:** ✅ vigente

**Contexto**
La auditoría H-050 confirmó que el binding implícito compara el segmento de ruta (string sin tipo) contra PKs `bigint`: en PostgreSQL un valor no numérico aborta con `SQLSTATE[22P02]`/`22003` y el handler global responde `500` genérico; en SQLite devuelve `404` sin evidencia de seguridad. La corrección de `{pendingItem}` ya había introducido `resolveRouteBinding` con `filter_var` (`FILTER_VALIDATE_INT`, `min_range: 0`), pero copiarlo por modelo no escala a las familias restantes de la matriz. La elección de mecanismo quedó como candidata (c) del plan de corrección registrado en `AUDITORIA.md`.

**Opciones evaluadas**
| Opción | A favor | En contra |
|---|---|---|
| A — `resolveRouteBinding` copiado por modelo | Explícito y probado en `PendingItem` | Duplica la regla en cada modelo; deriva de contrato |
| B — `Route::bind` en un provider | Centralizado en un punto | Efecto equivalente fuera del modelo; no reutiliza la resolución por defecto ni los scoped bindings |
| C — trait `RejectsInvalidIntegerRouteBindings` | Regla única junto al modelo; conserva `resolveRouteBindingQuery`, scoped bindings y `resolveSoftDeletableRouteBinding`; extensible por familia | Sólo cubre bindings implícitos, no resoluciones manuales ni type-hints escalares |
| D — `whereNumber()` en la ruta | Una restricción por ruta | Rechaza en el matching de ruta, antes de todo middleware: convierte el `401` de anónimo/inactivo en `404` y rompe la precedencia vigente |

**Decisión**
Los modelos cuyo binding implícito apunta a una PK entera adoptan el trait `App\Models\Concerns\RejectsInvalidIntegerRouteBindings`. La guarda sólo aplica cuando el campo de binding es la PK numérica del modelo (campo nulo → route key = key name y `getKeyType() === 'int'`): bindings sobre campos alternativos (`{modelo:campo}`) y PKs string conservan la resolución por defecto del framework. Un segmento inválido devuelve `null` → `ModelNotFoundException` → `404` dentro de `SubstituteBindings`, sin consultar la tabla; los válidos se normalizan a `int` antes de `resolveRouteBindingQuery`. `resolveSoftDeletableRouteBinding` recibe la misma guarda (`withoutGlobalScope(SoftDeletingScope::class)`, equivalente al `withTrashed` del framework) para futuros modelos con SoftDeletes. No se crea `BaseModel` ni se cambia la herencia del dominio. Alcance inicial: `User`, `MissingItemRequest` y `PendingItem` (refactor de su implementación duplicada sin cambio de contrato). Las resoluciones manuales `{base}`/`{photo}` y el `{id}` int de admin storage quedan fuera del trait por forma de defecto distinta.

**Por qué**
El trait mantiene la precedencia `auth:sanctum` → binding → `user.active` → `has.role`/`admin` → Form Request (el rechazo ocurre en `SubstituteBindings`, no en el matching de ruta), no toca middleware, casts ni captura de `QueryException`, y concentra la regla entero ≥ 0 en un solo punto auditable para las familias restantes de H-050.

**Trade-off aceptado**
`filter_var` acepta `+id` y espacios alrededor del número (se normalizan al id antes de consultar) y rechaza ceros a la izquierda — contrato fijado en tests, idéntico al ya acreditado en `PendingItem`. La guarda no protege bindings con campo explícito distinto de la PK ni type-hints escalares: cada familia debe revisar su forma de defecto antes de adoptar el trait.

**Revisión 2026-11-06 — la misma autoridad gobierna resoluciones manuales**
Las 5 rutas de fotos/anotaciones que reciben `{base}`/`{photo}` como escalares y los resuelven dentro de la acción (`PalletBasePhotoController`, `PhotoAnnotationController`, `PalletPhotoController`) adoptaron el contrato de D-033 sin cambiar de mecanismo: el trait expuso `normalizeRouteId()` (`?int`, `null` = rechazar sin consultar) y `findOrFailRouteId()` (`ModelNotFoundException` idéntico al `findOrFail` del framework) como estáticos públicos, y `integerRouteBindingValue` pasó a delegar en `normalizeRouteId` — una sola implementación del `filter_var`, sin lógica copiada en controladores. La normalización ocurre en el punto exacto donde antes corría `find`/`findOrFail`, así que la precedencia propia de cada ruta queda intacta: la resolución manual corre después de todo el middleware (`auth:sanctum` → `{pallet}` → `user.active` → `has.role`), por lo que inactivo (`401`) y sin-rol en escritura (`403`) nunca llegan al segmento — diferencia deliberada y preservada respecto al binding implícito — y `done` conserva su `409` donde cada acción lo evaluaba. Los lookups por relación (`$base->photos()`, `$pallet->photos()`) mantienen su scope de ownership; sólo se normaliza el segmento antes de consultar. No hubo trade-off nuevo: es la misma regla entero ≥ 0 en el mismo trait, aplicada al segundo punto de resolución que la auditoría H-050 había dejado fuera por forma de defecto distinta. Contrato y precedencias en `ManualPhotoParameterContractTest` (SQLite + espejo `postgres`).

**Revisión 2026-11-28 — el `{id}` escalar de Admin Storage cierra el inventario**
Los 2 DELETE de `/admin/storage/{pallets,orders}/{id}` eran la última forma de defecto de H-050: declaraban `int $id` y un segmento no numérico producía `TypeError` de coerción PHP → `500` en ambos motores. Adoptaron el mismo mecanismo sin trade-off nuevo: la firma quedó escalar y `Pallet::normalizeRouteId()`/`Order::normalizeRouteId()` normalizan dentro de la acción, en el punto de la consulta — después de `auth:sanctum` → `user.active` → `admin`, así que `401`/`403` siempre ganan al segmento—, y el `null` produce el mismo `404` que un id inexistente sin consultar la tabla. Contrato y precedencias en `AdminStorageIdContractTest` (SQLite + espejo `postgres`). Con esta rebanada el inventario de bindings/parámetros bigint de H-050 queda cubierto; H-052 permanece como hallazgo separado.

**Referencia normativa:** `BE-API`, `BE-DATA`, `BE-ERR`, `SEC-INPUT`, `QA-CONTRACT`, `H-050`, `AUDITORIA.md`

---

## D-034 — Continuidad entre sesiones y cierre verificable por bloque

**Fecha:** 2026-12-07
**Estado:** vigente para el trabajo en ramas que incorporen este contrato;
contrato y gate incorporados en la candidata, con protección acreditada en los
registros del stack. La revisión de responsabilidades Git del 2026-12-09 queda
preparada localmente hasta su publicación autorizada.
**Autorización:** usuario: «ok entonces configuremoslo asi».

**Contexto:** sesiones nuevas, informes externos y planes superpuestos dificultan
reconstruir qué se implementó, verificó o desplegó. Leer todas las biblias en cada
prompt consume contexto y no demuestra aplicación.

**Opciones:** cargar todo siempre (alto coste y ruido), confiar en resúmenes del
chat (no persistentes), o instrucciones cortas + selección por router + evidencia
estructurada y checks. Se elige la tercera, aplicando DO-CI, QA-GATE, QA-STATIC y
el gobierno existente; no se introduce teoría técnica nueva.

**Decisión:** AGENTS exige apertura/cierre y lectura de la skill versionada
pallet-bloques; contexto-proyecto carga identidad, router, estado actual de PLAN y
normas seleccionadas. PLAN es el único estado/prioridad, ROADMAP un índice;
se conserva el roadmap anterior y el encabezado histórico de PLAN. EJECUCION
resume sesiones y enlaza JSON por bloque con hora real, normas/evidencia, checks,
impacto documental y continuidad. No se actualizan documentos sin impacto sólo
para cumplir una lista. Consultas informales no generan registros.

Se versiona el código reutilizable del paquete de backup aprobado, byte a byte,
con manifiesto y límites; datos, claves, exports y runs permanecen fuera de Git.
No se ejecutan operaciones productivas por disponer del código. Conservar el pin
de proveniencia; cambios futuros requieren revisión y nueva evidencia.

**Gate:** workflow Project consistency sólo en pull_request, tests de casos
negativos y cobertura del diff por registros de cierre. Exige base de PR válida
y nunca reduce el control a estructura; el mismo día se reservó el check a PR
para evitar runs duplicados push/PR. CI valida estructura, referencias, hashes y
algunas contradicciones concretas; no acredita veracidad ni aplicación semántica.
DO-CI exige además comprobar CI remoto sobre el SHA exacto y protección efectiva.
La evidencia remota sobre `9a809a2`, la detección en PR #5 y el bloqueo efectivo en
PR #6 están en `docs/evidencia/`; la protección quedó activa sólo en
`codex/migration-preflight-plan` (ruleset `pallet-control-stack-ci`). No se
atribuye el CI histórico a HEADs posteriores ni se declara integración hecha.

**Trade-off:** un registro por bloque añade mantenimiento, pero permite detectar
omisiones sin cargar todo el historial. Puede ampliarse durante el mismo bloque;
para integrar pilas antiguas se declara cobertura explícita sin inventar ensayos.
Los cambios al propio control necesitan revisión; no hay garantía automática de
cumplimiento total. Skill/AGENTS no amplían permisos ni sustituyen instrucciones
del usuario. No crear commits para registrar el CI de ese mismo commit.

**Modelos:** SWE-2 Flash High queda como preferencia de ejecución si está disponible;
Gemini 3.8 Flash como alternativa de prueba/revisión. Es preferencia del usuario,
no una norma técnica, comparación de calidad ni cambio en la cuenta de Devin.

**Evidencia:** [contrato](docs/CONTRATO-BLOQUES.md),
[registro](docs/bloques/2026-12-07-contexto-continuidad.json).


### Revisión 2026-12-09 — responsabilidades Git de Devin y Codex

**Origen:** aclaración expresa del usuario y pedido de actualizar AGENTS y skills.
Devin implementa, documenta y ejecuta gates en la rama/worktree indicados; entrega
cambios sin commit. Sólo crea una rama local si el prompt define nombre y base.
Codex revisa el diff real y prepara la propuesta de commit/push/PR para aprobación
del usuario, ejecuta lo autorizado y verifica CI sobre el HEAD final. Merge,
deploy, protecciones y operaciones productivas requieren autorización independiente.
No repetir una aprobación ya concedida para el mismo alcance. Detalle único del
procedimiento: docs/CONTRATO-BLOQUES.md, sección Flujo Git; AGENTS fija los roles
y la skill aplica las dos entregas. Las publicaciones históricas autorizadas de
Devin se conservan; no se modifica autoría, firma ni historial.

**Estado de esta revisión:** preparada y verificada localmente; sin commit, push,
PR ni integración. No concede acceso GitHub ni altera configuración de agentes.
**Trade-off:** revisión/publicación centralizadas en Codex añaden una entrega
explícita, con autorización sobre un resultado revisable; mantienen implementación
separada de publicación. Consultas sin cambios no generan commits.
**Evidencia:** docs/bloques/2026-12-09-coordinacion-git.json.

**Revisión aprobada por el usuario 2026-12-11 — nombres de ramas:** usar
nombres descriptivos sin asistentes, modelos ni marcas de IA. Se renombraron
21 ramas locales y 13 remotas, conservando sus SHAs y los contenidos de los
worktrees. Por el comportamiento nativo de GitHub, el usuario autorizó cerrar
y reemplazar los PR #1–#3: sus equivalentes son #14–#16, todos en borrador
y con los mismos commits. Las conversaciones/revisiones originales quedan
en los PR cerrados. Se trasladó únicamente el destino del ruleset
`pallet-control-stack-ci` a `release/migration-preflight-plan`, conservando
reglas, checks y bloqueo de force-push/borrado. Sin merge ni deploy.
**Trade-off aceptado:** cambian números/URLs de los PR abiertos; se conserva
la historia en los originales y se enlaza desde sus reemplazos. La norma
persistente está en AGENTS, la skill y el contrato; no se reescribe evidencia
histórica para eliminar los nombres anteriores.

---

## D-035 — Sesión resiliente ante fallos transitorios de `/auth/me` (H-056)

**Fecha:** 2026-12-10
**Estado:** aprobada por el usuario el 2026-12-11 sobre el diff revisado;
implementación preparada sobre `1d19593` y publicación autorizada. Vigente
para esta integración; no acredita merge ni release/deploy.

**Contexto**
H-056 (relevamiento de fallos y recuperación, Recorrido 1, propuesta P3):
`refreshMe` trataba todo fallo de `GET /auth/me` como sesión inválida y
ejecutaba `endSession()`: un `500`, un timeout de 15 s o un corte de red
destruían el token y obligaban a re-login aunque el token siguiera siendo
válido en servidor, y el usuario no distinguía «sesión vencida» de «backend
caído». D-024 definió `endSession` como única autoridad de cierre y D-030 lo
lista entre sus disparadores («`/auth/me` fallido»); esta adaptación precisa
ese disparador sin cambiar la autoridad ni la purga de caches.

**Revisión 2026-12-10 (segunda pasada de Codex):** la primera versión aceptaba
cualquier `user` truthy y degradaba ante cualquier error distinto de
`401`/`403`. Se acotó la excepción a los fallos transitorios previstos
(`5xx`, sin respuesta, `200` inválido) —el resto de errores HTTP vuelve a
cerrar sesión— y se validó la identidad contra el contrato real del backend.

**Opciones evaluadas**

| Opción | A favor | En contra |
|---|---|---|
| Seguir cerrando sesión ante cualquier fallo | Un solo camino, sin estados nuevos | Indisponibilidad evitable ante inestabilidad del backend o de la red (cold starts de Render Free); el token válido se descarta sin evidencia de invalidación |
| Reintento automático con backoff | Recuperación sin acción del usuario | Complejidad nueva, posibles envíos simultáneos y un estado «verificando» prolongado; P3 pedía reintento acotado |
| Conservar token + estado degradado con reintento manual | Cambio mínimo; el token no se pierde; el usuario decide cuándo reintentar | La app queda en estado degradado hasta la acción del usuario; el token conservado no acredita sesión |

**Decisión aprobada**
- `refreshMe` clasifica el fallo de `/auth/me` con la excepción acotada a
  los fallos transitorios previstos: sin respuesta HTTP (red, timeout,
  abort) o `5xx` con respuesta conservan el token y publican
  `sessionError`; un `200` con identidad inválida según el contrato hace
  lo mismo. `401` (que el cliente API ya deriva a `endSession` vía
  `onUnauthorized`), `403` y cualquier otro error HTTP —incluidos otros
  `4xx` como `400`, `404` o `422`— ejecutan `endSession`, igual que antes
  del bloque.
- La identidad sólo se confirma con la forma real del contrato
  (`AuthController::me` devuelve `{ user: User }`): `user` debe ser un
  objeto con `id` numérico, `name` y `email` no vacíos. Un `200` truthy
  con otra forma (`{}`, array, string, campos faltantes) no publica
  usuario ni monta pantallas privadas.
- Mientras `sessionError` está activo y no hay `user`, `RequireAuth` monta
  `SessionUnavailable` (mensaje + «Reintentar» + enlace a `/login`) en lugar
  de las pantallas privadas: no se publica identidad ni roles y ninguna
  query privada se monta.
- `retrySession` es manual y comparte una única promesa en vuelo: no hay
  envíos simultáneos, polling ni reintentos automáticos.
- Un `200` con `user` válido confirma la identidad, limpia `sessionError`
  y habilita la navegación normal.
- Las respuestas tardías se descartan comparando el token de la petición con
  el almacenado: un logout o un re-login durante la verificación no es
  revertido ni pisado.
- `endSession` sigue siendo la única autoridad de cierre y ahora también
  limpia `sessionError`; la purga de caches privadas (D-030) no cambia.

**Trade-off aceptado**
Conservar el token ante un fallo técnico se justifica por falta de evidencia
de invalidación, pero traslada al usuario la decisión de reintentar: si el
backend está caído, la app permanece en el estado degradado hasta pulsar
«Reintentar» o entrar a `/login` (enlace incluido para cambiar de cuenta sin
borrar el token a mano). Los errores HTTP no previstos —incluido `403` y
otros `4xx`— conservan el cierre de sesión previo por alcance: su
semántica específica no se revisó en este bloque. No hay
persistencia offline nueva: `GAP-OFFLINE` sigue intacto y no se cachean
datos privados adicionales.

**Referencia normativa:** `FE-SESSION`, `FE-DATA`, `FE-STATE`, `FE-UI`,
`FE-A11Y`, `SEC-IDENTITY`, `SEC-AUTHZ`, `BE-API`, `BE-ERR`, `QA-CONTRACT`,
`QA-RESILIENCE`, `H-056`, `D-024`, `D-030`

## D-036 — Modelo de estado OCR con recuperación durable y activación cerrada (H-054/H-055)

**Fecha:** 2026-12-11
**Estado:** D1–D8 y D10 de la propuesta aprobadas como diseño y D9 aprobada
como requisito de transición por el usuario en el chat del bloque
`ocr-recovery-backend`, sobre la base `214eedc`. La aprobación es de
diseño: no acredita implementación verificada, merge, despliegue ni
activación. El modelo nuevo queda detrás del control
`ocr.recovery_enabled`, cerrado por defecto.

**Contexto**
H-054 documenta que un fallo del proveedor OCR (o imagen ausente) persiste
`ocr_processed_at` igual que un éxito: la foto queda "completada" sin datos
y `trigger-ocr` responde `409` para siempre. H-055 documenta que dos
triggers concurrentes pasan el chequeo sin lock y despachan dos jobs
pagos. La propuesta `docs/relevamientos/ocr-recuperacion-propuesta.md`
(v1.2) y `docs/relevamientos/ocr-decisiones-propuestas.md` (etiquetas
D1–D10, distintas de los IDs de este archivo) definieron el modelo; el
usuario aprobó D1–D8 y D10 como diseño y D9 como requisito de transición.

**Decisión aprobada (consolidación de D1–D10)**
- **D1 — Modelo de estado:** cinco estados efectivos (`pendiente`,
  `encolado`, `ejecutando`, `completado`, `fallido`), UUID de generación
  por intento (`ocr_attempt_id`), error saneado (`ocr_error`) y contador
  durable de recuperaciones (`ocr_recovery_count`): cuatro columnas
  aditivas, sin backfill ni reclasificación. `ocr_processed_at`
  informado implica `completado` siempre, también en filas legadas.
- **D2 — Trigger idempotente:** `200` con `already_queued=true` y estado
  real cuando el intento sigue en curso; `409` para completado y pedido
  `done`; `404`/`429` y autorización sin cambios. El `200` no crea
  intento ni job nuevo.
- **D3 — Éxito vacío:** un OCR exitoso con cero EANs es `completado`,
  sin error y sin nuevo escaneo por esta ruta.
- **D4 — Barrido durable:** pasada cada 60 s mientras el servicio corre
  (programa supervisord dedicado), umbral inicial 360 s sin progreso,
  runner único por advisory lock de PostgreSQL y máximo 3
  recuperaciones automáticas por intención manual. `encolado` stale
  conserva el UUID; `ejecutando` stale recibe UUID nuevo sin reiniciar
  el presupuesto. Agotamiento deja `fallido`/`recovery_exhausted`
  visible con señal técnica saneada.
- **D5 — Sin backfill:** las fotos históricas no se modifican ni
  reclasifican; las completadas ambiguas quedan `409`. El inventario
  histórico opcional queda fuera de este bloque.
- **D6 — D-031 intacta:** ninguna escritura OCR sobre pedidos `done`;
  el barrido los excluye y la autoridad se revalida bajo lock por
  candidato.
- **D7 — Escrituras saneadas:** todos los campos y eventos nuevos usan
  códigos controlados, IDs y clase de excepción cuando corresponde;
  nunca mensaje crudo del proveedor, secretos, rutas, headers ni
  payloads. El saneamiento integral del `ocr_log` histórico es un
  bloque separado.
- **D8 — Reintento manual:** sólo desde `fallido`/`pendiente`, con el
  throttle `10,1` vigente y la advertencia de costo existente; sin
  nuevo límite vitalicio por foto. Una nueva intención manual aceptada
  reinicia el presupuesto automático.
- **D9 — Transición (precondición operativa):** el modelo nuevo no se
  activa hasta acreditar la retirada efectiva de todas las instancias
  anteriores. Procedimiento futuro — **no ejecutado**:
  a. Revalidar consumidores y capturar IDs de instancias anteriores.
  b. Desplegar el SHA revisado con `OCR_RECOVERY_ENABLED` ausente o
     `false`.
  c. Correlacionar las instancias nuevas con el SHA desplegado y el
     control cerrado (señal operativa saneada: instancia, SHA, flag).
  d. Acreditar la retirada de todas las instancias anteriores y la
     ausencia de consumidores antiguos conocidos. Un badge Live, un
     contador de conexiones en cero o esperar un tiempo fijo no
     sustituyen evidencia.
  e. Sólo después, mediante autorización independiente, activar OCR.
  f. Si la lectura de instancias no está disponible, la evidencia es
     incompleta o el despliegue falla, mantener cerrado y abortar la
     activación.
  Hechos de la inspección (2026-12-11): producción Render
  `srv-d7hjl3rbc2fs73dihndg` (Docker Free, `master`, `e9af8ab`,
  auto-deploy Off, endpoint Neon `ep-wandering-smoke-aqeojm0u`, base
  `neondb`); staging `srv-dc5r4vp7lnhs73d18op0` (Docker Free, `9a1dbd9`,
  auto-deploy On Commit, base `pallet_control_staging_db`). La API
  pública de instancias devuelve ID y fecha de creación, no SHA: no
  atribuirle una comprobación de versión que no realiza. El plan Free
  no provee Shell/SSH; el usuario declara aplicar cambios de entorno
  mediante build/redeploy y sólo conoce su PC y Render — no afirmar
  ausencia universal de otros consumidores. Un rollback a código viejo
  requiere controlar nuevamente los escritores: ese código no respeta
  el control nuevo. No integrar credenciales de Render ni activación
  automática al producto.
- **D10 — Guarda legada obligatoria:** un payload sin UUID de generación
  (job encolado por código viejo) sólo escribe con `ocr_status` y
  `ocr_processed_at` NULL, bajo la misma autoridad de pedido, incluidos
  los logs incrementales; si la fila ya fue reclamada por el modelo
  nuevo el job es no-op. Esto no convierte al worker viejo en seguro ni
  prueba una sola llamada externa de jobs legados: D9 sigue vigente.

**Implementación aprobada como diseño**
Migración aditiva de cuatro columnas en `order_ticket_photos`; estado
efectivo único derivado en el modelo; trigger transaccional con lock del
pedido `FOR SHARE` y de la foto `FOR UPDATE`, UPDATE condicional y
dispatch post-commit con degradación visible; claim atómico
`encolado→ejecutando` por UUID; escrituras del resultado siempre bajo
lock de pedido + guarda de generación/estado; `failed()` y `release()`
condicionados al intento vigente; `OcrRecoveryService` + comando
`ocr:recover-stale` supervisado cada 60 s; control
`ocr.recovery_enabled` cerrado por defecto que bloquea nuevas
intenciones (503 recuperable) y recuperaciones sin descartar jobs ya
encolados.

**Trade-off aceptado**
Sin exactly-once ni máximo global de gasto: la exclusión es por fila y
por intento, no por llamada al proveedor; un despacho duplicado externo
a la cola sigue siendo posible y cuesta como máximo un intento por
generación. El `503` del trigger con el control cerrado es deliberado:
preserva autenticación, pertenencia y conflictos, y permite reintentar
cuando el entorno se habilite. Las fotos `ejecutando`/`encolado` sobre
pedidos `done` pueden quedar sin terminar hasta una reapertura
auditada (D-031).

**Referencia normativa:** `BE-ASYNC`, `BE-TX`, `BE-DATA`, `BE-API`,
`BE-ERR`, `SEC-AUTHZ`, `SEC-SECRET`, `SEC-ABUSE`, `SEC-LOG`, `DO-RELEASE`,
`DO-CONTAINER`, `DO-ENV`, `DO-OBS`, `QA-CONTRACT`, `QA-INVARIANT`,
`QA-RESILIENCE`, `D-019`, `D-020`, `D-025`, `D-031`, `D-034`, `H-054`,
`H-055`, `docs/relevamientos/ocr-recuperacion-propuesta.md`,
`docs/relevamientos/ocr-decisiones-propuestas.md`
