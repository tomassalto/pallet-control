import { Link } from "react-router-dom";
import Button from "../ui/Button";

/**
 * Estado recuperable de sesión (H-056): /auth/me falló por un error
 * transitorio —5xx con respuesta, timeout o corte de red sin respuesta, o
 * una respuesta exitosa sin identidad válida— y el token se conservó,
 * pero la identidad todavía no está confirmada. No se muestran datos
 * privados ni roles; la salida es reintentar la verificación o ir a
 * /login para ingresar con otra cuenta.
 */
export default function SessionUnavailable({ checking = false, onRetry }) {
  return (
    <div
      role="alert"
      className="mx-auto mt-10 w-full max-w-md rounded-2xl border border-gray-200 bg-white p-6 text-center shadow-sm dark:border-gray-700 dark:bg-gray-900"
    >
      <h2 className="text-lg font-bold text-gray-900 dark:text-white">
        No pudimos verificar tu sesión
      </h2>
      <p className="mt-2 text-sm text-gray-600 dark:text-gray-300">
        No pudimos confirmar tu sesión con el servidor. Puede ser un problema
        temporal de conexión o del servicio; tu sesión sigue guardada en este
        dispositivo y podés reintentar sin volver a iniciar sesión.
      </p>
      <div className="mt-5 flex flex-col items-center gap-3">
        <Button
          text={checking ? "Verificando…" : "Reintentar"}
          // H-UI-1: aria-disabled en lugar de disabled — un botón disabled
          // pierde el foco al activarse por teclado y no lo recupera. Con
          // aria-disabled sigue enfocable y anunciado; el guard bloquea
          // reactivaciones mientras la verificación está en vuelo.
          aria-disabled={checking}
          onClick={() => {
            if (!checking) onRetry?.();
          }}
          className={
            checking ? "w-full opacity-60 cursor-not-allowed" : "w-full"
          }
        />
        <Link
          to="/login"
          className="text-sm text-gray-500 hover:text-gray-900 hover:underline dark:text-gray-400 dark:hover:text-white"
        >
          ¿Querés ingresar con otra cuenta? Iniciá sesión
        </Link>
      </div>
    </div>
  );
}
