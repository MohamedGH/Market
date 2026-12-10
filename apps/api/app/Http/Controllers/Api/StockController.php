<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockController extends VendorController
{
    public function markets(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        return response()->json([
            'data' => $vendor->markets()
                ->orderBy('name')
                ->get(['markets.id', 'markets.name', 'markets.city', 'markets.status']),
        ]);
    }

    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $marketId = $this->validatedMarketId($request, $vendor);
        [$locationType, $locationId] = $this->location($vendor, $marketId);

        $products = $vendor->products()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $stocks = StockItem::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->get()
            ->keyBy('product_id');
        $centralThresholds = StockItem::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->where('location_type', 'vendor')
            ->where('location_id', $vendor->id)
            ->pluck('alert_threshold', 'product_id');

        return response()->json([
            'data' => $products->map(function (Product $product) use ($stocks, $centralThresholds, $marketId): array {
                $stock = $stocks->get($product->id);
                $quantity = (float) ($stock?->quantity ?? 0);
                $threshold = (float) ($stock?->alert_threshold ?? $centralThresholds->get($product->id, 0));

                return [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'unit' => $product->unit,
                    'quantity' => $quantity,
                    'alert_threshold' => $threshold,
                    'is_low' => $quantity <= $threshold,
                    'market_id' => $marketId,
                ];
            }),
        ]);
    }

    public function alerts(Request $request, Vendor $vendor): JsonResponse
    {
        $payload = $this->index($request, $vendor)->getData(true);

        return response()->json([
            'data' => collect($payload['data'])
                ->filter(fn (array $item): bool => $item['is_low'])
                ->map(function (array $item): array {
                    $item['suggested_reorder_quantity'] = max(
                        (float) $item['alert_threshold'] * 2 - (float) $item['quantity'],
                        (float) $item['alert_threshold']
                    );

                    return $item;
                })
                ->values(),
        ]);
    }

    public function movements(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $marketId = $this->validatedMarketId($request, $vendor);

        $movements = $vendor->stockMovements()
            ->with([
                'product:id,name,unit',
                'supplier:id,name',
                'market:id,name',
            ])
            ->when(
                $marketId === null,
                fn ($query) => $query->whereNull('market_id'),
                fn ($query) => $query->where('market_id', $marketId)
            )
            ->latest('occurred_at')
            ->limit(250)
            ->get();

        return response()->json(['data' => $movements]);
    }

    public function storeMovement(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'movement_type' => ['required', 'in:receipt,issue,adjustment'],
            'quantity' => ['required', 'numeric', 'not_in:0', 'between:-999999,999999'],
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'reason' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'uuid'],
        ]);

        if (round(abs((float) $data['quantity']), 3) < 0.001) {
            throw ValidationException::withMessages([
                'quantity' => ['La quantité doit être d’au moins 0,001 unité.'],
            ]);
        }

        if (in_array($data['movement_type'], ['receipt', 'issue'], true) && (float) $data['quantity'] <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Une entrée ou une sortie doit être exprimée par une quantité positive.'],
            ]);
        }

        if (($data['supplier_id'] ?? null) && $data['movement_type'] !== 'receipt') {
            throw ValidationException::withMessages([
                'supplier_id' => ['Un fournisseur ne peut être associé qu’à une entrée de stock.'],
            ]);
        }

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        [$locationType, $locationId] = $this->location($vendor, $marketId);
        $product = $vendor->products()->whereKey($data['product_id'])->where('is_active', true)->firstOrFail();
        $supplier = isset($data['supplier_id'])
            ? $vendor->suppliers()->whereKey($data['supplier_id'])->where('is_active', true)->firstOrFail()
            : null;
        $idempotencyKey = $data['idempotency_key'] ?? (string) Str::uuid();

        [$movement, $duplicate, $stockQuantity] = DB::transaction(function () use (
            $vendor, $product, $data, $marketId, $locationType, $locationId, $supplier, $idempotencyKey
        ): array {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            // The database uniqueness constraint is global, so look up the
            // key globally as well. A cross-vendor collision is a 409, not a
            // late unique-constraint exception.
            $existing = StockMovement::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                abort_unless((int) $existing->vendor_id === (int) $vendor->id, 409, 'Cette clé d’idempotence appartient à un autre vendeur.');
                $expectedDelta = match ($data['movement_type']) {
                    'receipt' => (float) $data['quantity'],
                    'issue' => -(float) $data['quantity'],
                    default => (float) $data['quantity'],
                };
                $sameRequest = (int) $existing->product_id === (int) $product->id
                    && $existing->movement_type === $data['movement_type']
                    && (float) $existing->quantity === round($expectedDelta, 3)
                    && $existing->location_type === $locationType
                    && (int) $existing->location_id === (int) $locationId
                    && (int) ($existing->supplier_id ?? 0) === (int) ($supplier?->id ?? 0)
                    && (string) ($existing->reason ?? '') === (string) ($data['reason'] ?? '');

                abort_unless($sameRequest, 409, 'Cette clé d’idempotence a déjà été utilisée pour un mouvement différent.');

                $quantity = StockItem::query()
                    ->where('product_id', $product->id)
                    ->where('location_type', $locationType)
                    ->where('location_id', $locationId)
                    ->value('quantity');

                return [$existing, true, (float) ($quantity ?? 0)];
            }

            $defaultThreshold = $locationType === 'market'
                ? (float) (StockItem::query()
                    ->where('product_id', $product->id)
                    ->where('location_type', 'vendor')
                    ->where('location_id', $vendor->id)
                    ->value('alert_threshold') ?? 0)
                : 0;
            $stock = StockItem::query()->firstOrCreate(
                ['product_id' => $product->id, 'location_type' => $locationType, 'location_id' => $locationId],
                ['quantity' => 0, 'alert_threshold' => $defaultThreshold]
            );
            $stock = StockItem::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();

            $inputQuantity = (float) $data['quantity'];
            $delta = match ($data['movement_type']) {
                'receipt' => $inputQuantity,
                'issue' => -$inputQuantity,
                default => $inputQuantity,
            };
            $nextQuantity = round((float) $stock->quantity + $delta, 3);

            if ($nextQuantity < 0) {
                throw ValidationException::withMessages([
                    'quantity' => ['Le stock disponible est insuffisant pour cette sortie.'],
                ]);
            }

            $stock->update(['quantity' => $nextQuantity]);

            $movement = StockMovement::create([
                'product_id' => $product->id,
                'vendor_id' => $vendor->id,
                'market_id' => $marketId,
                'supplier_id' => $supplier?->id,
                'movement_type' => $data['movement_type'],
                'location_type' => $locationType,
                'location_id' => $locationId,
                'quantity' => $delta,
                'reason' => $data['reason'] ?? null,
                'idempotency_key' => $idempotencyKey,
                'occurred_at' => now(),
            ]);

            return [$movement, false, $nextQuantity];
        });

        return response()->json([
            'data' => $movement->load(['product:id,name,unit', 'supplier:id,name', 'market:id,name']),
            'stock_quantity' => $stockQuantity,
            'duplicate' => $duplicate,
        ], $duplicate ? 200 : 201);
    }

    public function transfer(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'min:0.001', 'max:999999'],
            'source_market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'destination_market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'reason' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $sourceMarketId = isset($data['source_market_id']) ? (int) $data['source_market_id'] : null;
        $destinationMarketId = isset($data['destination_market_id']) ? (int) $data['destination_market_id'] : null;

        if ($sourceMarketId === $destinationMarketId) {
            throw ValidationException::withMessages([
                'destination_market_id' => ['La source et la destination doivent être deux emplacements différents.'],
            ]);
        }

        foreach (array_filter([$sourceMarketId, $destinationMarketId]) as $marketId) {
            if (! $vendor->markets()->whereKey($marketId)->exists()) {
                throw ValidationException::withMessages([
                    'market_id' => ['Un des marchés sélectionnés n’est pas associé à ce vendeur.'],
                ]);
            }
        }

        $product = $vendor->products()->whereKey($data['product_id'])->where('is_active', true)->firstOrFail();
        $sourceType = $sourceMarketId ? 'market' : 'vendor';
        $sourceId = $sourceMarketId ?? $vendor->id;
        $destinationType = $destinationMarketId ? 'market' : 'vendor';
        $destinationId = $destinationMarketId ?? $vendor->id;

        [$transfer, $duplicate] = DB::transaction(function () use (
            $vendor, $product, $data, $sourceMarketId, $destinationMarketId, $sourceType, $sourceId, $destinationType, $destinationId
        ): array {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $existing = StockTransfer::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing) {
                abort_unless((int) $existing->vendor_id === (int) $vendor->id, 409, 'Cette clé d’idempotence appartient à un autre vendeur.');
                $sameRequest = (int) $existing->product_id === (int) $product->id
                    && round((float) $existing->quantity, 3) === round((float) $data['quantity'], 3)
                    && (int) ($existing->source_market_id ?? 0) === (int) ($sourceMarketId ?? 0)
                    && (int) ($existing->destination_market_id ?? 0) === (int) ($destinationMarketId ?? 0)
                    && (string) ($existing->reason ?? '') === (string) ($data['reason'] ?? '');

                abort_unless($sameRequest, 409, 'Cette clé d’idempotence a déjà été utilisée pour un transfert différent.');

                return [$existing->load(['product:id,name,unit', 'sourceMarket:id,name', 'destinationMarket:id,name']), true];
            }

            $source = StockItem::query()
                ->where('product_id', $product->id)
                ->where('location_type', $sourceType)
                ->where('location_id', $sourceId)
                ->first();

            if (! $source) {
                throw ValidationException::withMessages([
                    'quantity' => ['Aucun stock disponible dans l’emplacement source.'],
                ]);
            }

            $destination = StockItem::query()->firstOrCreate(
                ['product_id' => $product->id, 'location_type' => $destinationType, 'location_id' => $destinationId],
                ['quantity' => 0, 'alert_threshold' => (float) $source->alert_threshold]
            );

            $lockedStocks = StockItem::query()
                ->whereIn('id', [$source->id, $destination->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $source = $lockedStocks->get($source->id);
            $destination = $lockedStocks->get($destination->id);
            $quantity = round((float) $data['quantity'], 3);

            if (! $source || ! $destination || (float) $source->quantity < $quantity) {
                throw ValidationException::withMessages([
                    'quantity' => ['Le stock disponible est insuffisant pour ce transfert.'],
                ]);
            }

            $source->update(['quantity' => round((float) $source->quantity - $quantity, 3)]);
            $destination->update(['quantity' => round((float) $destination->quantity + $quantity, 3)]);

            $reference = 'TR-'.now()->format('Ymd').'-'.Str::upper(Str::random(8));
            $transfer = StockTransfer::create([
                'vendor_id' => $vendor->id,
                'product_id' => $product->id,
                'source_location_type' => $sourceType,
                'source_location_id' => $sourceId,
                'source_market_id' => $sourceMarketId,
                'destination_location_type' => $destinationType,
                'destination_location_id' => $destinationId,
                'destination_market_id' => $destinationMarketId,
                'quantity' => $quantity,
                'reference' => $reference,
                'idempotency_key' => $data['idempotency_key'],
                'reason' => $data['reason'] ?? null,
                'occurred_at' => now(),
            ]);

            foreach ([
                [
                    'type' => 'transfer_out',
                    'location_type' => $sourceType,
                    'location_id' => $sourceId,
                    'market_id' => $sourceMarketId,
                    'quantity' => -$quantity,
                ],
                [
                    'type' => 'transfer_in',
                    'location_type' => $destinationType,
                    'location_id' => $destinationId,
                    'market_id' => $destinationMarketId,
                    'quantity' => $quantity,
                ],
            ] as $side) {
                StockMovement::create([
                    'product_id' => $product->id,
                    'vendor_id' => $vendor->id,
                    'market_id' => $side['market_id'],
                    'movement_type' => $side['type'],
                    'location_type' => $side['location_type'],
                    'location_id' => $side['location_id'],
                    'quantity' => $side['quantity'],
                    'reason' => ($data['reason'] ?? 'Transfert interne').' · '.$reference,
                    'transfer_reference' => $reference,
                    'idempotency_key' => (string) Str::uuid(),
                    'occurred_at' => now(),
                ]);
            }

            return [$transfer->load(['product:id,name,unit', 'sourceMarket:id,name', 'destinationMarket:id,name']), false];
        });

        return response()->json(['data' => $transfer, 'duplicate' => $duplicate], $duplicate ? 200 : 201);
    }

    public function updateThreshold(Request $request, Vendor $vendor, Product $product): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $product->vendor_id === (int) $vendor->id && $product->is_active, 404);

        $data = $request->validate([
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'alert_threshold' => ['required', 'numeric', 'min:0', 'max:999999'],
        ]);

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        [$locationType, $locationId] = $this->location($vendor, $marketId);

        $stock = DB::transaction(function () use ($vendor, $product, $locationType, $locationId, $data): StockItem {
            // Use the same vendor-first lock order as sales, receipts and
            // inventory operations so concurrent stock writes are serialized.
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $stock = StockItem::query()
                ->where('product_id', $product->id)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->lockForUpdate()
                ->first();

            if ($stock) {
                $stock->update(['alert_threshold' => $data['alert_threshold']]);
            } else {
                $stock = StockItem::query()->create([
                    'product_id' => $product->id,
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                    'quantity' => 0,
                    'alert_threshold' => $data['alert_threshold'],
                ]);
            }

            return $stock->refresh();
        }, 3);

        return response()->json([
            'data' => [
                'product_id' => $product->id,
                'quantity' => (float) $stock->quantity,
                'alert_threshold' => (float) $stock->alert_threshold,
                'is_low' => (float) $stock->quantity <= (float) $stock->alert_threshold,
                'market_id' => $marketId,
            ],
        ]);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function location(Vendor $vendor, ?int $marketId): array
    {
        if ($marketId !== null) {
            abort_unless($vendor->markets()->whereKey($marketId)->exists(), 404);

            return ['market', $marketId];
        }

        return ['vendor', $vendor->id];
    }

    private function validatedMarketId(Request $request, Vendor $vendor): ?int
    {
        $data = $request->validate(['market_id' => ['nullable', 'integer', 'exists:markets,id']]);
        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;

        if ($marketId !== null) {
            abort_unless($vendor->markets()->whereKey($marketId)->exists(), 404);
        }

        return $marketId;
    }
}
