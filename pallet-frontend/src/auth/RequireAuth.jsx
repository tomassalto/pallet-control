import { Navigate } from "react-router-dom";
import { useAuth } from "../hooks/useAuth";
import { PageSpinner } from "../ui/Spinner";
import SessionUnavailable from "./SessionUnavailable";

export default function RequireAuth({ children }) {
  const { user, booting, sessionError, sessionChecking, retrySession } =
    useAuth();

  // Mientras el contexto verifica el token con /auth/me, no redirigir todavía
  if (booting) return <PageSpinner />;

  // Identidad confirmada: montar la pantalla privada.
  if (user) return children;

  // Token conservado pero sesión sin confirmar (H-056): estado
  // recuperable con reintento manual. Nunca se monta contenido privado.
  if (sessionError) {
    return (
      <SessionUnavailable checking={sessionChecking} onRetry={retrySession} />
    );
  }

  return <Navigate to="/login" replace />;
}
