<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\Sale;
use App\Models\StockItem;
use App\Models\StockMovement;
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

        $sales = $vendor->sales()->with('items')
            ->latest('sold_at')->limit(100)->get();

        return response()->json(['data' => $sales]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'items.*.cost_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'discount_total' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,card,transfer,other'],
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'idempotency_key' => ['required', 'uuid'],
            'sold_at' => ['nullable', 'date'],
        ]);

        $existing = $vendor->sales()->where('idempotency_key', $data['idempotency_key'])->with('items')->first();
        if ($existing) {
            return response()->json(['data' => $existing, 'duplicate' => true]);
        }

        $productIds = collect($data['items'])->pluck('product_id')->unique();
        $products = $vendor->products()
            ->whereIn('id', $productIds)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        if ($products->count() !== $productIds->count()) {
            throw ValidationException::withMessages(['items' => ['Un ou plusieurs produits ne sont pas accessibles dans ce compte vendeur.']]);
        }

        $sale = DB::transaction(function () use ($vendor, $data, $products): Sale {
            $subtotal = 0.0;
            $preparedItems = [];

            foreach ($data['items'] as $line) {
                /** @var Product $product */
                $product = $products->get($line['product_id']);
                $quantity = (float) $line['quantity'];
                // Offline sales carry the price observed by the seller at checkout time.
                // Online clients may omit it and keep using the authoritative catalog price.
                $unitPrice = isset($line['unit_price']) ? (float) $line['unit_price'] : (float) $product->price;
                $costPrice = isset($line['cost_price']) ? (float) $line['cost_price'] : (float) $product->cost_price;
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

            $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
            if ($marketId !== null && ! $vendor->markets()->whereKey($marketId)->exists()) {
                throw ValidationException::withMessages(['market_id' => ['Ce marché ne fait pas partie des marchés associés au vendeur.']]);
            }
            $locationType = $marketId !== null ? 'market' : 'vendor';
            $locationId = $marketId ?? $vendor->id;

            $discount = (float) ($data['discount_total'] ?? 0);
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount_total' => ['La remise ne peut pas dépasser le sous-total.']]);
            }

            $sale = $vendor->sales()->create([
                'market_id' => $data['market_id'] ?? null,
                'reference' => 'MC-'.now()->format('Ymd').'-'.Str::upper(Str::random(7)),
                'idempotency_key' => $data['idempotency_key'],
                'subtotal' => round($subtotal, 2),
                'discount_total' => $discount,
                'total' => round($subtotal - $discount, 2),
                'payment_method' => $data['payment_method'],
                'payment_status' => 'paid',
                'sold_at' => isset($data['sold_at']) ? Carbon::parse($data['sold_at']) : now(),
            ]);

            foreach ($preparedItems as $line) {
                /** @var Product $product */
                $product = $line['product'];
                $stock = StockItem::query()
                    ->where('product_id', $product->id)
                    ->where('location_type', $locationType)
                    ->where('location_id', $locationId)
                    ->lockForUpdate()
                    ->first();

                if (! $stock || (float) $stock->quantity < $line['quantity']) {
                    throw ValidationException::withMessages([
                        'items' => ['Stock insuffisant pour le produit : '.$product->name.'.'],
                    ]);
                }

                $stock->update(['quantity' => round((float) $stock->quantity - $line['quantity'], 3)]);

                $sale->items()->create([
                    'product_id' => $product->id,
                    'label' => $product->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'cost_price' => $line['cost_price'],
                    'line_total' => $line['line_total'],
                ]);

                StockMovement::create([
                    'product_id' => $product->id,
                    'vendor_id' => $vendor->id,
                    'market_id' => $marketId,
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                    'movement_type' => 'sale',
                    'quantity' => -$line['quantity'],
                    'reason' => 'Vente '.$sale->reference,
                    'idempotency_key' => (string) Str::uuid(),
                    'occurred_at' => now(),
                ]);
            }

            return $sale->load('items');
        });

        return response()->json(['data' => $sale], 201);
    }
}