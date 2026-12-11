import { useCallback, useEffect, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { apiGet, apiPost, setOnUnauthorized } from "../api/client";
import { clearPrivateCaches } from "./privateCaches";
import { toastError } from "../ui/toast";
import { AuthContext } from "./AuthContextValue";

// Contrato real de GET /auth/me (AuthController::me): { user: User }.
// El modelo serializa id numérico, name y email siempre presentes; un
// cuerpo truthy con otra forma no confirma identidad.
function isValidUser(user) {
  return (
    user !== null &&
    typeof user === "object" &&
    !Array.isArray(user) &&
    typeof user.id === "number" &&
    typeof user.name === "string" &&
    user.name.length > 0 &&
    typeof user.email === "string" &&
    user.email.length > 0
  );
}

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null);
  const [booting, setBooting] = useState(true);
  // H-056: hay token pero /auth/me falló de forma transitoria (5xx,
  // timeout o corte de red sin respuesta HTTP, o 200 con identidad
  // inválida). El token se conserva pero
  // NO acredita sesión: no se publica user ni se montan pantallas
  // privadas hasta que una verificación responda 200 con usuario.
  const [sessionError, setSessionError] = useState(false);
  const [sessionChecking, setSessionChecking] = useState(false);
  // Una sola verificación en vuelo: el arranque, el doble montaje de
  // StrictMode y el reintento manual comparten la misma promesa.
  const checkInFlight = useRef(null);
  // AuthProvider vive dentro de QueryClientProvider (main.jsx).
  const queryClient = useQueryClient();

  // Única autoridad de invalidación de sesión: un 401 autenticado
  // (registrado en api/client) o un logout terminan acá. Idempotente.
  // También purga las caches privadas del service worker (H-051): Cache
  // Storage no se limpia solo y sobreviviría al cambio de usuario en un
  // dispositivo compartido. Es fire-and-forget a propósito: el borrado
  // es inherentemente asíncrono y la barrera para una identidad nueva ya
  // la dan el bootstrap y login/register, que sí esperan la purga.
  // clearPrivateCaches nunca rechaza, así que no puede romper el cierre
  // de sesión en navegadores sin Cache API.
  const endSession = useCallback(() => {
    localStorage.removeItem("token");
    queryClient.cancelQueries();
    queryClient.clear();
    setUser(null);
    setSessionError(false);
    void clearPrivateCaches();
  }, [queryClient]);

  useEffect(() => {
    setOnUnauthorized(endSession);
    return () => setOnUnauthorized(null);
  }, [endSession]);

  // Verifica la identidad contra GET /auth/me. La excepción de H-056 es
  // acotada: sólo los fallos transitorios previstos —sin respuesta HTTP
  // (red, timeout, abort) o 5xx— y el 200 con identidad inválida según el
  // contrato conservan el token y dejan sessionError para que RequireAuth
  // muestre el estado recuperable. Un 401 (ya gestionado por el cliente
  // API vía onUnauthorized), un 403 y cualquier otro error HTTP ejecutan
  // endSession, igual que antes del bloque. Las respuestas tardías se
  // descartan si el token cambió o la sesión se cerró mientras tanto:
  // nunca restauran una sesión cerrada ni pisan una sesión nueva.
  const refreshMe = useCallback(() => {
    if (checkInFlight.current) return checkInFlight.current;

    const token = localStorage.getItem("token");
    if (!token) return Promise.resolve();

    setSessionChecking(true);
    const check = (async () => {
      try {
        const data = await apiGet("/auth/me");
        if (localStorage.getItem("token") !== token) return;
        if (isValidUser(data?.user)) {
          setUser(data.user);
          setSessionError(false);
        } else {
          // 200 sin identidad válida según el contrato: no confirma sesión.
          setSessionError(true);
        }
      } catch (err) {
        if (localStorage.getItem("token") !== token) return;
        const status = err?.response?.status;
        const transient =
          err?.response == null ||
          (typeof status === "number" && status >= 500 && status < 600);
        if (transient) {
          setSessionError(true);
        } else {
          endSession();
        }
      } finally {
        checkInFlight.current = null;
        setSessionChecking(false);
      }
    })();
    checkInFlight.current = check;
    return check;
  }, [endSession]);

  useEffect(() => {
    (async () => {
      await refreshMe();
      setBooting(false);
    })();
  }, [refreshMe]);

  async function login(email, password) {
    const data = await apiPost("/auth/login", { email, password });
    // Barrera ante cambio de usuario en el mismo dispositivo (H-051): la
    // identidad nueva no se publica hasta que termine la purga privada.
    // El catch evita que una Cache API rota bloquee el login.
    await clearPrivateCaches().catch(() => {});
    localStorage.setItem("token", data.token);
    setUser(data.user);
    setSessionError(false);
    return data.user;
  }

  /**
   * register() devuelve siempre { autoLogin: true, user }: el backend
   * auto-verifica el email y devuelve token en todos los registros.
   */
  async function register(name, email, password, password_confirmation) {
    const data = await apiPost("/auth/register", {
      name,
      email,
      password,
      password_confirmation,
    });

    // Misma barrera que login (H-051): la identidad nueva no se publica
    // hasta que termine la purga privada.
    await clearPrivateCaches().catch(() => {});
    localStorage.setItem("token", data.token);
    setUser(data.user);
    setSessionError(false);
    return { autoLogin: true, user: data.user };
  }

  async function logout() {
    try {
      await apiPost("/auth/logout", {});
    } catch (e) {
      toastError(e?.message || "Error en logout");
    } finally {
      endSession();
    }
  }

  return (
    <AuthContext.Provider
      value={{
        user,
        booting,
        sessionError,
        sessionChecking,
        login,
        register,
        logout,
        retrySession: refreshMe,
      }}
    >
      {children}
    </AuthContext.Provider>
  );
}
