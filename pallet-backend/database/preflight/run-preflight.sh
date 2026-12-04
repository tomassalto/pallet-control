#!/usr/bin/env bash
# run-preflight.sh — envoltorio reproducible del diagnóstico preflight.sql.
#
# Ejecuta el comando recibido (normalmente `psql -X ... -f preflight.sql`)
# conservando stdout y stderr juntos en el log indicado, y PROPAGA el
# código de salida real al invocador:
#   - falla si el comando (psql) termina con código distinto de 0;
#   - falla si `tee` no pudo escribir el log o si la anotación final del
#     log falla (evidencia incompleta cuenta como fallo);
#   - el estado de cada etapa se captura en PIPESTATUS inmediatamente
#     después del pipeline, antes de cualquier otro comando, de modo que
#     los comandos de logging posteriores no pueden pisarlo.
#
# Uso:
#   ./run-preflight.sh <archivo-log> [--] <comando> [args...]
#
# Ejemplo (ver GUIA.md §3.4):
#   EV="preflight-$(date +%Y%m%d-%H%M%S)-<base>.log"
#   ./pallet-backend/database/preflight/run-preflight.sh "$EV" -- \
#     psql -X -v ON_ERROR_STOP=1 \
#       -v esperado_base=<base> -v esperado_usuario=<rol> \
#       -v esperado_host=<ip> -v esperado_puerto=<puerto> \
#       -v esperado_esquema=<esquema> -v esperado_version=<mayor.menor> \
#       "host=<host> port=<puerto> dbname=<base> user=<usuario> sslmode=require" \
#       -f pallet-backend/database/preflight/preflight.sql
#
# El log termina con dos líneas de anotación:
#   exit_cmd=<código real del comando>   exit_tee=<código de tee>
# y el script devuelve el PRIMER código distinto de 0 encontrado
# (o 0 si todas las etapas tuvieron éxito).
#
# Variante validada: bash (Git Bash) + psql 17.12 — ver GUIA.md §5.

set -u

uso="uso: $0 <archivo-log> [--] <comando> [args...]"
if [ "$#" -lt 2 ]; then
  echo "$uso" >&2
  exit 64
fi

log="$1"
shift
if [ "${1:-}" = "--" ]; then
  shift
fi
if [ "$#" -eq 0 ]; then
  echo "$uso" >&2
  exit 64
fi

# stdout+stderr del comando → terminal y log, en vivo.
"$@" 2>&1 | tee "$log"
# PIPESTATUS se captura como primer paso posterior al pipeline:
# [0] = comando (psql), [1] = tee. Ningún comando intermedio puede
# alterar esta captura.
st_cmd=("${PIPESTATUS[@]}")

# Anotación final de la evidencia (stdout y log). Su propio estado se
# captura igual, antes de calcular el código de retorno.
printf 'exit_cmd=%s\nexit_tee=%s\n' "${st_cmd[0]:-127}" "${st_cmd[1]:-127}" \
  | tee -a "$log"
st_note=("${PIPESTATUS[@]}")

rc=0
for s in "${st_cmd[@]}" "${st_note[@]}"; do
  if [ "$s" != "0" ]; then
    rc="$s"
    break
  fi
done

exit "$rc"
