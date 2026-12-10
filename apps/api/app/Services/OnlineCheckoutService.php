<?php

namespace App\Services;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderItem;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class OnlineCheckoutService
{
    public function __construct(private readonly StripeApiService $stripe)
    {
    }

    /**
     * Create one hosted Checkout Session for one seller. Prices and stock are
     * always read from the server-side catalogue, never from the browser.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createCheckout(Vendor $vendor, array $data): array
    {
        if (! $this->stripe->isConfigured()) {
            abort(503, 'Stripe n’est pas configuré sur le serveur.');
        }

        $productLines = collect($data['items'])
            ->groupBy('product_id')
            ->map(fn ($lines): float => round((float) $lines->sum('quantity'), 3))
            ->sortKeys();

        $canonicalItems = $productLines->map(fn (float $quantity, int|string $productId): array => [
            'product_id' => (int) $productId,
            'quantity' => $quantity,
        ])->values()->all();
        $payloadHash = hash('sha256', json_encode([
            'customer_name' => trim($data['customer_name']),
            'customer_email' => mb_strtolower(trim($data['customer_email'])),
            'items' => $canonicalItems,
        ], JSON_THROW_ON_ERROR));

        $existing = OnlineOrder::query()
            ->where('idempotency_key', $data['idempotency_key'])
            ->first();

        if ($existing) {
            $this->assertSameCheckoutRequest($existing, $vendor, $payloadHash);

            return $this->resumeCheckout($existing);
        }

        $this->refreshConnectedAccount($vendor);

        $order = DB::transaction(function () use ($vendor, $data, $productLines, $payloadHash): OnlineOrder {
            // Serialize checkout creation per seller so a retry cannot create
            // a second local order while the first request is creating Stripe Checkout.
            $lockedVendor = Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $existing = OnlineOrder::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $this->assertSameCheckoutRequest($existing, $lockedVendor, $payloadHash);

                return $existing->load(['items', 'vendor']);
            }

            $productIds = $productLines->keys()->map(fn ($id): int => (int) $id)->all();
            $products = $lockedVendor->products()
                ->whereIn('id', $productIds)
                ->where('is_active', true)
                ->where('is_published', true)
                ->get()
                ->keyBy('id');

            if ($products->count() !== count($productIds)) {
                throw ValidationException::withMessages([
                    'items' => ['Un ou plusieurs produits ne sont plus disponibles chez ce vendeur.'],
                ]);
            }

            $stockRows = StockItem::query()
                ->whereIn('product_id', $productIds)
                ->where('location_type', 'vendor')
                ->where('location_id', $lockedVendor->id)
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('product_id');

            $reserved = OnlineOrderItem::query()
                ->selectRaw('product_id, SUM(quantity) as reserved_quantity')
                ->whereIn('product_id', $productIds)
                ->whereHas('order', fn ($query) => $query
                    ->where('status', 'pending')
                    ->where('expires_at', '>', now()))
                ->groupBy('product_id')
                ->pluck('reserved_quantity', 'product_id');

            $subtotalCents = 0;
            $prepared = [];

            foreach ($productLines as $productId => $quantity) {
                /** @var Product $product */
                $product = $products->get((int) $productId);
                $stock = $stockRows->get((int) $productId);
                $available = (float) ($stock?->quantity ?? 0) - (float) ($reserved[$productId] ?? 0);

                if (! $stock || $available < $quantity) {
                    throw ValidationException::withMessages([
                        'items' => ['Stock insuffisant pour '.$product->name.'. Réduisez la quantité ou réessayez plus tard.'],
                    ]);
                }

                $unitPriceCents = (int) round((float) $product->price * 100);
                $lineTotalCents = (int) round($unitPriceCents * (float) $quantity);
                $subtotalCents += $lineTotalCents;
                $prepared[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'unit_price' => $unitPriceCents / 100,
                    'line_total' => $lineTotalCents / 100,
                    'unit' => $product->unit,
                    'cost_price' => (float) $product->cost_price,
                ];
            }

            if ($subtotalCents < 50) {
                throw ValidationException::withMessages([
                    'items' => ['Le montant minimum d’une commande en ligne est de 0,50 €.'],
                ]);
            }

            $feePercent = min(99.0, max(0.0, (float) config('services.stripe.platform_fee_percent', 0)));
            $feeCents = (int) round($subtotalCents * $feePercent / 100);

            $order = OnlineOrder::query()->create([
                'vendor_id' => $lockedVendor->id,
                'public_reference' => (string) Str::uuid(),
                'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash,
                'customer_name' => trim($data['customer_name']),
                'customer_email' => mb_strtolower(trim($data['customer_email'])),
                'subtotal' => $subtotalCents / 100,
                'platform_fee' => $feeCents / 100,
                'total' => $subtotalCents / 100,
                'currency' => 'eur',
                'status' => 'pending',
                'expires_at' => now()->addMinutes(45),
            ]);

            foreach ($prepared as $line) {
                $product = $line['product'];
                $order->items()->create([
                    'product_id' => $product->id,
                    'label' => $product->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'cost_price' => $line['cost_price'],
                    'line_total' => $line['line_total'],
                    'unit' => $line['unit'],
                ]);
            }

            return $order->load(['items', 'vendor']);
        });

        if (! $order->wasRecentlyCreated) {
            return $this->resumeCheckout($order);
        }

        return $this->createStripeSession($order);
    }

    /**
     * Validate an idempotency key against the original seller and request payload.
     */
    private function assertSameCheckoutRequest(OnlineOrder $order, Vendor $vendor, string $payloadHash): void
    {
        abort_unless((int) $order->vendor_id === (int) $vendor->id, 409, 'Cette clé de commande est déjà utilisée.');
        if ($order->payload_hash !== null) {
            abort_unless(hash_equals($order->payload_hash, $payloadHash), 409, 'Cette clé de commande a déjà été utilisée avec un autre panier ou un autre client.');
        }
    }

    /**
     * Resume an existing Checkout session without creating a second charge.
     *
     * @return array<string, mixed>
     */
    private function resumeCheckout(OnlineOrder $existing): array
    {
        if (! $existing->stripe_checkout_session_id) {
            if ($existing->status !== 'pending') {
                throw ValidationException::withMessages([
                    'idempotency_key' => ['Cette commande ne peut plus être reprise. Créez une nouvelle commande.'],
                ]);
            }

            return $this->createStripeSession($existing);
        }

        $session = $this->stripe->request(
            'GET',
            '/v1/checkout/sessions/'.$existing->stripe_checkout_session_id,
        );
        $eventType = ($session['status'] ?? null) === 'expired'
            ? 'checkout.session.expired'
            : 'checkout.session.completed';
        $this->handleCheckoutEvent($eventType, $session);
        $existing->refresh();

        if (($session['status'] ?? null) === 'open' && $existing->status === 'pending' && filled($session['url'] ?? null)) {
            return $this->checkoutResponse($existing, $session['url'], true);
        }

        if ($existing->status === 'paid') {
            return [
                'already_paid' => true,
                'order_reference' => $existing->public_reference,
                'status' => 'paid',
            ];
        }

        throw ValidationException::withMessages([
            'idempotency_key' => ['Cette commande n’est plus payable. Créez une nouvelle commande.'],
        ]);
    }

    /**
     * Retrieve and synchronize a Checkout Session when the buyer returns.
     * The webhook remains the primary fulfilment mechanism.
     *
     * @return array<string, mixed>
     */
    public function synchronizeCheckoutSession(string $sessionId): array
    {
        $order = OnlineOrder::query()
            ->where('stripe_checkout_session_id', $sessionId)
            ->firstOrFail();

        if ($order->status === 'pending') {
            $session = $this->stripe->request('GET', '/v1/checkout/sessions/'.$sessionId);
            if (($session['id'] ?? null) !== $sessionId) {
                abort(404);
            }

            $this->handleCheckoutEvent('checkout.session.completed', $session);
        }

        return $this->publicOrder(OnlineOrder::query()
            ->with(['vendor:id,business_name,city', 'items'])
            ->findOrFail($order->id));
    }

    /**
     * Process Checkout and refund webhook events. Repeated webhook deliveries
     * are safe because the order and sale are locked and idempotent.
     *
     * @param array<string, mixed> $object
     */
    public function handleCheckoutEvent(string $type, array $object): void
    {
        if ($type === 'refund.updated') {
            $orderId = data_get($object, 'metadata.market_order_id');
            if ($orderId) {
                $order = OnlineOrder::query()->find($orderId);
                if ($order && in_array($order->status, ['refund_pending', 'refund_required'], true)) {
                    $status = $object['status'] ?? '';
                    $order->update([
                        'status' => $status === 'succeeded' ? 'refunded' : ($status === 'failed' ? 'refund_required' : 'refund_pending'),
                    ]);
                }
            }

            return;
        }

        if (! str_starts_with($type, 'checkout.session.')) {
            return;
        }

        $sessionId = $object['id'] ?? null;
        $orderId = data_get($object, 'metadata.market_order_id');
        if (! is_string($sessionId) || ! $orderId) {
            return;
        }

        $order = OnlineOrder::query()
            ->whereKey($orderId)
            ->where('stripe_checkout_session_id', $sessionId)
            ->first();

        if (! $order) {
            return;
        }

        if ($type === 'checkout.session.expired' || $type === 'checkout.session.async_payment_failed') {
            if ($order->status === 'pending') {
                $order->update(['status' => $type === 'checkout.session.expired' ? 'expired' : 'failed']);
            }

            return;
        }

        if (! in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return;
        }

        if (($object['payment_status'] ?? null) !== 'paid' || $order->status === 'paid') {
            return;
        }

        $paymentIntent = $object['payment_intent'] ?? null;
        if (is_array($paymentIntent)) {
            $paymentIntent = $paymentIntent['id'] ?? null;
        }

        $expectedAmount = (int) round((float) $order->total * 100);
        $receivedAmount = (int) ($object['amount_total'] ?? -1);
        $currency = strtolower((string) ($object['currency'] ?? ''));
        $metadataVendorId = (int) data_get($object, 'metadata.vendor_id', 0);

        if (! is_string($paymentIntent) || $paymentIntent === '') {
            $order->update(['status' => 'refund_required']);
            throw new RuntimeException('Le paiement Stripe ne contient aucun PaymentIntent.');
        }

        if ($receivedAmount !== $expectedAmount || $currency !== 'eur' || $metadataVendorId !== (int) $order->vendor_id) {
            $this->refundUnexpectedPayment($order, $paymentIntent);
            return;
        }

        $inventoryConflict = DB::transaction(function () use ($order, $paymentIntent): bool {
            $lockedOrder = OnlineOrder::query()->with('items')->lockForUpdate()->findOrFail($order->id);
            if (in_array($lockedOrder->status, ['paid', 'refunded', 'refund_pending'], true)) {
                return false;
            }

            // A previous delivery may have reached the refund path before Stripe
            // acknowledged it. Re-run the idempotent refund instead of fulfilling.
            if ($lockedOrder->status === 'refund_required') {
                return true;
            }

            $existingSale = Sale::query()
                ->where('idempotency_key', $lockedOrder->idempotency_key)
                ->lockForUpdate()
                ->first();

            if ($existingSale) {
                if ((int) $existingSale->vendor_id !== (int) $lockedOrder->vendor_id
                    || round((float) $existingSale->total, 2) !== round((float) $lockedOrder->total, 2)) {
                    return true;
                }

                $lockedOrder->update([
                    'sale_id' => $existingSale->id,
                    'stripe_payment_intent_id' => $paymentIntent,
                    'status' => 'paid',
                    'paid_at' => $existingSale->sold_at,
                ]);

                return false;
            }

            $productIds = $lockedOrder->items->pluck('product_id')->filter()->map(fn ($id): int => (int) $id)->all();
            if (count($productIds) !== $lockedOrder->items->count()) {
                return true;
            }

            $stockRows = StockItem::query()
                ->whereIn('product_id', $productIds)
                ->where('location_type', 'vendor')
                ->where('location_id', $lockedOrder->vendor_id)
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('product_id');

            foreach ($lockedOrder->items as $item) {
                $stock = $stockRows->get((int) $item->product_id);
                if (! $stock || (float) $stock->quantity < (float) $item->quantity) {
                    return true;
                }
            }

            $sale = Sale::query()->create([
                'vendor_id' => $lockedOrder->vendor_id,
                'reference' => 'MC-'.now()->format('Ymd').'-'.Str::upper(Str::random(7)),
                'idempotency_key' => $lockedOrder->idempotency_key,
                'payload_hash' => hash('sha256', 'online-checkout:'.$lockedOrder->id.':'.$lockedOrder->idempotency_key),
                'subtotal' => $lockedOrder->subtotal,
                'discount_total' => 0,
                'total' => $lockedOrder->total,
                'payment_method' => 'card',
                'payment_status' => 'paid',
                'sold_at' => now(),
            ]);

            foreach ($lockedOrder->items as $item) {
                $stock = $stockRows->get((int) $item->product_id);
                $stock->update([
                    'quantity' => round((float) $stock->quantity - (float) $item->quantity, 3),
                ]);

                $sale->items()->create([
                    'product_id' => $item->product_id,
                    'label' => $item->label,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'cost_price' => $item->cost_price,
                    'line_total' => $item->line_total,
                ]);

                StockMovement::query()->create([
                    'product_id' => $item->product_id,
                    'vendor_id' => $lockedOrder->vendor_id,
                    'location_type' => 'vendor',
                    'location_id' => $lockedOrder->vendor_id,
                    'movement_type' => 'sale',
                    'quantity' => -((float) $item->quantity),
                    'reason' => mb_substr('Commande en ligne '.$lockedOrder->public_reference, 0, 120),
                    'idempotency_key' => (string) Str::uuid(),
                    'occurred_at' => now(),
                ]);
            }

            $lockedOrder->update([
                'sale_id' => $sale->id,
                'stripe_payment_intent_id' => $paymentIntent,
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            return false;
        });

        if ($inventoryConflict) {
            $this->refundUnexpectedPayment($order, $paymentIntent);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createStripeSession(OnlineOrder $order): array
    {
        $order->loadMissing(['items', 'vendor']);
        $frontendUrl = rtrim((string) config('services.stripe.frontend_url'), '/');
        if ($frontendUrl === '') {
            throw new RuntimeException('STRIPE_FRONTEND_URL doit être configuré.');
        }

        $parameters = [
            'mode' => 'payment',
            'locale' => 'fr',
            'customer_email' => $order->customer_email,
            'client_reference_id' => $order->public_reference,
            'success_url' => $frontendUrl.'/shop?payment=success&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $frontendUrl.'/shop?payment=cancelled',
            'expires_at' => $order->expires_at->timestamp,
            'metadata[market_order_id]' => (string) $order->id,
            'metadata[vendor_id]' => (string) $order->vendor_id,
            'metadata[public_reference]' => $order->public_reference,
            'metadata[customer_name]' => $order->customer_name,
            'payment_intent_data[transfer_data][destination]' => $order->vendor->stripe_account_id,
            'payment_intent_data[metadata][market_order_id]' => (string) $order->id,
        ];

        $feeCents = (int) round((float) $order->platform_fee * 100);
        if ($feeCents > 0) {
            $parameters['payment_intent_data[application_fee_amount]'] = $feeCents;
        }

        foreach ($order->items as $index => $item) {
            $prefix = 'line_items['.$index.']';
            $parameters[$prefix.'[price_data][currency]'] = 'eur';
            $parameters[$prefix.'[price_data][unit_amount]'] = (int) round((float) $item->line_total * 100);
            $parameters[$prefix.'[price_data][product_data][name]'] = $item->label;
            $quantityLabel = rtrim(rtrim(number_format((float) $item->quantity, 3, '.', ''), '0'), '.');
            $parameters[$prefix.'[price_data][product_data][description]'] = 'Quantité : '.$quantityLabel.' '.$item->unit;
            $parameters[$prefix.'[quantity]'] = 1;
        }

        $session = $this->stripe->request(
            'POST',
            '/v1/checkout/sessions',
            $parameters,
            null,
            'market-checkout-order-'.$order->id,
        );

        if (! filled($session['id'] ?? null) || ! filled($session['url'] ?? null)) {
            throw new RuntimeException('Stripe n’a pas retourné de lien Checkout valide.');
        }

        $order->update([
            'stripe_checkout_session_id' => $session['id'],
            'expires_at' => isset($session['expires_at'])
                ? now()->setTimestamp((int) $session['expires_at'])
                : $order->expires_at,
        ]);

        return $this->checkoutResponse($order->fresh(), $session['url'], false);
    }

    private function refreshConnectedAccount(Vendor $vendor): void
    {
        if (! $vendor->stripe_account_id) {
            throw ValidationException::withMessages([
                'vendor' => ['Ce vendeur n’a pas encore relié son compte Stripe Connect.'],
            ]);
        }

        $account = $this->stripe->request('GET', '/v1/accounts/'.$vendor->stripe_account_id);
        $chargesEnabled = (bool) ($account['charges_enabled'] ?? false);
        $payoutsEnabled = (bool) ($account['payouts_enabled'] ?? false);

        $vendor->update([
            'stripe_charges_enabled' => $chargesEnabled,
            'stripe_payouts_enabled' => $payoutsEnabled,
            'stripe_details_submitted' => (bool) ($account['details_submitted'] ?? false),
        ]);

        if (! $chargesEnabled || ! $payoutsEnabled) {
            throw ValidationException::withMessages([
                'vendor' => ['Le compte Stripe du vendeur doit terminer ses vérifications avant d’accepter les commandes en ligne.'],
            ]);
        }
    }

    private function refundUnexpectedPayment(OnlineOrder $order, string $paymentIntent): void
    {
        $order->update(['status' => 'refund_required']);

        try {
            $refund = $this->stripe->request('POST', '/v1/refunds', [
                'payment_intent' => $paymentIntent,
                'reverse_transfer' => 'true',
                'refund_application_fee' => 'true',
                'metadata[market_order_id]' => (string) $order->id,
                'metadata[public_reference]' => $order->public_reference,
            ], null, 'market-order-refund-'.$order->id);
        } catch (Throwable $exception) {
            throw new RuntimeException('Le stock ne permet pas de confirmer cette commande et le remboursement doit être repris.', previous: $exception);
        }

        $refundStatus = $refund['status'] ?? 'pending';
        $order->update([
            'stripe_payment_intent_id' => $paymentIntent,
            'status' => $refundStatus === 'succeeded' ? 'refunded' : ($refundStatus === 'failed' ? 'refund_required' : 'refund_pending'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutResponse(OnlineOrder $order, string $url, bool $alreadyExists): array
    {
        return [
            'checkout_url' => $url,
            'order_reference' => $order->public_reference,
            'total' => (float) $order->total,
            'currency' => $order->currency,
            'expires_at' => $order->expires_at?->toISOString(),
            'already_exists' => $alreadyExists,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function publicOrder(OnlineOrder $order): array
    {
        return [
            'reference' => $order->public_reference,
            'status' => $order->status,
            'total' => (float) $order->total,
            'currency' => $order->currency,
            'paid_at' => $order->paid_at?->toISOString(),
            'vendor' => [
                'id' => $order->vendor_id,
                'name' => $order->vendor?->business_name,
                'city' => $order->vendor?->city,
            ],
            'items' => $order->items->map(fn (OnlineOrderItem $item): array => [
                'product_id' => $item->product_id,
                'label' => $item->label,
                'unit' => $item->unit,
                'quantity' => (float) $item->quantity,
                'line_total' => (float) $item->line_total,
            ])->values(),
        ];
    }
}
