# Probe de transporte Guzzle

Comprueba el transporte HTTP real de Guzzle (ext-curl) dentro de la imagen de
producción, con un fixture HTTP en loopback. Cierra la verificación de
compatibilidad Guzzle/libcurl pendiente del bloque `composer-security-followup`.

## Archivos

- `probe.php` — cliente: ejecuta los escenarios y emite JSON por escenario más
  un resumen final. Exit 0 si todo pasa, 1 si algún escenario falla.
- `fixture-server.php` — servidor HTTP/1.1 mínimo en `127.0.0.1` (keep-alive,
  `Expect: 100-continue`, rutas `/ok`, `/echo`, `/upload`, `/drop`,
  `/upload-drop`). Sin DB, filesystem persistente, red externa ni secretos.

## Precondición de transporte

Antes de correr escenarios el probe exige las capacidades efectivas de ambos
caminos cURL y aborta con diagnóstico (exit 1) si falta alguna:

- `extension_loaded('curl')`, `curl_version()` operativa y
  `CURLOPT_CUSTOMREQUEST` definida.
- Las funciones `curl_*` que Guzzle invoca en el camino síncrono
  (`curl_exec`, `curl_errno`, `curl_init`, `curl_setopt`, `curl_error`,
  `curl_getinfo`, `curl_close`, `curl_reset`), en el asíncrono
  (`curl_multi_init/add_handle/exec/info_read/select/remove_handle/close/
  setopt/strerror`) y `curl_version`.
- Que el handler efectivo del `Client` por defecto resuelva a
  `CurlMultiHandler` y `CurlHandler` (se desenvuelve el `HandlerStack`).

`extension_loaded('curl')` por sí solo no alcanza: `disable_functions`
puede dejar la extensión cargada y `Utils::chooseHandler()` cae a
`StreamHandler`, con lo que el probe validaría streams y no
`curl_exec`/`curl_multi`. En ese caso el registro `precondition` falla y no
se ejecuta ningún escenario.

## Escenarios

| ID | Qué verifica | Camino Guzzle |
|---|---|---|
| S0 | 5 GET /ok secuenciales, mismo cliente | síncrono (`curl_exec`) |
| S1 | 2 async secuenciales + 3 async concurrentes | async (`curl_multi`) |
| S2 | POST /echo con cuerpo, integridad sha256 | sync + async |
| S3 | Upload de archivo ficticio de 256 KiB por stream | sync + async |
| S4 | `/drop` (cierre sin respuesta), excepción de transporte validada y recuperación | sync + async |
| S5 | `/upload-drop` (upload cortado), excepción validada y recuperación por el mismo modo + integridad sha256 de `/echo` | sync + async |
| S6 | callback `progress` que lanza excepción centinela (se exige que se ejecute y que la excepción sea la centinela) y recuperación | sync + async |
| S7 | GET /ok final de sanidad | síncrono |

Los caminos síncrono/asíncrono corresponden a los consumidores reales:
Laravel `Http` (Telegram) usa el primero y aws-sdk-php/R2 el segundo.

En S4/S5 la excepción capturada debe ser `ConnectException` o
`RequestException` de Guzzle **sin respuesta HTTP**, sobre el request
esperado (método y path) y con `errno` cURL en el handler context; un error
de opciones o una respuesta HTTP de error no satisfacen el escenario. El
errno no se fija a un valor único porque difiere legítimamente entre
plataformas/libcurl. En S5 la recuperación usa el mismo modo que falló
(`CurlHandler` y `CurlMultiHandler` mantienen pools separados) y verifica
la integridad sha256 del cuerpo de `/echo`.

## Uso local (PHP 8.4)

```sh
php tools/guzzle-transport-probe/probe.php
# o con autoload explícito:
php tools/guzzle-transport-probe/probe.php pallet-backend/vendor/autoload.php
```

## Uso en la imagen (job `container-security`)

El workflow monta sólo este directorio en solo lectura y ejecuta el probe con
el usuario no-root de la imagen, sin red externa (`--network none`; loopback
sigue disponible) y sin entrypoint productivo:

```sh
docker run --rm --network none \
  --entrypoint php \
  -v "$PWD/tools/guzzle-transport-probe:/probe:ro" \
  pallet-control:ci \
  /probe/probe.php /app/pallet-backend/vendor/autoload.php
```

## Límites

- Cubre la capa de transporte (handlers curl). No levanta la app Laravel ni
  ejercita la firma AWS, el middleware de reintento de aws-sdk ni el cliente
  HTTP de Laravel más allá del handler compartido.
- El fixture es HTTP/1.1 plano en loopback: no cubre TLS, HTTP/2 real ni
  proxies.
- El bug de libcurl 8.14/8.15 corregido en Guzzle 7.17.5 (error 65 tras
  rewind) sólo se reproduce con esas versiones de libcurl; el probe registra
  `curl_version()` para contrastar con la imagen.
