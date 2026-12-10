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
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'idempotency_key' => ['required', 'uuid'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        $occurredAt = isset($data['occurred_at'])
            ? Carbon::parse($data['occurred_at'])->toISOString()
            : null;
        $payloadHash = hash('sha256', json_encode([
            'product_id' => (int) $data['product_id'],
            'market_id' => $marketId,
            'loss_type' => $data['loss_type'],
            'quantity' => round((float) $data['quantity'], 3),
            'unit_cost' => array_key_exists('unit_cost', $data) && $data['unit_cost'] !== null
                ? round((float) $data['unit_cost'], 2)
                : null,
            'notes' => $data['notes'] ?? null,
            'occurred_at' => $occurredAt,
        ], JSON_THROW_ON_ERROR));

        [$loss, $duplicate] = DB::transaction(function () use (
            $vendor, $data, $marketId, $occurredAt, $payloadHash
        ): array {
            // Serialize loss submissions for this seller before stock is locked.
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $existing = Loss::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing) {
                abort_unless((int) $existing->vendor_id === (int) $vendor->id, 409, 'Cette clé d’idempotence appartient à une autre opération.');
                if ($existing->payload_hash !== null) {
                    abort_unless(hash_equals($existing->payload_hash, $payloadHash), 409, 'Cette clé d’idempotence a déjà été utilisée pour une perte différente.');
                }

                return [$existing->load('product:id,name,unit'), true];
            }

            $product = $vendor->products()
                ->whereKey($data['product_id'])
                ->where('is_active', true)
                ->firstOrFail();

            if ($marketId !== null && ! $vendor->markets()->whereKey($marketId)->exists()) {
                throw ValidationException::withMessages([
                    'market_id' => ['Ce marché ne fait pas partie des marchés associés au vendeur.'],
                ]);
            }

            $locationType = $marketId !== null ? 'market' : 'vendor';
            $locationId = $marketId ?? $vendor->id;
            $stock = StockItem::query()
                ->where('product_id', $product->id)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->lockForUpdate()
                ->first();

            if (! $stock || (float) $stock->quantity < (float) $data['quantity']) {
                throw ValidationException::withMessages([
                    'quantity' => ['Stock insuffisant pour enregistrer cette perte.'],
                ]);
            }

            $unitCost = (float) ($data['unit_cost'] ?? $product->cost_price);
            $loss = $vendor->losses()->create([
                'product_id' => $product->id,
                'market_id' => $marketId,
                'loss_type' => $data['loss_type'],
                'quantity' => round((float) $data['quantity'], 3),
                'unit_cost' => $unitCost,
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash,
                'occurred_at' => $occurredAt !== null ? Carbon::parse($occurredAt) : now(),
            ]);

            $stock->update([
                'quantity' => round((float) $stock->quantity - (float) $data['quantity'], 3),
            ]);

            StockMovement::create([
                'product_id' => $product->id,
                'vendor_id' => $vendor->id,
                'market_id' => $marketId,
                'location_type' => $locationType,
                'location_id' => $locationId,
                'movement_type' => 'loss',
                'quantity' => -((float) $data['quantity']),
                'reason' => 'Perte '.$loss->loss_type,
                'idempotency_key' => (string) Str::uuid(),
                'occurred_at' => $loss->occurred_at,
            ]);

            return [$loss->load('product:id,name,unit'), false];
        }, 3);

        return response()->json(['data' => $loss, 'duplicate' => $duplicate], $duplicate ? 200 : 201);
    }
}
