/**
 * usePhotoOcr — Estado y flujo de escaneo OCR de una foto de ticket.
 *
 * Encapsula el estado del modal, el polling y el cleanup,
 * eliminando duplicación entre TicketCard y AddTicketModal.
 *
 * Contrato del modelo nuevo (D-036 / H-054/H-055):
 *  - Estado efectivo único: ocr_processed_at informado implica
 *    'completado' siempre (también legado); sin timestamp manda el
 *    ocr_status recibido o 'pendiente'. Nunca se infiere procesamiento
 *    desde ocr_log.
 *  - El POST trigger-ocr responde 200 tanto para intento nuevo como
 *    para intento ya en curso (already_queued): en ambos casos se
 *    sigue sondeando, sin error ni reintento automático.
 *  - 'fallido' es terminal recuperable: se muestra el fallo y se
 *    permite un reintento manual que vuelve a la confirmación con la
 *    advertencia de costo. Agotar el sondeo local (5 min / 5 errores)
 *    no declara fallo en el servidor ni crea otro intento.
 *  - resumeScan retoma el seguimiento de una foto ya en curso
 *    (encolado/ejecutando) sólo con GET ocr-status: no crea intención
 *    nueva, no muestra la confirmación de consumo y sirve para
 *    continuar tras cerrar el modal, recargar o agotar el sondeo.
 *  - Las consultas pueden solaparse: cada GET lleva un correlativo
 *    local y sólo se aplica la respuesta más nueva ya vista; al
 *    terminar (completado, fallido, 5 min, 5 errores) o al cerrar,
 *    desmontar o reemplazar la sesión se invalidan las respuestas
 *    pendientes. La antigüedad no se deduce comparando UUIDs.
 *  - 503 (control de activación cerrado), 409 (completado/pedido
 *    done), 404 y 429 se muestran como errores recuperables del
 *    modal; 401/403 los maneja la autoridad de sesión del cliente.
 *  - D-031: con orderDone ninguna intención manual escribe — la
 *    confirmación no emite POST aunque se invoque con el modal ya
 *    abierto cuando el pedido pasa a done; resumeScan sigue siendo
 *    sólo GET y permanece disponible.
 *
 * @param {object}        options
 * @param {string|number} options.orderId
 * @param {string|number} options.ticketId
 * @param {boolean}       [options.orderDone] — pedido finalizado:
 *   bloquea confirmScan/retryScan (sólo lectura permitida)
 * @param {function}      [options.onDone] — callback(photoId, statusData)
 *   cuando el intento llega a un estado terminal (completado o fallido)
 *
 * @returns {{ scanState, openScan, confirmScan, retryScan, resumeScan, closeScan }}
 *   scanState: null | {
 *     photoId, step: 'confirm'|'scanning', log, done, eansCount,
 *     status, attemptId, error, canRetry
 *   }
 */

import { useEffect, useRef, useState } from "react";
import { apiGet, apiPost } from "../api/client";

export const OCR_MAX_MS = 5 * 60 * 1000;
export const OCR_MAX_ERRORS = 5;
export const OCR_POLL_MS = 2000;

/**
 * Estado efectivo único de una foto (misma regla que el modelo
 * OrderTicketPhoto del backend): ocr_processed_at informado ⇒
 * 'completado'; si no, el ocr_status recibido o 'pendiente'.
 * Nunca se infiere procesamiento desde ocr_log.
 */
export function effectiveOcrStatus(photo) {
  if (photo?.ocr_processed_at) return "completado";
  const status = photo?.ocr_status;
  return typeof status === "string" && status !== "" ? status : "pendiente";
}

/**
 * Mensaje recuperable para un ocr_error saneado del backend. Los
 * códigos son los definidos por TicketOcrService/OcrRecoveryService;
 * nunca se muestra el mensaje crudo del proveedor.
 */
function ocrErrorMessage(code) {
  switch (code) {
    case "image_missing":
      return "La imagen no está disponible en el servidor.";
    case "provider_not_configured":
      return "El proveedor OCR no está configurado en este entorno.";
    case "provider_unavailable":
      return "El proveedor OCR no respondió. Podés reintentar.";
    case "recovery_exhausted":
      return "Se agotaron las recuperaciones automáticas del escaneo.";
    case "job_exhausted":
      return "El trabajo de escaneo falló definitivamente.";
    default:
      return "El escaneo falló. Podés reintentar.";
  }
}

const EMPTY_SCAN = (photoId) => ({
  photoId,
  step:      "confirm",
  log:       "",
  done:      false,
  eansCount: null,
  status:    null,
  attemptId: null,
  error:     null,
  canRetry:  false,
});

export function usePhotoOcr({ orderId, ticketId, orderDone = false, onDone }) {
  const [scanState, setScanState] = useState(null);
  const pollRef     = useRef(null);
  // D-031: pedido finalizado — ninguna intención manual puede
  // escribir. Se refleja en un ref para que la guarda de confirmScan
  // también cubra el caso de confirmar con el modal ya abierto
  // cuando el pedido pasa a done.
  const orderDoneRef = useRef(orderDone);
  // Sesión del seguimiento: se incrementa en openScan/resumeScan/
  // closeScan/unmount para que respuestas tardías de una foto o
  // sesión anterior se descarten en lugar de contaminar el estado
  // vigente.
  const sessionRef  = useRef(0);
  // Guarda del POST trigger-ocr: el id de sesión que está posteando.
  // Evita el doble envío incluso antes del siguiente render.
  const postingRef  = useRef(null);
  const onDoneRef   = useRef(onDone);

  useEffect(() => {
    onDoneRef.current = onDone;
  });

  useEffect(() => {
    orderDoneRef.current = orderDone;
  }, [orderDone]);

  // Cleanup del intervalo y de la sesión al desmontar: cerrar el
  // seguimiento local nunca cancela el job del servidor.
  useEffect(
    () => () => {
      sessionRef.current += 1;
      clearInterval(pollRef.current);
    },
    [],
  );

  function openScan(photoId) {
    sessionRef.current += 1;
    clearInterval(pollRef.current);
    setScanState(EMPTY_SCAN(photoId));
  }

  // Vuelve a la confirmación (con la advertencia de costo) tras un
  // fallo recuperable reportado por el servidor.
  function retryScan() {
    if (!scanState) return;
    openScan(scanState.photoId);
  }

  function closeScan() {
    sessionRef.current += 1;
    clearInterval(pollRef.current);
    setScanState(null);
  }

  // Retoma el seguimiento de una foto ya en curso (encolado o
  // ejecutando) o de cualquier estado no terminal: abre el modal
  // directo en "scanning" y sondea sólo con GET ocr-status. No crea
  // intención nueva ni muestra la confirmación de consumo.
  function resumeScan(photoId) {
    const session = sessionRef.current + 1;
    sessionRef.current = session;
    clearInterval(pollRef.current);
    setScanState({
      ...EMPTY_SCAN(photoId),
      step: "scanning",
      log:  "Consultando el estado del escaneo…",
    });
    startPolling(photoId, session);
  }

  function patchScan(photoId, patch) {
    setScanState((prev) =>
      prev && prev.photoId === photoId ? { ...prev, ...patch } : prev,
    );
  }

  function startPolling(photoId, session, initial = {}) {
    clearInterval(pollRef.current);
    // Límites del sondeo (D-024): 5 minutos totales o 5 errores
    // consecutivos de consulta. Agotarlos no declara fallo en el
    // servidor ni crea otro intento.
    const startedAt = Date.now();
    const url = `/orders/${orderId}/tickets/${ticketId}/photos/${photoId}/ocr-status`;
    let consecutiveErrors = 0;
    let attemptId = initial.attemptId ?? null;
    // Correlativo local de las consultas emitidas y mayor correlativo
    // ya aplicado: una respuesta sólo se aplica si es más nueva que
    // la última aplicada, así una consulta solapada que responde
    // tarde no hace retroceder la generación vigente. La antigüedad
    // no se deduce comparando UUIDs del intento.
    let reqSeq = 0;
    let appliedSeq = 0;
    // Época del sondeo: se incrementa al terminar (completado,
    // fallido, 5 min, 5 errores) para invalidar toda respuesta que
    // siga en vuelo. Cierre, desmontaje y reemplazo los invalida la
    // sesión.
    let epoch = 0;

    const tick = async () => {
      if (sessionRef.current !== session) {
        clearInterval(intervalId);
        return;
      }
      if (Date.now() - startedAt >= OCR_MAX_MS) {
        clearInterval(intervalId);
        epoch += 1;
        patchScan(photoId, {
          done: true,
          log: "El escaneo está demorando más de lo esperado. Cerrá y volvé a abrir la foto más tarde.",
        });
        return;
      }
      reqSeq += 1;
      const mySeq = reqSeq;
      const myEpoch = epoch;
      try {
        const data = await apiGet(url);
        // Sesión reemplazada, corte ya aplicado o respuesta más vieja
        // que una ya aplicada: se descarta sin tocar el estado.
        if (
          sessionRef.current !== session ||
          epoch !== myEpoch ||
          mySeq <= appliedSeq
        ) {
          return;
        }
        appliedSeq = mySeq;
        consecutiveErrors = 0;

        if (data?.ocr_log) {
          patchScan(photoId, { log: data.ocr_log });
        }

        // Rotación vigente del intento (el barrido puede emitir un
        // UUID nuevo): se sigue el estado actual y no se conservan
        // resultados, errores ni contadores del intento anterior.
        const nextAttempt =
          typeof data?.ocr_attempt_id === "string" ? data.ocr_attempt_id : null;
        if (nextAttempt !== null && nextAttempt !== attemptId) {
          attemptId = nextAttempt;
          patchScan(photoId, {
            attemptId,
            eansCount: null,
            error:     null,
            canRetry:  false,
          });
        }

        const status = effectiveOcrStatus(data);
        patchScan(photoId, { status });

        if (status === "completado") {
          clearInterval(intervalId);
          epoch += 1;
          patchScan(photoId, {
            done:      true,
            status:    "completado",
            eansCount: typeof data?.ocr_eans_count === "number" ? data.ocr_eans_count : 0,
          });
          onDoneRef.current?.(photoId, data);
          return;
        }

        if (status === "fallido") {
          clearInterval(intervalId);
          epoch += 1;
          patchScan(photoId, {
            done:     true,
            status:   "fallido",
            canRetry: true,
            error: {
              code:    typeof data?.ocr_error === "string" ? data.ocr_error : null,
              message: ocrErrorMessage(data?.ocr_error),
            },
          });
          // Reconciliar la foto en la vista aunque el intento falló.
          onDoneRef.current?.(photoId, data);
          return;
        }
      } catch {
        if (
          sessionRef.current !== session ||
          epoch !== myEpoch ||
          mySeq <= appliedSeq
        ) {
          return;
        }
        appliedSeq = mySeq;
        consecutiveErrors += 1;
        if (consecutiveErrors >= OCR_MAX_ERRORS) {
          clearInterval(intervalId);
          epoch += 1;
          patchScan(photoId, {
            done: true,
            log: "No se pudo consultar el estado del escaneo. Intentá de nuevo más tarde.",
          });
        }
      }
    };

    const intervalId = setInterval(tick, OCR_POLL_MS);
    pollRef.current = intervalId;
  }

  async function confirmScan() {
    if (!scanState) return;
    const { photoId } = scanState;
    // D-031: sobre un pedido done no se emite ninguna escritura OCR.
    // La guarda cubre también la confirmación con el modal abierto
    // cuando el pedido pasa a finalizado; la UI ya no ofrece la
    // acción, esto es la última línea de defensa.
    if (orderDoneRef.current) {
      setScanState((prev) =>
        prev && prev.photoId === photoId
          ? {
              ...prev,
              step:     "scanning",
              done:     true,
              canRetry: false,
              log:      "[ERROR] El pedido está finalizado: no se puede iniciar un nuevo escaneo OCR.",
            }
          : prev,
      );
      return;
    }
    const session = sessionRef.current;
    // Doble envío: la guarda cubre el POST completo, incluso antes
    // del siguiente render. Cada sesión nueva puede postear una vez.
    if (postingRef.current === session) return;
    postingRef.current = session;

    setScanState((prev) =>
      prev && {
        ...prev,
        step:      "scanning",
        log:       "Iniciando escaneo OCR…",
        done:      false,
        eansCount: null,
        error:     null,
        canRetry:  false,
      },
    );

    try {
      const data = await apiPost(
        `/orders/${orderId}/tickets/${ticketId}/photos/${photoId}/trigger-ocr`,
      );
      if (sessionRef.current !== session) return;

      // 200: intento nuevo o ya en curso (already_queued). En ambos
      // casos se continúa el seguimiento sin error ni reintentos.
      const status = typeof data?.ocr_status === "string" ? data.ocr_status : null;
      const attemptId = typeof data?.photo?.ocr_attempt_id === "string"
        ? data.photo.ocr_attempt_id
        : null;
      setScanState((prev) =>
        prev && prev.photoId === photoId
          ? { ...prev, status, attemptId }
          : prev,
      );
      startPolling(photoId, session, { attemptId });
    } catch (e) {
      if (sessionRef.current !== session) return;
      const httpStatus = e?.response?.status;
      const body = e?.response?.data;
      const msg = body?.message || e.message || "Error al iniciar OCR";
      const ocrStatus = typeof body?.ocr_status === "string" ? body.ocr_status : null;

      // 409 con foto completada: el servidor es la autoridad; se
      // reconcilia la vista para no seguir mostrándola como pendiente.
      if (httpStatus === 409 && ocrStatus === "completado") {
        onDoneRef.current?.(photoId, { ocr_status: "completado" });
      }

      setScanState((prev) =>
        prev && prev.photoId === photoId
          ? { ...prev, done: true, log: `[ERROR] ${msg}`, status: ocrStatus }
          : prev,
      );
    } finally {
      if (postingRef.current === session) postingRef.current = null;
    }
  }

  return { scanState, openScan, confirmScan, retryScan, resumeScan, closeScan };
}
