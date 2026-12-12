<?php

namespace App\Http\Controllers\Api;

use App\Models\TerminalPaymentSession;
use App\Models\Vendor;
use App\Services\OnlineCheckoutService;
use App\Services\StripeApiService;
use App\Services\TerminalPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class StripeWebhookController
{
    public function __construct(
        private readonly StripeApiService $stripe,
        private readonly TerminalPaymentService $payments,
        private readonly OnlineCheckoutService $onlineCheckout,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $event = $this->stripe->verifyWebhook(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
            );
        } catch (Throwable $exception) {
            Log::warning('Stripe webhook signature verification failed.');
            return response()->json(['message' => 'Signature invalide.'], 400);
        }

        $type = $event['type'] ?? '';
        $object = data_get($event, 'data.object', []);
        $connectedAccountId = $event['account'] ?? null;

        try {
            if ($type === 'account.updated' && isset($object['id'])) {
                $vendor = Vendor::query()->where('stripe_account_id', $object['id'])->first();
                if ($vendor) {
                    DB::transaction(function () use ($vendor, $object): void {
                        $locked = Vendor::query()
                            ->whereKey($vendor->id)
                            ->lockForUpdate()
                            ->firstOrFail();

                        $locked->update([
                            'stripe_charges_enabled' => (bool) ($object['charges_enabled'] ?? false),
                            'stripe_payouts_enabled' => (bool) ($object['payouts_enabled'] ?? false),
                            'stripe_details_submitted' => (bool) ($object['details_submitted'] ?? false),
                        ]);
                    }, 3);
                }
            }

            $paymentIntentId = null;
            if (str_starts_with($type, 'terminal.reader.action_')) {
                $paymentIntentId = data_get($object, 'action.process_payment_intent.payment_intent');
            } elseif ($type === 'payment_intent.succeeded') {
                $paymentIntentId = $object['id'] ?? null;
            }

            if (is_string($paymentIntentId) && $paymentIntentId !== '') {
                $session = TerminalPaymentSession::query()
                    ->where('stripe_payment_intent_id', $paymentIntentId)
                    ->first();

                if ($session && (! $connectedAccountId || $session->vendor?->stripe_account_id === $connectedAccountId)) {
                    $this->payments->synchronize($session);
                }
            }

            if ($type === 'refund.updated' && is_array($object)) {
                $this->payments->handleRefundEvent(
                    $object,
                    is_string($connectedAccountId) ? $connectedAccountId : null,
                );

                // Checkout charges and refunds are created on the platform
                // account. Connected-account refund events belong to Terminal
                // and must never mutate an OnlineOrder, even if metadata overlaps.
                if ($connectedAccountId === null) {
                    $this->onlineCheckout->handleCheckoutEvent($type, $object);
                }
            }

            if (
                $connectedAccountId === null
                && in_array($type, [
                    'checkout.session.completed',
                    'checkout.session.expired',
                    'checkout.session.async_payment_succeeded',
                    'checkout.session.async_payment_failed',
                ], true)
            ) {
                $retryCheckoutWebhook = $this->onlineCheckout->handleCheckoutEvent(
                    $type,
                    is_array($object) ? $object : [],
                );

                if ($retryCheckoutWebhook) {
                    // A previous worker has claimed the refund but has not
                    // confirmed the Stripe result. Ask Stripe to retry this
                    // delivery rather than acknowledging a possibly lost job.
                    return response()->json(['message' => 'Remboursement en cours de reprise.'], 500);
                }
            }
        } catch (Throwable $exception) {
            Log::error('Stripe webhook processing failed.', [
                'event_id' => $event['id'] ?? null,
                'event_type' => $type,
                'exception' => $exception::class,
            ]);

            // Return a non-2xx response so Stripe retries transient processing failures.
            return response()->json(['message' => 'Traitement différé.'], 500);
        }

        return response()->json(['received' => true]);
    }
}
