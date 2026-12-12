<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ActivityLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTicketPhotoRequest;
use App\Jobs\ProcessTicketOcr;
use App\Models\Order;
use App\Models\OrderTicket;
use App\Models\OrderTicketPhoto;
use App\Services\FinalizationService;
use App\Services\PhotoPersistenceService;
use App\Services\StorageCleanupService;
use App\Services\TicketOcrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OrderTicketController extends Controller
{
    public function __construct(
        private readonly PhotoPersistenceService $photoPersistence,
        private readonly StorageCleanupService $storageCleanup,
        private readonly FinalizationService $finalizationService,
    ) {}

    // GET /orders/{order}/tickets
    public function index(Order $order)
    {
        $tickets = $order->tickets()->with('photos')->get();

        return response()->json($tickets);
    }

    // POST /orders/{order}/tickets
    public function store(Request $request, Order $order)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        return DB::transaction(function () use ($order, $data) {
            // El estado se relee bajo lock: un pedido finalizado es inmutable.
            $lockedOrder = $this->finalizationService->lockOrderForWrite($order->id);
            if (is_array($lockedOrder)) {
                return response()->json($lockedOrder['error'], $lockedOrder['status']);
            }

            $ticket = OrderTicket::create([
                'order_id' => $order->id,
                'code' => $data['code'],
                'note' => $data['note'] ?? null,
            ]);

            ActivityLogger::log(
                action: 'order_ticket_created',
                entityType: 'order_ticket',
                entityId: $ticket->id,
                description: "Ticket agregado al pedido '{$order->code}': " . ($ticket->code ?? 'Sin código'),
                newValues: ['ticket_id' => $ticket->id, 'code' => $ticket->code],
                orderId: $order->id,
            );

            return response()->json($ticket->load('photos'), 201);
        });
    }

    // POST /orders/{order}/tickets/{ticket}/photos
    public function storePhoto(Request $request, Order $order, OrderTicket $ticket)
    {
        // Verificar que el ticket pertenece al pedido
        if ($ticket->order_id !== $order->id) {
            return response()->json(['message' => 'Ticket no encontrado'], 404);
        }

        // Las reglas/mensajes vienen de StoreTicketPhotoRequest pero se
        // aplican aquí: la comprobación de pertenencia (404) va primero.
        $data = $request->validate(
            StoreTicketPhotoRequest::reglas(),
            StoreTicketPhotoRequest::mensajes(),
        );

        $file = $data['photo'];

        // Convertir a WebP
        $photo = $this->photoPersistence->persist(
            $file,
            "orders/{$order->id}/tickets/{$ticket->id}",
            95,
            6000,
            6000,
            function (string $path) use ($data, $file, $order, $ticket): OrderTicketPhoto {
                // El estado se relee bajo lock dentro de la transacción:
                // un pedido finalizado es inmutable. El conflicto lanza
                // DomainConflictException, que además compensa el archivo.
                $this->finalizationService->assertOrderWritable($order->id);

                $maxIndex = $ticket->photos()->max('order_index') ?? -1;

                $photo = OrderTicketPhoto::create([
                    'ticket_id' => $ticket->id,
                    'path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                    'note' => $data['note'] ?? null,
                    'order_index' => $maxIndex + 1,
                ]);

                ActivityLogger::log(
                    action: 'order_ticket_photo_uploaded',
                    entityType: 'order_ticket_photo',
                    entityId: $photo->id,
                    description: "Foto agregada al ticket del pedido '{$order->code}': {$file->getClientOriginalName()}",
                    newValues: ['ticket_id' => $ticket->id, 'photo_id' => $photo->id, 'original_name' => $file->getClientOriginalName()],
                    orderId: $order->id,
                );

                return $photo;
            },
        );

        // NO despacha OCR automáticamente — el usuario lo dispara
        // manualmente desde el frontend con el botón "Escanear ticket".

        return response()->json([
            'photo' => $photo->fresh(),
            'url' => $photo->fresh()->url,
        ], 201);
    }

    // GET /orders/{order}/tickets/{ticket}/photos/{photo}/ocr-status
    // Devuelve el estado actual del OCR para polling del frontend.
    public function photoOcrStatus(Order $order, OrderTicket $ticket, OrderTicketPhoto $photo)
    {
        if ($ticket->order_id !== $order->id || $photo->ticket_id !== $ticket->id) {
            return response()->json(['message' => 'No encontrado'], 404);
        }

        return response()->json([
            'id' => $photo->id,
            // Estado efectivo único: processed_at informado implica
            // 'completado' también en filas legadas (ver modelo).
            'ocr_status' => $photo->ocr_status,
            'ocr_attempt_id' => $photo->ocr_attempt_id,
            'ocr_error' => $photo->ocr_error,
            'ocr_processed_at' => $photo->ocr_processed_at,
            'ocr_log' => $photo->ocr_log,
            'ocr_eans_count' => count(($photo->ocr_data['eans'] ?? [])),
        ]);
    }

    // GET /orders/{order}/tickets/{ticket}/photos/{photo}/highlights
    // Mapa de distribución del pedido: EANs detectados por OCR coloreados por pallet.
    // Precondiciones (validadas aquí, no en el frontend):
    //   1. La foto tiene ocr_data (fue escaneada)
    //   2. Todas las unidades del pedido están distribuidas en bases
    //   3. El pedido tiene unidades en 2+ pallets distintos
    public function photoHighlights(Order $order, OrderTicket $ticket, OrderTicketPhoto $photo)
    {
        if ($ticket->order_id !== $order->id || $photo->ticket_id !== $ticket->id) {
            return response()->json(['message' => 'No encontrado'], 404);
        }

        if (! $photo->ocr_data) {
            return response()->json(['ready' => false, 'reason' => 'Esta foto no ha sido escaneada aún.']);
        }

        // Cargar ítems del pedido
        $order->load('items');
        $orderItems = $order->items->keyBy('ean');
        $orderEans = $orderItems->keys()->all();

        // Distribución completa: por EAN, por pallet, por base
        $rows = DB::table('pallet_base_order_items as pboi')
            ->join('pallet_bases as pb', 'pb.id', '=', 'pboi.base_id')
            ->join('pallets as p', 'p.id', '=', 'pb.pallet_id')
            ->join('order_items as oi', 'oi.id', '=', 'pboi.order_item_id')
            ->where('oi.order_id', $order->id)
            ->select(
                'oi.ean',
                'p.id as pallet_id',
                'p.code as pallet_code',
                'pb.id as base_id',
                'pb.name as base_name',
                DB::raw('SUM(pboi.qty) as qty')
            )
            ->groupBy('oi.ean', 'p.id', 'p.code', 'pb.id', 'pb.name')
            ->get();

        // Agrupar por EAN y acumular metadata de pallets
        $distributionByEan = [];
        $palletMeta = [];   // pallet_id => [id, code, total_qty, product_eans, base_ids]

        foreach ($rows as $row) {
            $distributionByEan[$row->ean][] = [
                'pallet_id' => $row->pallet_id,
                'pallet_code' => $row->pallet_code,
                'base_name' => $row->base_name ?? 'Base',
                'qty' => (int) $row->qty,
            ];

            if (! isset($palletMeta[$row->pallet_id])) {
                $palletMeta[$row->pallet_id] = [
                    'id' => $row->pallet_id,
                    'code' => $row->pallet_code,
                    'total_qty' => 0,
                    'product_eans' => [],
                    'base_ids' => [],
                ];
            }
            $palletMeta[$row->pallet_id]['total_qty'] += (int) $row->qty;
            $palletMeta[$row->pallet_id]['product_eans'][$row->ean] = true;
            $palletMeta[$row->pallet_id]['base_ids'][$row->base_id] = true;
        }

        // Precondición 1: todas las unidades del pedido distribuidas
        foreach ($orderItems as $ean => $item) {
            $distQty = array_sum(array_column($distributionByEan[$ean] ?? [], 'qty'));
            if ($distQty < $item->qty) {
                return response()->json([
                    'ready' => false,
                    'reason' => "Hay productos sin organizar en bases. Por ejemplo: \"{$item->description}\" tiene {$distQty} de {$item->qty} u. distribuidas.",
                ]);
            }
        }

        // Precondición 2: 2+ pallets con unidades del pedido
        $palletCount = count($palletMeta);
        if ($palletCount < 2) {
            return response()->json([
                'ready' => false,
                'reason' => $palletCount === 0
                    ? 'Ningún producto está organizado en bases aún.'
                    : 'Todo el pedido está en un solo pallet. Usá la vista pública QR del pallet para ver los highlights.',
            ]);
        }

        // Asignar color_index estable (ordenado por pallet_id)
        ksort($palletMeta);
        $colorIndex = 0;
        $palletColorMap = [];  // pallet_id => color_index
        $palletsResponse = [];

        foreach ($palletMeta as $palletId => $meta) {
            $palletColorMap[$palletId] = $colorIndex;
            $palletsResponse[] = [
                'id' => $palletId,
                'code' => $meta['code'],
                'color_index' => $colorIndex,
                'base_count' => count($meta['base_ids']),
                'product_count' => count($meta['product_eans']),
                'total_qty' => $meta['total_qty'],
            ];
            $colorIndex++;
        }

        // Extraer mejores detecciones del ocr_data (fuzzy-matching guiado por orderEans)
        $detections = TicketOcrService::extractBestDetections($photo->ocr_data, $orderEans);

        // Construir highlights enriquecidos con datos de distribución
        $highlights = [];

        foreach ($detections as $ean => $detection) {
            $orderItem = $orderItems->get($ean);

            if (! $orderItem) {
                // EAN detectado por OCR que no pertenece a este pedido
                $highlights[] = [
                    'ean' => $ean,
                    'detected_ean' => $detection['detected_ean'],
                    'description' => null,
                    'qty_order' => null,
                    'is_split' => false,
                    'pallet_color_index' => null,
                    'not_in_order' => true,
                    'pallet_breakdown' => [],
                    'bbox' => $detection['bbox'],
                    'ean_bbox' => $detection['ean_bbox'],
                    'img_w' => $detection['img_w'],
                    'img_h' => $detection['img_h'],
                ];

                continue;
            }

            $breakdown = $distributionByEan[$ean] ?? [];
            $palletIdsHere = array_unique(array_column($breakdown, 'pallet_id'));
            $isSplit = count($palletIdsHere) > 1;

            // Añadir color_index a cada entrada del breakdown
            $breakdownWithColors = array_map(fn ($b) => array_merge($b, [
                'color_index' => $palletColorMap[$b['pallet_id']] ?? null,
            ]), $breakdown);

            $highlights[] = [
                'ean' => $ean,
                'detected_ean' => $detection['detected_ean'],
                'description' => $orderItem->description,
                'qty_order' => $orderItem->qty,
                'is_split' => $isSplit,
                'pallet_color_index' => $isSplit ? null : ($palletColorMap[$palletIdsHere[0]] ?? null),
                'not_in_order' => false,
                'pallet_breakdown' => $breakdownWithColors,
                'bbox' => $detection['bbox'],
                'ean_bbox' => $detection['ean_bbox'],
                'img_w' => $detection['img_w'],
                'img_h' => $detection['img_h'],
            ];
        }

        return response()->json([
            'ready' => true,
            'pallets' => $palletsResponse,
            'highlights' => $highlights,
            'img_w' => $photo->ocr_data['img_w'] ?? null,
            'img_h' => $photo->ocr_data['img_h'] ?? null,
        ]);
    }

    // DELETE /orders/{order}/tickets/{ticket}
    public function destroy(Order $order, OrderTicket $ticket)
    {
        // Verificar que el ticket pertenece al pedido
        if ($ticket->order_id !== $order->id) {
            return response()->json(['message' => 'Ticket no encontrado'], 404);
        }

        return DB::transaction(function () use ($order, $ticket) {
            // El estado se relee bajo lock: un pedido finalizado es inmutable.
            $lockedOrder = $this->finalizationService->lockOrderForWrite($order->id);
            if (is_array($lockedOrder)) {
                return response()->json($lockedOrder['error'], $lockedOrder['status']);
            }

            $lockedTicket = OrderTicket::whereKey($ticket->id)->lockForUpdate()->first();
            if (! $lockedTicket || $lockedTicket->order_id !== $order->id) {
                return response()->json(['message' => 'Ticket no encontrado'], 404);
            }

            $ticketCode = $lockedTicket->code ?? 'Sin código';
            $ticketId = $lockedTicket->id;

            // Las fotos caen por cascada FK; se registran intenciones de
            // borrado para todos sus objetos.
            $photos = $lockedTicket->photos()->lockForUpdate()->get();
            $paths = $photos->pluck('path')->all();

            $lockedTicket->delete();

            ActivityLogger::log(
                action: 'order_ticket_deleted',
                entityType: 'order_ticket',
                entityId: null,
                description: "Ticket eliminado del pedido '{$order->code}': {$ticketCode}",
                oldValues: ['ticket_id' => $ticketId, 'code' => $ticketCode, 'photos_count' => $photos->count()],
                orderId: $order->id,
            );

            $this->storageCleanup->scheduleDeletion($paths, 'order_ticket_deleted');

            return response()->json(['message' => 'Ticket eliminado'], 200);
        });
    }

    // POST /orders/{order}/tickets/{ticket}/photos/{photo}/trigger-ocr
    // El usuario confirma manualmente que quiere escanear (consume 1 request de Azure).
    //
    // Contrato del modelo nuevo (H-054/H-055):
    //  - 200 + intento nuevo: transición atómica a 'encolado' con UUID
    //    de generación y dispatch post-commit.
    //  - 200 idempotente: intento ya en curso ('encolado'/'ejecutando'),
    //    sin nuevo intento ni job; ocr_status refleja el estado real.
    //  - 409: foto completada (processed_at informado, también legado)
    //    o pedido done (autoridad del pedido, D-031).
    //  - 503: nueva intención bloqueada por el control de activación
    //    cerrado (ocr.recovery_enabled); respuesta recuperable que
    //    preserva autenticación, pertenencia y conflictos.
    //  - 404/429: pertenencia y throttle sin cambios.
    public function triggerOcr(Order $order, OrderTicket $ticket, OrderTicketPhoto $photo)
    {
        if ($ticket->order_id !== $order->id || $photo->ticket_id !== $ticket->id) {
            return response()->json(['message' => 'No encontrado'], 404);
        }

        $result = DB::transaction(function () use ($order, $ticket, $photo) {
            // El estado del pedido se relee bajo lock: un pedido
            // finalizado es inmutable (D-031).
            $lockedOrder = $this->finalizationService->lockOrderForWrite($order->id);
            if (is_array($lockedOrder)) {
                return ['kind' => 'error', 'error' => $lockedOrder['error'], 'status' => $lockedOrder['status']];
            }

            // La foto se bloquea FOR UPDATE: dos triggers concurrentes
            // se serializan aquí y el segundo observa el intento ya
            // creado en lugar de duplicarlo.
            $lockedPhoto = OrderTicketPhoto::query()->lockForUpdate()->find($photo->id);
            if (! $lockedPhoto || $lockedPhoto->ticket_id !== $ticket->id) {
                return ['kind' => 'error', 'error' => ['message' => 'Foto no encontrada'], 'status' => 404];
            }

            $effective = $lockedPhoto->ocr_status;

            // Terminal: una foto completada jamás vuelve a escanearse.
            if ($effective === OrderTicketPhoto::OCR_COMPLETED) {
                return [
                    'kind' => 'error',
                    'error' => [
                        'message' => 'Esta foto ya fue escaneada anteriormente.',
                        'ocr_status' => OrderTicketPhoto::OCR_COMPLETED,
                    ],
                    'status' => 409,
                ];
            }

            // Intento en curso: respuesta idempotente con el estado
            // real; no crea trabajo nuevo.
            if (in_array($effective, OrderTicketPhoto::OCR_IN_PROGRESS, true)) {
                return ['kind' => 'idempotent', 'photo' => $lockedPhoto, 'ocr_status' => $effective];
            }

            // Nueva intención (pendiente/fallido): el control de
            // activación cerrado bloquea sólo este camino. La consulta
            // de estado, los conflictos y los jobs ya encolados no se
            // ven afectados.
            if (! config('ocr.recovery_enabled', false)) {
                Log::info('OCR trigger bloqueado: modelo nuevo deshabilitado', [
                    'photo_id' => $lockedPhoto->id,
                    'ocr_status' => $effective,
                ]);

                return ['kind' => 'disabled', 'ocr_status' => $effective];
            }

            $attemptId = (string) Str::uuid();

            // Transición atómica: la condición viaja en el UPDATE. Bajo
            // el FOR UPDATE la fila no puede cambiar, pero si el
            // rowCount no es 1 nunca se declara éxito para trabajo
            // inexistente: se relee y se clasifica el estado real.
            $updated = OrderTicketPhoto::query()
                ->whereKey($lockedPhoto->id)
                ->whereNull('ocr_processed_at')
                ->where(function ($query) {
                    $query->whereNull('ocr_status')
                        ->orWhereIn('ocr_status', OrderTicketPhoto::OCR_RETRIGGERABLE);
                })
                ->update([
                    'ocr_status' => OrderTicketPhoto::OCR_QUEUED,
                    'ocr_attempt_id' => $attemptId,
                    // Nueva intención manual aceptada: reinicia el
                    // presupuesto de recuperaciones automáticas.
                    'ocr_recovery_count' => 0,
                    'ocr_error' => null,
                ]);

            if ($updated !== 1) {
                $lockedPhoto->refresh();
                $effective = $lockedPhoto->ocr_status;

                if (in_array($effective, OrderTicketPhoto::OCR_IN_PROGRESS, true)) {
                    return ['kind' => 'idempotent', 'photo' => $lockedPhoto, 'ocr_status' => $effective];
                }

                return [
                    'kind' => 'error',
                    'error' => [
                        'message' => $effective === OrderTicketPhoto::OCR_COMPLETED
                            ? 'Esta foto ya fue escaneada anteriormente.'
                            : 'No se pudo iniciar el escaneo. Reintentá.',
                        'ocr_status' => $effective,
                    ],
                    'status' => 409,
                ];
            }

            // Append al ocr_log (antes se sobrescribía): cada intento
            // queda trazado sin perder el historial.
            $line = '[' . date('H:i:s') . '] Escaneo encolado. Iniciando en breve…';
            $current = $lockedPhoto->getRawOriginal('ocr_log') ?? '';
            $lockedPhoto->ocr_log = $current === '' ? $line : $current . "\n" . $line;
            $lockedPhoto->saveQuietly();

            ActivityLogger::log(
                action: 'order_ticket_ocr_triggered',
                entityType: 'order_ticket_photo',
                entityId: $lockedPhoto->id,
                description: "OCR disparado manualmente para foto del ticket del pedido '{$order->code}'",
                newValues: ['photo_id' => $lockedPhoto->id, 'ocr_attempt_id' => $attemptId],
                orderId: $order->id,
            );

            return ['kind' => 'accepted', 'photo_id' => $lockedPhoto->id, 'attempt_id' => $attemptId];
        });

        return match ($result['kind']) {
            'error' => response()->json($result['error'], $result['status']),
            'idempotent' => response()->json([
                'message' => 'OCR ya en curso',
                'photo' => $result['photo']->fresh(),
                'ocr_status' => $result['ocr_status'],
                'already_queued' => true,
            ]),
            'disabled' => response()->json([
                'message' => 'El escaneo OCR no está habilitado en este entorno.',
                'ocr_status' => $result['ocr_status'],
            ], 503),
            'accepted' => $this->respondOcrAccepted($result['photo_id'], $result['attempt_id']),
        };
    }

    /**
     * Dispatch post-commit del intento aceptado: el estado 'encolado'
     * ya es durable y el job nunca corre dentro de la transacción.
     *
     * @return JsonResponse
     */
    private function respondOcrAccepted(int $photoId, string $attemptId)
    {
        ProcessTicketOcr::dispatchSafely($photoId, $attemptId);

        return response()->json([
            'message' => 'OCR iniciado',
            'photo' => OrderTicketPhoto::query()->find($photoId),
            'ocr_status' => OrderTicketPhoto::OCR_QUEUED,
            'already_queued' => false,
        ]);
    }

    // DELETE /orders/{order}/tickets/{ticket}/photos/{photo}
    public function destroyPhoto(Order $order, OrderTicket $ticket, OrderTicketPhoto $photo)
    {
        // Verificar que el ticket pertenece al pedido
        if ($ticket->order_id !== $order->id) {
            return response()->json(['message' => 'Ticket no encontrado'], 404);
        }

        return DB::transaction(function () use ($order, $ticket, $photo) {
            // El estado se relee bajo lock: un pedido finalizado es inmutable.
            $lockedOrder = $this->finalizationService->lockOrderForWrite($order->id);
            if (is_array($lockedOrder)) {
                return response()->json($lockedOrder['error'], $lockedOrder['status']);
            }

            $lockedPhoto = OrderTicketPhoto::whereKey($photo->id)->lockForUpdate()->first();
            if (! $lockedPhoto || $lockedPhoto->ticket_id !== $ticket->id) {
                return response()->json(['message' => 'Foto no encontrada'], 404);
            }

            $photoName = $lockedPhoto->original_name;
            $paths = [$lockedPhoto->path];

            $lockedPhoto->delete();

            ActivityLogger::log(
                action: 'order_ticket_photo_deleted',
                entityType: 'order_ticket_photo',
                entityId: null,
                description: "Foto eliminada del ticket del pedido '{$order->code}': {$photoName}",
                oldValues: ['ticket_id' => $ticket->id, 'photo_id' => $lockedPhoto->id, 'original_name' => $photoName],
                orderId: $order->id,
            );

            $this->storageCleanup->scheduleDeletion($paths, 'order_ticket_photo_deleted');

            return response()->json(['message' => 'Foto eliminada'], 200);
        });
    }
}
