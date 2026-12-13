import { describe, expect, it, vi, beforeEach, afterEach } from "vitest";
import { act, render, screen, fireEvent, waitFor } from "@testing-library/react";
import { TicketCard, AddTicketModal } from "./TicketSection";
import { OCR_MAX_MS } from "../../hooks/usePhotoOcr";

// jsdom no implementa scrollIntoView; el log del OCR lo usa al montar.
if (typeof window !== "undefined" && window.HTMLElement) {
  window.HTMLElement.prototype.scrollIntoView = () => {};
}

function photo(overrides = {}) {
  return {
    id: 1,
    url: "https://example.test/foto.webp",
    path: "tickets/1/foto.webp",
    created_at: "2026-01-01T00:00:00Z",
    ocr_processed_at: null,
    ocr_status: null,
    ocr_log: null,
    ocr_error: null,
    ...overrides,
  };
}

function ticketWith(photos) {
  return { id: 7, code: "T-001", note: null, photos };
}

function renderCard(photos, { orderDone = false } = {}) {
  render(
    <TicketCard
      ticket={ticketWith(photos)}
      orderId={1}
      orderDone={orderDone}
      highlightsReady={false}
      onUpdate={vi.fn()}
    />,
  );
  fireEvent.click(screen.getByRole("button", { name: "Ver fotos" }));
}

function mockTicketFlow(photos) {
  let uploadIndex = 0;
  fetch.mockImplementation((url, options = {}) => {
    if (options.method === "POST" && url.endsWith("/tickets")) {
      return Promise.resolve(new Response(JSON.stringify({ id: 5, code: "T-1" }), { status: 200 }));
    }
    if (options.method === "POST" && url.includes("/photos")) {
      const p = photos[uploadIndex++];
      return Promise.resolve(new Response(JSON.stringify({ photo: p }), { status: 201 }));
    }
    return Promise.resolve(new Response(JSON.stringify({}), { status: 200 }));
  });
}

async function crearTicketYSubirFotos(photos) {
  mockTicketFlow(photos);
  render(<AddTicketModal orderId={1} onClose={vi.fn()} onSuccess={vi.fn()} />);

  fireEvent.change(screen.getByPlaceholderText("Ej: R-12345"), {
    target: { value: "T-1" },
  });
  fireEvent.click(screen.getByRole("button", { name: /Crear ticket/ }));
  await screen.findByText(/Ticket/);

  const input = document.querySelector('input[type="file"]');
  for (const p of photos) {
    fireEvent.change(input, {
      target: { files: [new File(["x"], "foto.webp", { type: "image/webp" })] },
    });
    await waitFor(() => expect(screen.getByText(`Foto #${p.id}`)).toBeTruthy());
  }
}

function jsonResponse(body, status = 200) {
  return Promise.resolve(
    new Response(JSON.stringify(body), {
      status,
      headers: { "Content-Type": "application/json" },
    }),
  );
}

function estadoOcr(overrides = {}) {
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

beforeEach(() => {
  vi.stubGlobal("fetch", vi.fn(() => Promise.resolve(
    new Response(JSON.stringify({}), { status: 200 }),
  )));
});

afterEach(() => {
  vi.useRealTimers();
});

describe("TicketCard — estados OCR", () => {
  it("representa los cinco estados en badges y contador", () => {
    renderCard([
      photo({ id: 1, ocr_status: "pendiente" }),
      photo({ id: 2, ocr_status: "encolado" }),
      photo({ id: 3, ocr_status: "ejecutando" }),
      photo({ id: 4, ocr_status: "completado", ocr_processed_at: "2026-01-01T00:00:00Z" }),
      photo({ id: 5, ocr_status: "fallido", ocr_error: "job_exhausted" }),
      // Legado: sólo timestamp, sin ocr_status ⇒ completado.
      photo({ id: 6, ocr_processed_at: "2026-01-01T00:00:00Z" }),
    ]);

    expect(screen.getByText("Sin escanear")).toBeTruthy();
    expect(screen.getByText("En cola…")).toBeTruthy();
    expect(screen.getByText("Procesando…")).toBeTruthy();
    expect(screen.getAllByText("✓ Escaneado")).toHaveLength(2);
    expect(screen.getByText("Falló")).toBeTruthy();
    // Contador: sólo completadas (legado incluido).
    expect(screen.getByText(/2\/6 fotos escaneadas/)).toBeTruthy();
  });

  it("processed_at informado implica completado aunque ocr_status diga lo contrario", () => {
    renderCard([
      photo({ id: 1, ocr_processed_at: "2026-01-01T00:00:00Z", ocr_status: "ejecutando" }),
    ]);
    expect(screen.getByText("✓ Escaneado")).toBeTruthy();
    expect(screen.queryByText("Procesando…")).toBeNull();
    expect(screen.getByText(/1\/1 fotos? escaneada/)).toBeTruthy();
  });

  it("ocr_log sin timestamp ni estado no simula procesamiento", () => {
    renderCard([photo({ id: 1, ocr_log: "[10:00:00] ERROR: falló" })]);
    expect(screen.getByText("Sin escanear")).toBeTruthy();
    expect(screen.queryByText("Procesando…")).toBeNull();
  });

  it("la intención manual sólo existe desde pendiente y fallido", () => {
    renderCard([
      photo({ id: 1, ocr_status: "pendiente" }),
      photo({ id: 2, ocr_status: "fallido" }),
      photo({ id: 3, ocr_status: "encolado" }),
      photo({ id: 4, ocr_status: "ejecutando" }),
      photo({ id: 5, ocr_status: "completado", ocr_processed_at: "2026-01-01T00:00:00Z" }),
    ]);

    expect(screen.getByRole("button", { name: "Escanear" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "Reintentar" })).toBeTruthy();
    // Ni encolado, ni ejecutando, ni completado ofrecen acción.
    expect(screen.getAllByRole("button", { name: /Escanear|Reintentar/ })).toHaveLength(2);
  });

  it("sobre pedido done no hay acción de escaneo aunque la foto sea reintentable", () => {
    renderCard(
      [photo({ id: 1, ocr_status: "pendiente" }), photo({ id: 2, ocr_status: "fallido" })],
      { orderDone: true },
    );
    expect(screen.queryByRole("button", { name: /Escanear|Reintentar/ })).toBeNull();
    // Los badges de estado siguen visibles.
    expect(screen.getByText("Sin escanear")).toBeTruthy();
    expect(screen.getByText("Falló")).toBeTruthy();
  });

  it("el modal de confirmación muestra la advertencia de costo", () => {
    renderCard([photo({ id: 1, ocr_status: "pendiente" })]);
    fireEvent.click(screen.getByRole("button", { name: "Escanear" }));

    expect(screen.getByText(/consume un crédito de Azure/)).toBeTruthy();
    expect(screen.getByRole("button", { name: "Sí, escanear" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "Cancelar" })).toBeTruthy();
  });
});

describe("AddTicketModal — estados OCR de fotos subidas", () => {
  it("muestra acción sólo para pendiente/fallido y badge para el resto", async () => {
    await crearTicketYSubirFotos([
      photo({ id: 9, ocr_status: "pendiente" }),
      photo({ id: 10, ocr_status: "fallido", ocr_error: "provider_unavailable" }),
      photo({ id: 11, ocr_status: "ejecutando" }),
      photo({ id: 12, ocr_status: "completado", ocr_processed_at: "2026-01-01T00:00:00Z" }),
    ]);

    expect(screen.getAllByRole("button", { name: /Escanear con OCR|Reintentar/ })).toHaveLength(2);
    expect(screen.getByText("Falló")).toBeTruthy();
    expect(screen.getByText("Procesando…")).toBeTruthy();
    expect(screen.getByText("✓ Escaneado")).toBeTruthy();
  });

  it("un completado legado (sólo timestamp) no ofrece reintento", async () => {
    await crearTicketYSubirFotos([
      photo({ id: 9, ocr_processed_at: "2026-01-01T00:00:00Z" }),
    ]);
    expect(screen.queryByRole("button", { name: /Escanear|Reintentar/ })).toBeNull();
    expect(screen.getByText("✓ Escaneado")).toBeTruthy();
  });
});

describe("retomar seguimiento de fotos en curso (sólo GET)", () => {
  it("TicketCard: 'Ver estado' abre el sondeo sin POST ni confirmación de consumo", async () => {
    vi.useFakeTimers();
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) return jsonResponse(estadoOcr());
      return jsonResponse({});
    });
    const onUpdate = vi.fn();
    const { unmount } = render(
      <TicketCard
        ticket={ticketWith([
          photo({ id: 1, ocr_status: "encolado" }),
          photo({ id: 2, ocr_status: "ejecutando" }),
        ])}
        orderId={1}
        orderDone={false}
        highlightsReady={false}
        onUpdate={onUpdate}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: "Ver fotos" }));

    const botones = screen.getAllByRole("button", { name: "Ver estado" });
    expect(botones).toHaveLength(2);
    fireEvent.click(botones[0]);

    // Directo al seguimiento: sin advertencia de costo ni paso confirm.
    expect(screen.getByText(/Consultando el estado del escaneo/)).toBeTruthy();
    expect(screen.queryByText(/consume un crédito/)).toBeNull();

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    const urls = fetch.mock.calls.map(([u]) => u);
    expect(urls.some((u) => u.includes("trigger-ocr"))).toBe(false);
    expect(urls.some((u) => u.includes("/photos/1/ocr-status"))).toBe(true);
    expect(urls.some((u) => u.includes("/photos/2/ocr-status"))).toBe(false);

    unmount();
  });

  it("TicketCard: el seguimiento retomado reconcilia el terminal con onUpdate", async () => {
    vi.useFakeTimers();
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) {
        return jsonResponse(estadoOcr({
          ocr_status: "completado",
          ocr_processed_at: "2026-01-01T00:00:00Z",
          ocr_eans_count: 4,
        }));
      }
      return jsonResponse({});
    });
    const onUpdate = vi.fn();
    const { unmount } = render(
      <TicketCard
        ticket={ticketWith([photo({ id: 1, ocr_status: "encolado" })])}
        orderId={1}
        orderDone={false}
        highlightsReady={false}
        onUpdate={onUpdate}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: "Ver fotos" }));
    fireEvent.click(screen.getByRole("button", { name: "Ver estado" }));

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    expect(onUpdate).toHaveBeenCalled();
    expect(fetch.mock.calls.filter(([u]) => u.includes("trigger-ocr"))).toHaveLength(0);

    unmount();
  });

  it("TicketCard: 'Ver estado' es de sólo lectura y sigue disponible en pedido done", () => {
    renderCard([photo({ id: 1, ocr_status: "ejecutando" })], { orderDone: true });
    expect(screen.getByRole("button", { name: "Ver estado" })).toBeTruthy();
    // La restricción de escritura no aplica: no hay acción manual.
    expect(screen.queryByRole("button", { name: /Escanear|Reintentar/ })).toBeNull();
  });

  it("TicketCard: cerrar tras agotar el sondeo refresca el ticket", async () => {
    vi.useFakeTimers();
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) return jsonResponse(estadoOcr());
      return jsonResponse({});
    });
    const onUpdate = vi.fn();
    const { unmount } = render(
      <TicketCard
        ticket={ticketWith([photo({ id: 1, ocr_status: "ejecutando" })])}
        orderId={1}
        orderDone={false}
        highlightsReady={false}
        onUpdate={onUpdate}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: "Ver fotos" }));
    fireEvent.click(screen.getByRole("button", { name: "Ver estado" }));

    // Corte local de D-024: done sin terminal del servidor.
    await act(async () => { await vi.advanceTimersByTimeAsync(OCR_MAX_MS); });
    fireEvent.click(screen.getByRole("button", { name: "Cerrar" }));

    // El cierre con estado no terminal pide refrescar el ticket.
    expect(onUpdate).toHaveBeenCalled();

    unmount();
  });

  it("AddTicketModal: 'Ver estado' sondea sólo con GET tras cerrar el escaneo", async () => {
    await crearTicketYSubirFotos([photo({ id: 9 })]);

    // Escaneo manual completo hasta agotar el sondeo local.
    vi.useFakeTimers();
    fetch.mockImplementation((url, options = {}) => {
      if (options.method === "POST" && url.includes("trigger-ocr")) {
        return jsonResponse({
          ocr_status: "encolado",
          photo: { id: 9, ocr_attempt_id: "uuid-A" },
        });
      }
      if (url.includes("ocr-status")) return jsonResponse(estadoOcr({ id: 9 }));
      return jsonResponse({});
    });

    fireEvent.click(screen.getByRole("button", { name: "Escanear con OCR" }));
    fireEvent.click(screen.getByRole("button", { name: "Sí, escanear" }));
    await act(async () => { await Promise.resolve(); });
    await act(async () => { await vi.advanceTimersByTimeAsync(OCR_MAX_MS); });

    // Cierre tras el corte: la fila conserva el estado reflejado.
    fireEvent.click(screen.getByRole("button", { name: "Cerrar" }));
    expect(screen.getByText("Procesando…")).toBeTruthy();
    expect(screen.getByRole("button", { name: "Ver estado" })).toBeTruthy();

    const postsAntes = fetch.mock.calls.filter(
      ([u, o]) => o?.method === "POST" && u.includes("trigger-ocr"),
    ).length;
    expect(postsAntes).toBe(1);

    // Retomar el seguimiento: sólo GET, sin nuevo POST ni confirmación.
    fireEvent.click(screen.getByRole("button", { name: "Ver estado" }));
    expect(screen.getByText(/Consultando el estado del escaneo/)).toBeTruthy();
    expect(screen.queryByText(/consume un crédito/)).toBeNull();
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });

    const postsDespues = fetch.mock.calls.filter(
      ([u, o]) => o?.method === "POST" && u.includes("trigger-ocr"),
    ).length;
    expect(postsDespues).toBe(1);
    expect(
      fetch.mock.calls.filter(([u]) => u.includes("/photos/9/ocr-status")).length,
    ).toBeGreaterThan(0);
  });
});

describe("restricción D-031 — pedidos done", () => {
  function urlsDe(metodo) {
    return fetch.mock.calls
      .filter(([, o]) => !metodo || o?.method === metodo)
      .map(([u]) => u);
  }

  it("pedido done: un fallido informado por GET no ofrece reintento ni POST", async () => {
    vi.useFakeTimers();
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) {
        return jsonResponse(estadoOcr({
          ocr_status: "fallido",
          ocr_error: "image_missing",
        }));
      }
      return jsonResponse({});
    });
    renderCard([photo({ id: 1, ocr_status: "ejecutando" })], { orderDone: true });
    fireEvent.click(screen.getByRole("button", { name: "Ver estado" }));

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    // El resultado fallido queda visible y se puede cerrar, pero no
    // hay reintento ni confirmación de consumo.
    expect(screen.getByText("La imagen no está disponible en el servidor.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Reintentar" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Sí, escanear" })).toBeNull();
    expect(urlsDe().filter((u) => u.includes("trigger-ocr"))).toHaveLength(0);

    fireEvent.click(screen.getByRole("button", { name: "Cerrar" }));
    expect(screen.queryByText("Escanear ticket con OCR")).toBeNull();
    expect(urlsDe().filter((u) => u.includes("trigger-ocr"))).toHaveLength(0);
  });

  it("pedido que pasa a done con la confirmación abierta no envía POST", () => {
    const { rerender } = render(
      <TicketCard
        ticket={ticketWith([photo({ id: 1, ocr_status: "pendiente" })])}
        orderId={1}
        orderDone={false}
        highlightsReady={false}
        onUpdate={vi.fn()}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: "Ver fotos" }));
    fireEvent.click(screen.getByRole("button", { name: "Escanear" }));
    expect(screen.getByRole("button", { name: "Sí, escanear" })).toBeTruthy();

    // El pedido se finaliza con el modal de confirmación abierto.
    rerender(
      <TicketCard
        ticket={ticketWith([photo({ id: 1, ocr_status: "pendiente" })])}
        orderId={1}
        orderDone={true}
        highlightsReady={false}
        onUpdate={vi.fn()}
      />,
    );

    expect(screen.queryByRole("button", { name: "Sí, escanear" })).toBeNull();
    expect(screen.getByText(/pedido está finalizado/i)).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Cancelar" }));
    expect(urlsDe().filter((u) => u.includes("trigger-ocr"))).toHaveLength(0);
  });

  it("pedido abierto y foto fallida permite reintento con confirmación y POST", async () => {
    vi.useFakeTimers();
    fetch.mockImplementation((url, options = {}) => {
      if (options.method === "POST" && url.includes("trigger-ocr")) {
        return jsonResponse({
          ocr_status: "encolado",
          photo: { id: 1, ocr_attempt_id: "uuid-B" },
        });
      }
      if (url.includes("ocr-status")) {
        return jsonResponse(estadoOcr({
          id: 1,
          ocr_status: "fallido",
          ocr_error: "provider_unavailable",
        }));
      }
      return jsonResponse({});
    });
    renderCard([photo({ id: 1, ocr_status: "ejecutando" })], { orderDone: false });
    fireEvent.click(screen.getByRole("button", { name: "Ver estado" }));

    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    fireEvent.click(screen.getByRole("button", { name: "Reintentar" }));
    expect(screen.getByText(/consume un crédito/)).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Sí, escanear" }));
    await act(async () => { await vi.advanceTimersByTimeAsync(2000); });

    expect(
      fetch.mock.calls.filter(
        ([u, o]) => o?.method === "POST" && u.includes("trigger-ocr"),
      ),
    ).toHaveLength(1);
  });

  it("pedido done: 'Ver estado' sondea fotos activas sólo con GET", async () => {
    vi.useFakeTimers();
    fetch.mockImplementation((url) => {
      if (url.includes("ocr-status")) return jsonResponse(estadoOcr({ id: 1 }));
      return jsonResponse({});
    });
    renderCard(
      [photo({ id: 1, ocr_status: "encolado" }), photo({ id: 2, ocr_status: "ejecutando" })],
      { orderDone: true },
    );
    fireEvent.click(screen.getAllByRole("button", { name: "Ver estado" })[0]);
    expect(screen.getByText(/Consultando el estado del escaneo/)).toBeTruthy();

    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });

    const statusCalls = fetch.mock.calls.filter(([u]) => u.includes("ocr-status"));
    expect(statusCalls.length).toBeGreaterThanOrEqual(2);
    expect(statusCalls.every(([u]) => u.includes("/photos/1/ocr-status"))).toBe(true);
    expect(urlsDe("POST").filter((u) => u.includes("trigger-ocr"))).toHaveLength(0);
  });
});
