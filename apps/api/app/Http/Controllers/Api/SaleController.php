<?php

namespace App\Http\Controllers\Api;

use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\TerminalPaymentSession;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaleController extends VendorController
{
    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        return response()->json([
            'data' => $vendor->sales()->with('items')->latest('sold_at')->limit(100)->get(),
        ]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:999999'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'items.*.cost_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'discount_total' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            // Card payments are created only after the Stripe Terminal flow confirms capture.
            'payment_method' => ['required', 'in:cash,transfer,other'],
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'idempotency_key' => ['required', 'uuid'],
            'sold_at' => ['nullable', 'date'],
        ]);

        // Hash the normalized request, not the current catalogue values. A retry
        // must match the original request even if a product price has since changed.
        $canonicalItems = collect($data['items'])->map(fn (array $line): array => [
            'product_id' => (int) $line['product_id'],
            'quantity' => number_format(round((float) $line['quantity'], 3), 3, '.', ''),
            'unit_price' => array_key_exists('unit_price', $line) && $line['unit_price'] !== null
                ? number_format(round((float) $line['unit_price'], 2), 2, '.', '')
                : null,
            'cost_price' => array_key_exists('cost_price', $line) && $line['cost_price'] !== null
                ? number_format(round((float) $line['cost_price'], 2), 2, '.', '')
                : null,
        ])->all();
        usort($canonicalItems, fn (array $left, array $right): int => strcmp(
            json_encode($left, JSON_THROW_ON_ERROR),
            json_encode($right, JSON_THROW_ON_ERROR),
        ));

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        $payloadHash = hash('sha256', json_encode([
            'items' => $canonicalItems,
            'discount_total' => number_format(round((float) ($data['discount_total'] ?? 0), 2), 2, '.', ''),
            'payment_method' => $data['payment_method'],
            'market_id' => $marketId,
            'sold_at' => $data['sold_at'] ?? null,
        ], JSON_THROW_ON_ERROR));

        [$sale, $duplicate] = DB::transaction(function () use ($vendor, $data, $canonicalItems, $marketId, $payloadHash): array {
            // Serialize sale creation for this seller, then lock stock rows in a
            // stable product order to avoid double decrements and deadlocks.
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $existing = Sale::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing) {
                abort_unless((int) $existing->vendor_id === (int) $vendor->id, 409, 'Cette clé d’idempotence appartient à une autre vente.');
                $existing->loadMissing('items');
                if (is_string($existing->payload_hash)) {
                    abort_unless(
                        hash_equals($existing->payload_hash, $payloadHash),
                        409,
                        'Cette clé d’idempotence a déjà été utilisée pour une vente différente.',
                    );
                } else {
                    // Preserve retries for sales accepted before payload hashes
                    // were deployed. Optional historical prices remain wildcards.
                    $unmatched = $existing->items->map(fn ($item): array => [
                        'product_id' => (int) $item->product_id,
                        'quantity' => number_format(round((float) $item->quantity, 3), 3, '.', ''),
                        'unit_price' => number_format(round((float) $item->unit_price, 2), 2, '.', ''),
                        'cost_price' => number_format(round((float) $item->cost_price, 2), 2, '.', ''),
                    ])->all();

                    $legacyItemsMatch = count($unmatched) === count($canonicalItems);
                    foreach ($canonicalItems as $line) {
                        $found = null;
                        foreach ($unmatched as $index => $stored) {
                            if (
                                $stored['product_id'] === $line['product_id']
                                && $stored['quantity'] === $line['quantity']
                                && ($line['unit_price'] === null || $stored['unit_price'] === $line['unit_price'])
                                && ($line['cost_price'] === null || $stored['cost_price'] === $line['cost_price'])
                            ) {
                                $found = $index;
                                break;
                            }
                        }
                        if ($found === null) {
                            $legacyItemsMatch = false;
                            break;
                        }
                        unset($unmatched[$found]);
                    }

                    $legacySaleMatches = $legacyItemsMatch
                        && round((float) $existing->discount_total, 2) === round((float) ($data['discount_total'] ?? 0), 2)
                        && $existing->payment_method === $data['payment_method']
                        && (int) ($existing->market_id ?? 0) === (int) ($marketId ?? 0)
                        && (! isset($data['sold_at']) || $existing->sold_at?->timestamp === Carbon::parse($data['sold_at'])->timestamp);

                    abort_unless($legacySaleMatches, 409, 'Cette ancienne clé de vente correspond à un contenu différent.');
                    $existing->update(['payload_hash' => $payloadHash]);
                }

                return [$existing->load('items'), true];
            }

            // Cash and Stripe Terminal keys must not collide across their
            // separate idempotency tables. Both flows hold the seller lock, so
            // this check is race-safe against terminal session creation.
            $terminalSession = TerminalPaymentSession::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            abort_if(
                $terminalSession !== null,
                409,
                'Cette clé d’idempotence est déjà utilisée par une session de paiement Stripe.',
            );

            abort_if(
                OnlineOrder::query()->where('idempotency_key', $data['idempotency_key'])->exists(),
                409,
                'Cette clé d’idempotence est déjà utilisée par une commande en ligne.',
            );

            if ($marketId !== null && ! $vendor->markets()->whereKey($marketId)->exists()) {
                throw ValidationException::withMessages([
                    'market_id' => ['Ce marché ne fait pas partie des marchés associés au vendeur.'],
                ]);
            }

            $productIds = collect($canonicalItems)->pluck('product_id')->unique()->values();
            $products = $vendor->products()
                ->whereIn('id', $productIds)
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== $productIds->count()) {
                throw ValidationException::withMessages([
                    'items' => ['Un ou plusieurs produits ne sont pas accessibles dans ce compte vendeur.'],
                ]);
            }

            $locationType = $marketId !== null ? 'market' : 'vendor';
            $locationId = $marketId ?? $vendor->id;
            $requiredByProduct = collect($canonicalItems)
                ->groupBy('product_id')
                ->map(fn ($lines): float => round($lines->sum(fn (array $line): float => (float) $line['quantity']), 3));

            $stocks = StockItem::query()
                ->whereIn('product_id', $productIds)
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('product_id');

            foreach ($requiredByProduct as $productId => $requiredQuantity) {
                $stock = $stocks->get((int) $productId);
                $product = $products->get((int) $productId);

                if (! $stock || (float) $stock->quantity < $requiredQuantity) {
                    throw ValidationException::withMessages([
                        'items' => ['Stock insuffisant pour le produit : '.$product->name.'.'],
                    ]);
                }
            }

            $preparedItems = [];
            $subtotal = 0.0;

            foreach ($canonicalItems as $line) {
                /** @var Product $product */
                $product = $products->get((int) $line['product_id']);
                $quantity = (float) $line['quantity'];
                // Offline sales carry the price observed by the seller at checkout time.
                // If omitted, the current server-side catalogue remains authoritative.
                $unitPrice = $line['unit_price'] !== null ? (float) $line['unit_price'] : (float) $product->price;
                $costPrice = $line['cost_price'] !== null ? (float) $line['cost_price'] : (float) $product->cost_price;
                $lineTotal = round($unitPrice * $quantity, 2);
                $subtotal += $lineTotal;
                $preparedItems[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'cost_price' => $costPrice,
                    'line_total' => $lineTotal,
                ];
            }

            $subtotal = round($subtotal, 2);
            $discount = round((float) ($data['discount_total'] ?? 0), 2);
            if ($discount > $subtotal) {
                throw ValidationException::withMessages([
                    'discount_total' => ['La remise ne peut pas dépasser le sous-total.'],
                ]);
            }

            $sale = $vendor->sales()->create([
                'market_id' => $marketId,
                'reference' => 'MC-'.now()->format('Ymd').'-'.Str::upper(Str::random(7)),
                'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash,
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'total' => round($subtotal - $discount, 2),
                'payment_method' => $data['payment_method'],
                'payment_status' => 'paid',
                'sold_at' => isset($data['sold_at']) ? Carbon::parse($data['sold_at']) : now(),
            ]);

            foreach ($requiredByProduct as $productId => $requiredQuantity) {
                $stock = $stocks->get((int) $productId);
                $stock->update([
                    'quantity' => round((float) $stock->quantity - $requiredQuantity, 3),
                ]);

                StockMovement::create([
                    'product_id' => (int) $productId,
                    'vendor_id' => $vendor->id,
                    'market_id' => $marketId,
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                    'movement_type' => 'sale',
                    'quantity' => -$requiredQuantity,
                    'reason' => 'Vente '.$sale->reference,
                    'idempotency_key' => (string) Str::uuid(),
                    'occurred_at' => now(),
                ]);
            }

            foreach ($preparedItems as $line) {
                /** @var Product $product */
                $product = $line['product'];
                $sale->items()->create([
                    'product_id' => $product->id,
                    'label' => $product->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'cost_price' => $line['cost_price'],
                    'line_total' => $line['line_total'],
                ]);
            }

            return [$sale->load('items'), false];
        }, 3);

        return response()->json(['data' => $sale, 'duplicate' => $duplicate], $duplicate ? 200 : 201);
    }
}
