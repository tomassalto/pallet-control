// Simulación determinista del modelo de estados OCR propuesto (datos ficticios).
//
// QUÉ ES: un modelo ejecutable de la LÓGICA de diseño — elegibilidad del
// trigger, claim por attempt_id, escritura terminal guardada, ruta legada,
// barrido de stale y presupuesto de recuperación — con pasos explícitos
// claim → proveedor → escritura para poder intercalar escenarios
// (executor viejo todavía vivo, escrituras tardías, enqueue perdido).
//
// QUÉ NO ES / QUÉ NO PRUEBA:
// - No prueba locks ni atomicidad de PostgreSQL: los UPDATE condicionales
//   se modelan como operaciones atómicas sobre objetos en memoria.
// - No prueba concurrencia real: los escenarios corren en secuencia
//   determinista; la serialización efectiva depende del SQL propuesto.
// - No prueba exactly-once en el proveedor: el modelo cuenta llamadas y
//   puede mostrar duplicación acotada (p.ej. recuperación de un
//   `ejecutando` stale con ejecutor viejo vivo ⇒ 2 llamadas), que es el
//   costo documentado del diseño.
// - No es código del producto ni un gate de CI. Ver LEEME.md.
//
// Uso: node tools/ocr-state-sim/sim.mjs → exit 0 si todos los checks pasan.

const photos = new Map();
const providerCalls = [];
const queue = []; // jobs realmente encolados (un dispatch puede "perderse")
let now = 0;
const tick = () => ++now;
let seq = 0;
const newAttempt = () => 'att-' + (++seq);

const T_STALE = 300;        // umbral de stale del modelo (segundos)
const MAX_RECOVERIES = 3;   // recuperaciones automáticas por intento manual

function makePhoto(id, init = {}) {
  photos.set(id, {
    id,
    status: init.status ?? null,         // columna ocr_status: null|pendiente|encolado|ejecutando|completado|fallido
    attempt_id: init.attempt_id ?? null, // uuid del intento vigente
    recovery_count: init.recovery_count ?? 0,
    processed_at: init.processed_at ?? null,
    ocr_data: init.ocr_data ?? null,
    ocr_error: init.ocr_error ?? null,
    updated_at: init.updated_at ?? 0,
  });
}

// Estado efectivo único (propuesta §4/§5): processed_at informado implica
// `completado` tanto en filas legadas como en la ventana de mezcla, porque
// el código viejo sólo lo escribe al finalizar y el nuevo sólo en la
// transición a completado.
function effectiveStatus(p) {
  if (p.processed_at !== null) return 'completado';
  return p.status ?? 'pendiente';
}

// Elegibilidad del UPDATE condicional del trigger (§5):
//   ocr_processed_at IS NULL
//   AND (ocr_status IS NULL OR ocr_status IN ('pendiente','fallido'))
// Unifica filas nuevas y legadas sin backfill ni inferencias.
function isEligible(p) {
  return p.processed_at === null &&
    (p.status === null || p.status === 'pendiente' || p.status === 'fallido');
}

const age = (photoId, seconds) => { photos.get(photoId).updated_at = now - seconds; };

// ── trigger-ocr propuesto ──────────────────────────────────────────────
// Devuelve {http, job?}; el dispatch es un paso separado (enqueue).
function trigger(photoId) {
  const p = photos.get(photoId);
  if (!p) return { http: 404, job: null };
  if (!isEligible(p)) {
    const eff = effectiveStatus(p);
    return { http: eff === 'completado' ? 409 : 200, idempotent: eff !== 'completado', job: null, eff };
  }
  const attemptId = newAttempt();
  p.status = 'encolado';
  p.attempt_id = attemptId;
  p.recovery_count = 0;   // intento manual nuevo: presupuesto de recuperación se reinicia
  p.ocr_error = null;
  p.updated_at = tick();
  return { http: 200, attemptId, job: { photoId, attemptId, legacy: false }, eff: 'encolado' };
}

const enqueue = (job) => queue.push(job);

// ── job propuesto, por pasos ───────────────────────────────────────────
// claim: UPDATE ... SET ejecutando WHERE attempt_id=? AND status='encolado'
//        AND processed_at IS NULL  → sólo un ejecutor por intento.
function claim(job) {
  const p = photos.get(job.photoId);
  const ok = !!p && !job.legacy &&
    p.status === 'encolado' && p.attempt_id === job.attemptId && p.processed_at === null;
  if (ok) { p.status = 'ejecutando'; p.updated_at = tick(); }
  return ok;
}

// Llamada al proveedor ficticio: cuenta costo real aunque la escritura
// luego se descarte (un executor viejo sí llamó al proveedor).
function provider(job, result) {
  providerCalls.push({ photoId: job.photoId, attempt: job.attemptId ?? 'legacy', result });
  return result;
}

// Escritura terminal guardada (dentro del lock de writePhotoWhileOrderOpen):
// exige attempt vigente + status ejecutando + processed_at IS NULL.
// Regla terminal de sólo lectura: una vez que CUALQUIER código informó
// processed_at (worker viejo incluido), el modelo nuevo no puede sacar
// la fila de `completado` efectivo — ni con 'completed' ni con 'failed'.
// El primer resultado terminal gana; el intento nuevo se descarta entero.
function writeTerminal(job, outcome, errorCode = null, eans = []) {
  const p = photos.get(job.photoId);
  const vigente = !!p && p.attempt_id === job.attemptId &&
    p.status === 'ejecutando' && p.processed_at === null;
  if (!vigente) return false;
  if (outcome === 'completed') {
    p.status = 'completado';
    p.processed_at = 'ts';
    p.ocr_data = { eans };
    p.ocr_error = null;
  } else {
    p.status = 'fallido';
    p.ocr_error = errorCode;
    p.processed_at = null;  // invariante: processed_at sólo en completado
    p.ocr_data = null;
  }
  p.updated_at = tick();
  return true;
}

// Excepción del worker con reintentos disponibles: vuelve a encolado con
// el MISMO attempt_id (reintento de cola, no recuperación). Si processed_at
// ya fue informado por otro escritor, no libera: la fila es terminal.
function releaseForRetry(job) {
  const p = photos.get(job.photoId);
  if (p && p.attempt_id === job.attemptId && p.status === 'ejecutando' &&
      p.processed_at === null) {
    p.status = 'encolado';
    p.updated_at = tick();
  }
}

// failed() del job (intentos agotados): fallido si el attempt sigue
// vigente y la fila no es terminal (processed_at IS NULL).
function markJobFailed(job) {
  const p = photos.get(job.photoId);
  if (p && p.attempt_id === job.attemptId && p.processed_at === null &&
      (p.status === 'encolado' || p.status === 'ejecutando')) {
    p.status = 'fallido';
    p.ocr_error = 'job_exhausted';
    p.processed_at = null;
    p.updated_at = tick();
  }
}

// Ruta legada (payload sin attemptId, encolado antes del cambio):
// sólo puede escribir si la fila sigue virgen para el modelo nuevo
// (ocr_status NULL y processed_at NULL). Nunca toca estados nuevos.
// El código viejo persistía processed_at aunque el proveedor fallara
// (H-054): result='null' lo reproduce.
function legacyRun(photoId, result) {
  const p = photos.get(photoId);
  providerCalls.push({ photoId, attempt: 'legacy', result });
  if (!p || p.status !== null || p.processed_at !== null) {
    return { wrote: false };
  }
  p.processed_at = 'ts';
  p.ocr_data = result === 'null' ? null : { eans: result === 'ok-eans' ? [{ ean: '7792798003716' }] : [] };
  p.updated_at = tick();
  return { wrote: true };
}

// ── barrido de stale propuesto (ocr:recover-stale) ─────────────────────
// Reglas (§6 de la propuesta):
//  - encolado stale  → re-dispatch del MISMO attempt_id (no hubo claim,
//    no puede haber ejecutor vivo); UPDATE refresca updated_at y suma
//    recovery_count.
//  - ejecutando stale → NUEVA generación de attempt_id: el ejecutor
//    anterior, si sigue vivo, queda invalidado por la guarda de intento.
//  - recovery_count >= MAX_RECOVERIES → fallido 'recovery_exhausted'.
// Supone runner único (lock del comando); la atomicidad real es SQL.
function sweep() {
  const actions = [];
  for (const p of photos.values()) {
    if (p.processed_at !== null) continue;                    // terminal efectivo
    if (p.status !== 'encolado' && p.status !== 'ejecutando') continue;
    if (now - p.updated_at <= T_STALE) continue;
    if (p.recovery_count >= MAX_RECOVERIES) {
      p.status = 'fallido';
      p.ocr_error = 'recovery_exhausted';
      p.updated_at = tick();
      actions.push({ photo: p.id, action: 'exhausted' });
      continue;
    }
    p.recovery_count++;
    if (p.status === 'encolado') {
      p.updated_at = tick();
      actions.push({ photo: p.id, action: 'redispatch', attemptId: p.attempt_id });
    } else {
      const prev = p.attempt_id;
      p.attempt_id = newAttempt();
      p.status = 'encolado';
      p.updated_at = tick();
      actions.push({ photo: p.id, action: 'regenerate', from: prev, attemptId: p.attempt_id });
    }
  }
  return actions;
}

// ── Escenarios ─────────────────────────────────────────────────────────
const results = [];
const check = (name, cond, detail = '') => results.push({ name, pass: !!cond, detail: String(detail) });
const eff = (id) => effectiveStatus(photos.get(id));
const callsFor = (id) => providerCalls.filter(c => c.photoId === id).length;

// S1: doble trigger → un solo attempt; segundo 200 idempotente sin job
makePhoto(1);
const t1 = trigger(1);
const t2 = trigger(1);
check('S1a primer trigger acepta', t1.http === 200 && t1.job !== null);
check('S1b segundo trigger idempotente sin job', t2.http === 200 && t2.job === null && t2.idempotent === true);
check('S1c un solo attempt_id', photos.get(1).attempt_id === t1.attemptId);

// S2: dispatch duplicado del mismo attempt → claim único, proveedor 1 vez
enqueue(t1.job);
enqueue({ photoId: 1, attemptId: t1.attemptId, legacy: false }); // reintento manual de la misma fila jobs
const c1 = claim(queue[0]);
provider(queue[0], 'ok-eans');
const w1 = writeTerminal(queue[0], 'completed', null, [{ ean: '7792798003716' }]);
const cDup = claim(queue[1]); // segunda entrega: ya no está encolado
check('S2a primer claim ok', c1 === true);
check('S2b claim duplicado rechazado', cDup === false);
check('S2c proveedor llamado UNA vez', callsFor(1) === 1, `calls=${callsFor(1)}`);
check('S2d completado con datos', w1 === true && eff(1) === 'completado' && photos.get(1).ocr_data.eans.length === 1);

// S3: fila histórica completada (processed_at, ocr_status NULL) → 409
//     Regresión: el UPDATE viejo aceptaba NULL incondicionalmente.
makePhoto(10, { processed_at: 'ts-legado', ocr_data: { eans: [{ ean: '1' }] } });
const t10 = trigger(10);
check('S3 historico completado → 409', t10.http === 409 && t10.job === null, `http=${t10.http}`);

// S4: fila histórica ambigua (processed_at + ocr_data null, fallo-en-
//     proveedor indistinguible de 0 EANs) → también 409: no se infiere.
makePhoto(11, { processed_at: 'ts-legado', ocr_data: null });
const t11 = trigger(11);
check('S4 historico ambiguo → 409 (sin inferencia de fallo)', t11.http === 409 && eff(11) === 'completado', `http=${t11.http} eff=${eff(11)}`);

// S5: fila histórica virgen (todo NULL) → elegible → ciclo completo
makePhoto(12);
const t12 = trigger(12);
check('S5 historico virgen → 200 encolado', t12.http === 200 && photos.get(12).status === 'encolado');
enqueue(t12.job);
claim(queue.at(-1));
provider(queue.at(-1), 'ok-eans');
writeTerminal(queue.at(-1), 'completed', null, [{ ean: '2' }]);
check('S5 ciclo completa a completado', eff(12) === 'completado');

// S6: job legado (sin attemptId) sobre fila virgen → escribe como hoy;
//     trigger posterior → 409
makePhoto(13);
const l13 = legacyRun(13, 'ok-eans');
check('S6a job legado escribe en fila virgen', l13.wrote === true && eff(13) === 'completado');
const t13 = trigger(13);
check('S6b trigger posterior → 409', t13.http === 409);

// S7: trigger nuevo reclama la fila; escritura tardía de job legado → no-op.
//     La llamada al proveedor legado igual costó (duplicación acotada).
makePhoto(14);
const t14 = trigger(14);
enqueue(t14.job);
const c14 = claim(queue.at(-1));
const l14 = legacyRun(14, 'null'); // worker viejo termina tarde: H-054 escribiría processed_at
check('S7a claim del intento nuevo ok', c14 === true);
check('S7b escritura legada tardía descartada', l14.wrote === false);
provider(queue.at(-1), 'ok-eans');
writeTerminal(queue.at(-1), 'completed', null, [{ ean: '3' }]);
check('S7c intento nuevo completa', eff(14) === 'completado' && photos.get(14).ocr_data.eans.length === 1);
check('S7d proveedor llamado 2 veces (legado+nuevo, costo documentado)', callsFor(14) === 2, `calls=${callsFor(14)}`);

// S8: proveedor null → fallido recuperable → re-disparo con attempt nuevo;
//     zombie del attempt viejo no puede ni reclamar ni escribir
makePhoto(20);
const t20a = trigger(20);
enqueue(t20a.job);
claim(queue.at(-1));
provider(queue.at(-1), 'null');
writeTerminal(queue.at(-1), 'failed', 'provider_unavailable');
check('S8a provider null → fallido', eff(20) === 'fallido' && photos.get(20).ocr_error === 'provider_unavailable' && photos.get(20).processed_at === null);
const t20b = trigger(20);
check('S8b fallido → re-disparable con attempt nuevo', t20b.http === 200 && t20b.attemptId !== t20a.attemptId);
const zombie20 = { photoId: 20, attemptId: t20a.attemptId, legacy: false };
check('S8c zombie no puede reclamar', claim(zombie20) === false);
check('S8d zombie no puede escribir', writeTerminal(zombie20, 'completed', null, [{ ean: 'x' }]) === false);
check('S8e proveedor no llamado por zombie', callsFor(20) === 1, `calls=${callsFor(20)}`);

// S9: excepción → release a encolado (mismo attempt) → retry completa;
//     segundo foto agota tries → failed() → fallido 'job_exhausted'
makePhoto(21);
const t21 = trigger(21);
enqueue(t21.job);
claim(queue.at(-1));
provider(queue.at(-1), 'exception');
releaseForRetry(queue.at(-1));
check('S9a excepción libera a encolado mismo attempt', photos.get(21).status === 'encolado' && photos.get(21).attempt_id === t21.attemptId);
claim(queue.at(-1)); // reintento del worker: mismo job, mismo attempt
provider(queue.at(-1), 'ok-eans');
writeTerminal(queue.at(-1), 'completed', null, [{ ean: '4' }]);
check('S9b retry mismo attempt completa', eff(21) === 'completado');
check('S9c proveedor llamado 2 veces (= tries=2 vigente)', callsFor(21) === 2, `calls=${callsFor(21)}`);

makePhoto(22);
const t22 = trigger(22);
enqueue(t22.job);
claim(queue.at(-1)); provider(queue.at(-1), 'exception'); releaseForRetry(queue.at(-1));
claim(queue.at(-1)); provider(queue.at(-1), 'exception'); releaseForRetry(queue.at(-1));
markJobFailed(t22.job); // tries agotados → failed()
check('S9d tries agotados → fallido job_exhausted', eff(22) === 'fallido' && photos.get(22).ocr_error === 'job_exhausted');

// S10: queue:retry manual de un attempt superado → no-op total
const zr = { photoId: 22, attemptId: t22.attemptId, legacy: false };
check('S10a queue:retry viejo no reclama', claim(zr) === false);
check('S10b queue:retry viejo no escribe', writeTerminal(zr, 'completed', null, [{ ean: 'y' }]) === false);

// S11: dispatch perdido post-commit → fila encolada stale → barrido
//      re-despacha el MISMO attempt; el job recuperado completa
makePhoto(23);
const t23 = trigger(23);
// enqueue() omitido a propósito: equivale a fallar afterCommit/dispatch
age(23, 400);
const sw11 = sweep();
check('S11a barrido detecta encolado stale', sw11.some(a => a.photo === 23 && a.action === 'redispatch'), JSON.stringify(sw11));
check('S11b mismo attempt_id (no hubo ejecutor)', photos.get(23).attempt_id === t23.attemptId);
check('S11c recovery_count = 1', photos.get(23).recovery_count === 1);
enqueue({ photoId: 23, attemptId: photos.get(23).attempt_id, legacy: false });
claim(queue.at(-1)); provider(queue.at(-1), 'ok-eans'); writeTerminal(queue.at(-1), 'completed', null, [{ ean: '5' }]);
check('S11d intento recuperado completa', eff(23) === 'completado');

// S12: ejecutando stale con ejecutor VIEJO TODAVÍA VIVO → el barrido
//      regenera attempt_id; la escritura tardía del viejo se descarta;
//      el nuevo ejecutor completa. Coste: 2 llamadas al proveedor.
makePhoto(24);
const t24 = trigger(24);
const jobA = { photoId: 24, attemptId: t24.attemptId, legacy: false };
enqueue(jobA);
claim(jobA);                    // ejecutando, proveedor "lento"
provider(jobA, 'ok-eans');      // A ya llamó al proveedor; resultado pendiente
age(24, 400);                   // supera T_STALE sin escritura terminal
const sw12 = sweep();
check('S12a barrido regenera attempt', sw12.some(a => a.photo === 24 && a.action === 'regenerate'), JSON.stringify(sw12));
check('S12b attempt nuevo != viejo', photos.get(24).attempt_id !== t24.attemptId && photos.get(24).status === 'encolado');
const jobB = { photoId: 24, attemptId: photos.get(24).attempt_id, legacy: false };
enqueue(jobB);
const wA = writeTerminal(jobA, 'completed', null, [{ ean: 'viejo' }]); // A termina tarde
check('S12c escritura tardía del ejecutor viejo descartada', wA === false);
claim(jobB);
provider(jobB, 'ok-eans');
writeTerminal(jobB, 'completed', null, [{ ean: 'nuevo' }]);
check('S12d nuevo intento completa', eff(24) === 'completado' && photos.get(24).ocr_data.eans[0].ean === 'nuevo');
check('S12e proveedor llamado 2 veces (coste acotado documentado)', callsFor(24) === 2, `calls=${callsFor(24)}`);

// S13: ejecutor viejo termina ANTES del barrido → completado → sweep no-op
makePhoto(25);
const t25 = trigger(25);
const job25 = { photoId: 25, attemptId: t25.attemptId, legacy: false };
claim(job25); provider(job25, 'ok-eans'); writeTerminal(job25, 'completed', null, [{ ean: '6' }]);
age(25, 400);
const sw13 = sweep();
check('S13a barrido ignora completado', !sw13.some(a => a.photo === 25), JSON.stringify(sw13));
const t25b = trigger(25);
check('S13b completado → 409', t25b.http === 409);

// S14: presupuesto durable de recuperación → agotado → fallido;
//      re-disparo manual reinicia el contador
makePhoto(26);
trigger(26); // nunca se despacha
for (let i = 0; i < 4; i++) { age(26, 400); sweep(); }
check('S14a recuperaciones agotadas → fallido recovery_exhausted', eff(26) === 'fallido' && photos.get(26).ocr_error === 'recovery_exhausted', `eff=${eff(26)} err=${photos.get(26).ocr_error}`);
check('S14b exactamente MAX_RECOVERIES recuperaciones', photos.get(26).recovery_count === MAX_RECOVERIES, `count=${photos.get(26).recovery_count}`);
const t26b = trigger(26);
check('S14c re-disparo manual aceptado y contador reiniciado', t26b.http === 200 && photos.get(26).recovery_count === 0);

// S15: escritura tardía post-completado — el attempt A queda fallido, el
//      usuario reintenta (attempt B) y completa; un zombie de A que llega
//      después no puede escribir.
makePhoto(27);
const t27a = trigger(27);
const j27a = { photoId: 27, attemptId: t27a.attemptId, legacy: false };
claim(j27a); provider(j27a, 'null'); writeTerminal(j27a, 'failed', 'provider_unavailable');
const t27b = trigger(27);
const j27b = { photoId: 27, attemptId: t27b.attemptId, legacy: false };
claim(j27b); provider(j27b, 'ok-eans'); writeTerminal(j27b, 'completed', null, [{ ean: '7' }]);
const w27z = writeTerminal(j27a, 'completed', null, [{ ean: 'zombie' }]); // queue:retry resucitado
check('S15a escritura zombie post-completado descartada', w27z === false && photos.get(27).ocr_data.eans[0].ean === '7');

// S16: ventana de mezcla — worker viejo escribe processed_at antes del
//      claim del intento nuevo → claim rechazado, proveedor NO llamado,
//      estado efectivo completado → trigger posterior 409
makePhoto(28);
const t28 = trigger(28);
const j28 = { photoId: 28, attemptId: t28.attemptId, legacy: false };
photos.get(28).processed_at = 'ts-viejo';   // escritura del worker viejo
photos.get(28).ocr_data = { eans: [] };
check('S16a claim rechazado si processed_at ya informado', claim(j28) === false);
check('S16b proveedor no llamado', callsFor(28) === 0, `calls=${callsFor(28)}`);
check('S16c efectivo completado → 409', eff(28) === 'completado' && trigger(28).http === 409);

// S17: el barrido no toca filas legadas (ocr_status NULL)
makePhoto(29); // virgen, jamás disparada ni enrolada
const sw17 = sweep();
check('S17 barrido ignora filas sin estado nuevo', !sw17.some(a => a.photo === 29) && photos.get(29).status === null);

// S18: REGRESIÓN Codex — intercalación exacta:
//   1) trigger + claim del job NUEVO (attempt vigente, ejecutando)
//   2) worker VIEJO escribe processed_at + ocr_data (escritura sin guardas)
//   3) writeTerminal del job nuevo (fallo) → debe ser DESCARTADO:
//      processed_at informado es terminal de sólo lectura para el modelo
//      nuevo; el primer resultado terminal gana y el intento nuevo se
//      descarta entero (ni 'completed' ni 'failed' pueden sacarlo de
//      completado efectivo, ni releaseForRetry ni markJobFailed).
makePhoto(30);
const t30 = trigger(30);
const j30 = { photoId: 30, attemptId: t30.attemptId, legacy: false };
enqueue(j30);
claim(j30);                                   // ejecutando, intento nuevo vigente
provider(j30, 'null');                        // proveedor del intento nuevo falló
photos.get(30).processed_at = 'ts-viejo';     // 2) worker viejo escribe terminal
photos.get(30).ocr_data = { eans: [{ ean: 'viejo' }] };
check('S18a efectivo completado por processed_at viejo', eff(30) === 'completado');
check('S18b writeTerminal(fallido) descartado: processed_at y datos viejos intactos',
  writeTerminal(j30, 'failed', 'provider_unavailable') === false &&
  photos.get(30).processed_at === 'ts-viejo' && eff(30) === 'completado');
check('S18c writeTerminal(completado) también descartado',
  writeTerminal(j30, 'completed', null, [{ ean: 'nuevo' }]) === false &&
  photos.get(30).ocr_data.eans[0].ean === 'viejo');
markJobFailed(j30);                           // intento agotado sobre fila terminal
check('S18d markJobFailed no saca de completado', eff(30) === 'completado' && photos.get(30).processed_at === 'ts-viejo');
check('S18e trigger posterior → 409', trigger(30).http === 409);
check('S18f barrido no toca la fila terminal', !sweep().some(a => a.photo === 30));

// S18g: misma regla en la ruta de excepción — releaseForRetry no-op si
//       processed_at fue informado mid-flight.
makePhoto(31);
const t31 = trigger(31);
const j31 = { photoId: 31, attemptId: t31.attemptId, legacy: false };
claim(j31); provider(j31, 'exception');
photos.get(31).processed_at = 'ts-viejo2';    // worker viejo escribe antes del release
releaseForRetry(j31);
check('S18g releaseForRetry no-op con processed_at informado',
  photos.get(31).status === 'ejecutando' && eff(31) === 'completado');

const pass = results.filter(r => r.pass).length;
console.log(JSON.stringify(results, null, 1));
console.log(`\n${pass}/${results.length} checks OK`);
process.exit(pass === results.length ? 0 : 1);
