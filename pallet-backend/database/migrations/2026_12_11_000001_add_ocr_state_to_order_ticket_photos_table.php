<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Estado OCR durable del modelo nuevo (H-054/H-055): cinco estados
     * efectivo-derivados, UUID de generación por intento, error saneado
     * y contador durable de recuperaciones del barrido. Aditiva: sin
     * backfill ni reclasificación de filas históricas — el estado
     * efectivo se deriva en el modelo (processed_at informado implica
     * completado, también en legado).
     */
    public function up(): void
    {
        Schema::table('order_ticket_photos', function (Blueprint $table) {
            $table->string('ocr_status', 20)->nullable()->after('ocr_log');
            $table->uuid('ocr_attempt_id')->nullable()->after('ocr_status');
            $table->text('ocr_error')->nullable()->after('ocr_attempt_id');
            $table->unsignedSmallInteger('ocr_recovery_count')->default(0)->after('ocr_error');
        });
    }

    public function down(): void
    {
        Schema::table('order_ticket_photos', function (Blueprint $table) {
            $table->dropColumn(['ocr_status', 'ocr_attempt_id', 'ocr_error', 'ocr_recovery_count']);
        });
    }
};
