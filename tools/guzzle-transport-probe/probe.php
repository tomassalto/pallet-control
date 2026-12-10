<?php

declare(strict_types=1);

/**
 * Probe de transporte HTTP real de Guzzle para la imagen candidata.
 *
 * Ejecuta requests reales contra fixture-server.php en loopback, usando el
 * autoload de vendor/ de la aplicación (misma instalación que producción).
 * Cubre los dos caminos de transporte que usa el proyecto:
 *
 *   - requests síncronas ($client->request/get/post) -> CurlHandler (curl_exec),
 *     el camino de Laravel\Http (TelegramBotClient, TelegramNotifier,
 *     WhatsAppNotifier).
 *   - requests asíncronas (getAsync/sendAsync) -> CurlMultiHandler (curl_multi),
 *     el camino de aws-sdk-php/R2 (sendAsync()->wait()).
 *
 * Uso:
 *   php probe.php [ruta/al/vendor/autoload.php]
 *
 * Aislamiento: sólo loopback, sin DB/R2/Telegram/Render, sin .env ni datos del
 * host. El fixture y el archivo de upload son ficticios y se limpian al salir.
 *
 * Salida: una línea JSON por escenario y un resumen final. Exit 0 si todo pasa.
 */

$autoload = $argv[1] ?? '';
if ($autoload === '') {
    $autoload = getenv('PROBE_AUTOLOAD') ?: '';
}
if ($autoload === '') {
    $autoload = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
        . 'pallet-backend' . DIRECTORY_SEPARATOR
        . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
}
if (!is_file($autoload)) {
    fwrite(STDERR, json_encode(['result' => 'fail', 'error' => "autoload no encontrado: {$autoload}"]) . "\n");
    exit(2);
}
require $autoload;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use Psr\Http\Message\ResponseInterface;

$results = [];
$runtime = [
    'php' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'curl_ext' => extension_loaded('curl'),
    'curl_version' => \function_exists('curl_version') ? curl_version() : null,
    'allow_url_fopen' => (bool) ini_get('allow_url_fopen'),
    'guzzle' => class_exists(\Composer\InstalledVersions::class)
        ? \Composer\InstalledVersions::getVersion('guzzlehttp/guzzle')
        : null,
    'probe_dir' => 'tools/guzzle-transport-probe',
];

function emit(string $id, string $status, string $detail, float $startedAt): void
{
    global $results;
    $results[] = [
        'id' => $id,
        'status' => $status,
        'detail' => $detail,
        'ms' => round((microtime(true) - $startedAt) * 1000, 1),
    ];
    echo json_encode(end($results), JSON_UNESCAPED_SLASHES) . "\n";
}

function scenario(string $id, callable $fn): void
{
    $t0 = microtime(true);
    try {
        emit($id, 'pass', $fn(), $t0);
    } catch (\Throwable $e) {
        emit($id, 'fail', get_class($e) . ': ' . $e->getMessage(), $t0);
    }
}

function assertOk(ResponseInterface $response, string $what = ''): void
{
    if ($response->getStatusCode() !== 200) {
        throw new \RuntimeException("{$what}status inesperado: {$response->getStatusCode()}");
    }
}

function assertJsonOk(ResponseInterface $response, string $what = ''): void
{
    assertOk($response, $what);
    $json = json_decode((string) $response->getBody(), true);
    if (!is_array($json) || empty($json['ok'])) {
        throw new \RuntimeException("{$what}cuerpo inesperado en /ok");
    }
}

/**
 * Verifica las capacidades efectivas que exigen los dos caminos cURL de
 * Guzzle: CurlHandler (curl_exec, síncrono) y CurlMultiHandler (curl_multi_*,
 * asíncrono), más las funciones que CurlFactory invoca en ambos.
 *
 * extension_loaded('curl') no alcanza: disable_functions puede dejar la
 * extensión cargada y Utils::chooseHandler() cae a StreamHandler, con lo que
 * el probe validaría streams y no curl_exec/curl_multi. Si falta cualquier
 * capacidad se aborta con diagnóstico antes de correr escenarios.
 *
 * @return array{missing_functions: string[], handlers: string[]}
 */
function assertCurlTransportReady(Client $client): array
{
    $problems = [];

    if (!extension_loaded('curl')) {
        $problems[] = 'extensión curl no cargada';
    }
    if (!\function_exists('curl_version') || !is_array(curl_version())) {
        $problems[] = 'curl_version() no disponible';
    }
    if (!\defined('CURLOPT_CUSTOMREQUEST')) {
        $problems[] = 'constante CURLOPT_CUSTOMREQUEST no definida';
    }
    if (\class_exists(\GuzzleHttp\Handler\CurlVersion::class)
        && !\GuzzleHttp\Handler\CurlVersion::supportsCurlHandler()) {
        $problems[] = 'CurlVersion::supportsCurlHandler() es false';
    }

    $required = [
        // Comunes a CurlHandler/CurlMultiHandler vía CurlFactory.
        'curl_init', 'curl_setopt', 'curl_error', 'curl_getinfo', 'curl_close',
        'curl_reset', 'curl_version',
        // Camino síncrono (CurlHandler).
        'curl_exec', 'curl_errno',
        // Camino asíncrono (CurlMultiHandler).
        'curl_multi_init', 'curl_multi_add_handle', 'curl_multi_exec',
        'curl_multi_info_read', 'curl_multi_select', 'curl_multi_remove_handle',
        'curl_multi_close', 'curl_multi_setopt', 'curl_multi_strerror',
    ];
    $missing = array_values(array_filter($required, fn ($f) => !\function_exists($f)));
    if ($missing !== []) {
        $problems[] = 'funciones curl no disponibles: ' . implode(', ', $missing);
    }

    // Aunque las funciones existan, el handler efectivo del cliente debe
    // resolver a los handlers cURL en ambos caminos; si chooseHandler() cae
    // a StreamHandler el probe no prueba curl_exec/curl_multi.
    $handlers = effectiveHandlerClasses($client);
    $hasMulti = in_array(\GuzzleHttp\Handler\CurlMultiHandler::class, $handlers, true);
    $hasSync = in_array(\GuzzleHttp\Handler\CurlHandler::class, $handlers, true);
    if (!$hasMulti || !$hasSync) {
        $problems[] = 'handler efectivo sin cobertura cURL completa (encontrados: '
            . ($handlers === [] ? 'ninguno identificable' : implode(', ', $handlers))
            . '; se esperaban CurlMultiHandler y CurlHandler)';
    }

    if ($problems !== []) {
        throw new \RuntimeException(
            'precondición de transporte cURL no cumplida: ' . implode('; ', $problems)
        );
    }

    return ['missing_functions' => $missing, 'handlers' => $handlers];
}

/**
 * Desenvuelve el HandlerStack del cliente hasta las hojas del proxy de
 * handlers (Proxy::wrapSync/wrapStreaming/wrapTlsFallback guardan los
 * handlers internos en variables `use` de la closure) y devuelve las clases
 * de los handlers efectivos. Si la estructura interna cambia y no se puede
 * identificar ninguna hoja, devuelve lista vacía y la precondición falla.
 *
 * @return string[]
 */
function effectiveHandlerClasses(Client $client): array
{
    $stack = $client->getConfig('handler');
    if (!$stack instanceof \GuzzleHttp\HandlerStack) {
        return ['(handler no es HandlerStack: ' . get_debug_type($stack) . ')'];
    }
    $prop = new \ReflectionProperty(\GuzzleHttp\HandlerStack::class, 'handler');
    $prop->setAccessible(true);
    $handler = $prop->getValue($stack);
    if ($handler === null) {
        return [];
    }

    $classes = [];
    $walk = function ($h) use (&$walk, &$classes): void {
        if ($h instanceof \Closure) {
            foreach ((new \ReflectionFunction($h))->getStaticVariables() as $name => $inner) {
                if (\in_array($name, ['default', 'sync', 'streaming', 'fallback'], true)
                    && (\is_object($inner) || $inner instanceof \Closure)) {
                    $walk($inner);
                }
            }
            return;
        }
        if (\is_object($h)) {
            $classes[] = \get_class($h);
        }
    };
    $walk($handler);

    return array_values(array_unique($classes));
}

/**
 * El fallo provocado en S4/S5 debe ser un error de transporte cURL, no un
 * error de opciones ni una respuesta HTTP de error: se exige
 * ConnectException/RequestException sin respuesta, sobre el request
 * esperado, con errno cURL en el handler context. El errno no se fija a un
 * valor único porque difiere legítimamente entre plataformas/libcurl.
 */
function assertCurlTransportFailure(\Throwable $e, string $method, string $path, string $mode): void
{
    if (!$e instanceof \GuzzleHttp\Exception\ConnectException
        && !$e instanceof \GuzzleHttp\Exception\RequestException) {
        throw new \RuntimeException(
            "{$mode} {$method} {$path}: se esperaba fallo de transporte cURL, llegó "
            . \get_class($e) . ': ' . $e->getMessage()
        );
    }
    if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->getResponse() !== null) {
        throw new \RuntimeException(
            "{$mode} {$method} {$path}: el handler devolvió respuesta HTTP "
            . $e->getResponse()->getStatusCode() . ' en vez de corte de transporte'
        );
    }
    $request = $e->getRequest();
    if ($request->getMethod() !== $method || $request->getUri()->getPath() !== $path) {
        throw new \RuntimeException(
            "{$mode}: la excepción corresponde a {$request->getMethod()} {$request->getUri()->getPath()}, "
            . "se esperaba {$method} {$path}"
        );
    }
    $errno = $e->getHandlerContext()['errno'] ?? null;
    if (!\is_int($errno)) {
        throw new \RuntimeException(
            "{$mode} {$method} {$path}: handler_context sin errno cURL (recibido: "
            . \var_export($errno, true) . ')'
        );
    }
}

/**
 * S6 sólo es válido si la excepción observada es la centinela del callback
 * (misma instancia o envolviéndola en la cadena de previous). Cualquier otro
 * Throwable — timeout, error de opciones o excepción ajena — no acredita el
 * comportamiento del handler.
 */
function assertSentinelException(\Throwable $thrown, \Throwable $sentinel, string $mode): void
{
    for ($e = $thrown; $e !== null; $e = $e->getPrevious()) {
        if ($e === $sentinel) {
            return;
        }
    }
    throw new \RuntimeException(
        "{$mode}: se esperaba la excepción centinela del callback progress, llegó "
        . \get_class($thrown) . ': ' . $thrown->getMessage()
    );
}

// ── Fixture en loopback ────────────────────────────────────────────────────

function reservePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new \RuntimeException("no se pudo reservar puerto: {$errstr}");
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    if ($port <= 0) {
        throw new \RuntimeException('puerto efímero inválido');
    }
    return $port;
}

function startFixture(): array
{
    $fixture = __DIR__ . DIRECTORY_SEPARATOR . 'fixture-server.php';
    $port = reservePort();
    $out = tempnam(sys_get_temp_dir(), 'guzzle-probe-out-');
    $err = tempnam(sys_get_temp_dir(), 'guzzle-probe-err-');

    $stdin = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open(
        [PHP_BINARY, $fixture, (string) $port],
        [
            0 => ['file', $stdin, 'r'],
            1 => ['file', $out, 'a'],
            2 => ['file', $err, 'a'],
        ],
        $pipes
    );
    if (!is_resource($proc)) {
        @unlink($out);
        @unlink($err);
        throw new \RuntimeException('proc_open del fixture falló');
    }

    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp !== false) {
            fclose($fp);
            $ready = true;
            break;
        }
        $status = proc_get_status($proc);
        if (!$status['running']) {
            break;
        }
        usleep(100000);
    }

    if (!$ready) {
        proc_terminate($proc);
        proc_close($proc);
        $tail = is_file($err) ? trim((string) file_get_contents($err)) : '';
        @unlink($out);
        @unlink($err);
        throw new \RuntimeException('fixture no arrancó' . ($tail !== '' ? ": {$tail}" : ''));
    }

    return ['proc' => $proc, 'port' => $port, 'out' => $out, 'err' => $err];
}

function stopFixture(array $fixture): void
{
    if (is_resource($fixture['proc'])) {
        proc_terminate($fixture['proc']);
        proc_close($fixture['proc']);
    }
    foreach (['out', 'err'] as $key) {
        if (is_file($fixture[$key])) {
            @unlink($fixture[$key]);
        }
    }
}

// ── Main ───────────────────────────────────────────────────────────────────

$fixture = null;
$uploadFile = null;
$stage = 'precondition';

try {
    // Un único cliente con el handler por defecto: el mismo camino que toman
    // Laravel\Http y aws-sdk-php (HandlerStack::create -> chooseHandler).
    $client = new Client([
        'timeout' => 20.0,
        'connect_timeout' => 5.0,
        'http_errors' => true,
    ]);
    $runtime['curl_transport'] = assertCurlTransportReady($client);

    $stage = 'fixture';
    $fixture = startFixture();
    $base = 'http://127.0.0.1:' . $fixture['port'];
    $stage = 'scenarios';

    // S0: requests sucesivas con el mismo cliente (camino síncrono, curl_exec)
    scenario('S0-sync-sequential', function () use ($client, $base) {
        for ($i = 0; $i < 5; $i++) {
            assertJsonOk($client->get($base . '/ok'), "GET /ok #{$i}: ");
        }
        return '5 GET /ok secuenciales sobre el mismo cliente';
    });

    // S1: requests asíncronas sucesivas y concurrentes (camino curl_multi)
    scenario('S1-async-sequential+concurrent', function () use ($client, $base) {
        foreach ([1, 2] as $i) {
            assertJsonOk($client->getAsync($base . '/ok')->wait(), "async /ok #{$i}: ");
        }
        $promises = [];
        for ($i = 0; $i < 3; $i++) {
            $promises[] = $client->getAsync($base . '/ok', [
                'headers' => ['Connection' => 'close'],
            ]);
        }
        $responses = PromiseUtils::all($promises)->wait();
        foreach ($responses as $i => $response) {
            assertJsonOk($response, "async concurrent /ok #{$i}: ");
        }
        return '2 async secuenciales + 3 async concurrentes';
    });

    // S2: bodies de texto con rewind (mismo cliente, sync + async)
    scenario('S2-post-echo-bodies', function () use ($client, $base) {
        foreach (['sync-1', 'sync-2'] as $i => $tag) {
            $body = "probe-body-{$tag}-" . str_repeat('x', 4096);
            $r = $client->post($base . '/echo', ['body' => $body]);
            $json = json_decode((string) $r->getBody(), true);
            if (($json['received'] ?? null) !== strlen($body)
                || ($json['sha256'] ?? null) !== hash('sha256', $body)) {
                throw new \RuntimeException("echo sync #{$i} no verificó cuerpo");
            }
        }
        $body = 'probe-body-async';
        $r = $client->postAsync($base . '/echo', ['body' => $body])->wait();
        $json = json_decode((string) $r->getBody(), true);
        if (($json['received'] ?? null) !== strlen($body)
            || ($json['sha256'] ?? null) !== hash('sha256', $body)) {
            throw new \RuntimeException('echo async no verificó cuerpo');
        }
        return 'POST /echo sync x2 + async x1 con integridad sha256';
    });

    // S3: upload de archivo ficticio por stream (sync + async)
    $uploadBytes = random_bytes(256 * 1024);
    $uploadFile = tempnam(sys_get_temp_dir(), 'guzzle-probe-upload-');
    file_put_contents($uploadFile, $uploadBytes);
    $uploadSha = hash('sha256', $uploadBytes);

    scenario('S3-upload-file-stream', function () use ($client, $base, $uploadFile, $uploadBytes, $uploadSha) {
        foreach ([['sync', 'post'], ['async', 'postAsync']] as [$mode, $method]) {
            $opts = [
                'body' => \GuzzleHttp\Psr7\Utils::tryFopen($uploadFile, 'rb'),
                'headers' => ['Content-Type' => 'application/octet-stream'],
            ];
            $response = $mode === 'sync'
                ? $client->{$method}($base . '/upload', $opts)
                : $client->{$method}($base . '/upload', $opts)->wait();
            $json = json_decode((string) $response->getBody(), true);
            if (($json['received'] ?? null) !== strlen($uploadBytes)
                || ($json['sha256'] ?? null) !== $uploadSha) {
                throw new \RuntimeException("upload {$mode} no verificó integridad");
            }
        }
        return 'POST /upload 256KiB ficticio sync + async, sha256 verificado';
    });

    // S4: fallo de transporte controlado y recuperación (sync + async)
    scenario('S4-transport-failure-recovery', function () use ($client, $base) {
        foreach (['sync', 'async'] as $mode) {
            $failure = null;
            try {
                $mode === 'sync'
                    ? $client->get($base . '/drop')
                    : $client->getAsync($base . '/drop')->wait();
            } catch (\Throwable $e) {
                $failure = $e;
            }
            if ($failure === null) {
                throw new \RuntimeException("{$mode}: /drop no produjo fallo de transporte");
            }
            assertCurlTransportFailure($failure, 'GET', '/drop', $mode);
            $response = $mode === 'sync'
                ? $client->get($base . '/ok')
                : $client->getAsync($base . '/ok')->wait();
            assertJsonOk($response, "recovery {$mode}: ");
        }
        return 'GET /drop (cierre sin respuesta) sync+async; /ok posterior OK en ambos';
    });

    // S5: upload cortado a mitad de transferencia y recuperación. La
    // recuperación usa el mismo modo (sync/async) que falló: CurlHandler y
    // CurlMultiHandler mantienen pools de conexiones separados.
    scenario('S5-upload-cut-recovery', function () use ($client, $base, $uploadFile) {
        foreach (['sync', 'async'] as $mode) {
            $failure = null;
            try {
                $opts = [
                    'body' => \GuzzleHttp\Psr7\Utils::tryFopen($uploadFile, 'rb'),
                    'headers' => ['Content-Type' => 'application/octet-stream'],
                ];
                $mode === 'sync'
                    ? $client->post($base . '/upload-drop', $opts)
                    : $client->postAsync($base . '/upload-drop', $opts)->wait();
            } catch (\Throwable $e) {
                $failure = $e;
            }
            if ($failure === null) {
                throw new \RuntimeException("{$mode}: /upload-drop no produjo fallo de transporte");
            }
            assertCurlTransportFailure($failure, 'POST', '/upload-drop', $mode);

            $ok = $mode === 'sync'
                ? $client->get($base . '/ok')
                : $client->getAsync($base . '/ok')->wait();
            assertJsonOk($ok, "post-drop {$mode} /ok: ");

            $echoBody = 'post-drop-' . $mode;
            $echo = $mode === 'sync'
                ? $client->post($base . '/echo', ['body' => $echoBody])
                : $client->postAsync($base . '/echo', ['body' => $echoBody])->wait();
            $json = json_decode((string) $echo->getBody(), true);
            if (($json['received'] ?? null) !== strlen($echoBody)
                || ($json['sha256'] ?? null) !== hash('sha256', $echoBody)) {
                throw new \RuntimeException("post-drop {$mode} /echo no verificó integridad del cuerpo");
            }
        }
        return 'POST /upload-drop 256KiB sync+async; /ok y /echo (sha256) posteriores OK por modo';
    });

    // S6: callback progress que lanza una excepción centinela; el cliente
    // debe seguir usable. Se exige que el callback se haya ejecutado y que la
    // excepción observada sea la centinela (misma instancia o envolviéndola);
    // cualquier otro Throwable no acredita el comportamiento del handler.
    scenario('S6-callback-throw-recovery', function () use ($client, $base) {
        foreach (['sync', 'async'] as $mode) {
            $calls = 0;
            $sentinel = new \RuntimeException('probe-progress-throw');
            $opts = [
                'progress' => function () use (&$calls, $sentinel) {
                    $calls++;
                    throw $sentinel;
                },
            ];
            $thrown = null;
            try {
                $mode === 'sync'
                    ? $client->get($base . '/ok', $opts)
                    : $client->getAsync($base . '/ok', $opts)->wait();
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            if ($thrown === null) {
                throw new \RuntimeException("{$mode}: progress que lanza no produjo excepción");
            }
            if ($calls < 1) {
                throw new \RuntimeException("{$mode}: el callback progress no se ejecutó");
            }
            assertSentinelException($thrown, $sentinel, $mode);
            // El request posterior debe funcionar sobre el mismo handler.
            $response = $mode === 'sync'
                ? $client->get($base . '/ok')
                : $client->getAsync($base . '/ok')->wait();
            assertJsonOk($response, "post-callback {$mode}: ");
        }
        return 'progress que lanza excepción centinela sync+async; request posterior OK';
    });

    // S7: sanity final — el mismo cliente sigue sano al cierre del probe
    scenario('S7-final-health', function () use ($client, $base) {
        assertJsonOk($client->get($base . '/ok'), 'final: ');
        return 'GET /ok final sobre el mismo cliente';
    });
} catch (\Throwable $e) {
    emit($stage, 'fail', get_class($e) . ': ' . $e->getMessage(), microtime(true));
} finally {
    if ($fixture !== null) {
        stopFixture($fixture);
    }
    if (is_string($uploadFile) && is_file($uploadFile)) {
        @unlink($uploadFile);
    }
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'pass');
$summary = [
    'probe' => 'guzzle-transport',
    'runtime' => $runtime,
    'fixture_port' => $fixture['port'] ?? null,
    'scenarios' => count($results),
    'failed' => count($failed),
    'result' => $failed === [] ? 'pass' : 'fail',
];
echo json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

exit($failed === [] ? 0 : 1);
