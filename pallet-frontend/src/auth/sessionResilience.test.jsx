import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { QueryClientProvider, useQuery } from "@tanstack/react-query";
import { ToastContainer } from "react-toastify";
import { ThemeProvider } from "../context/ThemeContext";
import Login from "../pages/Login";
import RequireAuth from "./RequireAuth";
import SessionUnavailable from "./SessionUnavailable";
import { AuthProvider } from "./AuthContext";
import { useAuth } from "../hooks/useAuth";
import { createTestQueryClient } from "../test/renderWithClient";

// Regresión de H-056: un fallo transitorio de GET /auth/me (5xx, timeout o
// corte de red) no debe destruir el token ni la sesión en el arranque.
// El cliente API real y fetch controlado; sin mocks del contexto.

function respond(body, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function json(body, status = 200) {
  return Promise.resolve(respond(body, status));
}

// Vista protegida con una query privada: si se montara, expondría datos.
function VistaPrivada() {
  const { data } = useQuery({
    queryKey: ["privado"],
    queryFn: () => Promise.resolve({ dato: "DATO PRIVADO" }),
  });
  return (
    <>
      <p>CONTENIDO PROTEGIDO</p>
      <p>{data?.dato ?? "cargando"}</p>
    </>
  );
}

// Sonda fuera de las rutas: refleja el user del contexto en pantalla.
function AuthProbe({ onAuth }) {
  const auth = useAuth();
  onAuth?.(auth);
  return <p data-testid="sonda">{auth.user?.email ?? "sin-usuario"}</p>;
}

function renderApp({ initial = "/", onAuth, queryClient } = {}) {
  const qc = queryClient ?? createTestQueryClient();
  render(
    <MemoryRouter initialEntries={[initial]}>
      <QueryClientProvider client={qc}>
        <AuthProvider>
          <ThemeProvider>
            <AuthProbe onAuth={onAuth} />
            <Routes>
              <Route path="/login" element={<Login />} />
              <Route
                path="/"
                element={
                  <RequireAuth>
                    <VistaPrivada />
                  </RequireAuth>
                }
              />
            </Routes>
            <ToastContainer />
          </ThemeProvider>
        </AuthProvider>
      </QueryClientProvider>
    </MemoryRouter>,
  );
  return qc;
}

function stubCacheStorage(existing = ["api-cache", "photos-cache"]) {
  const deleted = [];
  vi.stubGlobal("caches", {
    keys: vi.fn(async () => existing),
    delete: vi.fn(async (name) => (deleted.push(name), true)),
  });
  return deleted;
}

// Contrato real de GET /auth/me (AuthController::me): { user: User } con
// id numérico, name y email siempre presentes.
const USUARIO = { id: 1, name: "Ana", email: "a@b.c", role: "admin" };

beforeEach(() => {
  vi.stubGlobal("fetch", vi.fn());
});

afterEach(() => {
  vi.unstubAllGlobals();
});

describe("H-056: /auth/me con fallo transitorio conserva la sesión", () => {
  it("un 500 con respuesta conserva el token y muestra reintento manual", async () => {
    localStorage.setItem("token", "tok-1");
    fetch.mockImplementation((url) =>
      url.includes("/auth/me")
        ? json({ message: "Error interno" }, 500)
        : json({ message: "nf" }, 404),
    );

    renderApp();

    expect(
      await screen.findByRole("button", { name: "Reintentar" }),
    ).toBeTruthy();
    expect(localStorage.getItem("token")).toBe("tok-1");
    // Identidad no confirmada: sin usuario, sin contenido privado y sin
    // redirección a /login (booting ya terminó).
    expect(screen.getByTestId("sonda").textContent).toBe("sin-usuario");
    expect(screen.queryByText("CONTENIDO PROTEGIDO")).toBeNull();
    expect(screen.queryByText("DATO PRIVADO")).toBeNull();
    expect(screen.queryByPlaceholderText("Email")).toBeNull();
  });

  it("un fallo de red sin respuesta HTTP conserva el token y muestra reintento", async () => {
    localStorage.setItem("token", "tok-1");
    fetch.mockImplementation(() =>
      Promise.reject(new TypeError("Failed to fetch")),
    );

    renderApp();

    expect(
      await screen.findByRole("button", { name: "Reintentar" }),
    ).toBeTruthy();
    expect(localStorage.getItem("token")).toBe("tok-1");
    expect(screen.getByTestId("sonda").textContent).toBe("sin-usuario");
    expect(screen.queryByText("CONTENIDO PROTEGIDO")).toBeNull();
    expect(screen.queryByPlaceholderText("Email")).toBeNull();
  });

  it("un timeout real de /auth/me (AbortController a los 15s) conserva el token", async () => {
    vi.useFakeTimers();
    localStorage.setItem("token", "tok-1");
    // fetch controlado que rechaza como el navegador real ante el abort.
    fetch.mockImplementation(
      (_url, options) =>
        new Promise((_, reject) => {
          options.signal.addEventListener("abort", () =>
            reject(
              new DOMException("The operation was aborted.", "AbortError"),
            ),
          );
        }),
    );

    renderApp();

    await act(async () => {
      await vi.advanceTimersByTimeAsync(15_000);
    });

    expect(
      screen.getByRole("button", { name: "Reintentar" }),
    ).toBeTruthy();
    expect(localStorage.getItem("token")).toBe("tok-1");
    expect(screen.getByTestId("sonda").textContent).toBe("sin-usuario");
    expect(screen.queryByText("CONTENIDO PROTEGIDO")).toBeNull();
  });

  it("el reintento manual confirma la identidad y monta la pantalla privada", async () => {
    localStorage.setItem("token", "tok-1");
    let meCalls = 0;
    fetch.mockImplementation((url) => {
      if (url.includes("/auth/me")) {
        meCalls += 1;
        return meCalls === 1
          ? json({ message: "Error interno" }, 500)
          : json({ user: USUARIO });
      }
      return json({ message: "nf" }, 404);
    });

    const user = userEvent.setup();
    renderApp();

    await user.click(
      await screen.findByRole("button", { name: "Reintentar" }),
    );

    expect(await screen.findByText("CONTENIDO PROTEGIDO")).toBeTruthy();
    expect(await screen.findByText("DATO PRIVADO")).toBeTruthy();
    expect(screen.getByTestId("sonda").textContent).toBe("a@b.c");
    expect(localStorage.getItem("token")).toBe("tok-1");
    expect(meCalls).toBe(2);
  });

  it("un reintento que responde 401 cierra la sesión por la autoridad única", async () => {
    localStorage.setItem("token", "tok-1");
    const deletedCaches = stubCacheStorage();
    let meCalls = 0;
    fetch.mockImplementation((url) =>
      url.includes("/auth/me")
        ? (++meCalls === 1
            ? json({ message: "Error interno" }, 500)
            : json({ message: "Unauthenticated." }, 401))
        : json({ message: "nf" }, 404),
    );

    const user = userEvent.setup();
    renderApp();

    await user.click(
      await screen.findByRole("button", { name: "Reintentar" }),
    );

    expect(await screen.findByText("Iniciar sesión")).toBeTruthy();
    expect(localStorage.getItem("token")).toBeNull();
    expect(screen.getByTestId("sonda").textContent).toBe("sin-usuario");
    expect(screen.queryByText("CONTENIDO PROTEGIDO")).toBeNull();
    await waitFor(() =>
      expect(deletedCaches.sort()).toEqual(["api-cache", "photos-cache"]),
    );
  });

  it("el reintento no admite envíos simultáneos", async () => {
    localStorage.setItem("token", "tok-1");
    let meCalls = 0;
    const pendientes = [];
    fetch.mockImplementation((url) => {
      if (url.includes("/auth/me")) {
        meCalls += 1;
        if (meCalls === 1) return json({ message: "Error interno" }, 500);
        return new Promise((resolve) => pendientes.push(resolve));
      }
      return json({ message: "nf" }, 404);
    });

    let auth;
    renderApp({ onAuth: (a) => (auth = a) });
    await screen.findByRole("button", { name: "Reintentar" });

    // Dos invocaciones seguidas comparten la misma verificación en vuelo.
    await act(async () => {
      auth.retrySession();
      auth.retrySession();
    });
    expect(meCalls).toBe(2);

    await act(async () => {
      pendientes[0](respond({ user: USUARIO }));
    });
    expect(await screen.findByText("CONTENIDO PROTEGIDO")).toBeTruthy();
    expect(meCalls).toBe(2);
  });

  it("un logout durante una verificación pendiente no restaura la sesión", async () => {
    localStorage.setItem("token", "tok-viejo");
    let resolveMe;
    fetch.mockImplementation((url) =>
      url.includes("/auth/me")
        ? new Promise((resolve) => (resolveMe = resolve))
        : url.includes("/auth/logout")
          ? json({ message: "Sesión cerrada." })
          : json({ message: "nf" }, 404),
    );

    let auth;
    renderApp({ onAuth: (a) => (auth = a) });

    await act(async () => {
      await auth.logout();
    });
    expect(localStorage.getItem("token")).toBeNull();

    // La respuesta tardía de /auth/me no debe reabrir la sesión cerrada.
    await act(async () => {
      resolveMe(respond({ user: { id: 1, name: "Viejo", email: "viejo@b.c" } }));
    });
    await act(async () => {});

    expect(screen.getByTestId("sonda").textContent).toBe("sin-usuario");
    expect(localStorage.getItem("token")).toBeNull();
  });

  it("una respuesta tardía de /auth/me no pisa una sesión nueva", async () => {
    localStorage.setItem("token", "tok-viejo");
    let resolveMe;
    fetch.mockImplementation((url) =>
      url.includes("/auth/me")
        ? new Promise((resolve) => (resolveMe = resolve))
        : url.includes("/auth/login")
          ? json({ token: "tok-nuevo", user: { id: 2, name: "Beto", email: "n@b.c" } })
          : json({ message: "nf" }, 404),
    );

    let auth;
    renderApp({ onAuth: (a) => (auth = a) });

    await act(async () => {
      await auth.login("n@b.c", "secreto");
    });
    expect(localStorage.getItem("token")).toBe("tok-nuevo");
    expect(screen.getByTestId("sonda").textContent).toBe("n@b.c");

    await act(async () => {
      resolveMe(respond({ user: { id: 1, name: "Viejo", email: "viejo@b.c" } }));
    });
    await act(async () => {});

    expect(screen.getByTestId("sonda").textContent).toBe("n@b.c");
    expect(localStorage.getItem("token")).toBe("tok-nuevo");
  });
});

describe("H-056: semántica conservada fuera del alcance", () => {
  it("un 403 de /auth/me mantiene el cierre de sesión actual", async () => {
    localStorage.setItem("token", "tok-1");
    fetch.mockImplementation((url) =>
      url.includes("/auth/me")
        ? json({ message: "Forbidden" }, 403)
        : json({ message: "nf" }, 404),
    );

    renderApp();

    expect(await screen.findByText("Iniciar sesión")).toBeTruthy();
    expect(localStorage.getItem("token")).toBeNull();
    expect(screen.queryByRole("button", { name: "Reintentar" })).toBeNull();
  });

  it("un 401 de /auth/me en el arranque cierra la sesión como antes", async () => {
    localStorage.setItem("token", "tok-viejo");
    fetch.mockImplementation((url) =>
      url.includes("/auth/me")
        ? json({ message: "Unauthenticated." }, 401)
        : json({ message: "nf" }, 404),
    );

    renderApp();

    expect(await screen.findByText("Iniciar sesión")).toBeTruthy();
    expect(localStorage.getItem("token")).toBeNull();
    expect(screen.queryByRole("button", { name: "Reintentar" })).toBeNull();
  });

  it("un 200 sin usuario válido no confirma identidad y ofrece reintento", async () => {
    localStorage.setItem("token", "tok-1");
    fetch.mockImplementation((url) =>
      url.includes("/auth/me") ? json({}) : json({ message: "nf" }, 404),
    );

    renderApp();

    expect(
      await screen.findByRole("button", { name: "Reintentar" }),
    ).toBeTruthy();
    expect(localStorage.getItem("token")).toBe("tok-1");
    expect(screen.getByTestId("sonda").textContent).toBe("sin-usuario");
    expect(screen.queryByText("CONTENIDO PROTEGIDO")).toBeNull();
  });
});

describe("H-056: contrato de identidad de /auth/me", () => {
  it("un 200 con usuario válido confirma identidad y monta la pantalla privada", async () => {
    localStorage.setItem("token", "tok-1");
    fetch.mockImplementation((url) =>
      url.includes("/auth/me")
        ? json({ user: USUARIO })
        : json({ message: "nf" }, 404),
    );

    renderApp();

    expect(await screen.findByText("CONTENIDO PROTEGIDO")).toBeTruthy();
    expect(screen.getByTestId("sonda").textContent).toBe("a@b.c");
    expect(localStorage.getItem("token")).toBe("tok-1");
  });

  // Un 200 truthy no basta: el contrato real exige un User con id
  // numérico, name y email. Cualquier otra forma no confirma identidad.
  const CUERPOS_INVALIDOS = [
    ["objeto sin user", {}],
    ["user vacío", { user: {} }],
    ["user array", { user: [] }],
    ["user string", { user: "usuario" }],
    ["user nulo", { user: null }],
    ["user sin name", { user: { id: 1, email: "a@b.c" } }],
    ["user sin email", { user: { id: 1, name: "Ana" } }],
    [
      "user con id no numérico",
      { user: { id: "1", name: "Ana", email: "a@b.c" } },
    ],
  ];

  it.each(CUERPOS_INVALIDOS)(
    "un 200 con %s no confirma identidad: token conservado, sin privado, reintento",
    async (_caso, body) => {
      localStorage.setItem("token", "tok-1");
      fetch.mockImplementation((url) =>
        url.includes("/auth/me")
          ? json(body)
          : json({ message: "nf" }, 404),
      );

      renderApp();

      expect(
        await screen.findByRole("button", { name: "Reintentar" }),
      ).toBeTruthy();
      expect(localStorage.getItem("token")).toBe("tok-1");
      expect(screen.getByTestId("sonda").textContent).toBe("sin-usuario");
      expect(screen.queryByText("CONTENIDO PROTEGIDO")).toBeNull();
      expect(screen.queryByPlaceholderText("Email")).toBeNull();
    },
  );

  it("el reintento tras un 200 inválido confirma la identidad", async () => {
    localStorage.setItem("token", "tok-1");
    let meCalls = 0;
    fetch.mockImplementation((url) => {
      if (url.includes("/auth/me")) {
        meCalls += 1;
        return meCalls === 1 ? json({ user: {} }) : json({ user: USUARIO });
      }
      return json({ message: "nf" }, 404);
    });

    const user = userEvent.setup();
    renderApp();

    await user.click(
      await screen.findByRole("button", { name: "Reintentar" }),
    );

    expect(await screen.findByText("CONTENIDO PROTEGIDO")).toBeTruthy();
    expect(screen.getByTestId("sonda").textContent).toBe("a@b.c");
    expect(meCalls).toBe(2);
  });
});

describe("H-056: errores HTTP fuera de la excepción conservan el cierre previo", () => {
  // La excepción de H-056 cubre sólo 5xx, fallos sin respuesta y 200
  // inválido. Otros errores HTTP (incluidos otros 4xx) cierran sesión como
  // antes del bloque: token eliminado y redirección a /login.
  it.each([400, 404, 422])(
    "un %i de /auth/me ejecuta endSession como antes, sin estado degradado",
    async (status) => {
      localStorage.setItem("token", "tok-1");
      fetch.mockImplementation((url) =>
        url.includes("/auth/me")
          ? json({ message: "Error" }, status)
          : json({ message: "nf" }, 404),
      );

      renderApp();

      expect(await screen.findByText("Iniciar sesión")).toBeTruthy();
      expect(localStorage.getItem("token")).toBeNull();
      expect(screen.queryByRole("button", { name: "Reintentar" })).toBeNull();
      expect(screen.queryByText("CONTENIDO PROTEGIDO")).toBeNull();
      expect(screen.getByTestId("sonda").textContent).toBe("sin-usuario");
    },
  );
});

describe("H-056/H-UI-1: Reintentar conserva el foco y un solo envío", () => {
  // jsdom no reproduce el comportamiento nativo de foco (un <button disabled>
  // sí pierde el foco en navegadores reales): la comprobación de foco en
  // navegador queda en la evidencia del harness CDP. Acá se fija el
  // contrato accesible: sin disabled nativo, aria-disabled refleja el estado
  // y el guard impide reactivaciones durante la verificación.
  it("el botón usa aria-disabled (no disabled nativo) y bloquea activación durante checking", async () => {
    const onRetry = vi.fn();
    const user = userEvent.setup();
    const { rerender } = render(
      <MemoryRouter>
        <SessionUnavailable checking={false} onRetry={onRetry} />
      </MemoryRouter>,
    );

    const idle = screen.getByRole("button", { name: "Reintentar" });
    expect(idle.disabled).toBe(false);
    expect(idle.getAttribute("aria-disabled")).toBe("false");

    await user.click(idle);
    expect(onRetry).toHaveBeenCalledTimes(1);

    rerender(
      <MemoryRouter>
        <SessionUnavailable checking={true} onRetry={onRetry} />
      </MemoryRouter>,
    );

    const busy = screen.getByRole("button", { name: "Verificando…" });
    // Sin disabled nativo: el botón sigue enfocable y activable por teclado.
    expect(busy.disabled).toBe(false);
    expect(busy.getAttribute("aria-disabled")).toBe("true");

    // Click y Enter durante el vuelo no deben re-enviar la verificación.
    await user.click(busy);
    await user.keyboard("{Enter}");
    expect(onRetry).toHaveBeenCalledTimes(1);
  });

  it("tras una verificación fallida el botón vuelve a habilitar la activación", async () => {
    localStorage.setItem("token", "tok-1");
    let meCalls = 0;
    const pendientes = [];
    fetch.mockImplementation((url) => {
      if (url.includes("/auth/me")) {
        meCalls += 1;
        if (meCalls === 1) return json({ message: "Error interno" }, 500);
        return new Promise((resolve) => pendientes.push(resolve));
      }
      return json({ message: "nf" }, 404);
    });

    const user = userEvent.setup();
    renderApp();

    await user.click(
      await screen.findByRole("button", { name: "Reintentar" }),
    );

    const busy = await screen.findByRole("button", { name: "Verificando…" });
    expect(busy.disabled).toBe(false);
    expect(busy.getAttribute("aria-disabled")).toBe("true");

    // Activaciones repetidas durante el vuelo: sin solicitudes extra.
    await user.click(busy);
    await user.keyboard("{Enter}");
    expect(meCalls).toBe(2);

    await act(async () => {
      pendientes[0](respond({ message: "Error interno" }, 500));
    });

    const retry = await screen.findByRole("button", { name: "Reintentar" });
    expect(retry.disabled).toBe(false);
    expect(retry.getAttribute("aria-disabled")).toBe("false");

    // Nueva falla resuelta: la siguiente activación sí verifica de nuevo.
    pendientes.length = 0;
    fetch.mockImplementation((url) => {
      if (url.includes("/auth/me")) {
        meCalls += 1;
        return meCalls <= 2
          ? json({ message: "Error interno" }, 500)
          : json({ user: USUARIO });
      }
      return json({ message: "nf" }, 404);
    });
    await user.click(retry);
    expect(await screen.findByText("CONTENIDO PROTEGIDO")).toBeTruthy();
    expect(meCalls).toBe(3);
  });
});
