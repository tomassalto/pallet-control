# Paquete aprobado importado — no ejecutado en producción

Copia byte a byte de los 23 archivos del manifiesto externo aprobado:
`f78b9cecefeed16554facc0b5ad35711ba5722742b18d9c689c88c5eaf0c6195`.
Origen local: `C:/Users/tomis/Documents/pallet-prod-backup-prep/`.
La importación del 2026-12-07 verifica cada hash y no incluye runs, claves, fotos,
dumps, `.env` ni exports. INFORME-CORRECCIONES es el informe saneado de los ensayos,
no evidencia de un backup productivo. LEEME y ejemplos conservan rutas históricas;
no son configuración actual ni instrucciones para ejecutarlos sin preparación.
Gitattributes conserva CRLF y un espacio final heredado en un comentario de
psql-readonly.php; la excepción de whitespace se limita a ese archivo aprobado.

Aplicación en este repo: DO-DR, SEC-DATA y runbook de producción. Antes de una
ventana, preparar fuera de Git una configuración con rutas absolutas válidas al
checkout, backend/vendor, binarios, credenciales, runRoot y keyRoot privados.
Revalidar identidad, destinos nominales y aislamiento. No ejecutar directamente
los ejemplos: conservan rutas de otro worktree y necesitan adaptarse. php-dr.ini
está orientado a Windows/PHP 8.4 local; comprobar extensiones, ACL y CA antes de uso.

Los ensayos ficticios y negativos reportados por el paquete se preservan como
historia. La importación sólo acredita proveniencia, escaneo acotado y sintaxis;
no reejecuta todos los ensayos ni acredita WINDOW_OK_VALIDACION integral o DO-DR
productivo. Cambiar ubicación no concede autorización para DB/R2/Render.

Destino offsite elegido por el usuario: carpeta privada de Drive **Pallet Control
- Backups cifrados**. Custodia de claves: gestor de contraseñas separado de Drive.
La elección no prueba que existan copias ni que se pueda recuperar la clave.
Validar acceso real durante la preparación autorizada. Los 12 objetos sin
referencia se preservan aparte, sin nuevas referencias ni decisión de borrado;
GAP-RETENTION sigue abierto.
