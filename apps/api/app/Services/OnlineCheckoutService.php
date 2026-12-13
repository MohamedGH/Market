<?php

namespace App\Services;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderEvent;
use App\Models\OnlineOrderItem;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockItem;
use App\Models\TerminalPaymentSession;
use App\Models\StockMovement;
use App\Models\Vendor;
use App\Mail\OnlineOrderStatusChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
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
            'quantity' => number_format($quantity, 3, '.', ''),
        ])->values()->all();
        $payloadHash = hash('sha256', json_encode([
            'vendor_id' => (int) $vendor->id,
            'customer_name' => trim($data['customer_name']),
            'customer_email' => mb_strtolower(trim($data['customer_email'])),
            'items' => $canonicalItems,
        ], JSON_THROW_ON_ERROR));

        $existing = OnlineOrder::query()
            ->with('items')
            ->where('idempotency_key', $data['idempotency_key'])
            ->first();

        if ($existing) {
            return $this->resumeExistingCheckout($existing, $vendor, $data, $payloadHash, $canonicalItems);
        }

        $this->refreshConnectedAccount($vendor);

        $order = DB::transaction(function () use ($vendor, $data, $productLines, $payloadHash, $canonicalItems): OnlineOrder {
            // Serialize reservation creation and re-check idempotency under the
            // seller lock to close the first-request race.
            $lockedVendor = Vendor::query()->lockForUpdate()->findOrFail($vendor->id);

            $existing = OnlineOrder::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing) {
                $this->assertCheckoutRequestMatches($existing, $vendor, $data, $payloadHash, $canonicalItems);

                return $existing->load(['items', 'vendor']);
            }

            abort_if(
                Sale::query()->where('idempotency_key', $data['idempotency_key'])->exists()
                || TerminalPaymentSession::query()->where('idempotency_key', $data['idempotency_key'])->exists(),
                409,
                'Cette clé d’idempotence est déjà utilisée par une vente ou une session de paiement.',
            );

            $productIds = $productLines->keys()->map(fn ($id): int => (int) $id)->all();
            $products = $lockedVendor->products()
                ->whereIn('id', $productIds)
                ->where('is_active', true)
                ->where('is_published', true)
                ->orderBy('id')
                ->lockForUpdate()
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
                $lineTotalCents = (int) round($unitPriceCents * $quantity);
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

            $this->recordOrderEvent(
                $order,
                'order.created',
                'Nouvelle commande en ligne',
                'Une commande a été créée et attend la confirmation du paiement Stripe.',
                'info',
            );

            return $order->load(['items', 'vendor']);
        }, 3);

        if (! $order->wasRecentlyCreated) {
            return $this->resumeExistingCheckout($order, $vendor, $data, $payloadHash, $canonicalItems);
        }

        return $this->createStripeSession($order);
    }

    /**
     * Validate a duplicate request, including rows created before payload hashes
     * were introduced. Legacy rows are upgraded only after matching their stored cart.
     *
     * @param array<string, mixed> $data
     * @param array<int, array{product_id:int, quantity:string}> $canonicalItems
     */
    private function assertCheckoutRequestMatches(
        OnlineOrder $existing,
        Vendor $vendor,
        array $data,
        string $payloadHash,
        array $canonicalItems,
    ): void {
        abort_unless((int) $existing->vendor_id === (int) $vendor->id, 409, 'Cette clé de commande est déjà utilisée.');

        if (is_string($existing->payload_hash)) {
            abort_unless(
                hash_equals($existing->payload_hash, $payloadHash),
                409,
                'Cette clé d’idempotence a déjà été utilisée pour un panier différent.',
            );

            return;
        }

        $storedItems = $existing->items
            ->map(fn (OnlineOrderItem $item): array => [
                'product_id' => (int) $item->product_id,
                'quantity' => number_format(round((float) $item->quantity, 3), 3, '.', ''),
            ])
            ->sortBy('product_id')
            ->values()
            ->all();

        $sameLegacyRequest = trim((string) $existing->customer_name) === trim($data['customer_name'])
            && mb_strtolower(trim((string) $existing->customer_email)) === mb_strtolower(trim($data['customer_email']))
            && $storedItems === $canonicalItems;

        abort_unless($sameLegacyRequest, 409, 'Cette ancienne clé de commande correspond à un contenu différent.');
        $existing->update(['payload_hash' => $payloadHash]);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, array{product_id:int, quantity:string}> $canonicalItems
     * @return array<string, mixed>
     */
    private function resumeExistingCheckout(
        OnlineOrder $existing,
        Vendor $vendor,
        array $data,
        string $payloadHash,
        array $canonicalItems,
    ): array {
        $this->assertCheckoutRequestMatches($existing, $vendor, $data, $payloadHash, $canonicalItems);
        $existing->refresh()->load(['items', 'vendor']);

        if ($existing->stripe_checkout_session_id) {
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

        if ($existing->status !== 'pending') {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Cette commande ne peut plus être reprise. Créez une nouvelle commande.'],
            ]);
        }

        return $this->createStripeSession($existing);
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
            ->with(['vendor:id,business_name,city', 'items', 'events'])
            ->findOrFail($order->id), true);
    }

    /**
     * Process Checkout and refund webhook events. Repeated webhook deliveries
     * are safe because the order and sale are locked and idempotent.
     *
     * @param array<string, mixed> $object
     */
    public function handleCheckoutEvent(string $type, array $object): bool
    {
        if ($type === 'refund.updated') {
            $orderId = data_get($object, 'metadata.market_order_id');
            $refundStatus = $object['status'] ?? '';

            if (! is_numeric($orderId) || ! in_array($refundStatus, ['succeeded', 'failed', 'pending'], true)) {
                return false;
            }

            $order = OnlineOrder::query()->find((int) $orderId);
            if (! $order) {
                return false;
            }

            $paymentIntent = $object['payment_intent'] ?? null;

            DB::transaction(function () use ($order, $paymentIntent, $refundStatus, $object): void {
                Vendor::query()->whereKey($order->vendor_id)->lockForUpdate()->firstOrFail();

                $lockedOrder = OnlineOrder::query()
                    ->lockForUpdate()
                    ->findOrFail($order->id);

                if (! in_array($lockedOrder->status, ['refund_pending', 'refund_required'], true)) {
                    return;
                }

                if (is_string($paymentIntent) && $paymentIntent !== '') {
                    if (
                        filled($lockedOrder->stripe_payment_intent_id)
                        && ! hash_equals((string) $lockedOrder->stripe_payment_intent_id, $paymentIntent)
                    ) {
                        return;
                    }

                    if (! filled($lockedOrder->stripe_payment_intent_id)) {
                        $lockedOrder->stripe_payment_intent_id = $paymentIntent;
                    }
                }

                // A refund.updated event can race the synchronous POST /refunds
                // response. Only succeeded confirms a full refund. A partial or
                // currency-mismatched refund remains actionable for reconciliation.
                if ($refundStatus === 'succeeded') {
                    $expectedAmount = (int) round((float) $lockedOrder->total * 100);
                    $amountMatches = ! array_key_exists('amount', $object)
                        || (int) $object['amount'] === $expectedAmount;
                    $currencyMatches = ! isset($object['currency'])
                        || strtolower((string) $object['currency']) === strtolower((string) $lockedOrder->currency);
                    $nextStatus = $amountMatches && $currencyMatches ? 'refunded' : 'refund_required';

                    $this->transitionOrder(
                        $lockedOrder,
                        $nextStatus,
                        $nextStatus === 'refunded' ? 'refund.succeeded' : 'refund.review_required',
                        $nextStatus === 'refunded' ? 'Remboursement confirmé' : 'Remboursement à vérifier',
                        $nextStatus === 'refunded'
                            ? 'Stripe a confirmé le remboursement intégral de cette commande.'
                            : 'Le remboursement reçu ne correspond pas au montant ou à la devise attendus.',
                        $nextStatus === 'refunded' ? 'success' : 'critical',
                        ['stripe_payment_intent_id' => $lockedOrder->stripe_payment_intent_id],
                        ['refund_id' => $object['id'] ?? null],
                    );
                } elseif ($refundStatus === 'failed' && $lockedOrder->status === 'refund_pending') {
                    $this->transitionOrder(
                        $lockedOrder,
                        'refund_required',
                        'refund.failed',
                        'Échec du remboursement',
                        'Stripe a signalé un échec du remboursement. Une vérification manuelle est nécessaire.',
                        'critical',
                        ['stripe_payment_intent_id' => $lockedOrder->stripe_payment_intent_id],
                        ['refund_id' => $object['id'] ?? null],
                    );
                } elseif (is_string($paymentIntent) && $paymentIntent !== '') {
                    $lockedOrder->save();
                }
                // A late "pending" event intentionally never changes the state:
                // in particular it cannot undo refund_required or refunded.
            }, 3);

            return false;
        }

        if (! str_starts_with($type, 'checkout.session.')) {
            return false;
        }

        $sessionId = $object['id'] ?? null;
        $orderId = data_get($object, 'metadata.market_order_id');
        if (! is_string($sessionId) || ! $orderId) {
            return false;
        }

        $order = OnlineOrder::query()
            ->whereKey($orderId)
            ->where('stripe_checkout_session_id', $sessionId)
            ->first();

        if (! $order) {
            return false;
        }

        if ($type === 'checkout.session.expired' || $type === 'checkout.session.async_payment_failed') {
            DB::transaction(function () use ($order, $type): void {
                Vendor::query()->whereKey($order->vendor_id)->lockForUpdate()->firstOrFail();
                $lockedOrder = OnlineOrder::query()->lockForUpdate()->findOrFail($order->id);

                if ($lockedOrder->status !== 'pending') {
                    return;
                }

                $nextStatus = $type === 'checkout.session.expired' ? 'expired' : 'failed';
                $this->transitionOrder(
                    $lockedOrder,
                    $nextStatus,
                    $nextStatus === 'expired' ? 'checkout.expired' : 'payment.failed',
                    $nextStatus === 'expired' ? 'Session de paiement expirée' : 'Paiement en ligne échoué',
                    $nextStatus === 'expired'
                        ? 'Le client n’a pas finalisé le paiement avant la date limite.'
                        : 'Stripe a signalé un échec du paiement asynchrone.',
                    'warning',
                );
            }, 3);

            return false;
        }

        if (! in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return false;
        }

        if (($object['payment_status'] ?? null) !== 'paid' || $order->status === 'paid') {
            return false;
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
            DB::transaction(function () use ($order): void {
                Vendor::query()->whereKey($order->vendor_id)->lockForUpdate()->firstOrFail();
                $lockedOrder = OnlineOrder::query()->lockForUpdate()->findOrFail($order->id);

                if (! in_array($lockedOrder->status, ['paid', 'refunded', 'refund_pending'], true)) {
                    $this->transitionOrder(
                        $lockedOrder,
                        'refund_required',
                        'refund.review_required',
                        'Remboursement à vérifier',
                        'Le paiement a été confirmé sans PaymentIntent exploitable. Une vérification manuelle est nécessaire.',
                        'critical',
                    );
                }
            }, 3);

            throw new RuntimeException('Le paiement Stripe ne contient aucun PaymentIntent. Le remboursement ne peut pas être soumis automatiquement.');
        }

        if ($receivedAmount !== $expectedAmount || $currency !== 'eur' || $metadataVendorId !== (int) $order->vendor_id) {
            if ($this->claimRefundForOrder($order, $paymentIntent)) {
                $this->submitClaimedRefund($order, $paymentIntent);

                return false;
            }

            return $this->refundClaimIsBeingProcessed($order, $paymentIntent);
        }

        $refundWasBusy = false;
        $refundClaimed = DB::transaction(function () use ($order, $paymentIntent, &$refundWasBusy): bool {
            // Keep the same lock order as cash sales and stock operations:
            // seller first, then order, then stock.
            Vendor::query()->whereKey($order->vendor_id)->lockForUpdate()->firstOrFail();

            $lockedOrder = OnlineOrder::query()->with('items')->lockForUpdate()->findOrFail($order->id);

            if (in_array($lockedOrder->status, ['paid', 'refunded'], true)) {
                return false;
            }

            $this->assertPaymentIntentMatchesOrder($lockedOrder, $paymentIntent);

            // A duplicate arriving while the request is active is ignored.
            // If the process died after claiming the row, a stale claim can be
            // recovered; submitClaimedRefund first looks up Stripe's refund list
            // so this recovery cannot create a second refund.
            if ($lockedOrder->status === 'refund_pending') {
                if (! $this->isRefundClaimStale($lockedOrder)) {
                    $refundWasBusy = true;

                    return false;
                }

                $this->transitionOrder(
                    $lockedOrder,
                    'refund_pending',
                    'refund.started',
                    'Remboursement lancé',
                    'Le paiement ne peut pas être finalisé automatiquement ; Stripe est sollicité pour rembourser le client.',
                    'warning',
                    ['stripe_payment_intent_id' => $paymentIntent],
                );
                $this->recordOrderEvent(
                    $lockedOrder,
                    'refund.recovery_started',
                    'Reprise du remboursement',
                    'Une reprise contrôlée du remboursement en attente a été lancée.',
                    'warning',
                    'refund_pending',
                );

                return true;
            }

            // A previous attempt may have failed at Stripe or timed out. A
            // repeated paid Checkout event can reclaim that actionable state,
            // but only one worker can move it to refund_pending.
            if ($lockedOrder->status === 'refund_required') {
                $this->transitionOrder(
                    $lockedOrder,
                    'refund_pending',
                    'refund.started',
                    'Remboursement lancé',
                    'Le paiement ne peut pas être finalisé automatiquement ; Stripe est sollicité pour rembourser le client.',
                    'warning',
                    ['stripe_payment_intent_id' => $paymentIntent],
                );

                return true;
            }

            if (! in_array($lockedOrder->status, ['pending', 'failed', 'expired'], true)) {
                return false;
            }

            $productIds = $lockedOrder->items->pluck('product_id')->filter()->map(fn ($id): int => (int) $id)->all();
            if (count($productIds) !== $lockedOrder->items->count()) {
                $this->transitionOrder(
                    $lockedOrder,
                    'refund_pending',
                    'refund.started',
                    'Remboursement lancé',
                    'Le paiement ne peut pas être finalisé automatiquement ; Stripe est sollicité pour rembourser le client.',
                    'warning',
                    ['stripe_payment_intent_id' => $paymentIntent],
                );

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

            // A legacy or cross-flow collision must never turn a cash or
            // Terminal sale into the sale record for this online payment.
            $inventoryConflict = Sale::query()
                ->where('idempotency_key', $lockedOrder->idempotency_key)
                ->exists();

            foreach ($lockedOrder->items as $item) {
                $stock = $stockRows->get((int) $item->product_id);
                if (! $stock || (float) $stock->quantity < (float) $item->quantity) {
                    $inventoryConflict = true;
                    break;
                }
            }

            if ($inventoryConflict) {
                // Claim the refund before leaving the row lock. Duplicate or
                // concurrent Checkout webhooks now observe refund_pending and
                // cannot issue another Stripe request.
                $this->transitionOrder(
                    $lockedOrder,
                    'refund_pending',
                    'refund.started',
                    'Remboursement lancé',
                    'Le paiement ne peut pas être finalisé automatiquement ; Stripe est sollicité pour rembourser le client.',
                    'warning',
                    ['stripe_payment_intent_id' => $paymentIntent],
                );

                return true;
            }

            $sale = Sale::query()->create([
                'vendor_id' => $lockedOrder->vendor_id,
                'reference' => 'MC-'.now()->format('Ymd').'-'.Str::upper(Str::random(7)),
                'idempotency_key' => $lockedOrder->idempotency_key,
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
                    'movement_type' => 'sale',
                    'quantity' => -((float) $item->quantity),
                    'reason' => mb_substr('Commande en ligne '.$lockedOrder->public_reference, 0, 120),
                    'idempotency_key' => (string) Str::uuid(),
                    'occurred_at' => now(),
                ]);
            }

            $this->transitionOrder(
                $lockedOrder,
                'paid',
                'payment.confirmed',
                'Paiement confirmé',
                'Le paiement Stripe est confirmé, la vente est enregistrée et le stock a été débité.',
                'success',
                [
                    'sale_id' => $sale->id,
                    'stripe_payment_intent_id' => $paymentIntent,
                    'paid_at' => now(),
                ],
            );

            return false;
        }, 3);

        if ($refundWasBusy) {
            // Another worker owns the active refund request. Do not acknowledge
            // this webhook yet: a 5xx lets Stripe retry if that worker crashes
            // before recording the Stripe response.
            return true;
        }

        if ($refundClaimed) {
            $this->submitClaimedRefund($order, $paymentIntent);
        }

        return false;
    }

    /**
     * Recover Checkout refunds whose worker claimed refund_pending and then
     * stopped before recording the Stripe outcome. Failed/partial refunds are
     * deliberately left for operator review; this job only reconciles stale
     * in-flight claims and never invents a second refund attempt.
     *
     * @return array{checked:int,claimed:int,refunded:int,still_pending:int,requires_attention:int,errors:int,skipped:int}
     */
    public function recoverStaleRefunds(int $limit = 50): array
    {
        $limit = max(1, min($limit, 500));
        $staleBefore = now()->subMinutes(2);

        $orders = OnlineOrder::query()
            ->where('status', 'refund_pending')
            ->whereNotNull('stripe_payment_intent_id')
            ->where('updated_at', '<=', $staleBefore)
            ->orderBy('updated_at')
            ->limit($limit)
            ->get();

        $result = [
            'checked' => $orders->count(),
            'claimed' => 0,
            'refunded' => 0,
            'still_pending' => 0,
            'requires_attention' => 0,
            'errors' => 0,
            'skipped' => 0,
        ];

        foreach ($orders as $order) {
            $paymentIntent = (string) $order->stripe_payment_intent_id;

            try {
                // Re-check the stale claim under the vendor + order locks. A
                // webhook or another scheduler may already own/reconcile it.
                if (! $this->claimRefundForOrder($order, $paymentIntent)) {
                    $result['skipped']++;

                    continue;
                }

                $result['claimed']++;
                $this->submitClaimedRefund($order, $paymentIntent);

                $status = $order->fresh()?->status;
                if ($status === 'refunded') {
                    $result['refunded']++;
                } elseif ($status === 'refund_pending') {
                    $result['still_pending']++;
                } else {
                    $result['requires_attention']++;
                }
            } catch (Throwable $exception) {
                $result['errors']++;

                Log::warning('Checkout refund recovery failed.', [
                    'online_order_id' => $order->id,
                    'exception' => $exception::class,
                ]);
            }
        }

        return $result;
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

        $tracking = $this->customerTrackingCredentials($order);
        $trackingQuery = http_build_query([
            'track' => $order->public_reference,
            'track_expires' => $tracking['expires'],
            'track_signature' => $tracking['signature'],
        ], '', '&', PHP_QUERY_RFC3986);

        $parameters = [
            'mode' => 'payment',
            'locale' => 'fr',
            'customer_email' => $order->customer_email,
            'client_reference_id' => $order->public_reference,
            'success_url' => $frontendUrl.'/shop?payment=success&session_id={CHECKOUT_SESSION_ID}&'.$trackingQuery,
            'cancel_url' => $frontendUrl.'/shop?payment=cancelled&'.$trackingQuery,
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
        $this->recordOrderEvent(
            $order,
            'checkout.session_created',
            'Lien de paiement créé',
            'Une session de paiement Stripe a été créée pour cette commande.',
            'info',
        );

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

    private function claimRefundForOrder(OnlineOrder $order, string $paymentIntent): bool
    {
        return DB::transaction(function () use ($order, $paymentIntent): bool {
            Vendor::query()->whereKey($order->vendor_id)->lockForUpdate()->firstOrFail();

            $lockedOrder = OnlineOrder::query()
                ->lockForUpdate()
                ->findOrFail($order->id);

            if (in_array($lockedOrder->status, ['paid', 'refunded'], true)) {
                return false;
            }

            if (
                $lockedOrder->status === 'refund_pending'
                && ! $this->isRefundClaimStale($lockedOrder)
            ) {
                return false;
            }

            if (! in_array($lockedOrder->status, ['pending', 'failed', 'expired', 'refund_required', 'refund_pending'], true)) {
                return false;
            }

            $this->assertPaymentIntentMatchesOrder($lockedOrder, $paymentIntent);

            // Persist the PaymentIntent and claim the refund atomically before
            // making the external request. Only the worker that changes the
            // state can submit the refund.
            $wasPending = $lockedOrder->status === 'refund_pending';
            $this->transitionOrder(
                $lockedOrder,
                'refund_pending',
                'refund.started',
                'Remboursement lancé',
                'Le paiement ne peut pas être finalisé automatiquement ; Stripe est sollicité pour rembourser le client.',
                'warning',
                ['stripe_payment_intent_id' => $paymentIntent],
            );
            if ($wasPending) {
                $this->recordOrderEvent(
                    $lockedOrder,
                    'refund.recovery_started',
                    'Reprise du remboursement',
                    'Une reprise contrôlée du remboursement en attente a été lancée.',
                    'warning',
                    'refund_pending',
                );
            }

            return true;
        }, 3);
    }

    private function refundClaimIsBeingProcessed(OnlineOrder $order, string $paymentIntent): bool
    {
        $current = $order->fresh();

        return $current !== null
            && $current->status === 'refund_pending'
            && ! $this->isRefundClaimStale($current)
            && filled($current->stripe_payment_intent_id)
            && hash_equals((string) $current->stripe_payment_intent_id, $paymentIntent);
    }

    private function isRefundClaimStale(OnlineOrder $order): bool
    {
        return ! $order->updated_at || $order->updated_at->lte(now()->subMinutes(2));
    }

    private function assertPaymentIntentMatchesOrder(OnlineOrder $order, string $paymentIntent): void
    {
        if (
            filled($order->stripe_payment_intent_id)
            && ! hash_equals((string) $order->stripe_payment_intent_id, $paymentIntent)
        ) {
            throw new RuntimeException('Le PaymentIntent Stripe ne correspond pas à cette commande. Aucun remboursement ne sera soumis.');
        }
    }

    private function submitClaimedRefund(OnlineOrder $order, string $paymentIntent): void
    {
        try {
            // Recover a refund accepted by Stripe if the PHP process stopped
            // after the POST but before it could persist the response. Stripe
            // idempotency keys expire after a retention window; looking up by
            // PaymentIntent + our order metadata also protects delayed retries.
            $existingRefunds = $this->stripe->request('GET', '/v1/refunds', [
                'payment_intent' => $paymentIntent,
                'limit' => 100,
            ]);

            $refundItems = is_array($existingRefunds['data'] ?? null)
                ? $existingRefunds['data']
                : [];

            foreach ($refundItems as $existingRefund) {
                if (
                    is_array($existingRefund)
                    && (string) data_get($existingRefund, 'metadata.market_order_id') === (string) $order->id
                ) {
                    $this->updateClaimedRefundOutcome($order, $paymentIntent, $existingRefund);

                    return;
                }
            }

            $refund = $this->stripe->request('POST', '/v1/refunds', [
                'payment_intent' => $paymentIntent,
                'reverse_transfer' => 'true',
                'refund_application_fee' => 'true',
                'metadata[market_order_id]' => (string) $order->id,
                'metadata[public_reference]' => $order->public_reference,
                'metadata[vendor_id]' => (string) $order->vendor_id,
            ], null, 'market-order-refund-'.$order->id);
        } catch (Throwable $exception) {
            // A timeout can happen after Stripe accepted the request. Keep the
            // stable Stripe idempotency key so the next delivery safely resumes
            // the same refund rather than creating a second one.
            $this->updateClaimedRefundOutcome($order, $paymentIntent, ['status' => 'failed']);

            throw new RuntimeException(
                'Le paiement est confirmé, mais Stripe n’a pas confirmé le remboursement. Le webhook doit être réessayé. Détail technique : '.$exception->getMessage(),
                previous: $exception,
            );
        }

        $this->updateClaimedRefundOutcome($order, $paymentIntent, $refund);
    }

    /**
     * Apply the Stripe Refund object without allowing an HTTP response or
     * out-of-order webhook to regress a newer local state.
     *
     * @param array<string, mixed> $refund
     */
    private function updateClaimedRefundOutcome(OnlineOrder $order, string $paymentIntent, array $refund): void
    {
        DB::transaction(function () use ($order, $paymentIntent, $refund): void {
            Vendor::query()->whereKey($order->vendor_id)->lockForUpdate()->firstOrFail();

            $lockedOrder = OnlineOrder::query()
                ->lockForUpdate()
                ->findOrFail($order->id);

            // A refund.updated webhook may have won the race with this response.
            // Never overwrite its confirmed or actionable state.
            if (
                $lockedOrder->status !== 'refund_pending'
                || ! hash_equals((string) $lockedOrder->stripe_payment_intent_id, $paymentIntent)
            ) {
                return;
            }

            $refundStatus = (string) ($refund['status'] ?? 'pending');
            $refundPaymentIntent = $refund['payment_intent'] ?? null;
            $expectedAmount = (int) round((float) $lockedOrder->total * 100);
            $amountMatches = ! array_key_exists('amount', $refund)
                || (int) $refund['amount'] === $expectedAmount;
            $currencyMatches = ! isset($refund['currency'])
                || strtolower((string) $refund['currency']) === strtolower((string) $lockedOrder->currency);
            $paymentIntentMatches = ! is_string($refundPaymentIntent)
                || $refundPaymentIntent === ''
                || hash_equals($paymentIntent, $refundPaymentIntent);

            if ($refundStatus === 'succeeded' && (! $amountMatches || ! $currencyMatches || ! $paymentIntentMatches)) {
                $refundStatus = 'failed';
            }

            $nextStatus = match ($refundStatus) {
                'succeeded' => 'refunded',
                'failed' => 'refund_required',
                default => 'refund_pending',
            };

            $this->transitionOrder(
                $lockedOrder,
                $nextStatus,
                $nextStatus === 'refunded' ? 'refund.succeeded' : ($nextStatus === 'refund_required' ? 'refund.failed' : 'refund.pending'),
                $nextStatus === 'refunded' ? 'Remboursement confirmé' : ($nextStatus === 'refund_required' ? 'Échec du remboursement' : 'Remboursement toujours en cours'),
                $nextStatus === 'refunded'
                    ? 'Stripe a confirmé le remboursement intégral de cette commande.'
                    : ($nextStatus === 'refund_required'
                        ? 'Le remboursement Stripe a échoué ou ne correspond pas à la commande. Une vérification manuelle est nécessaire.'
                        : 'Stripe n’a pas encore confirmé le remboursement.'),
                $nextStatus === 'refunded' ? 'success' : ($nextStatus === 'refund_required' ? 'critical' : 'warning'),
                [],
                ['refund_id' => $refund['id'] ?? null],
            );
        }, 3);
    }

    private function transitionOrder(
        OnlineOrder $order,
        string $nextStatus,
        string $eventType,
        string $title,
        string $description,
        string $severity = 'info',
        array $attributes = [],
        array $metadata = [],
    ): void {
        $previousStatus = (string) $order->status;
        $changed = $previousStatus !== $nextStatus;

        if ($changed) {
            $attributes = array_merge($attributes, [
                'status' => $nextStatus,
                'issue_acknowledged_at' => null,
                'issue_acknowledgement_note' => null,
                'issue_acknowledged_by' => null,
            ]);
        }

        if ($attributes !== []) {
            $order->update($attributes);
        }

        if ($changed) {
            $this->recordOrderEvent($order, $eventType, $title, $description, $severity, $previousStatus, $metadata);

            if ($nextStatus === 'paid' && $order->fulfillment_status === 'awaiting_payment') {
                $order->update(['fulfillment_status' => 'confirmed']);
                $this->recordOrderEvent(
                    $order,
                    'fulfillment.confirmed',
                    'Commande confirmée',
                    'Le paiement est confirmé. Le vendeur peut maintenant préparer votre commande.',
                    'success',
                    'awaiting_payment',
                    [],
                    'confirmed',
                );
                $this->notifyCustomerStatusChanged(
                    $order,
                    'Commande confirmée',
                    'Votre paiement est confirmé et votre commande a été transmise au vendeur.',
                );
            } else {
                $this->notifyCustomerStatusChanged($order, $title, $description);
            }
        }
    }

    private function recordOrderEvent(
        OnlineOrder $order,
        string $eventType,
        string $title,
        string $description,
        string $severity = 'info',
        ?string $fromStatus = null,
        array $metadata = [],
        ?string $toStatus = null,
    ): void {
        OnlineOrderEvent::query()->create([
            'online_order_id' => $order->id,
            'vendor_id' => $order->vendor_id,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus ?? $order->status,
            'title' => $title,
            'description' => $description,
            'severity' => $severity,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Advance fulfilment independently from the Stripe payment state.
     *
     * @return array<string, mixed>
     */
    public function updateFulfillmentStatus(Vendor $vendor, OnlineOrder $order, string $nextStatus): array
    {
        return DB::transaction(function () use ($vendor, $order, $nextStatus): array {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();
            $lockedOrder = $vendor->onlineOrders()->lockForUpdate()->findOrFail($order->id);

            abort_unless($lockedOrder->status === 'paid', 422, 'Seules les commandes payées peuvent être préparées.');

            $currentStatus = (string) $lockedOrder->fulfillment_status;
            $nextByStatus = [
                'confirmed' => 'preparing',
                'preparing' => 'ready',
                'ready' => 'completed',
            ];

            if ($currentStatus !== $nextStatus) {
                abort_unless(($nextByStatus[$currentStatus] ?? null) === $nextStatus, 422, 'Cette étape ne suit pas la progression actuelle de la commande.');

                $labels = [
                    'preparing' => ['Commande en préparation', 'Le vendeur prépare actuellement votre commande.'],
                    'ready' => ['Commande prête', 'Votre commande est prête à être récupérée auprès du vendeur.'],
                    'completed' => ['Commande remise', 'Le vendeur a confirmé la remise de votre commande.'],
                ];
                abort_unless(isset($labels[$nextStatus]), 422, 'Étape de préparation invalide.');
                [$title, $description] = $labels[$nextStatus];

                $lockedOrder->update(['fulfillment_status' => $nextStatus]);
                $this->recordOrderEvent(
                    $lockedOrder,
                    'fulfillment.'.$nextStatus,
                    $title,
                    $description,
                    'success',
                    $currentStatus,
                    [],
                    $nextStatus,
                );
                $this->notifyCustomerStatusChanged($lockedOrder, $title, $description);
            }

            return [
                'id' => $lockedOrder->id,
                'status' => $lockedOrder->status,
                'fulfillment_status' => $lockedOrder->fulfillment_status,
            ];
        }, 3);
    }

    /**
     * Validate the signed, time-limited customer link and return customer-safe data.
     *
     * @return array<string, mixed>
     */
    public function customerOrderTracking(string $reference, int $expires, string $signature): array
    {
        abort_unless($expires >= now()->timestamp && $expires <= now()->addDays(91)->timestamp, 403, 'Ce lien de suivi a expiré ou est invalide.');

        $key = (string) config('app.key');
        abort_if($key === '', 503, 'La clé de signature de l’application n’est pas configurée.');

        $expected = hash_hmac('sha256', $reference.'|'.$expires, $key);
        abort_unless(hash_equals($expected, $signature), 403, 'Ce lien de suivi est invalide.');

        $order = OnlineOrder::query()
            ->where('public_reference', $reference)
            ->with([
                'vendor:id,business_name,city',
                'items',
                'events' => fn ($query) => $query->orderByDesc('created_at')->limit(100),
            ])
            ->firstOrFail();

        return $this->publicOrder($order, true);
    }

    /**
     * Send e-mail after commit; a mail transport outage must never undo a payment.
     */
    public function notifyCustomerStatusChanged(OnlineOrder $order, string $title, string $description): void
    {
        $orderId = $order->id;

        DB::afterCommit(function () use ($orderId, $title, $description): void {
            $currentOrder = OnlineOrder::query()
                ->with('vendor:id,business_name,city')
                ->find($orderId);

            if (! $currentOrder || ! filter_var($currentOrder->customer_email, FILTER_VALIDATE_EMAIL)) {
                return;
            }

            $statusLabel = match ($currentOrder->status) {
                'refund_pending' => 'Remboursement en cours',
                'refund_required' => 'Remboursement à vérifier',
                'refunded' => 'Commande remboursée',
                'failed' => 'Paiement échoué',
                'expired' => 'Paiement expiré',
                'paid' => match ($currentOrder->fulfillment_status) {
                    'preparing' => 'En préparation',
                    'ready' => 'Prête à récupérer',
                    'completed' => 'Commande remise',
                    default => 'Commande confirmée',
                },
                default => 'Paiement en attente',
            };

            try {
                Mail::to($currentOrder->customer_email)->send(new OnlineOrderStatusChanged(
                    customerName: $currentOrder->customer_name,
                    orderReference: $currentOrder->public_reference,
                    eventTitle: $title,
                    eventDescription: $description,
                    statusLabel: $statusLabel,
                    trackingUrl: $this->customerTrackingUrl($currentOrder),
                    total: (float) $currentOrder->total,
                    currency: $currentOrder->currency,
                ));
            } catch (Throwable $exception) {
                Log::warning('Online order customer email notification failed.', [
                    'online_order_id' => $currentOrder->id,
                    'exception' => $exception::class,
                ]);
            }
        });
    }

    /**
     * @return array{expires:int,signature:string}
     */
    private function customerTrackingCredentials(OnlineOrder $order): array
    {
        $expires = now()->addDays(90)->timestamp;

        return [
            'expires' => $expires,
            'signature' => hash_hmac('sha256', $order->public_reference.'|'.$expires, (string) config('app.key')),
        ];
    }

    private function customerTrackingUrl(OnlineOrder $order): string
    {
        $frontendUrl = rtrim((string) (config('services.stripe.frontend_url') ?: config('app.url')), '/');
        $tracking = $this->customerTrackingCredentials($order);

        return $frontendUrl.'/shop?'.http_build_query([
            'track' => $order->public_reference,
            'track_expires' => $tracking['expires'],
            'track_signature' => $tracking['signature'],
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutResponse(OnlineOrder $order, string $url, bool $alreadyExists): array
    {
        return [
            'checkout_url' => $url,
            'tracking_url' => $this->customerTrackingUrl($order),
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
    private function publicOrder(OnlineOrder $order, bool $customerSafe = false): array
    {
        $order->loadMissing(['vendor:id,business_name,city', 'items', 'events']);

        $visibleEvents = $order->events
            ->filter(fn (OnlineOrderEvent $event): bool => $this->isCustomerVisibleOrderEvent($event))
            ->sortBy('created_at')
            ->map(fn (OnlineOrderEvent $event): array => [
                'id' => $event->id,
                'event_type' => $event->event_type,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'title' => $event->title,
                'description' => $event->description,
                'severity' => $event->severity,
                'created_at' => $event->created_at?->toISOString(),
            ])->values();

        return [
            'reference' => $order->public_reference,
            'status' => $order->status,
            'fulfillment_status' => $order->fulfillment_status,
            'total' => (float) $order->total,
            'currency' => $order->currency,
            'paid_at' => $order->paid_at?->toISOString(),
            'created_at' => $order->created_at?->toISOString(),
            'updated_at' => $order->updated_at?->toISOString(),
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
            'events' => $visibleEvents,
        ];
    }

    private function isCustomerVisibleOrderEvent(OnlineOrderEvent $event): bool
    {
        return $event->event_type === 'order.created'
            || str_starts_with($event->event_type, 'checkout.')
            || str_starts_with($event->event_type, 'refund.')
            || str_starts_with($event->event_type, 'fulfillment.');
    }
}
