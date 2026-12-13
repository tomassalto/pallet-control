import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { renderHook, act } from "@testing-library/react";
import { usePhotoOcr, effectiveOcrStatus, OCR_MAX_ERRORS, OCR_MAX_MS } from "./usePhotoOcr";

function json(body, status = 200) {
  return Promise.resolve(
    new Response(JSON.stringify(body), {
      status,
      headers: { "Content-Type": "application/json" },
    }),
  );
}

const deps = { orderId: 1, ticketId: 2, onDone: vi.fn() };

beforeEach(() => {
  vi.useFakeTimers();
  vi.stubGlobal("fetch", vi.fn());
});

afterEach(() => {
  vi.clearAllMocks();
});

describe("usePhotoOcr", () => {
  it("confirma, dispara trigger-ocr y sondea cada 2s hasta ocr_processed_at", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) return json({});
      if (url.includes("ocr-status")) {
        const calls = fetch.mock.calls.filter(([u]) =>
          u.includes("ocr-status"),
        ).length;
        if (calls < 2) return json({ ocr_processed_at: null, ocr_log: "Leyendo…" });
        return json({ ocr_processed_at: "now", ocr_eans_count: 3, ocr_log: "Listo" });
      }
      return json({}, 404);
    });
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    expect(fetch.mock.calls.some(([u]) => u.includes("trigger-ocr"))).toBe(true);

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.log).toBe("Leyendo…");
    expect(result.current.scanState.done).toBe(false);

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.eansCount).toBe(3);
    expect(onDone).toHaveBeenCalledWith(9, expect.objectContaining({ ocr_eans_count: 3 }));
  });

  it("si trigger-ocr falla muestra '[ERROR] mensaje' y termina", async () => {
    fetch.mockImplementation((url) =>
      url.includes("trigger-ocr")
        ? json({ message: "rate limit" }, 429)
        : json({}, 404),
    );
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    expect(result.current.scanState.log).toBe("[ERROR] rate limit");
    expect(result.current.scanState.done).toBe(true);
  });

  it("corta a los 5 errores consecutivos con mensaje recuperable", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) return json({});
      if (url.includes("ocr-status")) return json({ message: "boom" }, 500);
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    await act(async () => { await vi.advanceTimersByTimeAsync(60_000); });
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.log).toBe(
      "No se pudo consultar el estado del escaneo. Intentá de nuevo más tarde.",
    );

    // Ya no hay más consultas tras el corte.
    const callsAtStop = fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length;
    expect(callsAtStop).toBe(OCR_MAX_ERRORS);
    await act(async () => { await vi.advanceTimersByTimeAsync(10_000); });
    expect(
      fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length,
    ).toBe(callsAtStop);
  });

  it("un éxito reinicia el contador de errores", async () => {
    let calls = 0;
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) return json({});
      if (url.includes("ocr-status")) {
        calls += 1;
        // Errores en 1-4 y 6-10; un único éxito en el 5 reinicia la cuenta.
        if (calls === 5) return json({ ocr_processed_at: null, ocr_log: "ok" });
        return json({ message: "boom" }, 500);
      }
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    // 4 errores + 1 éxito (reset) + 4 errores: sigue sondeando.
    await act(async () => { await vi.advanceTimersByTimeAsync(18_000); });
    expect(result.current.scanState.done).toBe(false);

    // El 5º error consecutivo tras el reset corta.
    await act(async () => { await vi.advanceTimersByTimeAsync(2_000); });
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.log).toBe(
      "No se pudo consultar el estado del escaneo. Intentá de nuevo más tarde.",
    );
  });

  it("corta al superar 5 minutos totales con mensaje recuperable", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) return json({});
      return json({ ocr_processed_at: null, ocr_log: "…" });
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    await act(async () => { await vi.advanceTimersByTimeAsync(OCR_MAX_MS); });
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.log).toBe(
      "El escaneo está demorando más de lo esperado. Cerrá y volvé a abrir la foto más tarde.",
    );

    const callsAtStop = fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length;
    await act(async () => { await vi.advanceTimersByTimeAsync(10_000); });
    expect(
      fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length,
    ).toBe(callsAtStop);
  });
});

describe("effectiveOcrStatus", () => {
  it("ocr_processed_at informado implica completado, también en legado", () => {
    expect(effectiveOcrStatus({ ocr_processed_at: "2026-01-01", ocr_status: null })).toBe("completado");
    expect(effectiveOcrStatus({ ocr_processed_at: "2026-01-01" })).toBe("completado");
    // Fila ambigua heredada: timestamp + estado en curso ⇒ completado.
    expect(effectiveOcrStatus({ ocr_processed_at: "2026-01-01", ocr_status: "ejecutando" })).toBe("completado");
  });

  it("sin timestamp usa el ocr_status recibido o pendiente", () => {
    expect(effectiveOcrStatus({ ocr_status: "encolado" })).toBe("encolado");
    expect(effectiveOcrStatus({ ocr_status: "ejecutando" })).toBe("ejecutando");
    expect(effectiveOcrStatus({ ocr_status: "fallido" })).toBe("fallido");
    expect(effectiveOcrStatus({ ocr_status: null })).toBe("pendiente");
    expect(effectiveOcrStatus({})).toBe("pendiente");
    expect(effectiveOcrStatus(null)).toBe("pendiente");
  });

  it("nunca infiere procesamiento desde ocr_log", () => {
    expect(effectiveOcrStatus({ ocr_log: "[10:00:00] leyendo…" })).toBe("pendiente");
    expect(effectiveOcrStatus({ ocr_log: "ERROR: falló", ocr_status: "fallido" })).toBe("fallido");
  });
});

describe("usePhotoOcr — modelo nuevo", () => {
  function statusBody(overrides = {}) {
    return {
      id: 9,
      ocr_status: "ejecutando",
      ocr_attempt_id: "uuid-1",
      ocr_error: null,
      ocr_processed_at: null,
      ocr_log: "procesando",
      ocr_eans_count: 0,
      ...overrides,
    };
  }

  function mockTriggerThenStatus(statusSequence) {
    let statusCalls = 0;
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({
          message: "OCR iniciado",
          ocr_status: "encolado",
          already_queued: false,
          photo: { id: 9, ocr_attempt_id: "uuid-1" },
        });
      }
      if (url.includes("ocr-status")) {
        const body = statusSequence[Math.min(statusCalls, statusSequence.length - 1)];
        statusCalls += 1;
        return json(body);
      }
      return json({}, 404);
    });
    return () => statusCalls;
  }

  it("sigue encolado→ejecutando→completado y expone el estado vigente", async () => {
    mockTriggerThenStatus([
      statusBody({ ocr_status: "encolado", ocr_attempt_id: "uuid-1" }),
      statusBody({ ocr_status: "ejecutando", ocr_attempt_id: "uuid-1" }),
      statusBody({
        ocr_status: "completado",
        ocr_attempt_id: "uuid-1",
        ocr_processed_at: "2026-01-01T00:00:00Z",
        ocr_eans_count: 4,
      }),
    ]);
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    expect(result.current.scanState.status).toBe("encolado");
    expect(result.current.scanState.attemptId).toBe("uuid-1");

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.status).toBe("encolado");
    expect(result.current.scanState.done).toBe(false);

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.status).toBe("ejecutando");

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.eansCount).toBe(4);
    expect(onDone).toHaveBeenCalledWith(9, expect.objectContaining({ ocr_eans_count: 4 }));
  });

  it("completado con cero EANs es éxito sin coincidencias", async () => {
    mockTriggerThenStatus([
      statusBody({
        ocr_status: "completado",
        ocr_processed_at: "2026-01-01T00:00:00Z",
        ocr_eans_count: 0,
      }),
    ]);
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.eansCount).toBe(0);
    expect(result.current.scanState.canRetry).toBe(false);
    expect(onDone).toHaveBeenCalled();
  });

  it("fallido es terminal recuperable: mensaje saneado, canRetry y onDone", async () => {
    mockTriggerThenStatus([
      statusBody({ ocr_status: "ejecutando" }),
      statusBody({ ocr_status: "fallido", ocr_error: "provider_unavailable" }),
    ]);
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });

    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.status).toBe("fallido");
    expect(result.current.scanState.canRetry).toBe(true);
    expect(result.current.scanState.error).toEqual({
      code: "provider_unavailable",
      message: "El proveedor OCR no respondió. Podés reintentar.",
    });
    expect(onDone).toHaveBeenCalledWith(9, expect.objectContaining({ ocr_status: "fallido" }));

    // No hay más sondeo tras el terminal.
    const calls = fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length;
    await act(async () => { await vi.advanceTimersByTimeAsync(10_000); });
    expect(fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length).toBe(calls);
  });

  it("retryScan vuelve a la confirmación con la advertencia de costo", async () => {
    mockTriggerThenStatus([
      statusBody({ ocr_status: "fallido", ocr_error: "job_exhausted" }),
    ]);
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.canRetry).toBe(true);

    act(() => result.current.retryScan());
    expect(result.current.scanState.step).toBe("confirm");
    expect(result.current.scanState.done).toBe(false);
    expect(result.current.scanState.photoId).toBe(9);
  });

  it("un doble clic durante el POST genera un solo trigger-ocr", async () => {
    let resolvePost;
    const postPromise = new Promise((r) => { resolvePost = r; });
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) return postPromise;
      if (url.includes("ocr-status")) return json(statusBody({ ocr_status: "ejecutando" }));
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    // Dos confirmScan en el mismo tick, antes de cualquier render.
    await act(async () => {
      const p1 = result.current.confirmScan();
      const p2 = result.current.confirmScan();
      resolvePost(json({ message: "OCR iniciado", ocr_status: "encolado", photo: { id: 9 } }));
      await Promise.all([p1, p2]);
    });

    expect(
      fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr")).length,
    ).toBe(1);
  });

  it("200 con already_queued continúa el seguimiento sin error", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({
          message: "OCR ya en curso",
          ocr_status: "ejecutando",
          already_queued: true,
          photo: { id: 9, ocr_attempt_id: "uuid-9" },
        });
      }
      if (url.includes("ocr-status")) {
        return json(statusBody({
          ocr_status: "completado",
          ocr_attempt_id: "uuid-9",
          ocr_processed_at: "2026-01-01T00:00:00Z",
          ocr_eans_count: 2,
        }));
      }
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    expect(result.current.scanState.done).toBe(false);
    expect(result.current.scanState.log).not.toContain("[ERROR]");
    expect(result.current.scanState.status).toBe("ejecutando");

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.eansCount).toBe(2);
  });

  it("503 del control cerrado muestra mensaje recuperable sin sondeo ni reintentos", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({
          message: "El escaneo OCR no está habilitado en este entorno.",
          ocr_status: "pendiente",
        }, 503);
      }
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.log).toContain("no está habilitado");
    expect(result.current.scanState.canRetry).toBe(false);

    await act(async () => { await vi.advanceTimersByTimeAsync(10_000); });
    expect(fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length).toBe(0);
    expect(fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr")).length).toBe(1);
  });

  it("409 completado reconcilia la foto con onDone", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({
          message: "Esta foto ya fue escaneada anteriormente.",
          ocr_status: "completado",
        }, 409);
      }
      return json({}, 404);
    });
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.log).toContain("ya fue escaneada");
    expect(onDone).toHaveBeenCalledWith(9, { ocr_status: "completado" });
  });

  it("sigue la rotación vigente de ocr_attempt_id sin arrastrar resultados", async () => {
    let calls = 0;
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({ message: "OCR iniciado", ocr_status: "encolado", photo: { id: 9, ocr_attempt_id: "uuid-A" } });
      }
      if (url.includes("ocr-status")) {
        calls += 1;
        if (calls === 1) return json(statusBody({ ocr_status: "ejecutando", ocr_attempt_id: "uuid-A" }));
        if (calls === 2) {
          // El barrido rotó la generación: nuevo UUID, sigue en curso.
          return json(statusBody({ ocr_status: "encolado", ocr_attempt_id: "uuid-B" }));
        }
        return json(statusBody({
          ocr_status: "completado",
          ocr_attempt_id: "uuid-B",
          ocr_processed_at: "2026-01-01T00:00:00Z",
          ocr_eans_count: 7,
        }));
      }
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    expect(result.current.scanState.attemptId).toBe("uuid-A");

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.attemptId).toBe("uuid-A");

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.attemptId).toBe("uuid-B");
    expect(result.current.scanState.done).toBe(false);

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.eansCount).toBe(7);
  });

  it("ignora respuestas tardías al cambiar de foto", async () => {
    const pending = [];
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({ message: "OCR iniciado", ocr_status: "encolado", photo: { id: 9 } });
      }
      if (url.includes("ocr-status")) {
        const photoId = url.match(/photos\/(\d+)\/ocr-status/)[1];
        return new Promise((resolve) => {
          pending.push(() => resolve(json(statusBody({
            ocr_status: "ejecutando",
            ocr_log: `LOG-FOTO-${photoId}`,
          }))));
        });
      }
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(1));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    // GET de la foto 1 quedó en vuelo.

    // Cambio de foto antes de que responda.
    act(() => result.current.openScan(2));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    // Resuelven todas las respuestas en vuelo (foto 1 y foto 2).
    await act(async () => {
      pending.splice(0).forEach((r) => r());
      await Promise.resolve();
    });
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    // El estado visible es el de la foto 2; el log de la foto 1 nunca
    // contaminó la sesión vigente.
    expect(result.current.scanState.photoId).toBe(2);
    expect(result.current.scanState.log).toBe("LOG-FOTO-2");
  });

  it("desmontar detiene el sondeo local sin cancelar el job", async () => {
    mockTriggerThenStatus([statusBody({ ocr_status: "ejecutando" })]);
    const onDone = vi.fn();
    const { result, unmount } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    const callsBefore = fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length;
    unmount();
    await act(async () => { await vi.advanceTimersByTimeAsync(30_000); });

    expect(fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length).toBe(callsBefore);
    expect(onDone).not.toHaveBeenCalled();
  });

  it("agotar el sondeo local no declara fallido ni permite reintento", async () => {
    mockTriggerThenStatus([statusBody({ ocr_status: "ejecutando" })]);
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    await act(async () => { await vi.advanceTimersByTimeAsync(OCR_MAX_MS); });

    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.status).not.toBe("fallido");
    expect(result.current.scanState.canRetry).toBe(false);
    expect(result.current.scanState.log).toContain("demorando más de lo esperado");
  });
});

describe("usePhotoOcr — consultas solapadas", () => {
  function estado(overrides = {}) {
    return {
      id: 9,
      ocr_status: "ejecutando",
      ocr_attempt_id: "uuid-A",
      ocr_processed_at: null,
      ocr_error: null,
      ocr_eans_count: 0,
      ocr_log: "procesando",
      ...overrides,
    };
  }

  function diferida() {
    let resolve;
    const promise = new Promise((r) => { resolve = r; });
    return { promise, resolve };
  }

  // Deja dos GET de ocr-status en vuelo sin resolver.
  async function iniciarConGetPendientes() {
    const consultas = [];
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({
          ocr_status: "encolado",
          photo: { id: 9, ocr_attempt_id: "uuid-A" },
        });
      }
      const consulta = diferida();
      consultas.push(consulta);
      return consulta.promise;
    });
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));
    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });
    return { result, consultas, onDone };
  }

  it("dos GET pendientes resueltos en orden inverso sólo aplican la más nueva", async () => {
    const { result, consultas, onDone } = await iniciarConGetPendientes();
    expect(consultas).toHaveLength(2);

    // La consulta más nueva (uuid-B) responde primero.
    await act(async () => {
      consultas[1].resolve(json(estado({ ocr_attempt_id: "uuid-B", ocr_log: "LOG-NUEVO" })));
    });
    expect(result.current.scanState.attemptId).toBe("uuid-B");
    expect(result.current.scanState.log).toBe("LOG-NUEVO");

    // La más vieja (uuid-A) responde después: se descarta entera.
    await act(async () => {
      consultas[0].resolve(json(estado({ ocr_log: "LOG-VIEJO" })));
    });
    expect(result.current.scanState.attemptId).toBe("uuid-B");
    expect(result.current.scanState.log).toBe("LOG-NUEVO");
    expect(result.current.scanState.done).toBe(false);
    expect(onDone).not.toHaveBeenCalled();
  });

  it("una respuesta antigua no borra el fallo de la generación vigente", async () => {
    const { result, consultas, onDone } = await iniciarConGetPendientes();

    await act(async () => {
      consultas[1].resolve(json(estado({
        ocr_attempt_id: "uuid-B",
        ocr_status: "fallido",
        ocr_error: "provider_unavailable",
      })));
    });
    const terminal = structuredClone(result.current.scanState);
    expect(terminal.canRetry).toBe(true);

    await act(async () => {
      consultas[0].resolve(json(estado()));
    });
    expect(result.current.scanState).toEqual(terminal);
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it("un fallo antiguo no finaliza el seguimiento de la generación vigente", async () => {
    const { result, consultas, onDone } = await iniciarConGetPendientes();

    await act(async () => {
      consultas[1].resolve(json(estado({ ocr_attempt_id: "uuid-B" })));
    });
    await act(async () => {
      consultas[0].resolve(json(estado({
        ocr_status: "fallido",
        ocr_error: "job_exhausted",
      })));
    });

    expect(result.current.scanState.attemptId).toBe("uuid-B");
    expect(result.current.scanState.done).toBe(false);
    expect(result.current.scanState.canRetry).toBe(false);
    expect(onDone).not.toHaveBeenCalled();
  });

  it("un terminal aplicado invalida al resto y onDone no se duplica", async () => {
    const pendientes = [];
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({ ocr_status: "encolado", photo: { id: 9, ocr_attempt_id: "uuid-A" } });
      }
      const d = diferida();
      pendientes.push(d);
      return d.promise;
    });
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));
    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });
    expect(pendientes).toHaveLength(2);

    // El GET más viejo resuelve primero con fallido: terminal aplicado.
    await act(async () => {
      pendientes[0].resolve(json(estado({
        ocr_status: "fallido",
        ocr_error: "job_exhausted",
      })));
    });
    expect(result.current.scanState.status).toBe("fallido");
    expect(result.current.scanState.canRetry).toBe(true);
    expect(onDone).toHaveBeenCalledTimes(1);

    // El más nuevo resuelve después con completado: se descarta.
    await act(async () => {
      pendientes[1].resolve(json(estado({
        ocr_status: "completado",
        ocr_processed_at: "2026-01-01T00:00:00Z",
        ocr_eans_count: 5,
      })));
    });
    expect(result.current.scanState.status).toBe("fallido");
    expect(result.current.scanState.done).toBe(true);
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it("el corte de cinco minutos invalida respuestas que todavía estén pendientes", async () => {
    const { result, consultas, onDone } = await iniciarConGetPendientes();

    await act(async () => { await vi.advanceTimersByTimeAsync(OCR_MAX_MS - 4000); });
    const detenido = structuredClone(result.current.scanState);
    expect(detenido.done).toBe(true);
    expect(detenido.log).toContain("demorando");

    await act(async () => {
      consultas[0].resolve(json(estado()));
    });
    expect(result.current.scanState).toEqual(detenido);
    expect(onDone).not.toHaveBeenCalled();
  });

  it("el corte por cinco errores invalida respuestas pendientes", async () => {
    const pendientes = [];
    let call = 0;
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({ ocr_status: "encolado", photo: { id: 9, ocr_attempt_id: "uuid-A" } });
      }
      call += 1;
      if (call <= 4) return json({ message: "boom" }, 500);
      const d = diferida();
      pendientes.push(d);
      return d.promise;
    });
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));
    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());
    // 4 errores aplicados; los GET siguientes quedan pendientes.
    await act(async () => { await vi.advanceTimersByTimeAsync(14000); });
    expect(result.current.scanState.done).toBe(false);
    expect(pendientes.length).toBeGreaterThan(0);

    // El 5º error aplicado corta el sondeo e invalida el resto.
    await act(async () => {
      pendientes[0].resolve(json({ message: "boom" }, 500));
    });
    const detenido = structuredClone(result.current.scanState);
    expect(detenido.done).toBe(true);
    expect(detenido.log).toContain("No se pudo consultar");

    await act(async () => {
      pendientes.slice(1).forEach((d) => d.resolve(json(estado())));
      await Promise.resolve();
    });
    expect(result.current.scanState).toEqual(detenido);
    expect(onDone).not.toHaveBeenCalled();
  });

  it("cerrar el seguimiento invalida respuestas pendientes", async () => {
    const { result, consultas, onDone } = await iniciarConGetPendientes();

    act(() => result.current.closeScan());
    expect(result.current.scanState).toBeNull();

    await act(async () => {
      consultas.forEach((c) =>
        c.resolve(json(estado({
          ocr_status: "completado",
          ocr_processed_at: "2026-01-01T00:00:00Z",
        }))),
      );
    });
    expect(result.current.scanState).toBeNull();
    expect(onDone).not.toHaveBeenCalled();
  });

  it("reemplazar la foto invalida las respuestas del seguimiento anterior", async () => {
    const pendientes = [];
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({ ocr_status: "encolado", photo: { id: 9 } });
      }
      const d = diferida();
      pendientes.push({ url, d });
      return d.promise;
    });
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.openScan(1));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    // GET de la foto 1 quedó en vuelo.

    act(() => result.current.openScan(2));
    await act(async () => result.current.confirmScan());
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });
    // GET de la foto 2 quedó en vuelo.

    await act(async () => {
      for (const { url, d } of pendientes) {
        d.resolve(json(estado({
          ocr_log: url.includes("/photos/1/") ? "TARDIO-1" : "LOG-2",
        })));
      }
    });

    // La respuesta de la foto 1 nunca contaminó la sesión vigente.
    expect(result.current.scanState.photoId).toBe(2);
    expect(result.current.scanState.log).toBe("LOG-2");
    expect(onDone).not.toHaveBeenCalled();
  });
});

describe("usePhotoOcr — resumeScan (consulta sin POST)", () => {
  function estadoEnCurso(overrides = {}) {
    return {
      id: 9,
      ocr_status: "ejecutando",
      ocr_attempt_id: "uuid-A",
      ocr_processed_at: null,
      ocr_error: null,
      ocr_eans_count: 0,
      ocr_log: "procesando",
      ...overrides,
    };
  }

  it("abre el seguimiento directo en scanning y sondea sólo con GET", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) {
        return json(estadoEnCurso({
          ocr_status: "completado",
          ocr_processed_at: "2026-01-01T00:00:00Z",
          ocr_eans_count: 3,
        }));
      }
      return json({}, 404);
    });
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.resumeScan(9));
    expect(result.current.scanState.step).toBe("scanning");
    expect(result.current.scanState.done).toBe(false);

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    // Sólo GET ocr-status: ningún POST ni confirmación de consumo.
    expect(fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr"))).toHaveLength(0);
    expect(fetch.mock.calls.filter(([u]) => u.includes("ocr-status"))).toHaveLength(1);
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.eansCount).toBe(3);
    expect(onDone).toHaveBeenCalledWith(9, expect.objectContaining({ ocr_eans_count: 3 }));
  });

  it("resumeScan a fallido muestra el reintento manual sin POST", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) {
        return json(estadoEnCurso({
          ocr_status: "fallido",
          ocr_error: "provider_unavailable",
        }));
      }
      return json({}, 404);
    });
    const onDone = vi.fn();
    const { result } = renderHook(() => usePhotoOcr({ ...deps, onDone }));

    act(() => result.current.resumeScan(9));
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.status).toBe("fallido");
    expect(result.current.scanState.canRetry).toBe(true);
    expect(fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr"))).toHaveLength(0);
    expect(onDone).toHaveBeenCalledTimes(1);
  });

  it("resumeScan sigue sondeando mientras el servidor informe en curso", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) {
        return json(estadoEnCurso());
      }
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr(deps));

    act(() => result.current.resumeScan(9));
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });

    expect(result.current.scanState.done).toBe(false);
    expect(result.current.scanState.status).toBe("ejecutando");
    expect(fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr"))).toHaveLength(0);
    expect(fetch.mock.calls.filter(([u]) => u.includes("ocr-status")).length).toBeGreaterThanOrEqual(2);
  });
});

describe("usePhotoOcr — restricción D-031 (pedido done)", () => {
  it("confirmScan no emite POST sobre pedido done y muestra el bloqueo", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) {
        return json({
          id: 9,
          ocr_status: "ejecutando",
          ocr_attempt_id: "uuid-A",
          ocr_processed_at: null,
          ocr_error: null,
          ocr_eans_count: 0,
          ocr_log: "procesando",
        });
      }
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr({ ...deps, orderDone: true }));

    act(() => result.current.openScan(9));
    await act(async () => result.current.confirmScan());

    expect(fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr"))).toHaveLength(0);
    expect(fetch.mock.calls.filter(([u]) => u.includes("ocr-status"))).toHaveLength(0);
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.canRetry).toBe(false);
    expect(result.current.scanState.log).toContain("finalizado");
  });

  it("orderDone activado con la confirmación abierta bloquea el POST", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("trigger-ocr")) {
        return json({ ocr_status: "encolado", photo: { id: 9, ocr_attempt_id: "uuid-A" } });
      }
      return json({}, 404);
    });
    const { result, rerender } = renderHook(
      ({ orderDone }) => usePhotoOcr({ ...deps, orderDone }),
      { initialProps: { orderDone: false } },
    );

    act(() => result.current.openScan(9));
    // El pedido pasa a done con el modal de confirmación abierto.
    rerender({ orderDone: true });
    await act(async () => result.current.confirmScan());

    expect(fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr"))).toHaveLength(0);
    expect(result.current.scanState.done).toBe(true);
    expect(result.current.scanState.log).toContain("finalizado");
  });

  it("resumeScan sigue siendo sólo GET sobre pedido done", async () => {
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) {
        return json({
          id: 9,
          ocr_status: "fallido",
          ocr_attempt_id: "uuid-A",
          ocr_processed_at: null,
          ocr_error: "job_exhausted",
          ocr_eans_count: 0,
          ocr_log: "falló",
        });
      }
      return json({}, 404);
    });
    const { result } = renderHook(() => usePhotoOcr({ ...deps, orderDone: true }));

    act(() => result.current.resumeScan(9));
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    expect(result.current.scanState.status).toBe("fallido");
    expect(result.current.scanState.canRetry).toBe(true);
    expect(fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr"))).toHaveLength(0);
    expect(fetch.mock.calls.filter(([u]) => u.includes("ocr-status"))).toHaveLength(1);
  });
});
