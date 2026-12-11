# Contrato de continuidad — D-034

Este procedimiento aplica las normas existentes DO-CI, QA-GATE y QA-STATIC.
AGENTS contiene lo permanente, ROUTER selecciona teoría y PLAN mantiene el estado
actual. No se exige leer toda la historia al abrir cada sesión.

## Apertura

Desde la raíz ejecutar `node tools/contexto-proyecto.mjs`. Confirmar alcance,
rama/base, cambios ajenos y prioridad de PLAN. Elegir todas las rutas pertinentes
del router, cargar sus IDs con `--ids ID,ID` y leer las D/H relacionadas. El script
no elige rutas, no lee `.env`, no conecta servicios ni demuestra que el agente
entendió lo leído. No imprimir estado Git en un canal público si los nombres de
archivos privados revelan información sensible.

## Flujo Git — Devin implementa; Codex revisa y publica

Reparto solicitado por el usuario el 2026-12-09, vigente para los próximos bloques.
Las publicaciones anteriores autorizadas se conservan como historia; no se
reescriben commits, autores o informes para adaptarlos a este reparto.

1. **Codex prepara el bloque:** verifica estado local/remoto y versión candidata,
   selecciona base y nombre descriptivo `<tipo>/<bloque>`, define alcance, gates y entrega. El
   prompt indica el worktree/rama existente o autoriza crear una rama local desde
   una base concreta. No usar un SHA histórico como si fuera siempre el actual.
2. **Devin ejecuta:** conserva cambios ajenos, implementa y actualiza documentos
   según impacto. Ejecuta gates locales y entrega informe, diff, archivos, base y
   resultados. Deja cambios **sin commit**. No publica ramas, no abre ni actualiza
   PRs, no mergea, no despliega y no cambia identidad Git ni protecciones.
3. **Codex revisa:** comprueba los archivos y el diff reales, pruebas, evidencia,
   alcance y documentación. Un informe no sustituye la revisión. Si encuentra
   defectos, prepara un prompt de corrección antes de proponer publicación.
4. **Autorización concreta del usuario:** con el resultado preparado y revisado,
   Codex presenta archivos exactos, base/rama, mensaje completo de commit, remoto,
   destino del push y PR/base propuestos. Solicita aprobación para las acciones
   de commit/push/publicación de ese bloque que aún no estén autorizadas. Una
   aprobación puede agruparlas; no se repite para la misma acción y alcance.
5. **Codex publica lo aprobado:** hace commit con identidad legítima, mensaje en
   inglés e imperativo y sin atribuciones de agentes. Pushea la rama acordada y
   comprueba que HEAD remoto coincida. Abre/actualiza el PR autorizado con base
   explícita y espera los checks aplicables sobre el HEAD final exacto. Un PR
   nuevo se abre en borrador salvo indicación distinta; actualizar uno existente
   conserva su estado salvo autorización para cambiarlo.
6. **Cierre de publicación:** Codex entrega rama/base, commit, estado remoto,
   PR, checks con SHA y pendientes; prepara el siguiente prompt de Devin. Si CI
   falla, diagnostica el fallo y encarga una corrección cuando corresponda; no
   declara publicación verificada con checks fallidos o pendientes.

Devin distingue implementación y verificación local de publicación y CI remoto;
no declara un run futuro como exitoso. Los registros pueden acreditar el alcance
local y señalar publicación/CI como siguiente paso; no requieren un commit para
describir su propio commit ni un commit posterior sólo para anotar su propio CI.
Si no hay cambios versionables, no se fabrica un commit o PR para cerrar la tarea.

Si Devin y Codex no comparten checkout, la entrega incluye un parche aplicable o
artefacto saneado con base y diff verificables. Codex verifica su aplicación antes
de publicar; no supone que el código de otro entorno ya esté en el repositorio local.

Merge, deploy, cambios de protección y operaciones productivas requieren
autorización expresa independiente de commit/push/PR. Respetar protecciones y
checks, no publicar directamente a `master` o una rama protegida, no hacer
force-push ni reescribir historial sin autorización expresa. Preparar la versión
candidata no equivale a modificar la versión ya desplegada en Render.

Una nueva sesión o un aviso de cambio de instrucciones exige releer AGENTS,
ROUTER y la skill pertinentes. Leer cambios preparados en otro worktree no los
integra automáticamente: antes de incorporarlos, comparar su base con la rama
activa y preservar el trabajo concurrente. El acceso Git/GitHub se comprueba en
el entorno ejecutor; la autorización del usuario no concede credenciales.

## Cierre por bloque significativo

Crear `docs/bloques/<id>.json` y enlazarlo desde EJECUCION. Un bloque puede contener
varios commits; no se crea un registro por cada edición ni por una pregunta informal.
Un seguimiento del mismo bloque puede ampliar su registro; otro objetivo lleva otro
ID. Los registros son evidencia de ejecución, no otro backlog. PLAN conserva la
prioridad actual; no se borran sesiones ni decisiones históricas.

El JSON incluye estos campos (consultar el primer registro real como ejemplo):

| Campo | Contenido |
|---|---|
| `id`, `objetivo`, `alcance` | identificador legible, resultado y límites |
| `base_sha` | 40 caracteres, punto de partida; no un HEAD final autorreferencial |
| `inicio`, `cierre`, `zona` | horas observadas ISO 8601 con `-03:00`; zona `America/Argentina/Buenos_Aires` |
| `estado`, `desplegado` | implementado/verificado/parcial/bloqueado; despliegue separado |
| `archivos` | rutas relativas explícitas cubiertas por el bloque, incluidos documentos |
| `normas` | objetos con `id`, `aplicacion` concreta y ruta `evidencia` existente |
| `documentacion` | para PLAN/EJECUCION/AUDITORIA/DECISIONES: `estado` actualizado/no_aplica y `motivo` |
| `checks` | `comando`, `resultado` ok/fallo/pendiente/no_aplica y `detalle` observable |
| `evidencias` | tipo versionada/externa, `ruta`, `origen`, `alcance`; externa exige `sha256` |
| `siguiente_paso` | continuidad concreta y pendientes |

Un gate omitido requiere además `riesgo`, `responsable`, `vencimiento`; que un
documento no cambie no es una omisión de gate. `verificado` describe el alcance
declarado: no puede contener checks pendientes/fallidos. La aprobación de release
y el despliegue se acreditan con evidencia propia, nunca inferidos del estado.
Las horas históricas desconocidas se documentan como desconocidas en la narración;
las horas del registro corresponden al bloque presente. No inventar atestaciones.

Actualizar PLAN al cambiar estado/prioridad, AUDITORIA al cambiar un H y DECISIONES
al adoptar un trade-off. EJECUCION resume la sesión y enlaza el JSON. Registrar
explícitamente la consolidación pendiente si una tarea sólo autoriza un informe
fuera del repo. No duplicar teoría ni forzar cambios sin impacto en todos los docs.

## Comprobaciones

```sh
node --test tools/tests/coherencia.test.mjs
node tools/verificar-coherencia.mjs --base <SHA-base-completo>
git diff --check
```

Sin `--base`, el verificador comprueba estructura, referencias normativas y
registros existentes. Con base incluye diff del árbol de trabajo y archivos nuevos;
exige que los cierres incluidos en ese diff cubran todos los archivos cambiados
y que EJECUCION también cambie. En PR usa la base del PR, aunque el bloque haya
partido de otro commit. Al integrar una pila antigua puede necesitarse un registro
de integración que cubra el diff completo, conservando los informes originales.
No se inventan registros retrospectivos para afirmar gates que no se ejecutaron.

El workflow `Project consistency` corre sólo en `pull_request` y ejecuta tests y
control con `pull_request.base.sha`; si la base no resuelve a un commit, el job
falla y nunca se reduce a sólo estructura. No usa secretos ni servicios. El lint
PHP de las herramientas importadas se añade al CI existente.
El pin de proveniencia del paquete sólo cambia mediante revisión explícita de una
nueva versión, actualizando manifiesto, control y evidencia; no regenerarlo para
ocultar diferencias.

El control no prueba comprensión, veracidad de texto, resultado remoto ni
exhaustividad semántica del mapa norma→código. Tampoco impide que un cambio malicioso
al propio gate lo debilite: revisar modificaciones del gate y del workflow.
Una CI verde no acredita por sí sola el cumplimiento completo de las biblias.

## Activación entre sesiones y GitHub

Las nuevas sesiones deben abrir una rama que contenga AGENTS, ROUTER y la skill.
Los permisos y archivos de otras ramas no se propagan por memoria del chat.
La skill es portable en `.agents/skills/`; AGENTS ordena su lectura aunque la
selección automática del agente no ocurra. Verificar en la primera sesión nueva
que el comando de apertura funciona y que se cargó esa ruta.

Este cambio no cambia la cuenta de Devin ni reglas GitHub. El check
`project-consistency` queda reservado a `pull_request` para no duplicar runs con
el mismo nombre; la detección de una omisión de cobertura se acreditó en PR #5 y
el bloqueo efectivo en PR #6 contra `codex/migration-preflight-plan`, ambos
cerrados sin merge. La protección quedó activa sólo en esa rama mediante el
ruleset `pallet-control-stack-ci`; no cubre `codex/**` ni `master`. El contrato y
la consolidación de evidencia se incorporaron a la candidata mediante PR #4 y #7.
La promoción del resto de la pila y el despliegue siguen pendientes. La revisión
de responsabilidades Git del 2026-12-09 está preparada localmente, sin publicación.

Fuentes de integración: [AGENTS en Devin](https://docs.devin.ai/onboard-devin/agents-md),
[skills de Devin](https://docs.devin.ai/product-guides/skills),
[checkout v4.2.2](https://github.com/actions/checkout/releases/tag/v4.2.2),
[setup-node v4.4.0](https://github.com/actions/setup-node/releases/tag/v4.4.0).


## Nombres de ramas — actualización del usuario 2026-12-11

Los nombres describen la tarea (`docs/`, `fix/`, `security/`, `refactor/`,
`release/`, `test/`); no incluyen nombres de agentes, modelos ni marcas de IA.
La preferencia reemplaza el prefijo anterior. La trazabilidad histórica y los
commits se conservan. El usuario autorizó el renombrado existente y reemplazar
los PR #1–#3 por borradores #14–#16; el ruleset `pallet-control-stack-ci`
apunta ahora a `release/migration-preflight-plan` con las mismas reglas y
checks. La propagación de la pila y cualquier merge o deploy siguen requiriendo
autorización independiente. Ver el registro de nomenclatura en docs/bloques.
