<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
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
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'discount_total' => ['nullable', 'numeric', 'min:0'],
            'idempotency_key' => ['required', 'uuid'],
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
        ]);

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        if ($marketId !== null && ! $vendor->markets()->whereKey($marketId)->exists()) {
            throw ValidationException::withMessages([
                'market_id' => ['Ce marché ne fait pas partie des marchés associés au vendeur.'],
            ]);
        }

        $grouped = collect($data['items'])
            ->groupBy('product_id')
            ->map(fn ($lines) => round($lines->sum(fn ($line) => (float) $line['quantity']), 3))
            ->sortKeys();
        $discount = round((float) ($data['discount_total'] ?? 0), 2);
        $canonicalItems = $grouped->map(fn (float $quantity, int|string $productId): array => [
            'product_id' => (int) $productId,
            'quantity' => $quantity,
        ])->values()->all();
        $payloadHash = hash('sha256', json_encode([
            'market_id' => $marketId,
            'items' => $canonicalItems,
            'discount_total' => $discount,
        ], JSON_THROW_ON_ERROR));

        // Fast path for a previously created PaymentIntent. The payload must
        // match before the existing authorization can be returned or retried.
        $existing = TerminalPaymentSession::query()
            ->where('idempotency_key', $data['idempotency_key'])
            ->first();

        if ($existing) {
            $this->assertSamePaymentRequest($existing, $vendor, $payloadHash);

            if ($existing->stripe_payment_intent_id) {
                if ($existing->status === 'failed') {
                    return response()->json(['data' => $this->payments->retry($existing)]);
                }

                return response()->json(['data' => $this->payments->present($existing)]);
            }
        }

        $locationType = $marketId !== null ? 'market' : 'vendor';
        $locationId = $marketId ?? $vendor->id;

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

        // Lock the seller row and re-check the key inside the transaction. This
        // prevents two simultaneous cashier requests from creating two sessions.
        [$session, $duplicate] = DB::transaction(function () use (
            $vendor, $data, $marketId, $snapshotItems, $subtotal, $discount, $total, $payloadHash
        ): array {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $lockedExisting = TerminalPaymentSession::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->lockForUpdate()
                ->first();

            if ($lockedExisting) {
                $this->assertSamePaymentRequest($lockedExisting, $vendor, $payloadHash);

                if (! $lockedExisting->stripe_payment_intent_id) {
                    $lockedExisting->update([
                        'payload_hash' => $lockedExisting->payload_hash ?? $payloadHash,
                        'status' => 'creating',
                        'failure_code' => null,
                        'failure_message' => null,
                    ]);
                }

                return [$lockedExisting->fresh(), true];
            }

            $session = $vendor->terminalPaymentSessions()->create([
                'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash,
                'market_id' => $marketId,
                'items' => $snapshotItems,
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'total' => $total,
                'currency' => 'eur',
                'status' => 'creating',
            ]);

            return [$session, false];
        }, 3);

        if ($session->stripe_payment_intent_id) {
            if ($session->status === 'failed') {
                return response()->json(['data' => $this->payments->retry($session)]);
            }

            return response()->json(['data' => $this->payments->present($session)]);
        }

        // Resume an interrupted session with its original server-side cart snapshot.
        // Never replace an existing session's cart with a later browser payload.
        if ($duplicate) {
            $snapshotItems = $session->items;
            $subtotal = (float) $session->subtotal;
            $discount = (float) $session->discount_total;
            $total = (float) $session->total;
            $marketId = $session->market_id;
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

            $session->update(['stripe_payment_intent_id' => $intent['id']]);

            $reader = $this->stripe->request(
                'POST',
                '/v1/terminal/readers/'.$vendor->stripe_terminal_reader_id.'/process_payment_intent',
                ['payment_intent' => $intent['id']],
                $vendor->stripe_account_id,
                'market-terminal-process-'.$session->id,
            );

            $action = is_array($reader['action'] ?? null) ? $reader['action'] : [];
            $session->update([
                'status' => 'in_progress',
                'reader_action_status' => $action['status'] ?? 'in_progress',
            ]);
        } catch (\Throwable $exception) {
            $session->update([
                'status' => 'failed',
                'failure_code' => 'stripe_request_failed',
                'failure_message' => 'Le paiement n’a pas pu être démarré. Vérifiez l’état du lecteur avant toute nouvelle tentative.',
            ]);

            throw $exception;
        }

        return response()->json(
            ['data' => $this->payments->present($session->fresh())],
            $duplicate ? 200 : 201,
        );
    }

    private function assertSamePaymentRequest(
        TerminalPaymentSession $session,
        Vendor $vendor,
        string $payloadHash,
    ): void {
        abort_unless((int) $session->vendor_id === (int) $vendor->id, 409, 'Cette clé de paiement appartient à une autre opération.');
        if ($session->payload_hash !== null) {
            abort_unless(hash_equals($session->payload_hash, $payloadHash), 409, 'Cette clé de paiement a déjà été utilisée avec un autre panier.');
        }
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
