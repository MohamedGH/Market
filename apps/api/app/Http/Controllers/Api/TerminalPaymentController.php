<?php

namespace App\Http\Controllers\Api;

use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockItem;
use App\Models\TerminalPaymentSession;
use App\Models\Vendor;
use App\Services\StripeApiService;
use App\Services\TerminalPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class TerminalPaymentController extends VendorController
{
    public function __construct(
        private readonly StripeApiService $stripe,
        private readonly TerminalPaymentService $payments,
    ) {
    }

    public function create(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        if (! $this->stripe->isConfigured()) {
            return response()->json(['message' => 'Stripe n’est pas configuré sur le serveur.'], 503);
        }

        if (! $vendor->stripe_account_id || ! $vendor->stripe_terminal_reader_id || ! $vendor->stripe_charges_enabled) {
            throw ValidationException::withMessages([
                'terminal' => ['Le vendeur doit terminer son inscription Stripe et associer un lecteur compatible avant d’encaisser une carte.'],
            ]);
        }

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:999999'],
            'discount_total' => ['nullable', 'numeric', 'min:0'],
            'idempotency_key' => ['required', 'uuid'],
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
        ]);

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        if ($marketId !== null && ! $vendor->markets()->whereKey($marketId)->exists()) {
            throw ValidationException::withMessages(['market_id' => ['Ce marché ne fait pas partie des marchés associés au vendeur.']]);
        }
        $locationType = $marketId !== null ? 'market' : 'vendor';
        $locationId = $marketId ?? $vendor->id;

        $grouped = collect($data['items'])
            ->groupBy('product_id')
            ->map(fn ($lines) => round($lines->sum(fn ($line) => (float) $line['quantity']), 3))
            ->sortKeys();
        $canonicalItems = $grouped->map(fn (float $quantity, int|string $productId): array => [
            'product_id' => (int) $productId,
            'quantity' => number_format($quantity, 3, '.', ''),
        ])->values()->all();
        $discount = round((float) ($data['discount_total'] ?? 0), 2);
        $payloadHash = hash('sha256', json_encode([
            'market_id' => $marketId,
            'discount_total' => number_format($discount, 2, '.', ''),
            'items' => $canonicalItems,
        ], JSON_THROW_ON_ERROR));

        $products = $vendor->products()
            ->whereIn('id', $grouped->keys())
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        if ($products->count() !== $grouped->count()) {
            throw ValidationException::withMessages([
                'items' => ['Un produit du panier n’est plus disponible dans ce compte vendeur.'],
            ]);
        }

        $stockRows = StockItem::query()
            ->whereIn('product_id', $grouped->keys())
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->get()
            ->keyBy('product_id');

        $snapshotItems = [];
        $subtotal = 0.0;

        foreach ($grouped as $productId => $quantity) {
            /** @var Product $product */
            $product = $products->get((int) $productId);
            $stock = $stockRows->get((int) $productId);

            if (! $stock || (float) $stock->quantity < (float) $quantity) {
                throw ValidationException::withMessages([
                    'items' => ['Stock insuffisant pour '.$product->name.'.'],
                ]);
            }

            $lineTotal = round((float) $product->price * (float) $quantity, 2);
            $subtotal += $lineTotal;
            $snapshotItems[] = [
                'product_id' => $product->id,
                'label' => $product->name,
                'quantity' => (float) $quantity,
                'unit_price' => (float) $product->price,
                'cost_price' => (float) $product->cost_price,
                'line_total' => $lineTotal,
            ];
        }

        $subtotal = round($subtotal, 2);
        if ($discount > $subtotal) {
            throw ValidationException::withMessages([
                'discount_total' => ['La remise ne peut pas dépasser le sous-total.'],
            ]);
        }

        $total = round($subtotal - $discount, 2);
        if ($total < 0.50) {
            throw ValidationException::withMessages([
                'discount_total' => ['Le montant minimum d’un paiement par carte est de 0,50 €.'],
            ]);
        }

        // Lock the seller row before checking or creating the session. A second
        // request with the same key must see the first session, not create a
        // second authorization while the first request is talking to Stripe.
        [$session, $alreadyExists] = DB::transaction(function () use (
            $vendor, $data, $marketId, $grouped, $payloadHash, $snapshotItems, $subtotal, $discount, $total,
            $locationType, $locationId
        ): array {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $existing = TerminalPaymentSession::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing) {
                abort_unless((int) $existing->vendor_id === (int) $vendor->id, 409, 'Cette clé d’idempotence appartient à une autre session de paiement.');

                if (! is_string($existing->payload_hash)) {
                    $storedItems = collect($existing->items)->map(fn (array $item): array => [
                        'product_id' => (int) $item['product_id'],
                        'quantity' => number_format(round((float) $item['quantity'], 3), 3, '.', ''),
                    ])->sortBy('product_id')->values()->all();
                    abort_unless(
                        (int) ($existing->market_id ?? 0) === (int) ($marketId ?? 0)
                        && round((float) $existing->discount_total, 2) === $discount
                        && $storedItems === $grouped->map(fn (float $quantity, int|string $productId): array => [
                            'product_id' => (int) $productId,
                            'quantity' => number_format($quantity, 3, '.', ''),
                        ])->values()->all(),
                        409,
                        'Cette ancienne session ne correspond pas au contenu de la requête.',
                    );
                    $existing->update(['payload_hash' => $payloadHash]);
                } else {
                    abort_unless(
                        hash_equals($existing->payload_hash, $payloadHash),
                        409,
                        'Cette clé d’idempotence a déjà été utilisée pour un panier différent.',
                    );
                }

                return [$existing, true];
            }

            // Cash sales and terminal sessions use separate unique indexes.
            // The seller lock serializes both creation paths, making this
            // cross-table collision check safe from concurrent reuse.
            $existingSale = Sale::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            abort_if(
                $existingSale !== null,
                409,
                'Cette clé d’idempotence est déjà utilisée par une vente.',
            );

            abort_if(
                OnlineOrder::query()->where('idempotency_key', $data['idempotency_key'])->exists(),
                409,
                'Cette clé d’idempotence est déjà utilisée par une commande en ligne.',
            );

            $lockedStocks = StockItem::query()
                ->whereIn('product_id', $grouped->keys())
                ->where('location_type', $locationType)
                ->where('location_id', $locationId)
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('product_id');

            foreach ($grouped as $productId => $quantity) {
                $stock = $lockedStocks->get((int) $productId);
                if (! $stock || (float) $stock->quantity < $quantity) {
                    throw ValidationException::withMessages([
                        'items' => ['Le stock disponible a changé. Vérifiez le panier avant de relancer le paiement.'],
                    ]);
                }
            }

            return [$vendor->terminalPaymentSessions()->create([
                'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash,
                'market_id' => $marketId,
                'items' => $snapshotItems,
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'total' => $total,
                'currency' => 'eur',
                'status' => 'creating',
            ]), false];
        }, 3);

        if ($alreadyExists && $session->stripe_payment_intent_id) {
            $state = $this->payments->synchronize($session);
            if ($state['status'] === 'failed') {
                $state = $this->payments->retry($session->fresh());
            }

            return response()->json(['data' => $state], 200);
        }

        // Resume interrupted session creation with its original server-side cart
        // snapshot. Reusing the key and Stripe idempotency key cannot create a new charge.
        if ($alreadyExists) {
            $snapshotItems = $session->items;
            $subtotal = (float) $session->subtotal;
            $discount = (float) $session->discount_total;
            $total = (float) $session->total;
            $session = DB::transaction(function () use ($session): TerminalPaymentSession {
                $locked = TerminalPaymentSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    ! in_array($locked->status, ['paid', 'cancelled', 'refunded'], true),
                    409,
                    'Cette session de paiement a déjà atteint un état final.',
                );

                $locked->update([
                    'status' => 'creating',
                    'failure_code' => null,
                    'failure_message' => null,
                ]);

                return $locked;
            }, 3);
        }

        try {
            $intent = $this->stripe->request('POST', '/v1/payment_intents', [
                'amount' => (int) round($total * 100),
                'currency' => 'eur',
                'allowed_payment_method_types[0]' => 'card_present',
                'capture_method' => 'manual',
                'description' => 'Marché Connect — '.$vendor->business_name,
                'metadata[market_connect_vendor_id]' => (string) $vendor->id,
                'metadata[market_connect_market_id]' => $marketId !== null ? (string) $marketId : '',
                'metadata[market_connect_terminal_session_id]' => (string) $session->id,
            ], $vendor->stripe_account_id, 'market-terminal-payment-'.$vendor->id.'-'.$data['idempotency_key']);

            $session = DB::transaction(function () use ($session, $intent): TerminalPaymentSession {
                $locked = TerminalPaymentSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $locked->stripe_payment_intent_id === null
                    || hash_equals((string) $locked->stripe_payment_intent_id, (string) $intent['id']),
                    409,
                    'Cette session est déjà liée à un autre PaymentIntent Stripe.',
                );

                if ($locked->stripe_payment_intent_id === null) {
                    $locked->update(['stripe_payment_intent_id' => $intent['id']]);
                }

                return $locked;
            }, 3);

            $reader = $this->stripe->request(
                'POST',
                '/v1/terminal/readers/'.$vendor->stripe_terminal_reader_id.'/process_payment_intent',
                ['payment_intent' => $intent['id']],
                $vendor->stripe_account_id,
                'market-terminal-process-'.$session->id,
            );

            $action = is_array($reader['action'] ?? null) ? $reader['action'] : [];
            DB::transaction(function () use ($session, $action): void {
                $locked = TerminalPaymentSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! in_array($locked->status, ['paid', 'cancelled', 'refunded'], true)) {
                    $locked->update([
                        'status' => 'in_progress',
                        'reader_action_status' => $action['status'] ?? 'in_progress',
                        'failure_code' => null,
                        'failure_message' => null,
                    ]);
                }
            }, 3);
        } catch (\Throwable $exception) {
            DB::transaction(function () use ($session): void {
                $locked = TerminalPaymentSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! in_array($locked->status, ['paid', 'cancelled', 'refunded'], true)) {
                    $locked->update([
                        'status' => 'failed',
                        'failure_code' => 'stripe_request_failed',
                        'failure_message' => 'Le paiement n’a pas pu être démarré. Vérifiez l’état du lecteur avant toute nouvelle tentative.',
                    ]);
                }
            }, 3);

            throw $exception;
        }

        return response()->json(['data' => $this->payments->present($session->fresh())], $alreadyExists ? 200 : 201);
    }

    public function show(Request $request, Vendor $vendor, TerminalPaymentSession $session): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless($session->vendor_id === $vendor->id, 404);

        return response()->json(['data' => $this->payments->synchronize($session)]);
    }

    public function retry(Request $request, Vendor $vendor, TerminalPaymentSession $session): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless($session->vendor_id === $vendor->id, 404);

        return response()->json(['data' => $this->payments->retry($session)]);
    }
}
