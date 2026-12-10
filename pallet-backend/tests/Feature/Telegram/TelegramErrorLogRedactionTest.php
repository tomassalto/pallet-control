<?php

namespace Tests\Feature\Telegram;

use App\Helpers\TelegramNotifier;
use App\Models\Pallet;
use App\Models\PalletBase;
use App\Services\PhotoUploadService;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Mockery;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Tests\TestCase;

/**
 * Regresión SEC-LOG/SEC-SECRET: los catch de Throwable del notifier y del bot
 * no deben volcar getMessage() al log porque Guzzle incluye la URI
 * (bot{token}) en el mensaje de las excepciones de conexión.
 * Todos los marcadores usados son ficticios.
 */
class TelegramErrorLogRedactionTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN_FICTICIO = '123456789:FAKE_TELEGRAM_TOKEN_9Zx7QwErTyUiOp';

    private const FILE_ID_FICTICIO = 'FILE_ID_FICTICIO_NO_REAL_ABC123';

    private const CHAT_FICTICIO = 'CHAT_FICTICIO_555';

    private const EXTRA_SECRETO = 'SECRETO_FICTICIO_XYZ789';

    private const SECRETOS_FICTICIOS = [
        self::TOKEN_FICTICIO,
        self::FILE_ID_FICTICIO,
        self::CHAT_FICTICIO,
        self::EXTRA_SECRETO,
    ];

    private const WEBHOOK_SECRET_FICTICIO = 'secreto-webhook-ficticio';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.token' => self::TOKEN_FICTICIO,
            'services.telegram.chat_id' => self::CHAT_FICTICIO,
            'services.telegram.webhook_secret' => self::WEBHOOK_SECRET_FICTICIO,
        ]);
    }

    public function test_notifier_fallo_de_envio_no_propaga_ni_filtra_secretos(): void
    {
        $grabador = $this->grabadorDeLog();
        Http::fake(function (ClientRequest $request) {
            throw $this->excepcionConexionConSecretos($request);
        });
        Http::preventStrayRequests();

        // Un fallo de envío no debe hacer fallar al llamador.
        TelegramNotifier::send('Mensaje de prueba');

        $warnings = $this->registrosPorNivel($grabador->records, 'warning');
        $this->assertCount(1, $warnings);
        $this->assertSame('[Telegram] Notification failed', $warnings[0]['message']);
        $this->assertSame('sendMessage', $warnings[0]['context']['operation'] ?? null);
        $this->assertSame('telegram', $warnings[0]['context']['provider'] ?? null);
        $this->assertSame(ConnectionException::class, $warnings[0]['context']['exception'] ?? null);
        $this->assertSinSecretos($grabador->records);
    }

    public function test_notifier_exito_no_registra_ni_propaga(): void
    {
        $grabador = $this->grabadorDeLog();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        Http::preventStrayRequests();

        TelegramNotifier::send('Mensaje de prueba');

        $this->assertSame([], $grabador->records);
        Http::assertSentCount(1);
    }

    public function test_notifier_sin_configuracion_no_hace_http_ni_loguea(): void
    {
        $grabador = $this->grabadorDeLog();
        Http::fake();
        Http::preventStrayRequests();

        config(['services.telegram.token' => null, 'services.telegram.chat_id' => 'chat']);
        TelegramNotifier::send('Mensaje de prueba');

        config(['services.telegram.token' => 'token', 'services.telegram.chat_id' => null]);
        TelegramNotifier::send('Mensaje de prueba');

        Http::assertNothingSent();
        $this->assertSame([], $grabador->records);
    }

    public function test_caption_fallo_inesperado_no_filtra_secretos(): void
    {
        $grabador = $this->grabadorDeLog();
        $this->httpFallaAlDescargarFoto();

        $response = $this->postWebhook($this->updateFotoConCaption('t'));

        $response->assertOk()->assertExactJson(['ok' => true]);
        $this->assertMensajeGenericoEnviado('/sendMessage');

        $errores = $this->registrosPorNivel($grabador->records, 'error');
        $this->assertCount(1, $errores);
        $this->assertSame('[TelegramBot] handlePhotoWithCaption failed', $errores[0]['message']);
        $this->assertSame('handlePhotoWithCaption', $errores[0]['context']['operation'] ?? null);
        $this->assertSame('telegram', $errores[0]['context']['provider'] ?? null);
        $this->assertSame(ConnectionException::class, $errores[0]['context']['exception'] ?? null);
        $this->assertSinSecretos($grabador->records);
    }

    public function test_runupload_fallo_inesperado_no_filtra_secretos(): void
    {
        Cache::put('tg_photo_999', 'file_id_foto_ficticio', now()->addMinutes(5));
        $grabador = $this->grabadorDeLog();
        $this->httpFallaAlDescargarFoto();

        $response = $this->postWebhook($this->updateCallback('sel_t:1'));

        $response->assertOk()->assertExactJson(['ok' => true]);
        $this->assertMensajeGenericoEnviado('/editMessageText');

        $errores = $this->registrosPorNivel($grabador->records, 'error');
        $this->assertCount(1, $errores);
        $this->assertSame('[TelegramBot] runUpload failed', $errores[0]['message']);
        $this->assertSame('runUpload', $errores[0]['context']['operation'] ?? null);
        $this->assertSame('telegram', $errores[0]['context']['provider'] ?? null);
        $this->assertSame(ConnectionException::class, $errores[0]['context']['exception'] ?? null);
        $this->assertSinSecretos($grabador->records);
    }

    public function test_createbase_fallo_inesperado_no_filtra_secretos(): void
    {
        $pallet = Pallet::factory()->create();
        Cache::put('tg_photo_999', 'file_id_foto_ficticio', now()->addMinutes(5));
        $grabador = $this->grabadorDeLog();
        $this->httpFallaAlDescargarFoto();

        $response = $this->postWebhook($this->updateCallback('new_base:' . $pallet->id));

        $response->assertOk()->assertExactJson(['ok' => true]);
        $this->assertMensajeGenericoEnviado('/editMessageText');
        // La base se crea antes de la descarga: el efecto previo al fallo se conserva.
        $this->assertSame(1, PalletBase::count());

        $errores = $this->registrosPorNivel($grabador->records, 'error');
        $this->assertCount(1, $errores);
        $this->assertSame('[TelegramBot] createBaseAndUpload failed', $errores[0]['message']);
        $this->assertSame('createBaseAndUpload', $errores[0]['context']['operation'] ?? null);
        $this->assertSame('telegram', $errores[0]['context']['provider'] ?? null);
        $this->assertSame(ConnectionException::class, $errores[0]['context']['exception'] ?? null);
        $this->assertSinSecretos($grabador->records);
    }

    public function test_fallo_en_upload_borra_temporal_y_no_filtra_secretos(): void
    {
        $rutaTemporal = null;

        $photoUpload = Mockery::mock(PhotoUploadService::class);
        $photoUpload->shouldReceive('upload')
            ->once()
            ->andReturnUsing(function (UploadedFile $file) use (&$rutaTemporal) {
                $rutaTemporal = $file->getPathname();

                throw new RuntimeException(
                    'Fallo de storage para https://api.telegram.org/bot' . self::TOKEN_FICTICIO
                    . '/file/bot' . self::TOKEN_FICTICIO . ' file_id=' . self::FILE_ID_FICTICIO
                    . ' chat_id=' . self::CHAT_FICTICIO . ' Bearer ' . self::EXTRA_SECRETO,
                );
            });
        $this->app->instance(PhotoUploadService::class, $photoUpload);

        $grabador = $this->grabadorDeLog();
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/getFile')) {
                return Http::response([
                    'ok' => true,
                    'result' => ['file_path' => 'photos/file_1_ficticio.jpg'],
                ]);
            }
            if (str_contains($request->url(), '/file/bot')) {
                return Http::response('bytes-imagen-ficticios', 200, ['Content-Type' => 'image/jpeg']);
            }

            return Http::response(['ok' => true, 'result' => true]);
        });
        Http::preventStrayRequests();

        $response = $this->postWebhook($this->updateFotoConCaption('t'));

        $response->assertOk()->assertExactJson(['ok' => true]);
        $this->assertNotNull($rutaTemporal);
        // El finally existente debe borrar el temporal aunque el upload falle.
        $this->assertFileDoesNotExist($rutaTemporal);
        $this->assertMensajeGenericoEnviado('/sendMessage');

        $errores = $this->registrosPorNivel($grabador->records, 'error');
        $this->assertCount(1, $errores);
        $this->assertSame('[TelegramBot] handlePhotoWithCaption failed', $errores[0]['message']);
        $this->assertSame('handlePhotoWithCaption', $errores[0]['context']['operation'] ?? null);
        $this->assertSame('telegram', $errores[0]['context']['provider'] ?? null);
        $this->assertSame(RuntimeException::class, $errores[0]['context']['exception'] ?? null);
        $this->assertSinSecretos($grabador->records);
    }

    /**
     * Excepción de conexión que reproduce el mensaje real de Guzzle: incluye
     * la URI completa (con bot{token}) más marcadores sensibles adicionales.
     */
    private function excepcionConexionConSecretos(ClientRequest $request): ConnectException
    {
        $mensaje = 'cURL error 28: Connection timed out after 8002 milliseconds for '
            . $request->url() . '?file_id=' . self::FILE_ID_FICTICIO
            . '&chat_id=' . self::CHAT_FICTICIO . ' Authorization: Bearer ' . self::EXTRA_SECRETO;

        return new ConnectException($mensaje, $request->toPsrRequest());
    }

    /**
     * Todas las llamadas a api.telegram.org responden ok salvo getFile,
     * que falla como una conexión real (timeout con URI en el mensaje).
     */
    private function httpFallaAlDescargarFoto(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/getFile')) {
                throw $this->excepcionConexionConSecretos($request);
            }

            return Http::response(['ok' => true, 'result' => true]);
        });
        Http::preventStrayRequests();
    }

    private function postWebhook(array $payload): TestResponse
    {
        return $this->postJson('/api/v1/telegram/webhook', $payload, [
            'X-Telegram-Bot-Api-Secret-Token' => self::WEBHOOK_SECRET_FICTICIO,
        ]);
    }

    private function updateFotoConCaption(string $caption): array
    {
        return [
            'update_id' => 1,
            'message' => [
                'message_id' => 10,
                'chat' => ['id' => 123456],
                'from' => ['id' => 999],
                'photo' => [
                    ['file_id' => 'tamano_chico_ficticio', 'width' => 90, 'height' => 90, 'file_size' => 1000],
                    ['file_id' => 'file_id_foto_ficticio', 'width' => 800, 'height' => 600, 'file_size' => 50000],
                ],
                'caption' => $caption,
            ],
        ];
    }

    private function updateCallback(string $data): array
    {
        return [
            'update_id' => 2,
            'callback_query' => [
                'id' => 'callback-ficticio-1',
                'message' => ['chat' => ['id' => 123456], 'message_id' => 42],
                'from' => ['id' => 999],
                'data' => $data,
            ],
        ];
    }

    /**
     * Logger PSR-3 de prueba: conserva nivel, mensaje y contexto completos
     * de cada registro sin escribir en el canal real.
     */
    private function grabadorDeLog()
    {
        $grabador = new class extends AbstractLogger
        {
            /** @var list<array{level: string, message: string, context: array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => (string) $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
        Log::swap($grabador);

        return $grabador;
    }

    /**
     * @param list<array{level: string, message: string, context: array<array-key, mixed>}> $records
     * @return list<array{level: string, message: string, context: array<array-key, mixed>}>
     */
    private function registrosPorNivel(array $records, string $level): array
    {
        return array_values(array_filter(
            $records,
            fn (array $record) => $record['level'] === $level,
        ));
    }

    /**
     * @param list<array{level: string, message: string, context: array<array-key, mixed>}> $records
     */
    private function assertSinSecretos(array $records): void
    {
        foreach ($records as $record) {
            $volcado = $record['message'] . ' ' . (json_encode($record['context']) ?: '');
            foreach (self::SECRETOS_FICTICIOS as $secreto) {
                $this->assertStringNotContainsString(
                    $secreto,
                    $volcado,
                    "El registro {$record['level']} expone un marcador sensible: {$record['message']}",
                );
            }
        }
    }

    private function assertMensajeGenericoEnviado(string $fragmentoUrl): void
    {
        Http::assertSent(function (ClientRequest $request) use ($fragmentoUrl) {
            if (! str_contains($request->url(), $fragmentoUrl)) {
                return false;
            }
            $texto = $request->data()['text'] ?? '';

            return is_string($texto) && str_contains($texto, 'Ocurrió un error inesperado');
        });
    }
}
