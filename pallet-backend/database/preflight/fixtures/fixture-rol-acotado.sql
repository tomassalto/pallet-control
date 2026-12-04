-- Rol de diagnóstico con permisos insuficientes para los chequeos de
-- datos: conecta y lee `migrations` + catálogos (públicos), pero NO tiene
-- SELECT sobre las tablas de negocio. Sirve para demostrar que el comando
-- documentado devuelve fallo técnico (exit != 0) y conserva el ERROR en
-- la evidencia cuando los permisos no alcanzan.
--
-- Ejecutar UNA vez por clúster (el rol es global, no por base). Las bases
-- del laboratorio usan autenticación trust: el rol no necesita password.
-- Para usarlo: conectar como pf_sin_lectura y pasar
--   -v esperado_usuario=pf_sin_lectura
-- El diagnóstico superará identidad y secciones 2-4, y fallará en la
-- sección 3 (volúmenes) o 5 con ERROR permission denied.
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pf_sin_lectura') THEN
    CREATE ROLE pf_sin_lectura LOGIN;
  END IF;
END $$;
GRANT USAGE ON SCHEMA public TO pf_sin_lectura;
GRANT SELECT ON migrations TO pf_sin_lectura;
