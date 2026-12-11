<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\StockInventory;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockInventoryController extends VendorController
{
    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $marketId = $this->marketId($request, $vendor);

        return response()->json([
            'data' => $vendor->stockInventories()
                ->with('market:id,name')
                ->withCount('items')
                ->when(
                    $marketId === null,
                    fn ($query) => $query->whereNull('market_id'),
                    fn ($query) => $query->where('market_id', $marketId)
                )
                ->latest('started_at')
                ->limit(50)
                ->get(),
        ]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $data = $request->validate([
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        [$locationType, $locationId] = $this->location($vendor, $marketId);

        $inventory = DB::transaction(function () use ($vendor, $data, $marketId, $locationType, $locationId): StockInventory {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $reference = 'INV-'.now()->format('Ymd').'-'.Str::upper(Str::random(7));
            $inventory = $vendor->stockInventories()->create([
                'market_id' => $marketId,
                'reference' => $reference,
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'started_at' => now(),
            ]);

            $products = $vendor->products()
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $stocks = StockItem::query()
                ->whereIn('product_id', $products->pluck('id'))
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('product_id');

            foreach ($products as $product) {
                $inventory->items()->create([
                    'product_id' => $product->id,
                    'expected_quantity' => (float) ($stocks->get($product->id)?->quantity ?? 0),
                    'counted_quantity' => null,
                    'difference' => 0,
                ]);
            }

            return $inventory;
        });

        return response()->json([
            'data' => $inventory->load(['items.product:id,name,sku,unit', 'market:id,name']),
        ], 201);
    }

    public function show(Request $request, Vendor $vendor, StockInventory $inventory): JsonResponse
    {
        $this->authorizeInventory($request, $vendor, $inventory);

        return response()->json([
            'data' => $inventory->load(['items.product:id,name,sku,unit', 'market:id,name']),
        ]);
    }

    public function updateCounts(Request $request, Vendor $vendor, StockInventory $inventory): JsonResponse
    {
        $this->authorizeInventory($request, $vendor, $inventory);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.counted_quantity' => ['required', 'numeric', 'min:0', 'max:999999'],
        ]);

        DB::transaction(function () use ($inventory, $data): void {
            // The same parent lock is used by finalize(), preventing a count
            // update from racing with inventory posting.
            $lockedInventory = StockInventory::query()
                ->whereKey($inventory->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($lockedInventory->status === 'draft', 409, 'Cet inventaire est déjà clôturé.');

            foreach ($data['items'] as $line) {
                $item = $lockedInventory->items()
                    ->where('product_id', $line['product_id'])
                    ->lockForUpdate()
                    ->first();

                if (! $item) {
                    throw ValidationException::withMessages([
                        'items' => ['Un produit ne fait pas partie de cet inventaire.'],
                    ]);
                }

                $countedQuantity = round((float) $line['counted_quantity'], 3);
                $item->update([
                    'counted_quantity' => $countedQuantity,
                    'difference' => round($countedQuantity - (float) $item->expected_quantity, 3),
                ]);
            }
        });

        return response()->json([
            'data' => StockInventory::query()
                ->whereKey($inventory->id)
                ->with(['items.product:id,name,sku,unit', 'market:id,name'])
                ->firstOrFail(),
        ]);
    }

    public function finalize(Request $request, Vendor $vendor, StockInventory $inventory): JsonResponse
    {
        $this->authorizeInventory($request, $vendor, $inventory);

        $result = DB::transaction(function () use ($vendor, $inventory): array {
            // Use the same seller-first lock order as sales and stock movements.
            // Finalizing an inventory writes a movement with a vendor foreign key;
            // locking stock first could deadlock against a sale holding the vendor.
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $lockedInventory = StockInventory::query()
                ->whereKey($inventory->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInventory->status === 'posted') {
                return [$lockedInventory->load(['items.product:id,name,sku,unit', 'market:id,name']), true];
            }

            $items = $lockedInventory->items()->with('product')->orderBy('product_id')->get();

            if ($items->isEmpty() || $items->contains(fn ($item): bool => $item->counted_quantity === null)) {
                throw ValidationException::withMessages([
                    'items' => ['Renseignez le comptage de chaque produit avant de clôturer l’inventaire.'],
                ]);
            }

            $locationType = $lockedInventory->market_id ? 'market' : 'vendor';
            $locationId = $lockedInventory->market_id ?? $vendor->id;

            foreach ($items as $item) {
                $defaultThreshold = $lockedInventory->market_id !== null
                    ? (float) (StockItem::query()
                        ->where('product_id', $item->product_id)
                        ->where('location_type', 'vendor')
                        ->where('location_id', $vendor->id)
                        ->value('alert_threshold') ?? 0)
                    : 0;
                $stock = StockItem::query()->firstOrCreate(
                    ['product_id' => $item->product_id, 'location_type' => $locationType, 'location_id' => $locationId],
                    ['quantity' => 0, 'alert_threshold' => $defaultThreshold]
                );

                $stock = StockItem::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
                $counted = round((float) $item->counted_quantity, 3);
                $currentQuantity = round((float) $stock->quantity, 3);
                $expectedQuantity = round((float) $item->expected_quantity, 3);

                // Do not overwrite sales, receipts or losses recorded after the inventory snapshot.
                if ($currentQuantity !== $expectedQuantity) {
                    throw ValidationException::withMessages([
                        'items' => ["Le stock de {$item->product->name} a changé depuis le début de l’inventaire. Actualisez le comptage avant de clôturer."],
                    ]);
                }

                $actualDelta = round($counted - $currentQuantity, 3);
                $variance = round($counted - $expectedQuantity, 3);

                $stock->update(['quantity' => $counted]);
                $item->update(['difference' => $variance]);

                if ($actualDelta !== 0.0) {
                    StockMovement::create([
                        'product_id' => $item->product_id,
                        'vendor_id' => $vendor->id,
                        'market_id' => $lockedInventory->market_id,
                        'movement_type' => 'inventory',
                        'location_type' => $locationType,
                        'location_id' => $locationId,
                        'quantity' => $actualDelta,
                        'reason' => 'Régularisation inventaire '.$lockedInventory->reference,
                        'idempotency_key' => (string) Str::uuid(),
                        'occurred_at' => now(),
                    ]);
                }
            }

            $lockedInventory->update([
                'status' => 'posted',
                'posted_at' => now(),
            ]);

            return [$lockedInventory->fresh()->load(['items.product:id,name,sku,unit', 'market:id,name']), false];
        }, 3);

        return response()->json([
            'data' => $result[0],
            'already_posted' => $result[1],
        ], 200);
    }

    private function authorizeInventory(Request $request, Vendor $vendor, StockInventory $inventory): void
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $inventory->vendor_id === (int) $vendor->id, 404);
    }

    private function marketId(Request $request, Vendor $vendor): ?int
    {
        $data = $request->validate(['market_id' => ['nullable', 'integer', 'exists:markets,id']]);
        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;

        if ($marketId !== null) {
            abort_unless($vendor->markets()->whereKey($marketId)->exists(), 404);
        }

        return $marketId;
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
}
