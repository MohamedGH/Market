<?php

namespace App\Http\Controllers\Api;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderEvent;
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
            ->with([
                'items',
                'events' => fn ($query) => $query->orderByDesc('id')->limit(20),
            ])
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (OnlineOrder $order): array => [
                'id' => $order->id,
                'reference' => $order->public_reference,
                'status' => $order->status,
                'fulfillment_status' => $order->fulfillment_status,
                'customer_name' => $order->customer_name,
                'customer_email' => $order->customer_email,
                'total' => (float) $order->total,
                'currency' => $order->currency,
                'created_at' => $order->created_at?->toISOString(),
                'paid_at' => $order->paid_at?->toISOString(),
                'expires_at' => $order->expires_at?->toISOString(),
                'needs_attention' => $this->orderNeedsAttention($order),
                'attention_reason' => $this->orderAttentionReason($order),
                'issue_acknowledged_at' => $order->issue_acknowledged_at?->toISOString(),
                'issue_acknowledgement_note' => $order->issue_acknowledgement_note,
                'items' => $order->items->map(fn ($item): array => [
                    'label' => $item->label,
                    'unit' => $item->unit,
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'line_total' => (float) $item->line_total,
                ])->values(),
                'events' => $order->events->map(fn (OnlineOrderEvent $event): array => $this->presentOrderEvent($event))->values(),
            ]);

        return response()->json(['data' => $orders]);
    }

    public function vendorOrderEvents(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $events = OnlineOrderEvent::query()
            ->where('vendor_id', $vendor->id)
            ->with('order:id,public_reference,status')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return response()->json([
            'data' => $events->map(fn (OnlineOrderEvent $event): array => $this->presentOrderEvent($event) + [
                'order_reference' => $event->order?->public_reference,
                'order_status' => $event->order?->status,
            ])->values(),
            'unread_count' => OnlineOrderEvent::query()
                ->where('vendor_id', $vendor->id)
                ->whereNull('read_at')
                ->count(),
        ]);
    }

    public function markVendorOrderEventRead(Request $request, Vendor $vendor, int $event): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $notification = OnlineOrderEvent::query()
            ->where('vendor_id', $vendor->id)
            ->findOrFail($event);

        if (! $notification->read_at) {
            $notification->update(['read_at' => now()]);
        }

        return response()->json(['data' => $this->presentOrderEvent($notification->fresh())]);
    }

    public function acknowledgeOrderIssue(Request $request, Vendor $vendor, OnlineOrder $order): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $vendor, $order, $data): void {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();
            $lockedOrder = $vendor->onlineOrders()->lockForUpdate()->findOrFail($order->id);
            $needsAttention = in_array($lockedOrder->status, [
                'refund_pending', 'refund_required', 'failed', 'expired',
            ], true) || (
                $lockedOrder->status === 'pending'
                && $lockedOrder->expires_at
                && $lockedOrder->expires_at->isPast()
            );

            abort_unless($needsAttention, 422, 'Cette commande ne présente aucun problème nécessitant une prise en charge.');

            $note = filled($data['note'] ?? null) ? trim($data['note']) : null;
            $lockedOrder->update([
                'issue_acknowledged_at' => now(),
                'issue_acknowledgement_note' => $note,
                'issue_acknowledged_by' => $request->user()->id,
            ]);

            OnlineOrderEvent::query()->create([
                'online_order_id' => $lockedOrder->id,
                'vendor_id' => $vendor->id,
                'event_type' => 'issue.acknowledged',
                'from_status' => $lockedOrder->status,
                'to_status' => $lockedOrder->status,
                'title' => 'Problème pris en charge',
                'description' => $note ?? 'Le vendeur a confirmé la prise en charge de cette commande.',
                'severity' => 'info',
                'metadata' => ['actor' => 'vendor'],
            ]);
        }, 3);

        $acknowledged = $vendor->onlineOrders()->findOrFail($order->id);

        return response()->json([
            'data' => [
                'id' => $acknowledged->id,
                'status' => $acknowledged->status,
                'issue_acknowledged_at' => $acknowledged->issue_acknowledged_at?->toISOString(),
                'issue_acknowledgement_note' => $acknowledged->issue_acknowledgement_note,
            ],
            'message' => 'La prise en charge est enregistrée. Le statut du paiement n’a pas été modifié.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentOrderEvent(OnlineOrderEvent $event): array
    {
        return [
            'id' => $event->id,
            'online_order_id' => $event->online_order_id,
            'event_type' => $event->event_type,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'title' => $event->title,
            'description' => $event->description,
            'severity' => $event->severity,
            'metadata' => $event->metadata ?? [],
            'read_at' => $event->read_at?->toISOString(),
            'created_at' => $event->created_at?->toISOString(),
        ];
    }

    private function orderNeedsAttention(OnlineOrder $order): bool
    {
        return in_array($order->status, ['refund_pending', 'refund_required', 'failed', 'expired'], true)
            || ($order->status === 'pending' && $order->expires_at?->isPast() === true);
    }

    private function orderAttentionReason(OnlineOrder $order): ?string
    {
        return match ($order->status) {
            'refund_required' => 'Le remboursement doit être vérifié manuellement dans Stripe.',
            'refund_pending' => 'Le remboursement est toujours en cours de confirmation.',
            'failed' => 'Le paiement en ligne a échoué.',
            'expired' => 'La session de paiement a expiré.',
            'pending' => $order->expires_at?->isPast()
                ? 'Le délai de paiement est dépassé ; vérifiez la session Stripe.'
                : null,
            default => null,
        };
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

    public function customerOrderTracking(Request $request, string $reference, OnlineCheckoutService $checkout): JsonResponse
    {
        $data = $request->validate([
            'expires' => ['required', 'integer', 'min:1'],
            'signature' => ['required', 'string', 'size:64'],
        ]);

        return response()->json([
            'data' => $checkout->customerOrderTracking($reference, (int) $data['expires'], $data['signature']),
        ]);
    }

    public function updateOrderFulfillment(Request $request, Vendor $vendor, OnlineOrder $order, OnlineCheckoutService $checkout): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $data = $request->validate([
            'status' => ['required', 'string', 'in:preparing,ready,completed'],
        ]);

        return response()->json([
            'data' => $checkout->updateFulfillmentStatus($vendor, $order, $data['status']),
            'message' => 'La progression de la commande a été mise à jour.',
        ]);
    }

    public function checkoutStatus(string $sessionId, OnlineCheckoutService $checkout): JsonResponse
    {
        return response()->json([
            'data' => $checkout->synchronizeCheckoutSession($sessionId),
        ]);
    }
}
