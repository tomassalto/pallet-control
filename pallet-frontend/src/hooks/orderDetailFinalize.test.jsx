import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, renderHook, screen, waitFor } from "@testing-library/react";
import { QueryClientProvider } from "@tanstack/react-query";
import { ToastContainer } from "react-toastify";
import { useOrderDetailPage } from "./useOrderDetailPage";
import { createTestQueryClient } from "../test/renderWithClient";

function json(body, status = 200) {
  return Promise.resolve(
    new Response(JSON.stringify(body), {
      status,
      headers: { "Content-Type": "application/json" },
    }),
  );
}

function deferred() {
  let resolve, reject;
  const promise = new Promise((res, rej) => {
    resolve = res;
    reject = rej;
  });
  return { promise, resolve, reject };
}

const ORDER_ID = 1;

function orderPayload(status) {
  return {
    order: { id: ORDER_ID, code: "A-1", status, public_token: "tok" },
    pallets: [],
    items: [],
    tickets: [],
  };
}

/**
 * Monta useOrderDetailPage con React Query real y fetch mockeado.
 * postImpl recibe (url, options) para los POST /finalize|/reopen.
 */
function setup({ orderStatus = "open", postImpl } = {}) {
  const queryClient = createTestQueryClient();
  const calls = { orderGet: 0, canFinalizeGet: 0, finalizePost: 0, reopenPost: 0 };

  vi.stubGlobal(
    "fetch",
    vi.fn((url, options = {}) => {
      const u = String(url);
      const method = options.method || "GET";
      if (method === "POST" && u.endsWith("/finalize")) {
        calls.finalizePost += 1;
        return postImpl ? postImpl(u, options) : json({ message: "ok" });
      }
      if (method === "POST" && u.endsWith("/reopen")) {
        calls.reopenPost += 1;
        return postImpl ? postImpl(u, options) : json({ message: "ok" });
      }
      if (u.endsWith("/can-finalize")) {
        calls.canFinalizeGet += 1;
        return json({ can_finalize: true });
      }
      if (u.endsWith(`/orders/${ORDER_ID}`)) {
        calls.orderGet += 1;
        return json(orderPayload(orderStatus));
      }
      return json({ message: "nf" }, 404);
    }),
  );

  const utils = renderHook(() => useOrderDetailPage(ORDER_ID), {
    wrapper: ({ children }) => (
      <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
    ),
  });

  return { ...utils, calls, queryClient };
}

async function waitReady(result) {
  await waitFor(() => expect(result.current.canFinalize).toBe(true));
}

beforeEach(() => {
  vi.stubGlobal("fetch", vi.fn());
  vi.spyOn(window, "confirm").mockReturnValue(true);
  render(<ToastContainer />);
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe("useOrderDetailPage — finalizar pedido (H-053)", () => {
  it("no muestra éxito mientras el POST está pendiente; lo muestra tras resolver y reconcilia", async () => {
    const post = deferred();
    const { result, calls } = setup({ postImpl: () => post.promise });
    await waitReady(result);

    let done;
    act(() => {
      done = result.current.handleFinalize();
    });
    await waitFor(() => expect(calls.finalizePost).toBe(1));

    // Con el POST en vuelo no hay toast de éxito.
    expect(screen.queryByText("Pedido finalizado correctamente")).toBeNull();

    await act(async () => {
      post.resolve(json({ message: "Pedido finalizado correctamente" }));
      await done;
    });

    expect(await screen.findByText("Pedido finalizado correctamente")).toBeTruthy();
    // La mutación reconcilió el recurso: la query del pedido se refrescó.
    await waitFor(() => expect(calls.orderGet).toBeGreaterThanOrEqual(2));
  });

  it("un 409 muestra el message del backend y no éxito", async () => {
    const { result, calls } = setup({
      postImpl: () => json({ message: "El pedido ya está finalizado." }, 409),
    });
    await waitReady(result);

    await act(async () => result.current.handleFinalize());

    expect(calls.finalizePost).toBe(1);
    expect(await screen.findByText("El pedido ya está finalizado.")).toBeTruthy();
    expect(screen.queryByText("Pedido finalizado correctamente")).toBeNull();
  });

  it("un 500 muestra el mensaje genérico y no éxito", async () => {
    const { result } = setup({
      postImpl: () =>
        json({ message: "Ocurrió un error inesperado.", error_id: "e1" }, 500),
    });
    await waitReady(result);

    await act(async () => result.current.handleFinalize());

    expect(await screen.findByText("Ocurrió un error inesperado.")).toBeTruthy();
    expect(screen.queryByText("Pedido finalizado correctamente")).toBeNull();
  });

  it("un rechazo de red muestra el error y no éxito", async () => {
    const { result } = setup({
      postImpl: () => Promise.reject(new TypeError("Failed to fetch")),
    });
    await waitReady(result);

    await act(async () => result.current.handleFinalize());

    expect(await screen.findByText("Failed to fetch")).toBeTruthy();
    expect(screen.queryByText("Pedido finalizado correctamente")).toBeNull();
  });

  it("cancelar la confirmación no dispara ningún POST", async () => {
    window.confirm.mockReturnValue(false);
    const { result, calls } = setup();
    await waitReady(result);

    await act(async () => result.current.handleFinalize());

    expect(calls.finalizePost).toBe(0);
    expect(calls.reopenPost).toBe(0);
  });

  it("un segundo envío durante la espera no duplica el POST", async () => {
    const post = deferred();
    const { result, calls } = setup({ postImpl: () => post.promise });
    await waitReady(result);

    act(() => {
      result.current.handleFinalize();
      result.current.handleFinalize();
    });
    await waitFor(() => expect(calls.finalizePost).toBeGreaterThanOrEqual(1));

    // Sólo puede haber un POST en vuelo como máximo.
    expect(calls.finalizePost).toBe(1);

    await act(async () => {
      post.resolve(json({ message: "ok" }));
      await Promise.resolve();
    });
  });

  it("finalizing está activo durante el POST y se restablece al terminar", async () => {
    const post = deferred();
    const { result, calls } = setup({ postImpl: () => post.promise });
    await waitReady(result);
    expect(result.current.finalizing).toBe(false);

    let done;
    act(() => {
      done = result.current.handleFinalize();
    });
    await waitFor(() => expect(calls.finalizePost).toBe(1));
    await waitFor(() => expect(result.current.finalizing).toBe(true));

    await act(async () => {
      post.resolve(json({ message: "ok" }));
      await done;
    });
    await waitFor(() => expect(result.current.finalizing).toBe(false));
  });

  it("tras un fallo, una nueva acción confirmada envía otro POST", async () => {
    let attempt = 0;
    const { result, calls } = setup({
      postImpl: () => {
        attempt += 1;
        return attempt === 1
          ? json({ message: "Fallo simulado del servidor." }, 500)
          : json({ message: "ok" });
      },
    });
    await waitReady(result);

    // Primer intento: falla y la guardia debe liberarse.
    await act(async () => result.current.handleFinalize());
    expect(calls.finalizePost).toBe(1);
    expect(await screen.findByText("Fallo simulado del servidor.")).toBeTruthy();
    expect(result.current.finalizing).toBe(false);

    // Segundo intento confirmado: la guardia no quedó trabada.
    await act(async () => result.current.handleFinalize());
    expect(calls.finalizePost).toBe(2);
    expect(await screen.findByText("Pedido finalizado correctamente")).toBeTruthy();
  });
});

describe("useOrderDetailPage — reabrir pedido (H-053)", () => {
  it("no muestra éxito mientras el POST está pendiente; lo muestra tras resolver", async () => {
    const post = deferred();
    const { result, calls } = setup({
      orderStatus: "done",
      postImpl: () => post.promise,
    });
    // Con status done can-finalize no se consulta; esperamos la carga del pedido.
    await waitFor(() => expect(result.current.order?.status).toBe("done"));

    let done;
    act(() => {
      done = result.current.handleReopen();
    });
    await waitFor(() => expect(calls.reopenPost).toBe(1));

    expect(screen.queryByText("Pedido reabierto correctamente")).toBeNull();

    await act(async () => {
      post.resolve(json({ message: "Pedido reabierto correctamente" }));
      await done;
    });

    expect(await screen.findByText("Pedido reabierto correctamente")).toBeTruthy();
    await waitFor(() => expect(calls.orderGet).toBeGreaterThanOrEqual(2));
  });

  it("un error muestra el message y no éxito", async () => {
    const { result, calls } = setup({
      orderStatus: "done",
      postImpl: () => json({ message: "El pedido está abierto." }, 409),
    });
    await waitFor(() => expect(result.current.order?.status).toBe("done"));

    await act(async () => result.current.handleReopen());

    expect(calls.reopenPost).toBe(1);
    expect(await screen.findByText("El pedido está abierto.")).toBeTruthy();
    expect(screen.queryByText("Pedido reabierto correctamente")).toBeNull();
  });

  it("un 500 muestra el mensaje genérico y no éxito", async () => {
    const { result, calls } = setup({
      orderStatus: "done",
      postImpl: () =>
        json({ message: "Ocurrió un error inesperado.", error_id: "e2" }, 500),
    });
    await waitFor(() => expect(result.current.order?.status).toBe("done"));

    await act(async () => result.current.handleReopen());

    expect(calls.reopenPost).toBe(1);
    expect(await screen.findByText("Ocurrió un error inesperado.")).toBeTruthy();
    expect(screen.queryByText("Pedido reabierto correctamente")).toBeNull();
  });

  it("un rechazo de red muestra el error y no éxito", async () => {
    const { result, calls } = setup({
      orderStatus: "done",
      postImpl: () => Promise.reject(new TypeError("Failed to fetch")),
    });
    await waitFor(() => expect(result.current.order?.status).toBe("done"));

    await act(async () => result.current.handleReopen());

    expect(calls.reopenPost).toBe(1);
    expect(await screen.findByText("Failed to fetch")).toBeTruthy();
    expect(screen.queryByText("Pedido reabierto correctamente")).toBeNull();
  });

  it("cancelar la confirmación no dispara ningún POST", async () => {
    window.confirm.mockReturnValue(false);
    const { result, calls } = setup({ orderStatus: "done" });
    await waitFor(() => expect(result.current.order?.status).toBe("done"));

    await act(async () => result.current.handleReopen());

    expect(calls.reopenPost).toBe(0);
  });

  it("un segundo envío durante la espera no duplica el POST", async () => {
    const post = deferred();
    const { result, calls } = setup({
      orderStatus: "done",
      postImpl: () => post.promise,
    });
    await waitFor(() => expect(result.current.order?.status).toBe("done"));

    act(() => {
      result.current.handleReopen();
      result.current.handleReopen();
    });
    await waitFor(() => expect(calls.reopenPost).toBeGreaterThanOrEqual(1));

    expect(calls.reopenPost).toBe(1);

    await act(async () => {
      post.resolve(json({ message: "ok" }));
      await Promise.resolve();
    });
  });

  it("reopening está activo durante el POST y se restablece al terminar", async () => {
    const post = deferred();
    const { result, calls } = setup({
      orderStatus: "done",
      postImpl: () => post.promise,
    });
    await waitFor(() => expect(result.current.order?.status).toBe("done"));
    expect(result.current.reopening).toBe(false);

    let done;
    act(() => {
      done = result.current.handleReopen();
    });
    await waitFor(() => expect(calls.reopenPost).toBe(1));
    await waitFor(() => expect(result.current.reopening).toBe(true));

    await act(async () => {
      post.resolve(json({ message: "ok" }));
      await done;
    });
    await waitFor(() => expect(result.current.reopening).toBe(false));
  });

  it("tras un fallo, una nueva acción confirmada envía otro POST", async () => {
    let attempt = 0;
    const { result, calls } = setup({
      orderStatus: "done",
      postImpl: () => {
        attempt += 1;
        return attempt === 1
          ? json({ message: "Fallo simulado del servidor." }, 500)
          : json({ message: "ok" });
      },
    });
    await waitFor(() => expect(result.current.order?.status).toBe("done"));

    await act(async () => result.current.handleReopen());
    expect(calls.reopenPost).toBe(1);
    expect(await screen.findByText("Fallo simulado del servidor.")).toBeTruthy();
    expect(result.current.reopening).toBe(false);

    await act(async () => result.current.handleReopen());
    expect(calls.reopenPost).toBe(2);
    expect(await screen.findByText("Pedido reabierto correctamente")).toBeTruthy();
  });
});
