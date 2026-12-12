<?php

use App\Models\OrderTicketPhoto;
use App\Services\OcrRecoveryService;
use App\Services\TicketOcrService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Comando exclusivo del gate de concurrencia (APP_ENV=testing): invoca
// el camino real de escritura del OCR fuera de HTTP para acreditar la
// carrera contra la finalización.
if (app()->environment('testing')) {
    Artisan::command('test:ocr-persist {photoId} {--result}', function () {
        $photo = OrderTicketPhoto::find($this->argument('photoId'));
        if (! $photo) {
            return 1;
        }
        $service = app(TicketOcrService::class);
        $written = $service->writePhotoWhileOrderOpen($photo, function ($locked) {
            if ($this->option('result')) {
                $locked->update([
                    'ocr_data' => ['eans' => []],
                    'ocr_processed_at' => now(),
                ]);
            } else {
                $current = $locked->getRawOriginal('ocr_log') ?? '';
                $locked->ocr_log = $current === '' ? 'gate-line' : $current . "\ngate-line";
                $locked->saveQuietly();
            }
        });
        $this->info($written ? 'written' : 'discarded');

        return $written ? 0 : 1;
    });

    // Gates de concurrencia OCR (H-054/H-055): exponen el claim
    // atómico y el barrido durable fuera de HTTP para acreditar
    // carreras con procesos artisan concurrentes.
    Artisan::command('test:ocr-claim {photoId} {attemptId}', function () {
        $claimed = app(TicketOcrService::class)->claimAttempt(
            (int) $this->argument('photoId'),
            (string) $this->argument('attemptId'),
        );
        $this->info($claimed ? 'claimed' : 'rejected');

        return $claimed ? 0 : 1;
    });

    Artisan::command('test:ocr-release {photoId} {attemptId}', function () {
        $released = app(TicketOcrService::class)->releaseAttemptToQueued(
            (int) $this->argument('photoId'),
            (string) $this->argument('attemptId'),
        );
        $this->info($released ? 'released' : 'rejected');

        return $released ? 0 : 1;
    });

    // 'null' como attemptId expone la ruta legada (payload sin UUID).
    Artisan::command('test:ocr-fail {photoId} {attemptId}', function () {
        app(TicketOcrService::class)->markAttemptExhausted(
            (int) $this->argument('photoId'),
            $this->argument('attemptId') === 'null' ? null : (string) $this->argument('attemptId'),
        );
        $this->info('done');

        return 0;
    });

    Artisan::command('test:ocr-sweep {--limit=100} {--stale=360} {--max-recoveries=3}', function () {
        $stats = app(OcrRecoveryService::class)->recoverStale(
            (int) $this->option('limit'),
            (int) $this->option('stale'),
            (int) $this->option('max-recoveries'),
        );
        $this->info(json_encode($stats));

        return 0;
    });
}
