<?php

declare(strict_types=1);

/**
 * Fixture HTTP mínimo en loopback para el probe de transporte de Guzzle.
 *
 * Se ejecuta como subproceso del probe:
 *
 *   php fixture-server.php <puerto>
 *
 * Aislamiento: escucha sólo en 127.0.0.1, no usa DB, filesystem persistente,
 * red externa ni secretos. Soporta keep-alive HTTP/1.1 y Expect: 100-continue.
 *
 * Rutas:
 *   GET  /ok            -> 200 {"ok":true}
 *   POST /echo          -> 200 {"received":N,"sha256":"..."}
 *   POST /upload        -> igual que /echo (cuerpo de archivo ficticio)
 *   GET  /drop          -> cierra la conexión sin respuesta (fallo de transporte)
 *   POST /upload-drop   -> lee sólo parte del cuerpo declarado y cierra
 *                          (upload cortado a mitad de transferencia)
 */

$port = (int) ($argv[1] ?? 0);
if ($port <= 0 || $port > 65535) {
    fwrite(STDERR, "fixture-server: uso: php fixture-server.php <puerto>\n");
    exit(2);
}

$errno = 0;
$errstr = '';
$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "fixture-server: bind 127.0.0.1:{$port} falló: {$errstr}\n");
    exit(1);
}

const MAX_HEADER_BYTES = 65536;
const MAX_BODY_BYTES = 8388608;
const MAX_REQUESTS_PER_CONN = 100;
const READ_IDLE_TIMEOUT = 1;

while (true) {
    $conn = @stream_socket_accept($server, 30);
    if ($conn === false) {
        continue;
    }
    stream_set_timeout($conn, READ_IDLE_TIMEOUT);
    try {
        serveConnection($conn);
    } catch (\Throwable) {
        // Una conexión defectuosa no debe tumbar el fixture.
    }
    @fclose($conn);
}

/**
 * Atiende requests keep-alive sobre una conexión hasta que el cliente pida
 * cierre, se agoten los requests permitidos o haya un fallo de transporte.
 * Siempre devuelve con el socket listo para fclose() por el llamador.
 */
function serveConnection($conn): void
{
    for ($i = 0; $i < MAX_REQUESTS_PER_CONN; $i++) {
        $head = readHead($conn);
        if ($head === null) {
            return;
        }

        [$method, $path, $headers, $rest] = $head;

        $expect = $headers['expect'] ?? '';
        if (stripos($expect, '100-continue') !== false) {
            fwrite($conn, "HTTP/1.1 100 Continue\r\n\r\n");
        }

        // Fallo controlado: cerrar sin respuesta alguna.
        if ($method === 'GET' && $path === '/drop') {
            return;
        }

        $length = isset($headers['content-length']) ? (int) $headers['content-length'] : 0;

        // Upload cortado: se lee sólo una parte del cuerpo declarado y se
        // cierra; el resto queda sin leer y el cliente ve un fallo de transporte.
        if ($method === 'POST' && $path === '/upload-drop') {
            $pending = min(max($length, 0), 1460);
            $buffer = $rest;
            while (strlen($buffer) < $pending) {
                $chunk = fread($conn, min(8192, $pending - strlen($buffer)));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $buffer .= $chunk;
            }
            return;
        }

        $body = readBody($conn, $rest, $length);
        if ($body === null) {
            return;
        }

        [$statusLine, $payload] = route($method, $path, $body);

        $close = strcasecmp($headers['connection'] ?? '', 'close') === 0
            || $i === MAX_REQUESTS_PER_CONN - 1;

        $response = "HTTP/1.1 {$statusLine}\r\n"
            . "Content-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($payload) . "\r\n"
            . 'Connection: ' . ($close ? 'close' : 'keep-alive') . "\r\n"
            . "\r\n" . $payload;

        if (fwrite($conn, $response) === false) {
            return;
        }

        if ($close) {
            return;
        }
    }
}

/**
 * Lee los headers de un request y devuelve
 * [method, path, headers, resto-del-buffer]. null ante EOF, timeout o datos
 * inválidos.
 */
function readHead($conn): ?array
{
    $buf = '';
    while (strlen($buf) < MAX_HEADER_BYTES) {
        $chunk = fread($conn, 8192);
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $buf .= $chunk;
        if (strpos($buf, "\r\n\r\n") !== false) {
            break;
        }
    }

    $pos = strpos($buf, "\r\n\r\n");
    if ($pos === false) {
        return null;
    }

    $head = substr($buf, 0, $pos);
    $rest = substr($buf, $pos + 4);

    $lines = explode("\r\n", $head);
    $requestLine = array_shift($lines);
    if (!is_string($requestLine) || !preg_match('/^([A-Z]+)\s+(\S+)\s+HTTP\/\d(?:\.\d)?$/', $requestLine, $m)) {
        return null;
    }
    $path = parse_url($m[2], PHP_URL_PATH);
    $path = is_string($path) && $path !== '' ? $path : '/';

    $headers = [];
    foreach ($lines as $line) {
        $kv = explode(':', $line, 2);
        if (count($kv) === 2) {
            $headers[strtolower(trim($kv[0]))] = trim($kv[1]);
        }
    }

    return [$m[1], $path, $headers, $rest];
}

/**
 * Lee exactamente $length bytes de cuerpo, continuando desde $rest.
 * Devuelve null ante EOF, timeout o longitud inválida.
 */
function readBody($conn, string $rest, int $length): ?string
{
    if ($length < 0 || $length > MAX_BODY_BYTES) {
        return null;
    }
    $body = $rest;
    while (strlen($body) < $length) {
        $chunk = fread($conn, min(65536, $length - strlen($body)));
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $body .= $chunk;
    }
    return substr($body, 0, $length);
}

/**
 * @return array{0:string,1:string} status line y payload JSON
 */
function route(string $method, string $path, string $body): array
{
    if ($method === 'GET' && $path === '/ok') {
        return ['200 OK', '{"ok":true}'];
    }

    if ($method === 'POST' && ($path === '/echo' || $path === '/upload')) {
        return ['200 OK', (string) json_encode([
            'received' => strlen($body),
            'sha256' => hash('sha256', $body),
        ])];
    }

    return ['404 Not Found', '{"error":"not_found"}'];
}
