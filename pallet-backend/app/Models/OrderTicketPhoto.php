<?php

namespace App\Models;

use App\Models\Concerns\RejectsInvalidIntegerRouteBindings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class OrderTicketPhoto extends Model
{
    use RejectsInvalidIntegerRouteBindings;

    // Estados persistidos del modelo OCR nuevo. El estado efectivo se
    // deriva en getOcrStatusAttribute: ocr_processed_at informado
    // implica 'completado' siempre (terminal de sólo lectura, también
    // para filas legadas); si no, el ocr_status persistido o 'pendiente'.
    public const OCR_PENDING = 'pendiente';

    public const OCR_QUEUED = 'encolado';

    public const OCR_RUNNING = 'ejecutando';

    public const OCR_COMPLETED = 'completado';

    public const OCR_FAILED = 'fallido';

    /** Estados desde los que un trigger-ocr puede crear un intento nuevo. */
    public const OCR_RETRIGGERABLE = [self::OCR_PENDING, self::OCR_FAILED];

    /** Estados con un intento en curso (responden 200 idempotente). */
    public const OCR_IN_PROGRESS = [self::OCR_QUEUED, self::OCR_RUNNING];

    protected $fillable = [
        'ticket_id',
        'path',
        'original_name',
        'note',
        'order_index',
        'ocr_data',
        'ocr_processed_at',
        'ocr_log',
        'ocr_status',
        'ocr_attempt_id',
        'ocr_error',
        'ocr_recovery_count',
    ];

    protected $appends = ['url'];

    protected function casts(): array
    {
        return [
            'ocr_data' => 'array',
            'ocr_processed_at' => 'datetime',
            'ocr_recovery_count' => 'integer',
        ];
    }

    /**
     * Estado efectivo único del OCR (regla de la propuesta v1.2):
     * ocr_processed_at informado ⇒ 'completado' siempre — el código
     * viejo sólo lo escribía al finalizar y el nuevo sólo en la
     * transición a completado, así que una fila histórica ambigua se
     * lee como completada sin backfill. Sin timestamp, el estado
     * persistido o 'pendiente'.
     *
     * El valor crudo de la columna se lee con getRawOriginal('ocr_status').
     */
    public function getOcrStatusAttribute(): string
    {
        if ($this->ocr_processed_at !== null) {
            return self::OCR_COMPLETED;
        }

        return $this->attributes['ocr_status'] ?? self::OCR_PENDING;
    }

    public function getUrlAttribute(): string
    {
        return Storage::disk(config('filesystems.default', 'public'))->url($this->path);
    }

    /** @return BelongsTo<OrderTicket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(OrderTicket::class, 'ticket_id');
    }
}
