<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockController extends VendorController
{
    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $products = $vendor->products()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function (Product $product) use ($vendor): array {
                $stock = StockItem::query()
                    ->where('product_id', $product->id)
                    ->where('location_type', 'vendor')
                    ->where('location_id', $vendor->id)
                    ->first();

                return [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'unit' => $product->unit,
                    'quantity' => (float) ($stock?->quantity ?? 0),
                    'alert_threshold' => (float) ($stock?->alert_threshold ?? 0),
                    'is_low' => (float) ($stock?->quantity ?? 0) <= (float) ($stock?->alert_threshold ?? 0),
                ];
            });

        return response()->json(['data' => $products]);
    }

    public function movements(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $movements = $vendor->stockMovements()
            ->with('product:id,name,unit')
            ->latest('occurred_at')
            ->limit(100)
            ->get();

        return response()->json(['data' => $movements]);
    }

    public function storeMovement(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'movement_type' => ['required', 'in:receipt,adjustment'],
            'quantity' => ['required', 'numeric', 'not_in:0', 'between:-999999,999999'],
            'reason' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'uuid'],
        ]);

        if ($data['movement_type'] === 'receipt' && (float) $data['quantity'] <= 0) {
            throw ValidationException::withMessages(['quantity' => ['Une entrée de stock doit être positive.']]);
        }

        $product = $vendor->products()->whereKey($data['product_id'])->where('is_active', true)->firstOrFail();
        $idempotencyKey = $data['idempotency_key'] ?? (string) Str::uuid();

        $movement = DB::transaction(function () use ($vendor, $product, $data, $idempotencyKey): StockMovement {
            $existing = StockMovement::query()
                ->where('vendor_id', $vendor->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $existing;
            }

            $stock = StockItem::query()->firstOrCreate(
                ['product_id' => $product->id, 'location_type' => 'vendor', 'location_id' => $vendor->id],
                ['quantity' => 0, 'alert_threshold' => 0]
            );

            $stock = StockItem::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
            $nextQuantity = round((float) $stock->quantity + (float) $data['quantity'], 3);

            if ($nextQuantity < 0) {
                throw ValidationException::withMessages(['quantity' => ['Le stock disponible est insuffisant pour cette sortie.']]);
            }

            $stock->update(['quantity' => $nextQuantity]);

            return StockMovement::create([
                'product_id' => $product->id,
                'vendor_id' => $vendor->id,
                'movement_type' => $data['movement_type'],
                'quantity' => $data['quantity'],
                'reason' => $data['reason'] ?? null,
                'idempotency_key' => $idempotencyKey,
                'occurred_at' => now(),
            ]);
        });

        return response()->json([
            'data' => $movement->load('product:id,name,unit'),
            'stock_quantity' => (float) StockItem::query()
                ->where('product_id', $product->id)
                ->where('location_type', 'vendor')
                ->where('location_id', $vendor->id)
                ->value('quantity'),
        ], 201);
    }
}