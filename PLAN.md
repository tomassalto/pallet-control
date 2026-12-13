# 🗺️ PLAN — Pallet Control

Única fuente de prioridad y estado actual. Teoría: ROUTER y biblias; evidencia:
AUDITORIA/EJECUCION; decisiones: DECISIONES. El historial no es una orden de ejecución.

<!-- ESTADO-ACTUAL:INICIO -->
**Actualización:** 2026-12-11 · candidata remota `214eedc` (PR #18 integrado);
consolidación documental OCR v1.2 y decisiones propuestas, sin implementar/publicar.
**Base histórica de los bloques siguientes:** `6e2c126b973d2fcc84efb5edbbddc7929bf9b80e`
(merge del PR #11: probe de transporte `3d37450` sobre la candidata
`597be49`) contiene el parche de Carbon (`4a43573`), el saneamiento de
logs de Telegram (PR #9, `bd43c901`), el cambio mínimo Laravel/Guzzle
(PR #10, `6b52aea` publicado por Codex), la integración de PR #8 y el
probe `tools/guzzle-transport-probe/`. Sobre esa base, el bloque
`commonmark-security-fix` corrigió las tres advisories de
`league/commonmark` 2.10.4 (PKSA-2bmm-q557-5vc9/GHSA-jj45-w5cj-2hc8 media,
PKSA-m1cp-gj4q-vmzp/GHSA-h4px-59g8-q37c baja, PKSA-r8hh-2rbv-9n38/
GHSA-8q9g-2c37-97xp media) con el cambio mínimo del lock —0 installs,
1 update, 0 removals, `composer.json` intacto— a 2.10.9, versión que
cubre el advisory más restrictivo (`<=2.10.8` → parche 2.10.9).
Alcanzabilidad por lectura: sin consumidor de la librería en `app/`,
correos ni notificaciones; los `parse_mode` de Telegram/WhatsApp son de
la Bot API. `composer audit`/`--locked` en 0, instalación limpia desde
lock, Pint, PHPStan, suite backend (494 passed/2 skipped), frontend
lint/test/build/verify-sw y audits npm en verde localmente; H-061
registrado. Publicado en `7417df5` e integrado mediante PR #12, merge
`1d19593c246a6553a5f67ad80de2b5011e0bbdcb`: cuatro checks en verde y probe
8/8 dentro de la imagen del nuevo SHA, sin deploy. Ver
[captura externa de Codex](docs/evidencia/2026-12-11-pr12-integracion-codex.json).
Evidencia externa de Codex del 2026-12-10: ambos merges con los cuatro
checks en verde sobre sus SHAs
([captura](docs/evidencia/2026-12-10-pr10-pr8-integracion-codex.json),
SHA-256 `cc85833b…5841`); master no se tocó y no hubo deploy. La preparación inicial del probe partió de `597be49`; el bloque
`candidate-transport-check` agregó
`tools/guzzle-transport-probe/` (fixture HTTP loopback + escenarios de
requests sucesivas, upload, fallo de transporte y recuperación en los
caminos síncrono/asíncrono de Guzzle) y un paso en el job
`container-security` que lo ejecuta dentro de la imagen sin red externa,
con el usuario no-root y el probe montado en solo lectura. La revisión de
Codex detectó cuatro falsos positivos y el probe quedó corregido: exige
capacidades cURL efectivas de ambos caminos (sin aceptar fallback a
streams), recuperación S5 por el mismo modo con integridad de `/echo`,
centinela S6 reconocido con callback ejecutado y excepción de transporte
real validada en S4/S5 sin fijar errno; controles negativos
reproducibles en verde (cURL deshabilitado y excepción ajena → exit 1).
Probe local: 8/8 escenarios en verde con PHP 8.4.27, libcurl 8.23.0 y
Guzzle 7.17.4. El probe quedó publicado e integrado mediante PR #11
(6e2c126); el árbol con CommonMark quedó verificado por su propio CI remoto
y el probe dentro de la imagen en `1d19593`. No hubo deploy.
PR #7 está integrado en la candidata, cuya ref remota se confirmó en
214eedc el 2026-12-11. Esa rama alimenta el PR #16 (reemplazo de #3 tras renombrado); sigue draft.
La preservación
histórica quedó documentada en
[2026-12-07-evidencia-consolidada](docs/evidencia/2026-12-07-evidencia-consolidada.json).
**Coordinación Git (D-034):** Devin implementa, documenta y ejecuta gates;
entrega cambios sin commit. Codex revisa y presenta una propuesta concreta de
commit/push/PR para aprobación del usuario. Merge, deploy, protecciones y
operaciones productivas requieren autorización independiente. La revisión quedó
integrada mediante PR #8 en la candidata `597be49`; ver
[coordinación Git](docs/bloques/2026-12-09-coordinacion-git.json).
La ampliación documental se incorporó en `2f8259d` sobre H-053 `57af348`,
conservando su implementación, registros y pendientes operativos.
**Relevamiento 2026-12-09:** informe acotado de manejo de fallos y recuperación
en [docs/relevamientos/manejo-fallos.md](docs/relevamientos/manejo-fallos.md)
sobre `04d442e`: matriz por cuatro recorridos, escenarios de fallo y tres
propuestas priorizadas (P1 finalize/reopen de pedido — **implementada** el
mismo día, ver EJECUCION; P2 estado fallido de OCR; P3 sesión resiliente).
Hallazgos nuevos H-053 a H-056 en AUDITORIA; el informe quedó en v1.1 con
correcciones de precisión. Sin cambios de comportamiento en el relevamiento.
**Candidato:** siete rebanadas y red de seguridad cerradas en la pila; frontend
Vitest y CI existentes. H-050/H-052 cerrados en candidato; H-020/H-049 y las fases
3–6 conservan sus pendientes. No confundir corrección en candidato con despliegue.
**Producción conocida:** Render pallet-control, Docker Free, master Live e9af8ab;
Neon neondb PG 17.12 (82f091e); R2 pallet-control. Auto-deploy Off y bot WhatsApp
suspendido: confirmaciones del usuario, sin nueva inspección remota en este bloque.
Telegram sigue siendo el bot elegido. Env r2, reset false e IMPORT_BULTO ausente
son confirmaciones del usuario, no lectura de config() en runtime.
**Evidencia previa:** preflight real 2026-12-04 LIMPIO puntual, 31 históricas y 8
candidatas pendientes; ensayos ficticios PG 17.x y preflight 18.7; worker y barrido
acreditados en staging. No acreditan migración ni recuperación productivas.
**Preparación de backup:** paquete aprobado importado con 23 hashes intactos a
[tools/backup-produccion](tools/backup-produccion/INTEGRACION.md). Inventario R2
previo: 13 objetos, 1 referenciado en las tres tablas consultadas; los otros 12 se
preservan sin reinsertarlos ni considerarlos descartables. Alcance pendiente:
PostgreSQL, objetos R2 sin referencia dentro del alcance aprobado,
configuración/APP_KEY, cifrado y claves separadas; Drive privado elegido para
sobres. El usuario eligió **KeePassXC**, pero la bóveda y su recuperación no están
acreditadas. No dispone de medio extraíble y la ubicación alternativa sigue
pendiente; el trabajo de custodia está pausado por pedido del usuario. La nota
del paquete que asume gestor configurado no acredita esa preparación; se
conservan intactos el paquete y su pin de procedencia.
Sin copias reales aún; sin backup ni recuperación productiva acreditados.
**Saneamiento de logs de Telegram (2026-12-09):** bloque acotado en
`security/telegram-log-redaction` desde `2f8259d` (HEAD local de
`fix/h053-finalize-feedback`): los cuatro `catch` de `Throwable` del
notifier y del bot dejaban de volcar `getMessage()` al log —riesgo
sustentado por lectura: la URI con `bot{token}` en mensajes cURL de
Guzzle— y pasaron a mensaje estático con contexto mínimo, conservando
niveles y respuestas al usuario. H-057 corregido y verificado localmente
con regresiones; publicado mediante PR #9 (merge `bd43c901`) e integrado
en la candidata `597be49` mediante PR #8, sin deploy. Ver
[registro](docs/bloques/2026-12-09-telegram-log-redaction.json).
**Gate de seguridad de PR #8 (2026-12-09):** el job `ci` falló en
`composer audit` sobre `bd43c901` por dos advisories moderadas de
`nesbot/carbon` 3.15.1 (GHSA-2v85-79j8-g549 y GHSA-5m4p-gmwq-gpww, parche
3.15.2). Bloque acotado en `security/carbon-security-fix`: `composer update
nesbot/carbon` mínimo (sólo el lock, 3.15.1 → 3.15.2, `composer.json`
intacto). H-058 se publicó en PR #10 (commit `4a43573`, 2026-12-10),
después integrado vía `b4298ad` y PR #8 en la candidata `597be49`.
**Gate de seguridad de PR #10 (2026-12-10):** sobre `4a43573` pasaron
project-consistency, postgres-concurrency y container-security; `ci` falló
en `composer audit` con 14 advisories sobre `laravel/framework` v12.74.0
(9 medias: parches en 12.75.0, 12.76.0 y 12.77.0) y `guzzlehttp/guzzle`
7.16.1 (2 medias, 3 bajas: parches entre 7.16.3 y 7.17.4). Bloque acotado en
la misma rama y worktree: actualización mínima a `laravel/framework`
v12.77.0, `guzzlehttp/guzzle` 7.17.4 más `guzzlehttp/promises` 2.6.2 y
`guzzlehttp/psr7` 2.13.7 forzados por los requires de Guzzle (0 installs,
4 updates, 0 removals; `composer.json` intacto; `nesbot/carbon` se conserva
en 3.15.2). Audit en 0 y gates backend/frontend en verde localmente. H-059
se publicó como `6b52aea` en PR #10 y quedó integrado en la candidata
`597be49` mediante PR #8, con los cuatro checks verdes de ambos merges
acreditados en la captura externa. El backport de
GHSA-4829 a 12.77.0 quedó verificado (advisory, release notes, Packagist);
no se saltó a Laravel 13. Ver
[registro](docs/bloques/2026-12-10-laravel-guzzle-security-fix.json) y
[evidencia](docs/evidencia/2026-12-10-laravel-guzzle-security-audit.json).
**Sesión resiliente H-056 (2026-12-10):** bloque `h056-session-resilience`
sobre `6e2c126` (candidata `release/migration-preflight-plan` con PR #11
integrado): `GET /auth/me` con `5xx`, timeout, corte de red o `200` con
identidad inválida ya no ejecuta `endSession` — conserva el token, termina
`booting` y muestra un estado recuperable con «Reintentar»
(`SessionUnavailable`); la identidad sólo se confirma con la forma real
del contrato (`user` con `id` numérico, `name` y `email`) y `401`/`403` más
cualquier otro error HTTP no previsto mantienen el cierre por la autoridad
única, con limpieza de caches y protección ante respuestas tardías. Sin
identidad publicada ni pantallas privadas hasta el `200`. Regresión nueva
`sessionResilience.test.jsx` (24 tests; 9 fallaban antes reproduciendo
H-056 y 10 casos de la corrección de revisión fallaban sobre la primera
versión); suite frontend 99/99, lint, build, verify-sw y audit en verde.
Adaptación de D-024/D-030 aprobada en D-035 por el usuario el 2026-12-11.
Estado histórico de la preparación inicial; integración posterior indicada abajo. Ver
[registro](docs/bloques/2026-12-10-h056-session-resilience.json).
El 2026-12-11 Codex publicó el diff como PR #13 draft en `b32247a` sobre
`1d19593`, con los cuatro checks y el probe 8/8 verificados sobre ese SHA.
La revisión UI/accesibilidad posterior detectó la pérdida de foco de
«Reintentar»; la corrección (`aria-disabled` + guard) se publicó como
`a0133a7`. PR #13 quedó integrado en `24f85c0`, con los cuatro checks
y el probe 8/8 verificados sobre el merge. Suite frontend local 101/101
y evidencia externa del foco 14/14. D-035 está aprobada; H-056 está
integrado en candidata, sin deploy. H-062 permanece abierto y separado;
lector de pantalla real y zoom literal no acreditados. Ver
[captura de Codex](docs/evidencia/2026-12-11-pr13-integracion-codex.json).
Ver [registro UI](docs/bloques/2026-12-11-h056-session-focus.json).
**Preparación de release:** la entrega revisada `release-readiness-review`
se trasladó desde `6e2c126` a `docs/release-readiness-integration`, base
`24f85c0`, preservando CommonMark, H-056/D-035 y H-062. El runbook separa
ensayo de restauración y artefacto concreto de retorno, exige controlar
escritores y explicita el riesgo de `RESET_ON_STARTUP`/`IMPORT_BULTO` del
artefacto viejo. La propagación propuesta PR #16 → #15 → #14 no está
autorizada ni ejecutada; tampoco están decididas la ref final de release
ni las condiciones de ventana. No hay WINDOW_OK ni recuperación
productiva acreditada. Ver
[registro de integración](docs/bloques/2026-12-11-release-readiness-integration.json).
La integración documental y la política de nombres quedaron publicadas en
`0f128c0` y mergeadas mediante PR #17 en `c6e33c4`. Cuatro checks verdes y
probe 8/8 de ese merge acreditados en
[captura de Codex](docs/evidencia/2026-12-11-pr17-integracion-codex.json). Sin deploy.
**Clientes H-020:** entrega existente trasladada a
`refactor/h020-customer-integration` sobre `c6e33c4`, sin repetir implementación:
`CustomerController::store` usa `StoreCustomerRequest` y `validated()`, con
las mismas reglas y autoridad de middleware. 14 tests/73 assertions y suite
backend 508 passed/2 skipped (3262 assertions), Pint, PHPStan y audit locked
en 0. H-020 sigue parcial; H-060 (nombre duplicado → 500) queda abierto y
H-049 sin cambios. La evidencia anterior de audit fallido es histórica:
CommonMark ya está parcheado en esta base, sin cambios nuevos de dependencias.
Ver [registro](docs/bloques/2026-12-11-h020-customer-integration.json).
H-020 clientes quedó publicado en `409ba19` y mergeado mediante PR #18 en
`214eedc4cc16cedc6ce42f62e2062715264037b2`: cuatro checks verdes y probe 8/8
del merge, sin deploy. Ver [captura externa](docs/evidencia/2026-12-11-pr18-integracion-codex.json).
**OCR H-054/H-055:** propuesta v1.2 consolidada en
`docs/ocr-recovery-integration`; D1–D8 y D10 aprobadas como diseño y D9
como requisito de transición (D-036). Backend corregido tras revisión
Codex y verificado (90 tests PostgreSQL, 543 SQLite, cinco
reproducciones; evidencia
[revisión local](docs/evidencia/2026-12-11-ocr-revision-local.json)),
publicado como PR #19 en borrador con CI 4/4 verde sobre `0aafc99`,
sin merge ni deploy. Frontend adaptado al contrato y verificado
localmente sin commit en `fix/ocr-recovery-frontend` (worktree propio,
misma base `0aafc99`): cinco estados efectivos en badges/terminal/
contadores/acciones, reintento manual sólo desde pendiente/fallido,
sondeo D-024 con correlativo/época que impide que respuestas
solapadas pisen terminales o retrocedan la generación, guarda de
doble envío, camino de consulta GET ("Ver estado") para
encolado/ejecutando en ambas vistas y bloqueo D-031 de toda intención
manual OCR sobre pedidos done (incluido el reintento del modal y la
confirmación con el modal abierto); 147 tests Vitest en verde.
H-054/H-055 siguen abiertos hasta merge de ambos PR, despliegue y
operación D9. La custodia permanece pausada.
**Nombres de ramas:** preferencia del usuario aplicada: 21 locales y 13
remotas renombradas sin modificar commits ni trabajo pendiente. PR #1–#3
cerrados por GitHub al renombrar sus heads, con autorización expresa;
reemplazos #14–#16 en borrador y mismos commits. #14/#15 fallan composer
audit con dependencias antiguas; #16 alcanza la candidata `214eedc`, cuyos cuatro checks y probe están verificados. Su corrección
por propagación requiere autorización independiente. Ruleset trasladado a
`release/migration-preflight-plan`, conservando todas las reglas.
**Siguiente paso:** presentar la propuesta concreta de commit/push/PR
del frontend OCR y publicarla sólo con autorización del usuario;
gestionar el merge del backend (PR #19 draft) y del frontend, y antes
de cualquier activación ejecutar el procedimiento D9 con alcance
autorizado. Consolidación sin commit ni
publicación por instrucción del usuario; no repetir H-020 clientes, ya
integrado. No hay autorización de despliegue.
Custodia KeePassXC pausada: bóveda y recuperación no acreditadas; sin
medio externo ni ubicación alternativa elegida. Backup/restauración
productivos pendientes. H-020 clientes ya integrado; propuesta OCR consolidada
localmente sin publicar. Propuesta H-049 y relevamiento H-038 siguen sin
publicar; las propuestas
no son decisiones aprobadas ni implementaciones.
RPO/RTO, retención, ventana y release final siguen por definir.
**Abiertos:** H-029 tiene evidencia favorable y env productiva declarada, sin cerrar
persistencia productiva por extrapolación; H-038 requiere decisión sobre Nixpacks;
H-054/H-055 siguen abiertos; H-056 está integrado mediante PR #13
(`24f85c0`, D-035 aprobada), con cuatro checks y probe 8/8 del merge
verificados, sin deploy; H-062 permanece abierto y separado; H-053, H-057, H-058 y H-059
corregidos y verificados, integrados en la candidata `597be49` (PR #8, PR #9
y PR #10 mergeados; evidencia externa de checks verdes en
[docs/evidencia/2026-12-10-pr10-pr8-integracion-codex.json](docs/evidencia/2026-12-10-pr10-pr8-integracion-codex.json)),
sin deploy; H-061 corregido e integrado mediante PR #12 (`1d19593`),
con cuatro checks y probe en imagen verificados, sin deploy;
la comprobación de transporte Guzzle/libcurl de la imagen quedó
cubierta por `tools/guzzle-transport-probe` con verde local tras la
corrección de aserciones de la revisión de Codex e integración en PR #11
(6e2c126) y el probe del parche CommonMark pasó 8/8 en el CI de `1d19593`;
GAP-RETENTION bloquea borrados/archivados de negocio. La protección
del stack quedó activa en `release/migration-preflight-plan`; la elección del
modelo en Devin no se cambió.
<!-- ESTADO-ACTUAL:FIN -->

Historia del encabezado anterior: [PLAN al 2026-12-04](docs/historico/PLAN-20261204.md).
Detalle de consolidación y fuentes: EJECUCION, bloque 2026-12-07-contexto-continuidad.

## 📍 ESTADO GENERAL

```
Fase 0 — Reconocimiento        ✅ hecho   (AUDITORIA.md — 42 hallazgos, H-001 a H-041 + H-006b; H-042 a H-044 agregados después)
Fase 1 — Red de seguridad      ✅ hecho (gates activos y caracterización completos)
Fase Fundacional — Normativa  ✅ cinco autoridades y router por IDs estables
Fase 2 — Rebanadas verticales  ✅ 7 de 7 cerradas
Fase 3 — Dominio específico    🔲
Fase 4 — Performance           🟡 (H-040 medido y cerrado; baseline transversal guardado 2026-11-02 — sin N+1 medible; hot path siguiente: GET /orders)
Fase 5 — Infraestructura       🔲
Fase 6 — Presentación          🔲
```

---

## 🔥 PRIORIDAD INMEDIATA

1. Gestionar la publicación del backend OCR H-054/H-055 (PR #19 draft,
   `fix/ocr-recovery-backend`, control cerrado por defecto) y del frontend
   adaptado (`fix/ocr-recovery-frontend`, pendiente de commit), y encarar
   la integración de ambos. Verificar topología y plan de transición
   D9 con alcance autorizado antes de cualquier activación. H-020
   clientes y runbook ya integrados; no repetirlos.
2. Completar preparación recuperable y decisiones de ventana del
   [runbook](RUNBOOK-MIGRACION-PRODUCCION.md); no ejecutar migración por un LIMPIO anterior.
3. Conservar controles de escritores, respaldo, preflight final, migración,
   validación y reapertura en ese orden. El candidato migra en cada arranque.

## 🎯 PRÓXIMO PASO OPERATIVO

El resumen actual anterior es el punto de entrada. El paquete preflight ya fue
acreditado en 17.12 y 18.7 con datos ficticios; el diagnóstico real fue sólo lectura
con app activa. Preparar configuración, destinos, atestación y custodia antes de
solicitar una ventana. No hay WINDOW_OK ni recuperación productiva acreditada.

---

## 🧭 CÓMO SE PRIORIZÓ

Orden pedido: **riesgo de seguridad > corrupción/pérdida de datos > performance > calidad.**
Dentro de cada categoría, por severidad (`AUDITORIA.md` §3). El detalle de "qué está pasando" y "por qué importa" de cada `H-XXX` está en `AUDITORIA.md` — acá solo esfuerzo, impacto y si se puede automatizar.

**Esfuerzo:** 🟢 bajo (<1h, mecánico) · 🟡 medio (horas, requiere diseño/tests) · 🔴 alto (multi-día, toca varios archivos o cambia comportamiento).
**Automatizable:** ✅ sí (tooling/migración/CI, sin juicio de negocio) · 🟡 parcial (tooling detecta o hace el 80%, un humano decide/cierra el 20%) · ❌ no (requiere diseño y código a mano).

### 🔴 Seguridad

| ID | Hallazgo | Esfuerzo | Impacto | Automatizable |
|---|---|---|---|---|
| H-001 | IDOR/enumeración en `GET /public/orders/{code}` | 🟡 medio | Alto | ❌ no (resuelto mediante decisión D-006) |
| H-019 | `$e->getMessage()` filtrado al cliente en 4 controladores — ✅ resuelto | 🟢 bajo | Medio | 🟡 parcial |
| H-030 | Contenedor corre como root — ✅ resuelto | 🟢 bajo | Alto | ✅ sí |
| H-032 | `pallet-frontend/.env` trackeado en git — ✅ resuelto | 🟢 bajo | Medio | ✅ sí |
| H-002 | Webhook Telegram falla abierto sin secret | 🟢 bajo | Medio | ✅ sí |
| H-003 | Desactivar usuario no revoca tokens | 🟡 medio | Medio | ❌ no |
| H-025 | `APP_DEBUG` sin safeguard en el deploy — ✅ resuelto | 🟢 bajo | Medio | ✅ sí |
| H-004 | Rutas de verificación de email rotas — ✅ resuelto como duplicado de H-052 | 🟢 bajo | Bajo | ✅ sí |
| H-043 | `401` autenticado dejaba el usuario en memoria — ✅ resuelto (revisión D-024) | 🟢 bajo | Medio | ❌ no |
| H-051 | Service worker persistía API autenticada y evidencia entre sesiones — ✅ resuelto (D-030) | 🟡 medio | Alto | ✅ sí (`verify-sw.mjs` en CI) |

### 🔴 Integridad / pérdida de datos

| ID | Hallazgo | Esfuerzo | Impacto | Automatizable |
|---|---|---|---|---|
| H-028 | `RESET_ON_STARTUP` puede borrar toda la DB — ✅ resuelto estructuralmente | 🟢 bajo (verificar) / 🟡 medio (rediseñar el safeguard) | **Altísimo** | ✅ verificación / ❌ rediseño |
| H-029 | Fotos sin persistencia garantizada en redeploy — 🟡 evidencia favorable en staging (`FILESYSTEM_DISK=r2`, worker/barrido reales sobre R2); pendiente producción | 🟢 bajo (verificar) / 🟡 medio (warning en boot) | **Altísimo** | 🟡 parcial |
| H-005 | Race condition en `createBase`/`updateBase` | 🔴 alto | Alto | ❌ no |
| H-006 | Sin CHECK constraint "asignado ≤ pedido" — ✅ resuelto (D-020) | 🟡 medio | Alto | 🟡 parcial |
| H-006b | `adjustItem` sin techo de validación | 🟡 medio | Alto | ❌ no |
| H-007 | `migrate` lee stock antes de abrir la transacción | 🟡 medio | Alto | ❌ no |
| H-008 | Race duplicando EAN en `order_items` | 🟡 medio | Alto | ✅ sí |
| H-009 | Cero soft deletes en todo el esquema | 🔴 alto | Alto | 🟡 parcial |
| H-010 | Reducir `qty` sin validar lo ya asignado | 🟡 medio | Medio | ✅ sí |
| H-044 | Import eliminaba ítems ausentes con asignaciones — ✅ resuelto (revisión D-020) | 🟡 medio | Alto | ❌ no |
| H-045 | Finalizar/reabrir sin transacción ni lock — ✅ resuelto (D-026) | 🟡 medio | Alto | ❌ no |
| H-046 | `PATCH` de pallet/pedido escribe `status` sin reglas — ✅ resuelto (D-031) | 🟡 medio | Medio | ❌ no |
| H-047 | Intenciones de borrado sin retención ni exclusión entre procesos — ✅ resuelto (D-027) | 🟡 medio | Medio | ❌ no |
| H-048 | `pallet:archive` borraba storage antes que la base y purgaba audit logs — 🟡 contenido (D-028); borrado bloqueado por `GAP-RETENTION` | 🟡 medio | Alto | ❌ no (requiere política de negocio) |
| H-011 | Escrituras multi-tabla sin transacción — ✅ resuelto en flujos auditados (D-015 a D-018) | 🟡 medio | Medio | 🟡 parcial |
| H-012 | FKs sin índice (Postgres) — ✅ resuelto | 🟢 bajo | Medio | ✅ sí |
| H-013 | `activity_logs.pallet_id` no es FK real — ✅ resuelto | 🟢 bajo | Bajo | ✅ sí |
| H-015 | Sin CHECK constraints generales — ✅ resuelto para reglas por fila auditadas | 🟡 medio | Bajo | 🟡 parcial |
| H-017 | `ActivityLogger::log()` no atómico — ✅ resuelto en flujos auditados | 🟢 bajo | Bajo | ✅ sí (efecto colateral de H-011) |

### 🟡 Performance

| ID | Hallazgo | Esfuerzo | Impacto | Automatizable |
|---|---|---|---|---|
| H-040 | `PendingItemController::index` sin paginación — ✅ resuelto | 🟢 bajo | Medio | ✅ sí |
| — | Baseline de los 5 endpoints candidatos a N+1 — ✅ medido (PHPUnit, dataset fijo; `benchmarks/results/2026-11-02-backend-baseline.md`); k6 sigue pendiente para concurrencia real | 🟢 bajo | — (es medición, no fix) | ✅ sí |

### ⚪ Calidad

| ID | Hallazgo | Esfuerzo | Impacto | Automatizable |
|---|---|---|---|---|
| H-039 | Red de caracterización incorporada — ✅ cerrado en candidato (AUDITORIA) | 🔴 alto | Alto | 🟡 parcial (scaffolding sí, tests de negocio no) |
| H-018 | Sin handler global de excepciones — ✅ resuelto | 🟡 medio | Medio | ❌ no |
| H-031 | CI y cuatro checks vigentes acreditados en la candidata `214eedc`; protección efectiva limitada a `release/migration-preflight-plan` | 🟢 bajo | Alto | ✅ sí |
| H-020 | Controladores validan inline — 🟡 parcial: fotos (D-022), pendientes, solicitudes de faltantes y `attachPallet` migrados; clientes integrado vía PR #18; resto del inventario en `AUDITORIA.md` | 🔴 alto (por familias) | Bajo | 🟡 parcial |
| H-049 | Mensajes de validación devueltos como claves sin traducir (`validation.required`) | 🟢 bajo | Bajo | ❌ no (requiere decisión de texto) |
| H-050 | Id no tipado en regla `exists` o route binding sobre `bigint` produce `500` en PostgreSQL — ✅ resuelto: `exists` y los bindings `{pendingItem}`/`{user}`/`{missingItemRequest}`/`{order}`/`{pallet}`/`{ticket}`/`{photo}` de tickets/`{base}` de PalletBaseController/`{customer}`/`{item}` corregidos con el trait `RejectsInvalidIntegerRouteBindings` (`D-033`, 56 rutas con binding implícito), las 5 resoluciones manuales `{base}`/`{photo}` de fotos y anotaciones con la API pública del mismo trait y el `{id}` escalar de admin storage con `normalizeRouteId` dentro de la acción. Matriz y plan por familias en `AUDITORIA.md`; la uniformación `bail`/`exists` restante sigue bajo H-020 | 🟡 medio | Medio | ✅ sí |
| H-052 | Rutas de verificación de email (`/auth/verify/{id}`, `/auth/email/resend`) apuntaban a métodos inexistentes → `500` — ✅ resuelto: rutas, mailable, plantilla, `MustVerifyEmail` y ramas frontend retirados (la verificación ya se había eliminado en `b1b9c17`); el alta conserva su comportamiento efectivo (`email_verified_at` NULL); ambas rutas → `404` | 🟢 bajo | Bajo | ✅ sí |
| H-021 / H-022 / H-023 / H-027 | Códigos HTTP inconsistentes (401/403/409 vs 422/400) — ✅ resueltos (R-07, D-025) | 🟢 bajo c/u | Bajo | 🟡 parcial (CI puede flaggear, no decidir) |
| H-024 | Formato de error no estandarizado — ✅ resuelto | 🟡 medio (depende de H-018) | Bajo | ❌ no |
| H-041 | Larastan/PHPStan no instalado | 🟢 bajo | Medio | ✅ sí |
| H-033 / H-034 / H-035 / H-036 | Docker: Composer, contexto, digests y healthcheck — ✅ resueltos | 🟢 bajo c/u | Bajo | ✅ sí |
| H-014 / H-016 / H-026 / H-037 / H-038 | Varios ⚪ (columna muerta, índice duplicado, etc.) — H-014/H-016 ✅ cerrados (D-021), H-004 ✅ cerrado como duplicado de H-052 | 🟢 bajo c/u | Bajo | ✅ sí (salvo H-038, es decisión) |

---

## 📦 REBANADAS VERTICALES

> Protocolo de 8 puntos por endpoint, gobernado por `ROUTER.md` y `QA-GATE`. Un endpoint no se cierra hasta tener los 8 en verde.
> **Orden: empezando por los endpoints de escritura de stock** (la tabla real de stock es `pallet_base_order_items`, no un endpoint "movimientos" — este proyecto no tiene ese endpoint genérico, tiene estos 6).

### R-01 · `PATCH /pallets/{pallet}/bases/{base}/adjust-item`
```
✅ 1. Auth                  → auth:sanctum + has.role; 401 acreditado
✅ 2. Validación            → pertenencia y techo global dentro de la transacción
✅ 3. Negocio (tx + lock)   → lockForUpdate sobre order_items + locks pivot ordenados
🟡 4. Datos                 → invariante agregada protegida por lock; defensa DB transversal sigue en H-006
✅ 5. Respuesta (HTTP)      → conflicto de estado devuelve 409 con available/requested
✅ 6. Audit log             → misma transacción; rollback forzado acreditado
✅ 7. Tests                 → SQLite verde y concurrencia PostgreSQL verde en Actions run `40826632779`
✅ 8. Medición              → 9 queries constantes con 20 bases; `benchmarks/results/2026-10-29-r01-adjust-item.md`
```
**Estado:** ✅ cerrada. CI general y PostgreSQL concurrente verdes en Actions run `40827127268` sobre `78786b1`.
**Por qué primero:** es el endpoint con el gap más simple de cerrar (una sola escritura, sin la complejidad de `sync()` de los otros) y establece el patrón (lock + transacción + constraint) que R-02 y R-03 van a reusar.
**Hallazgos que resuelve:** H-006b, H-005 (patrón), H-006 (si se agrega constraint acá), H-023, H-017.

---

### R-02 · `POST /pallets/{pallet}/bases` + `PATCH /pallets/{pallet}/bases/{base}` (con items)
```
✅ 1. Auth                  → has.role preservado; ownership base/pallet devuelve 404
✅ 2. Validación            → Form Request rechaza items duplicados; pertenencia y techo se validan bajo lock
✅ 3. Negocio (tx + lock)   → create/update atómicos; order_items y pivots se bloquean en orden D-003
✅ 4. Datos                 → techo global entre pallets protegido; defensa DB transversal sigue en H-006
✅ 5. Respuesta (HTTP)      → conflictos de pertenencia, estado y disponibilidad devuelven 409
✅ 6. Audit log             → confirma dentro de la transacción; rollback forzado acreditado en create/update
✅ 7. Tests                 → 57 tests/135 assertions locales; PostgreSQL concurrente verde
✅ 8. Medición              → 14 queries constantes con 20 bases; `benchmarks/results/2026-10-29-r02-create-base.md`
```
**Nota:** se agrupan los dos endpoints porque comparten `PalletBaseService` — separarlos no reduce el riesgo, la corrección es una sola.
**Estado:** ✅ cerrada en `87d6a4b`; jobs `ci` y `postgres-concurrency` verdes en Actions run `40919324208`.
**Hallazgos que resuelve:** H-005, H-006, H-011 (parcial).

---

### R-03 · `POST /pallets/{pallet}/bases/{base}/migrate`
```
✅ 1. Auth                  → auth:sanctum + has.role; 401 y pertenencia origen acreditados
✅ 2. Validación            → items distintos y coherencia pallet/base destino
✅ 3. Negocio (tx + lock)   → pallets, bases, order_items y pivots bloqueados en orden determinista
✅ 4. Datos                 → débito, crédito y asociación del pedido confirman como una operación
✅ 5. Respuesta (HTTP)      → conflictos de estado, destino y stock devuelven 409
✅ 6. Audit log             → misma transacción; rollback forzado acreditado
✅ 7. Tests                 → 65 tests/165 assertions locales; PostgreSQL concurrente verde
✅ 8. Medición              → 15 queries constantes con 20 bases; `benchmarks/results/2026-10-29-r03-migrate-base.md`
```
**Estado:** ✅ cerrada en `28e6cf6`; jobs `ci` y `postgres-concurrency` verdes en Actions run `40922987827`.
**Hallazgos que resuelve:** H-007.

---

### R-04 · `POST /orders/{order}/items`
```
✅ 1. Auth                  → auth:sanctum + has.role; 401 acreditado
✅ 2. Validación            → `StoreOrderItemRequest`; EAN y últimos cuatro numéricos
✅ 3. Negocio (tx + lock)   → pedido bloqueado; alta y auditoría en una transacción
✅ 4. Datos                 → `UNIQUE(order_id, ean)` reversible y con preflight no destructivo
✅ 5. Respuesta (HTTP)      → duplicado devuelve 409 con el item existente
✅ 6. Audit log             → misma transacción; rollback forzado acreditado
✅ 7. Tests                 → 71 tests/177 assertions; concurrencia PostgreSQL `201/409` acreditada
✅ 8. Medición              → 7 queries constantes con 20 items; `benchmarks/results/2026-10-29-r04-add-order-item.md`
```
**Estado:** ✅ cerrada en `82af27c`; Actions run `40929456582` con `ci` y `postgres-concurrency` verdes. El commit `2ffc4de` agregó reintento acotado solo para fallos operativos de Packagist.
**Hallazgos que resuelve:** H-008, H-020 (parcial, solo este endpoint).

---

### R-05 · `PATCH /order-items/{item}`
```
✅ 1. Auth                  → auth:sanctum + has.role; 401 acreditado
✅ 2. Validación            → límite agregado se evalúa dentro de la transacción
✅ 3. Negocio (tx + lock)   → item y pivots bloqueados; reducción compite con asignaciones
✅ 4. Datos                 → suma global entre todas las bases, sin constraint simple inaplicable
✅ 5. Respuesta (HTTP)      → 409 estable con assigned/requested
✅ 6. Audit log             → misma transacción; rollback forzado acreditado
✅ 7. Tests                 → 75 tests/185 assertions; reducción vs. asignación concurrente acreditada
✅ 8. Medición              → 6 queries constantes con 20 asignaciones; `benchmarks/results/2026-10-29-r05-update-order-item.md`
```
**Estado:** ✅ cerrada en `85daa84`; Actions run `40931851828` con `ci` y `postgres-concurrency` verdes.
**Hallazgos que resuelve:** H-010.

---

### R-06 · `GET /public/orders/{token}`
```
✅ 1. Acceso                → token opaco de 48 caracteres; límites por IP + recurso (`D-006`)
✅ 2. Validación            → sólo 48 caracteres alfanuméricos; código o token inexistente devuelven 404
✅ 3. Negocio               → GET y solicitud de faltantes comparten la misma capacidad
✅ 4. Datos                 → token único, backfill reversible y oculto por defecto
✅ 5. Respuesta (HTTP)      → contrato público no expone el token; abuso devuelve 429 + Retry-After
✅ 6. Audit log             → no se registra cada lectura; se limitan y observan patrones (`D-006`)
✅ 7. Tests                 → 82 tests/226 assertions; token, contrato y rate limit acreditados en CI
✅ 8. Medición              → 6 queries con 20 ítems; `benchmarks/results/2026-10-29-r06-public-order.md`
```
**Estado:** ✅ cerrada en `f344770`; Actions run `40933450650` con `ci` y `postgres-concurrency` verdes.
**Hallazgos que resuelve:** H-001.

---

### R-07 · Auth transversal (login / desactivación / webhook Telegram)
```
✅ 1. Auth                  → 401 genérico; inactivos bloqueados; tokens revocados (`D-007`)
✅ 2. Validación            → identidad inexistente, password e inactivo no son distinguibles
✅ 3. Negocio               → Telegram falla cerrado sin secret y compara de forma segura
✅ 4. Datos                 → desactivación/rol, tokens y auditoría comparten transacción
✅ 5. Respuesta (HTTP)      → login inválido 401; secret inválido 401; config ausente 503
✅ 6. Audit log             → desactivación, reactivación y cambio de rol auditados sin secretos
✅ 7. Tests                 → 90 tests/256 assertions; auth, revocación, rollback y webhook acreditados
✅ 8. Medición              → n/a; operaciones acotadas por usuario
```
**Estado:** ✅ cerrada en `9bd77b7`; Actions run `40965649678` con `ci` y `postgres-concurrency` verdes.
**Hallazgos que resuelve:** H-002, H-003, H-021, H-022.

---

## 🧱 TAREAS TRANSVERSALES

> No son de un endpoint — son la base que hace posible cerrar las rebanadas de arriba sin reabrir todo después.

```
🔥 URGENTE, no-código:
✅ Eliminar RESET_ON_STARTUP del arranque y probar comando manual → H-028, H-037
□ Verificar FILESYSTEM_DISK=r2 en producción               → H-029 (staging ya acreditado)

Antes de tocar código de negocio (Fase 1 — red de seguridad):
✅ GitHub Actions: Pint → PHPStan → tests → composer audit      → H-031, `DO-CI`
✅ Larastan/PHPStan nivel 5 con baseline legacy                 → H-041
□ Branch protection en main                                     → `DO-CI`
✅ Tests de caracterización de los 6 endpoints de stock ANTES   → `QA-LEVELS` (`f114458` + `c44cafd`)
  de tocarlos — congelan el comportamiento actual para detectar
  regresiones durante R-01 a R-05
✅ Remediar H-042 en todos los componentes activos               → PHP/frontend/backend npm: ✅;
  gate de supply chain frontend verde (`npm audit` reportó 0       (`D-029` actualizado; `D-004` no
  vulnerabilidades el 2026-12-03; `whatsapp-bot/` fuera de gates)   reportó bajos en ese audit)
  (`whatsapp-bot/` es legado inactivo y queda fuera de gates/deploy)
✅ Handler global de excepciones + respuesta de error estándar   → H-018, H-024
□ Model::preventLazyLoading() en local                          → ✅ HECHO (esta sesión)
□ Debugbar en dev                                                → ✅ HECHO (esta sesión)
□ /benchmarks con script k6 + README                             → ✅ HECHO (esta sesión) —
                                                                     baseline guardado 2026-11-02; siguiente hot path: GET /orders

Constraints e índices (una migración, bajo riesgo, alto retorno):
✅ Índices en FKs sin cubrir (Postgres)                           → H-012, D-013
✅ activity_logs.pallet_id → FK real + preflight                  → H-013, D-013
✅ Guarda agregada mediante funciones/triggers                   → H-006, D-020

Docker/infra (mecánico, bajo riesgo):
✅ USER no-root en Dockerfile + user= en supervisord.conf         → H-030
✅ Sacar pallet-frontend/.env de git (git rm --cached) + gitignore → H-032
✅ .dockerignore: agregar *.md, tests/, storage/logs/*            → H-034
✅ HEALTHCHECK en Dockerfile                                       → H-036
✅ Pinear versiones de imágenes base a digest                      → H-035
✅ Sacar Composer de la imagen final (stage vendor separado)       → H-033
□ Decidir si nixpacks.toml sigue vigente o se borra                → H-038

Decisiones que necesitan entrada en DECISIONES.md antes de ejecutarse:
□ Soft delete vs. borrado físico en las tablas de movimiento       → H-009, `BE-DATA`
□ Estrategia de locking (lockForUpdate vs. optimista con versión)  → H-005, H-006b, H-007, `BE-TX`
✅ Code público de pedido: token opaco + límites por IP/recurso      → D-006, H-001, `SEC-ABUSE`

Más adelante (Fase 3+):
🟡 Migración de controladores a Form Request (fotos, pendientes, faltantes y attachPallet hechos; clientes integrado vía PR #18) → H-020
✅ Códigos HTTP: pasada de consistencia (422→409/403/401 según caso) → H-021,022,023,027 (D-025)
✅ PendingItemController::index con paginación y evidencia             → H-040, D-012
□ Infraestructura futura                                                → `DO-INFRA`, `DO-EDGE`, `DO-RELEASE`
□ Observabilidad y uptime                                               → `DO-OBS`
□ Backups + restauración probada                                       → `DO-DR`
□ README con evidencia de performance                                  → `BE-PERF`, `QA-PERF`
```

## 🧩 GAPS TEÓRICOS FUTUROS

No habilitan implementación hasta completar `BIBLIAS-GOBERNANZA.md §8`:

- `GAP-OFFLINE` — almacenamiento local y sincronización.
- `GAP-DESKTOP` — distribución y actualización Windows.
- `GAP-MOBILE` — clientes móviles y publicación.
- `GAP-TENANCY` — aislamiento SaaS multiempresa.
- `GAP-DEVICE` — identidad y revocación de dispositivos.

### GAP-RETENTION — Retención, archivado y eliminación de datos históricos

**Abierto:** 2026-10-31 · **Origen:** H-048, H-009, `DOMINIO.md` (preguntas abiertas) · **Bloquea:** cualquier borrado, anonimización o archivado de datos de negocio, incluido el modo destructivo de `pallet:archive` (D-028).

**Pregunta:** ¿qué datos históricos se pueden descartar o mover, después de qué hecho de negocio y con qué retención?
- Fotos de ticket (objeto y fila), `ocr_data` y `ocr_log`, tickets vacíos, pedidos finalizados.
- `activity_logs`: ¿se conservan siempre o por clase de evento?
- ¿"Archivar" significa mover a almacenamiento frío o exportar, o significa borrar?
- Hecho que inicia el plazo: hoy no existe una fecha de finalización, y `updated_at` no sirve. ¿Cómo afecta una reapertura?
- Obligaciones legales o comerciales sobre la evidencia documental, tratamiento de las copias de backup y quién autoriza una corrida.

**Riesgo:** borrar evidencia irrecuperable o el audit log, o hacerlo en base a un corte incorrecto. Si no se decide nada, el crecimiento queda sin límite (`DO-DR`).
**Impacto:** sin la respuesta, el modo destructivo no se implementa. El inventario de sólo lectura sirve para dimensionar la decisión.
**Salida esperada:** una decisión de dominio en `DOMINIO.md` con su D-XXX. Una vez aprobada, el rediseño debe cumplir los requisitos mínimos listados en D-028.

---

## 🤖 QUÉ SE AUTOMATIZA CON TOOLING (en vez de arreglar a mano)

| Tooling | Reemplaza arreglo manual de | Estado |
|---|---|---|
| **GitHub Actions** (lint+static+test+audit en cada push) | Revisión manual de "¿esto rompe algo?" en cada PR — atrapa regresiones automáticamente | ✅ Cuatro checks vigentes acreditados en `214eedc`, incluido `project-consistency`; no equivale a protección de `master` |
| **Larastan/PHPStan nivel 5 + baseline** | Errores de tipos y nulls sin bloquear por deuda legacy | ✅ implementado (H-041) |
| **Pint** | Estilo de código | ✅ ejecutado por CI en modo `--test` |
| **`composer audit` en CI** | Revisión manual de dependencias PHP vulnerables | ✅ composer audit + npm audit frontend activos; bot legado fuera de gates |
| **Migración de índices** (una sola migración con varios `->index()`) | Arreglar cada FK sin índice una por una | ✅ implementado, H-012 / D-013 |
| **`Model::preventLazyLoading()`** | Revisión manual de cada endpoint buscando N+1 — tira excepción sola en desarrollo | ✅ activo desde esta sesión |
| **Laravel Debugbar** | Contar queries a mano por endpoint | ✅ instalado desde esta sesión |
| **k6 (`benchmarks/`)** | "Me parece que está lento" sin número — da p50/p95/p99 reproducible | ✅ script armado, falta correrlo |
| **CHECK constraint en Postgres** | Repetir la validación "asignado ≤ pedido" en cada controlador nuevo que toque stock — la DB la garantiza una vez, para siempre | ✅ funciones/triggers agregados, H-006 / D-020 |
| **`unique(order_id, ean)`** | El check-then-insert manual de `OrderItemController::store` — Postgres rechaza el duplicado solo | ✅ implementado en R-04 (H-008) |
| **CI check simple** (`grep -r "getMessage()" en respuestas json`) | No previene el bug ya existente, pero evita que se reintroduzca una vez arreglado H-019 | 🔲 se puede armar como parte del pipeline de H-031 |

**Lo que NO se automatiza — necesita diseño humano:**
`lockForUpdate()` + transacciones en R-01 a R-04 (dónde exactamente poner el lock es una decisión de concurrencia, no mecánica) · el handler global de excepciones (H-018) · la decisión soft-delete vs. físico (H-009) · si el `code` público pasa a ser un token opaco (H-001) · los tests de negocio reales (H-039 — el scaffolding de factories sí se automatiza, el "qué probar" no).

---

## 🚫 DECIDIDO QUE NO

> Cosas que se evaluaron y se descartaron a propósito. Evita rediscutirlas cada sesión.

| Qué | Por qué no | Fecha |
|---|---|---|
| | | |
