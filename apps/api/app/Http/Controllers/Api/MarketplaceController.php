<?php

namespace App\Http\Controllers\Api;

use App\Models\OnlineOrderItem;
use App\Models\Product;
use App\Models\Vendor;
use App\Services\OnlineCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MarketplaceController extends VendorController
{
    public function products(Request $request): JsonResponse
    {
        $term = trim($request->string('search')->toString());

        $products = Product::query()
            ->with([
                'vendor:id,business_name,slug,city,stripe_account_id,stripe_charges_enabled,stripe_payouts_enabled',
                'stockItems' => fn ($query) => $query->where('location_type', 'vendor'),
            ])
            ->where('is_active', true)
            ->where('is_published', true)
            ->when($term !== '', fn ($query) => $query->where(function ($subQuery) use ($term): void {
                $like = '%'.mb_strtolower($term).'%';
                $subQuery->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(category) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$like]);
            }))
            ->orderBy('name')
            ->limit(100)
            ->get();

        $productIds = $products->pluck('id')->all();
        $reserved = OnlineOrderItem::query()
            ->selectRaw('product_id, SUM(quantity) as reserved_quantity')
            ->whereIn('product_id', $productIds)
            ->whereHas('order', fn ($query) => $query
                ->where('status', 'pending')
                ->where('expires_at', '>', now()))
            ->groupBy('product_id')
            ->pluck('reserved_quantity', 'product_id');

        return response()->json([
            'data' => $products->map(function (Product $product) use ($reserved): array {
                $stock = $product->stockItems->first(fn ($item) => (int) $item->location_id === (int) $product->vendor_id);
                $available = max(
                    0,
                    (float) ($stock?->quantity ?? 0) - (float) ($reserved[$product->id] ?? 0),
                );

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'category' => $product->category,
                    'description' => $product->description,
                    'price' => (float) $product->price,
                    'unit' => $product->unit,
                    'stock_quantity' => round($available, 3),
                    'vendor' => [
                        'id' => $product->vendor->id,
                        'name' => $product->vendor->business_name,
                        'slug' => $product->vendor->slug,
                        'city' => $product->vendor->city,
                        'checkout_enabled' => (bool) ($product->vendor->stripe_account_id && $product->vendor->stripe_charges_enabled && $product->vendor->stripe_payouts_enabled),
                    ],
                ];
            })->values(),
        ]);
    }


    public function vendorOrders(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $orders = $vendor->onlineOrders()
            ->with('items')
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn ($order): array => [
                'id' => $order->id,
                'reference' => $order->public_reference,
                'status' => $order->status,
                'customer_name' => $order->customer_name,
                'customer_email' => $order->customer_email,
                'total' => (float) $order->total,
                'currency' => $order->currency,
                'created_at' => $order->created_at?->toISOString(),
                'paid_at' => $order->paid_at?->toISOString(),
                'items' => $order->items->map(fn ($item): array => [
                    'label' => $item->label,
                    'unit' => $item->unit,
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'line_total' => (float) $item->line_total,
                ])->values(),
            ]);

        return response()->json(['data' => $orders]);
    }

    public function checkout(Request $request, Vendor $vendor, OnlineCheckoutService $checkout): JsonResponse
    {
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:120'],
            'customer_email' => ['required', 'email', 'max:190'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:999'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $result = $checkout->createCheckout($vendor, $data);
        $status = ($result['already_exists'] ?? false) || ($result['already_paid'] ?? false) ? 200 : 201;

        return response()->json($result, $status);
    }

    public function checkoutStatus(string $sessionId, OnlineCheckoutService $checkout): JsonResponse
    {
        return response()->json([
            'data' => $checkout->synchronizeCheckoutSession($sessionId),
        ]);
    }
}
