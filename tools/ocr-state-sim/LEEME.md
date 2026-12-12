# Simulación del modelo de estados OCR propuesto

Artefacto de experimento del bloque `ocr-recovery-design` (2026-12-10,
v1.2 tras segunda revisión de Codex). Verifica la **lógica de diseño** de
la máquina de estados propuesta en
[docs/relevamientos/ocr-recuperacion-propuesta.md](../../docs/relevamientos/ocr-recuperacion-propuesta.md)
(secciones 3, 5, 6, 7 y 8): no es código del producto ni un gate de CI.

## Qué es y qué no es

Es un **modelo determinista**: los escenarios corren en secuencia sobre
un estado en memoria y los `UPDATE` condicionales se modelan como
operaciones atómicas. El job se ejecuta en **pasos explícitos**
(`claim` → `provider` → `writeTerminal`, más `releaseForRetry`,
`markJobFailed`, `legacyRun` y `sweep`) para poder intercalar
ejecuciones: executor viejo todavía vivo durante una recuperación stale,
escrituras tardías, dispatch perdido y filas legadas.

**No prueba:**

- Locks ni atomicidad real de PostgreSQL (los `UPDATE ... WHERE` se
  asumen atómicos; la verificación real queda para
  `tests/Integration/Postgres`).
- Concurrencia real: no hay threads ni intercalación no determinista.
- Exactly-once en el proveedor: el modelo **cuenta** llamadas y puede
  mostrar duplicación acotada (p.ej. recuperar un `ejecutando` stale con
  ejecutor vivo ⇒ 2 llamadas), que es el costo documentado del diseño.

## Qué modela

- `trigger(photoId)` — el `UPDATE` condicional del trigger-ocr con el
  **predicado unificado de elegibilidad**: `ocr_processed_at IS NULL` y
  (`ocr_status` NULL/`pendiente`/`fallido`). Devuelve la respuesta HTTP
  propuesta (`200` nuevo / `200` idempotente / `409` / `404`).
- **Estado efectivo único**: `processed_at` informado ⇒ `completado`
  siempre; si no, `ocr_status ?? 'pendiente'`. Cubre filas legadas y la
  ventana de mezcla sin backfill.
- `claim(job)` — `encolado`→`ejecutando` sólo si `attempt_id` vigente,
  estado `encolado` y `processed_at IS NULL`.
- `provider(job, result)` — cuenta cada llamada (costo real aunque la
  escritura luego se descarte).
- `writeTerminal(job, outcome)` — escritura terminal guardada: exige
  `attempt_id` vigente, `ejecutando` **y** `ocr_processed_at IS NULL`
  (regla terminal de sólo lectura: una vez informado `processed_at` por
  cualquier código, el modelo nuevo no puede sacar la fila de
  `completado`; `fallido` limpia `processed_at`).
- `releaseForRetry` / `markJobFailed` — reintento de cola (mismo
  `attempt_id`) y `failed()` → `fallido`; ambos también exigen
  `processed_at IS NULL`.
- `legacyRun(photoId, result)` — payload sin `attemptId`: sólo escribe
  si `ocr_status IS NULL` (fila virgen para el modelo nuevo).
- `sweep()` — barrido `ocr:recover-stale`: `encolado` stale → re-dispatch
  del **mismo** `attempt_id`; `ejecutando` stale → **`attempt_id` nuevo**
  (nueva generación de ejecución); `recovery_count >= MAX_RECOVERIES` →
  `fallido`/`recovery_exhausted`. Umbral `T_STALE=300`, `MAX_RECOVERIES=3`
  (valores del modelo, decisión pendiente en la propuesta).

## Ejecución

```sh
node tools/ocr-state-sim/sim.mjs
```

Exit 0 si los 54 checks pasan. Sin dependencias, sin red, sin PHP, sin
base de datos y sin datos reales: todo el estado es ficticio en memoria.

## Escenarios cubiertos

- **S1–S2** H-055: doble trigger y dispatch duplicado → un intento, un
  claim, una llamada al proveedor.
- **S3–S5** elegibilidad unificada / regresión histórica: completada →
  `409`, ambigua → `409` sin inferencia, virgen → ciclo completo.
- **S6–S7** jobs legados: escritura sólo en fila virgen; tardía sobre
  fila reclamada → descartada.
- **S8–S10, S15** fallos: proveedor `null` → `fallido`; zombie y
  `queue:retry` superados → no-op; excepción → retry mismo attempt
  (`tries=2`); `failed()` → `job_exhausted`; escritura zombie
  post-completado descartada.
- **S11–S14, S17** recuperación stale: dispatch perdido → mismo
  `attempt_id`; `ejecutando` stale con ejecutor vivo → `attempt_id`
  nuevo y escritura vieja descartada; ejecutor que termina antes →
  sweep no-op; presupuesto durable → `recovery_exhausted` y reset por
  re-disparo manual; filas `ocr_status NULL` ignoradas.
- **S16** ventana de mezcla: `processed_at` escrito por código viejo
  antes del claim → claim rechazado, proveedor no llamado, `409`.
- **S18** regresión terminal (revisión v1.2): `processed_at` escrito por
  worker viejo **después** del claim y antes de la escritura terminal →
  `writeTerminal` (éxito y fallo), `releaseForRetry` y `markJobFailed`
  descartados; `processed_at`/`ocr_data` viejos intactos, efectivo
  `completado` permanente, trigger `409`, barrido no toca la fila.
