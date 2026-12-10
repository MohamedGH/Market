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
            throw ValidationException::withMessages(['market_id' => ['Ce marché ne fait pas partie des marchés associés au vendeur.']]);
        }
        $locationType = $marketId !== null ? 'market' : 'vendor';
        $locationId = $marketId ?? $vendor->id;

        $existing = $vendor->terminalPaymentSessions()
            ->where('idempotency_key', $data['idempotency_key'])
            ->first();

        if ($existing && $existing->stripe_payment_intent_id) {
            if ($existing->status === 'failed') {
                return response()->json(['data' => $this->payments->retry($existing)]);
            }

            return response()->json(['data' => $this->payments->present($existing)]);
        }

        $grouped = collect($data['items'])
            ->groupBy('product_id')
            ->map(fn ($lines) => round($lines->sum(fn ($line) => (float) $line['quantity']), 3));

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
        $discount = round((float) ($data['discount_total'] ?? 0), 2);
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

        // Resume an interrupted session with its original server-side cart snapshot.
        // Reusing the same key must never create a new charge.
        if ($existing) {
            $snapshotItems = $existing->items;
            $subtotal = (float) $existing->subtotal;
            $discount = (float) $existing->discount_total;
            $total = (float) $existing->total;
            $session = $existing;
            $session->update([
                'status' => 'creating',
                'failure_code' => null,
                'failure_message' => null,
            ]);
        } else {
            $session = $vendor->terminalPaymentSessions()->create([
                'idempotency_key' => $data['idempotency_key'],
                'market_id' => $marketId,
                'items' => $snapshotItems,
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'total' => $total,
                'currency' => 'eur',
                'status' => 'creating',
            ]);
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

        return response()->json(['data' => $this->payments->present($session->fresh())], 201);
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
