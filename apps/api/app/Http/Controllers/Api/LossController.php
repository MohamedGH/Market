<?php

namespace App\Http\Controllers\Api;

use App\Models\Loss;
use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LossController extends VendorController
{
    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        return response()->json([
            'data' => $vendor->losses()->with('product:id,name,unit')->latest('occurred_at')->limit(100)->get(),
        ]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'loss_type' => ['required', 'in:unsold,spoiled,damaged,other'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $product = $vendor->products()->whereKey($data['product_id'])->where('is_active', true)->firstOrFail();
        $existing = $vendor->losses()->where('idempotency_key', $data['idempotency_key'])->first();
        if ($existing) {
            return response()->json(['data' => $existing, 'duplicate' => true]);
        }

        $occurredAt = isset($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now();

        $loss = DB::transaction(function () use ($vendor, $product, $data, $occurredAt): Loss {
            $stock = StockItem::query()
                ->where('product_id', $product->id)
                ->where('location_type', 'vendor')
                ->where('location_id', $vendor->id)
                ->lockForUpdate()
                ->first();

            if (! $stock || (float) $stock->quantity < (float) $data['quantity']) {
                throw ValidationException::withMessages(['quantity' => ['Stock insuffisant pour enregistrer cette perte.']]);
            }

            $unitCost = (float) ($data['unit_cost'] ?? $product->cost_price);
            $loss = $vendor->losses()->create([
                'product_id' => $product->id,
                'loss_type' => $data['loss_type'],
                'quantity' => $data['quantity'],
                'unit_cost' => $unitCost,
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $data['idempotency_key'],
                'occurred_at' => $occurredAt,
            ]);

            $stock->update(['quantity' => round((float) $stock->quantity - (float) $data['quantity'], 3)]);

            StockMovement::create([
                'product_id' => $product->id,
                'vendor_id' => $vendor->id,
                'movement_type' => 'loss',
                'quantity' => -$data['quantity'],
                'reason' => 'Perte '.$loss->loss_type,
                'idempotency_key' => (string) Str::uuid(),
                'occurred_at' => $occurredAt,
            ]);

            return $loss->load('product:id,name,unit');
        });

        return response()->json(['data' => $loss], 201);
    }
}