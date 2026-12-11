<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Sale;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\TerminalPaymentSession;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TerminalPaymentService
{
    public function __construct(private readonly StripeApiService $stripe)
    {
    }

    /**
     * Refresh a server-driven reader payment and capture it only after stock
     * has been rechecked under database locks.
     *
     * @return array<string, mixed>
     */
    public function synchronize(TerminalPaymentSession $session): array
    {
        $session->refresh();
        if (in_array($session->status, ['paid', 'cancelled', 'refunded', 'refund_pending', 'refund_required'], true)) {
            return $this->present($session);
        }

        if (! $session->stripe_payment_intent_id) {
            return $this->present($session);
        }

        $vendor = $session->vendor;
        if (! $vendor || ! $vendor->stripe_account_id || ! $vendor->stripe_terminal_reader_id) {
            throw new RuntimeException('Le compte Stripe ou le lecteur associé à cette session est indisponible.');
        }

        // Keep the observed state so a slow Stripe response cannot overwrite a
        // newer local transition made by a webhook or another synchronization.
        $observedStatus = $session->status;
        $accountId = $vendor->stripe_account_id;
        $intent = $this->stripe->request(
            'GET',
            '/v1/payment_intents/'.$session->stripe_payment_intent_id,
            [],
            $accountId,
        );

        $reader = $this->stripe->request(
            'GET',
            '/v1/terminal/readers/'.$vendor->stripe_terminal_reader_id,
            [],
            $accountId,
        );

        $action = is_array($reader['action'] ?? null) ? $reader['action'] : [];
        $actionStatus = is_string($action['status'] ?? null) ? $action['status'] : 'unknown';
        $intentStatus = $intent['status'] ?? null;

        if (in_array($intentStatus, ['requires_capture', 'succeeded'], true)) {
            $this->assertPaymentIntentMatchesSession($intent, $session, $vendor);
            $this->captureAndCreateSale($session, $intent, $actionStatus);
        } else {
            $nextStatus = match (true) {
                $actionStatus === 'failed' => 'failed',
                in_array($intentStatus, ['canceled', 'cancelled'], true) => 'cancelled',
                default => 'in_progress',
            };

            DB::transaction(function () use ($session, $observedStatus, $action, $actionStatus, $nextStatus): void {
                $locked = TerminalPaymentSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    in_array($locked->status, ['paid', 'cancelled', 'refunded'], true)
                    || $locked->status !== $observedStatus
                ) {
                    return;
                }

                $locked->update([
                    'reader_action_status' => $actionStatus,
                    'failure_code' => $actionStatus === 'failed' ? ($action['failure_code'] ?? null) : null,
                    'failure_message' => $actionStatus === 'failed'
                        ? ($action['failure_message'] ?? 'Le lecteur n’a pas pu autoriser le paiement.')
                        : null,
                    'status' => $nextStatus,
                ]);
            }, 3);
        }

        return $this->present($session->fresh());
    }

    /**
     * Re-send the same PaymentIntent to the reader after a declined card.
     * Creating a new intent here could lead to duplicate authorizations.
     *
     * @return array<string, mixed>
     */
    public function retry(TerminalPaymentSession $session): array
    {
        $session->refresh();
        $vendor = $session->vendor;

        if (! $vendor || ! $vendor->stripe_account_id || ! $vendor->stripe_terminal_reader_id || ! $session->stripe_payment_intent_id) {
            throw new RuntimeException('La session de paiement ou le lecteur est incomplet.');
        }

        if ($session->status !== 'failed') {
            return $this->present($session);
        }

        $intent = $this->stripe->request(
            'GET',
            '/v1/payment_intents/'.$session->stripe_payment_intent_id,
            [],
            $vendor->stripe_account_id,
        );

        if (($intent['status'] ?? null) !== 'requires_payment_method') {
            throw new RuntimeException('Ce paiement ne peut pas être relancé. Vérifiez son état dans Stripe.');
        }

        // Claim the retry under a row lock before issuing the reader command.
        // Concurrent clicks therefore cannot start multiple reader actions.
        $attempt = DB::transaction(function () use ($session): ?int {
            $locked = TerminalPaymentSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'failed') {
                return null;
            }

            $attempt = (int) $locked->retry_attempts + 1;
            $locked->update([
                'status' => 'retrying',
                'retry_attempts' => $attempt,
                'failure_code' => null,
                'failure_message' => null,
            ]);

            return $attempt;
        }, 3);

        if ($attempt === null) {
            return $this->present($session->fresh());
        }

        try {
            $reader = $this->stripe->request(
                'POST',
                '/v1/terminal/readers/'.$vendor->stripe_terminal_reader_id.'/process_payment_intent',
                ['payment_intent' => $session->stripe_payment_intent_id],
                $vendor->stripe_account_id,
                'market-reader-retry-'.$session->id.'-'.$attempt,
            );

            $action = is_array($reader['action'] ?? null) ? $reader['action'] : [];
            DB::transaction(function () use ($session, $action): void {
                $locked = TerminalPaymentSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status === 'retrying') {
                    $locked->update([
                        'status' => 'in_progress',
                        'reader_action_status' => $action['status'] ?? 'in_progress',
                        'failure_code' => null,
                        'failure_message' => null,
                    ]);
                }
            }, 3);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($session): void {
                $locked = TerminalPaymentSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status === 'retrying') {
                    $locked->update([
                        'status' => 'failed',
                        'failure_code' => 'stripe_retry_failed',
                        'failure_message' => 'La nouvelle tentative n’a pas pu être confirmée. Vérifiez l’état du lecteur avant de relancer.',
                    ]);
                }
            }, 3);

            throw $exception;
        }

        return $this->present($session->fresh());
    }

    /**
     * @param array<string, mixed> $intent
     */
    private function captureAndCreateSale(TerminalPaymentSession $session, array $intent, string $actionStatus): void
    {
        $vendor = $session->vendor;
        if (! $vendor || ! $vendor->stripe_account_id) {
            throw new RuntimeException('Compte Stripe vendeur introuvable.');
        }

        try {
            DB::transaction(function () use ($session, $vendor, $intent, $actionStatus): void {
                // All sale-producing paths acquire locks in the same order.
                // Taking the stock lock before the seller can deadlock against
                // a cash sale that holds the seller and is waiting for stock.
                Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

                $lockedSession = TerminalPaymentSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedSession->sale_id) {
                    return;
                }

                $existingSale = Sale::query()
                    ->where('idempotency_key', $lockedSession->idempotency_key)
                    ->first();

                if ($existingSale) {
                    $lockedSession->update([
                        'sale_id' => $existingSale->id,
                        'status' => 'paid',
                        'reader_action_status' => $actionStatus,
                        'paid_at' => $existingSale->sold_at,
                    ]);
                    return;
                }

                $items = $lockedSession->items;
                $productIds = collect($items)->pluck('product_id')->unique()->values();
                $locationType = $lockedSession->market_id !== null ? 'market' : 'vendor';
                $locationId = $lockedSession->market_id ?? $vendor->id;
                $stocks = StockItem::query()
                    ->whereIn('product_id', $productIds)
                    ->where('location_type', $locationType)
                    ->where('location_id', $locationId)
                    ->orderBy('product_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('product_id');

                foreach ($items as $line) {
                    $stock = $stocks->get((int) $line['product_id']);
                    if (! $stock || (float) $stock->quantity < (float) $line['quantity']) {
                        throw new TerminalStockConflict('Stock insuffisant au moment de la validation du paiement. Aucune somme ne sera capturée.');
                    }
                }

                $this->assertPaymentIntentMatchesSession($intent, $lockedSession, $vendor);
                $intentStatus = $intent['status'] ?? null;
                if ($intentStatus === 'requires_capture') {
                    $captured = $this->stripe->request(
                        'POST',
                        '/v1/payment_intents/'.$lockedSession->stripe_payment_intent_id.'/capture',
                        [],
                        $vendor->stripe_account_id,
                        'market-terminal-capture-'.$lockedSession->id,
                    );
                    $this->assertPaymentIntentMatchesSession($captured, $lockedSession, $vendor);
                    $intentStatus = $captured['status'] ?? null;
                }

                if ($intentStatus !== 'succeeded') {
                    throw new RuntimeException('Stripe n’a pas confirmé la capture du paiement.');
                }

                $sale = $vendor->sales()->create([
                    'market_id' => $lockedSession->market_id,
                    'reference' => 'MC-'.now()->format('Ymd').'-'.Str::upper(Str::random(7)),
                    'idempotency_key' => $lockedSession->idempotency_key,
                    'subtotal' => $lockedSession->subtotal,
                    'discount_total' => $lockedSession->discount_total,
                    'total' => $lockedSession->total,
                    'payment_method' => 'card',
                    'payment_status' => 'paid',
                    'sold_at' => $lockedSession->created_at,
                ]);

                foreach ($items as $line) {
                    $productId = (int) $line['product_id'];
                    $stock = $stocks->get($productId);
                    $quantity = (float) $line['quantity'];
                    $stock->update([
                        'quantity' => round((float) $stock->quantity - $quantity, 3),
                    ]);

                    $sale->items()->create([
                        'product_id' => $productId,
                        'label' => $line['label'],
                        'quantity' => $quantity,
                        'unit_price' => $line['unit_price'],
                        'cost_price' => $line['cost_price'],
                        'line_total' => $line['line_total'],
                    ]);

                    StockMovement::create([
                        'product_id' => $productId,
                        'vendor_id' => $vendor->id,
                        'market_id' => $lockedSession->market_id,
                        'location_type' => $locationType,
                        'location_id' => $locationId,
                        'movement_type' => 'sale',
                        'quantity' => -$quantity,
                        'reason' => 'Paiement carte Stripe '.$sale->reference,
                        'idempotency_key' => (string) Str::uuid(),
                        'occurred_at' => now(),
                    ]);
                }

                $lockedSession->update([
                    'sale_id' => $sale->id,
                    'status' => 'paid',
                    'reader_action_status' => 'succeeded',
                    'failure_code' => null,
                    'failure_message' => null,
                    'paid_at' => now(),
                ]);
            }, 3);
        } catch (TerminalStockConflict $exception) {
            $latestIntent = $this->stripe->request(
                'GET',
                '/v1/payment_intents/'.$session->stripe_payment_intent_id,
                [],
                $vendor->stripe_account_id,
            );

            if (($latestIntent['status'] ?? null) === 'requires_capture') {
                $this->stripe->request(
                    'POST',
                    '/v1/payment_intents/'.$session->stripe_payment_intent_id.'/cancel',
                    [],
                    $vendor->stripe_account_id,
                    'market-terminal-cancel-'.$session->id,
                );
                DB::transaction(function () use ($session, $exception): void {
                    $locked = TerminalPaymentSession::query()
                        ->whereKey($session->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($locked->sale_id === null && $locked->status !== 'paid') {
                        $locked->update([
                            'status' => 'cancelled',
                            'failure_code' => 'stock_conflict',
                            'failure_message' => $exception->getMessage(),
                        ]);
                    }
                }, 3);
            } elseif (($latestIntent['status'] ?? null) === 'succeeded') {
                $refund = $this->stripe->request(
                    'POST',
                    '/v1/refunds',
                    [
                        'payment_intent' => $session->stripe_payment_intent_id,
                        'metadata[market_connect_terminal_session_id]' => (string) $session->id,
                        'metadata[market_connect_vendor_id]' => (string) $vendor->id,
                    ],
                    $vendor->stripe_account_id,
                    'market-terminal-refund-'.$session->id,
                );
                $refundStatus = $refund['status'] ?? 'pending';
                $nextStatus = match ($refundStatus) {
                    'succeeded' => 'refunded',
                    'failed' => 'refund_required',
                    default => 'refund_pending',
                };

                DB::transaction(function () use ($session, $exception, $nextStatus): void {
                    $locked = TerminalPaymentSession::query()
                        ->whereKey($session->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    // A webhook may arrive before the synchronous refund response.
                    // Never let that later response regress a confirmed outcome.
                    if (in_array($locked->status, ['paid', 'cancelled', 'refunded', 'refund_required'], true)) {
                        return;
                    }

                    $locked->update([
                        'status' => $nextStatus,
                        'failure_code' => $nextStatus === 'refunded' ? null : 'stock_conflict',
                        'failure_message' => $nextStatus === 'refunded'
                            ? null
                            : ($nextStatus === 'refund_required'
                                ? $exception->getMessage().' Stripe indique que le remboursement a échoué. Vérification manuelle nécessaire.'
                                : $exception->getMessage().' Le remboursement est en cours de confirmation par Stripe.'),
                    ]);
                }, 3);
            }

            return;
        }
    }

    /**
     * Synchronize a Terminal refund webhook without allowing late events to
     * move a confirmed refund backwards.
     *
     * @param array<string, mixed> $refund
     */
    public function handleRefundEvent(array $refund, ?string $connectedAccountId = null): void
    {
        $sessionId = data_get($refund, 'metadata.market_connect_terminal_session_id');
        $vendorId = data_get($refund, 'metadata.market_connect_vendor_id');
        $paymentIntentId = $refund['payment_intent'] ?? null;
        $status = $refund['status'] ?? null;

        if (
            ! is_numeric($sessionId)
            || ! is_numeric($vendorId)
            || ! is_string($paymentIntentId)
            || ! in_array($status, ['pending', 'succeeded', 'failed'], true)
        ) {
            return;
        }

        $session = TerminalPaymentSession::query()
            ->with('vendor')
            ->whereKey((int) $sessionId)
            ->first();

        if (
            ! $session
            || (int) $session->vendor_id !== (int) $vendorId
            || $session->stripe_payment_intent_id !== $paymentIntentId
            || ($connectedAccountId !== null && $session->vendor?->stripe_account_id !== $connectedAccountId)
        ) {
            return;
        }

        DB::transaction(function () use ($session, $status): void {
            $locked = TerminalPaymentSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($locked->status, ['paid', 'cancelled', 'refunded'], true) || $locked->sale_id !== null) {
                return;
            }

            $nextStatus = match ($status) {
                'succeeded' => 'refunded',
                'failed' => 'refund_required',
                default => 'refund_pending',
            };

            // A late pending delivery must not undo an actionable failure.
            if ($locked->status === 'refund_required' && $nextStatus === 'refund_pending') {
                return;
            }

            $locked->update([
                'status' => $nextStatus,
                'failure_code' => $nextStatus === 'refund_required' ? 'refund_failed' : null,
                'failure_message' => match ($nextStatus) {
                    'refund_pending' => 'Le paiement a été capturé, mais le remboursement est encore en cours de confirmation.',
                    'refund_required' => 'Stripe a signalé un échec du remboursement. Une vérification manuelle est nécessaire.',
                    default => null,
                },
            ]);
        }, 3);
    }

    /**
     * Verify the connected-account PaymentIntent is exactly the one created
     * for this immutable checkout session before capturing or recording a sale.
     *
     * @param array<string, mixed> $intent
     */
    private function assertPaymentIntentMatchesSession(
        array $intent,
        TerminalPaymentSession $session,
        Vendor $vendor,
    ): void {
        $expectedAmount = (int) round((float) $session->total * 100);
        $metadata = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];
        $status = $intent['status'] ?? null;

        $matches = ($intent['id'] ?? null) === $session->stripe_payment_intent_id
            && (int) ($intent['amount'] ?? -1) === $expectedAmount
            && strtolower((string) ($intent['currency'] ?? '')) === strtolower((string) $session->currency)
            && (string) ($metadata['market_connect_vendor_id'] ?? '') === (string) $vendor->id
            && (string) ($metadata['market_connect_terminal_session_id'] ?? '') === (string) $session->id
            && (string) ($metadata['market_connect_market_id'] ?? '') === (string) ($session->market_id ?? '');

        if ($status === 'succeeded') {
            $matches = $matches && (int) ($intent['amount_received'] ?? -1) === $expectedAmount;
        } elseif ($status === 'requires_capture' && array_key_exists('amount_capturable', $intent)) {
            $matches = $matches && (int) $intent['amount_capturable'] === $expectedAmount;
        }

        if (! $matches) {
            throw new RuntimeException('Les détails du paiement Stripe ne correspondent pas à la session de caisse. Aucune vente ne sera enregistrée.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function present(TerminalPaymentSession $session): array
    {
        return [
            'id' => $session->id,
            'status' => $session->status,
            'total' => (float) $session->total,
            'currency' => $session->currency,
            'reader_action_status' => $session->reader_action_status,
            'failure_code' => $session->failure_code,
            'failure_message' => $session->failure_message,
            'sale_id' => $session->sale_id,
            'market_id' => $session->market_id,
            'paid_at' => $session->paid_at?->toISOString(),
        ];
    }
}

class TerminalStockConflict extends RuntimeException
{
}
