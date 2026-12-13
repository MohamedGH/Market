<?php

namespace Tests\Feature;

use App\Models\OnlineOrder;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketplaceCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function publishedSellerProduct(string $suffix = ''): array
    {
        $registration = $this->postJson('/api/auth/register', [
            'name' => 'Camille Marchand',
            'email' => $suffix === '' ? 'camille-market@example.test' : 'camille-market-'.$suffix.'@example.test',
            'password' => 'market-connect-strong-password',
            'password_confirmation' => 'market-connect-strong-password',
            'business_name' => $suffix === '' ? 'Les Jardins du Marché' : 'Les Jardins du Marché '.$suffix,
            'city' => 'Lille',
        ])->assertCreated();

        $vendorId = $registration->json('vendors.0.id');
        $vendor = Vendor::query()->findOrFail($vendorId);
        $vendor->update([
            'stripe_account_id' => $suffix === '' ? 'acct_market_checkout_test' : 'acct_market_checkout_test_'.$suffix,
            'stripe_charges_enabled' => true,
            'stripe_payouts_enabled' => true,
        ]);

        $headers = ['Authorization' => 'Bearer '.$registration->json('token')];
        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$vendorId.'/products', [
            'name' => 'Pommes du verger',
            'category' => 'Fruits',
            'price' => 4.50,
            'cost_price' => 1.20,
            'unit' => 'kg',
            'initial_stock' => 5,
            'is_published' => true,
        ])->assertCreated()->json('data');

        return [
            'vendor_id' => $vendorId,
            'product_id' => $product['id'],
            'token' => $registration->json('token'),
        ];
    }

    private function fakeStripeCheckout(string $sessionId = 'cs_test_market_order'): void
    {
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.frontend_url' => 'http://localhost:5173',
            'services.stripe.platform_fee_percent' => 10,
        ]);

        Http::fake([
            'https://api.stripe.com/v1/accounts/acct_market_checkout_test' => Http::response([
                'id' => 'acct_market_checkout_test',
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'details_submitted' => true,
            ], 200),
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => $sessionId,
                'object' => 'checkout.session',
                'url' => 'https://checkout.stripe.test/session',
                'status' => 'open',
                'expires_at' => now()->addMinutes(45)->timestamp,
            ], 200),
        ]);
    }

    public function test_marketplace_only_lists_published_products_from_checkout_ready_sellers(): void
    {
        $seller = $this->publishedSellerProduct();

        $this->getJson('/api/marketplace/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $seller['product_id'])
            ->assertJsonPath('data.0.vendor.name', 'Les Jardins du Marché')
            ->assertJsonPath('data.0.stock_quantity', 5);
    }

    public function test_checkout_uses_server_catalogue_prices_and_connect_destination_without_creating_a_sale_early(): void
    {
        $seller = $this->publishedSellerProduct();
        $this->fakeStripeCheckout();
        $key = (string) Str::uuid();

        $response = $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [[
                'product_id' => $seller['product_id'],
                'quantity' => 2,
                'unit_price' => 0.01,
            ]],
            'idempotency_key' => $key,
        ]);

        $response->assertCreated()
            ->assertJsonPath('checkout_url', 'https://checkout.stripe.test/session')
            ->assertJsonPath('total', 9);

        $order = OnlineOrder::query()->firstOrFail();
        $this->withHeaders([])->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 3]],
            'idempotency_key' => $key,
        ])->assertStatus(409);
        $this->assertSame('pending', $order->status);
        $this->assertSame('9.00', $order->total);
        $this->assertSame('0.90', $order->platform_fee);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('stock_items', ['product_id' => $seller['product_id'], 'quantity' => 5]);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
                && str_contains($request->body(), 'payment_intent_data%5Btransfer_data%5D%5Bdestination%5D=acct_market_checkout_test')
                && str_contains($request->body(), 'application_fee_amount%5D=90')
                && str_contains($request->body(), 'unit_amount%5D=900')
                && str_contains($request->body(), 'customer_email=alex%40example.test');
        });
    }

    public function test_paid_checkout_is_fulfilled_once_when_the_buyer_returns_from_stripe(): void
    {
        $seller = $this->publishedSellerProduct();

        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.frontend_url' => 'http://localhost:5173',
            'services.stripe.platform_fee_percent' => 0,
        ]);

        Http::fake(function ($request) {
            if ($request->url() === 'https://api.stripe.com/v1/accounts/acct_market_checkout_test') {
                return Http::response([
                    'id' => 'acct_market_checkout_test',
                    'charges_enabled' => true,
                    'payouts_enabled' => true,
                ], 200);
            }

            if ($request->url() === 'https://api.stripe.com/v1/checkout/sessions' && $request->method() === 'POST') {
                return Http::response([
                    'id' => 'cs_test_market_paid',
                    'url' => 'https://checkout.stripe.test/paid',
                    'status' => 'open',
                    'expires_at' => now()->addMinutes(30)->timestamp,
                ], 200);
            }

            if ($request->url() === 'https://api.stripe.com/v1/checkout/sessions/cs_test_market_paid') {
                $order = OnlineOrder::query()->where('stripe_checkout_session_id', 'cs_test_market_paid')->firstOrFail();

                return Http::response([
                    'id' => 'cs_test_market_paid',
                    'status' => 'complete',
                    'payment_status' => 'paid',
                    'currency' => 'eur',
                    'amount_total' => 900,
                    'payment_intent' => 'pi_test_market_paid',
                    'metadata' => [
                        'market_order_id' => (string) $order->id,
                        'vendor_id' => (string) $order->vendor_id,
                    ],
                ], 200);
            }

            return Http::response(['error' => ['message' => 'Unexpected Stripe request']], 500);
        });

        $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 2]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $this->getJson('/api/marketplace/checkout/cs_test_market_paid')
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.total', 9)
            ->assertJsonPath('data.vendor.name', 'Les Jardins du Marché');

        $this->getJson('/api/marketplace/checkout/cs_test_market_paid')
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('sales', ['payment_method' => 'card', 'payment_status' => 'paid', 'total' => 9]);
        $this->assertDatabaseHas('stock_items', ['product_id' => $seller['product_id'], 'quantity' => 3]);
        $this->assertDatabaseHas('online_orders', ['stripe_checkout_session_id' => 'cs_test_market_paid', 'status' => 'paid']);
    }

    public function test_online_checkout_rejects_an_unpublished_product(): void
    {
        $registration = $this->postJson('/api/auth/register', [
            'name' => 'Vendeur Test',
            'email' => 'unpublished@example.test',
            'password' => 'market-connect-strong-password',
            'password_confirmation' => 'market-connect-strong-password',
            'business_name' => 'Stand non publié',
        ])->assertCreated();

        $vendorId = $registration->json('vendors.0.id');
        $vendor = Vendor::query()->findOrFail($vendorId);
        $vendor->update([
            'stripe_account_id' => 'acct_market_checkout_test',
            'stripe_charges_enabled' => true,
            'stripe_payouts_enabled' => true,
        ]);

        $headers = ['Authorization' => 'Bearer '.$registration->json('token')];
        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$vendorId.'/products', [
            'name' => 'Produit caché',
            'price' => 3,
            'cost_price' => 1,
            'unit' => 'piece',
            'initial_stock' => 3,
        ])->assertCreated()->json('data');

        $this->fakeStripeCheckout();

        $this->postJson('/api/marketplace/vendors/'.$vendorId.'/checkout', [
            'customer_name' => 'Client',
            'customer_email' => 'client@example.test',
            'items' => [['product_id' => $product['id'], 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable();

        $this->assertDatabaseCount('online_orders', 0);
    }

    public function test_fractional_weight_quantity_is_rounded_once_to_euro_cents_and_sent_as_a_checkout_line(): void
    {
        $seller = $this->publishedSellerProduct();
        $this->fakeStripeCheckout('cs_test_weight_order');

        $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 0.25]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('total', 1.13);

        $order = OnlineOrder::query()->with('items')->firstOrFail();
        $this->assertSame('1.13', $order->total);
        $this->assertSame('0.250', $order->items->first()->quantity);
        $this->assertSame('kg', $order->items->first()->unit);
        Http::assertSent(fn ($request): bool =>
            $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && str_contains($request->body(), 'unit_amount%5D=113')
            && str_contains($request->body(), 'Quantit%C3%A9%20%3A%200.25%20kg')
            && str_contains($request->body(), 'quantity%5D=1')
        );
    }

    public function test_checkout_webhook_confirms_sale_and_stock_once_with_a_valid_signature(): void
    {
        $seller = $this->publishedSellerProduct();
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.frontend_url' => 'http://localhost:5173',
            'services.stripe.webhook_secret' => 'whsec_market_checkout',
            'services.stripe.platform_fee_percent' => 10,
        ]);

        Http::fake([
            'https://api.stripe.com/v1/accounts/acct_market_checkout_test' => Http::response([
                'id' => 'acct_market_checkout_test',
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ], 200),
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_webhook_order',
                'url' => 'https://checkout.stripe.test/webhook',
                'status' => 'open',
                'expires_at' => now()->addMinutes(45)->timestamp,
            ], 200),
        ]);

        $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 2]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $order = OnlineOrder::query()->firstOrFail();
        $event = [
            'id' => 'evt_market_checkout_paid',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_webhook_order',
                'object' => 'checkout.session',
                'payment_status' => 'paid',
                'currency' => 'eur',
                'amount_total' => 900,
                'payment_intent' => 'pi_market_checkout_webhook',
                'metadata' => [
                    'market_order_id' => (string) $order->id,
                    'vendor_id' => (string) $order->vendor_id,
                ],
            ]],
        ];

        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_market_checkout');

        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload)->assertOk()->assertJsonPath('received', true);

        // A second delivery of the exact event must not create another sale.
        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload)->assertOk();

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('online_orders', ['id' => $order->id, 'status' => 'paid']);
        $this->assertDatabaseHas('stock_items', ['product_id' => $seller['product_id'], 'quantity' => 3]);
    }

    public function test_vendor_can_view_their_online_orders_and_customer_details(): void
    {
        $seller = $this->publishedSellerProduct();
        $this->fakeStripeCheckout('cs_test_vendor_order');

        $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $registration = $this->withHeaders(['Authorization' => 'Bearer '.User::query()
            ->where('email', 'camille-market@example.test')->firstOrFail()->createToken('test')->plainTextToken])
            ->getJson('/api/vendor/'.$seller['vendor_id'].'/online-orders');

        $registration->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer_name', 'Alex Client')
            ->assertJsonPath('data.0.customer_email', 'alex@example.test')
            ->assertJsonPath('data.0.status', 'pending');
    }


    public function test_paid_checkout_is_refunded_with_transfer_reversal_if_stock_is_no_longer_available(): void
    {
        $seller = $this->publishedSellerProduct();
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.frontend_url' => 'http://localhost:5173',
            'services.stripe.webhook_secret' => 'whsec_market_checkout',
            'services.stripe.platform_fee_percent' => 10,
        ]);

        Http::fake([
            'https://api.stripe.com/v1/accounts/acct_market_checkout_test' => Http::response([
                'id' => 'acct_market_checkout_test',
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ], 200),
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_conflicting_stock',
                'url' => 'https://checkout.stripe.test/conflict',
                'status' => 'open',
                'expires_at' => now()->addMinutes(45)->timestamp,
            ], 200),
            'https://api.stripe.com/v1/refunds?*' => Http::response(['data' => [], 'has_more' => false], 200),
            'https://api.stripe.com/v1/refunds' => Http::response([
                'id' => 're_test_market_refund',
                'status' => 'succeeded',
            ], 200),
        ]);

        $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 2]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $order = OnlineOrder::query()->firstOrFail();
        // Simulate an in-person sale consuming stock while the buyer is in Checkout.
        \App\Models\StockItem::query()
            ->where('product_id', $seller['product_id'])
            ->update(['quantity' => 1]);

        $event = [
            'id' => 'evt_market_checkout_stock_conflict',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_conflicting_stock',
                'object' => 'checkout.session',
                'payment_status' => 'paid',
                'currency' => 'eur',
                'amount_total' => 900,
                'payment_intent' => 'pi_market_checkout_conflict',
                'metadata' => [
                    'market_order_id' => (string) $order->id,
                    'vendor_id' => (string) $order->vendor_id,
                ],
            ]],
        ];

        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_market_checkout');

        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload)->assertOk();

        // Stripe retries the same paid event. The persisted refund claim must
        // prevent a second POST /refunds, not merely rely on Stripe idempotency.
        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload)->assertOk();

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('online_orders', [
            'id' => $order->id,
            'status' => 'refunded',
            'stripe_payment_intent_id' => 'pi_market_checkout_conflict',
        ]);
        $this->assertDatabaseHas('stock_items', ['product_id' => $seller['product_id'], 'quantity' => 1]);

        Http::assertSent(fn ($request): bool =>
            $request->url() === 'https://api.stripe.com/v1/refunds'
            && str_contains($request->body(), 'payment_intent=pi_market_checkout_conflict')
            && str_contains($request->body(), 'reverse_transfer=true')
            && str_contains($request->body(), 'refund_application_fee=true')
            && ($request->header('Idempotency-Key')[0] ?? null) === 'market-order-refund-'.$order->id
        );
        // Requests made before the webhook are the Connect account lookup and
        // Checkout Session creation; only one additional request may refund.
        Http::assertSentCount(4);
    }


    public function test_checkout_recovers_existing_stripe_refund_without_posting_a_second_refund(): void
    {
        $seller = $this->publishedSellerProduct();
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.frontend_url' => 'http://localhost:5173',
            'services.stripe.webhook_secret' => 'whsec_market_checkout',
            'services.stripe.platform_fee_percent' => 10,
        ]);

        $refundPosts = 0;
        Http::fake(function ($request) use (&$refundPosts) {
            if ($request->url() === 'https://api.stripe.com/v1/accounts/acct_market_checkout_test') {
                return Http::response([
                    'id' => 'acct_market_checkout_test',
                    'charges_enabled' => true,
                    'payouts_enabled' => true,
                ], 200);
            }

            if ($request->url() === 'https://api.stripe.com/v1/checkout/sessions') {
                return Http::response([
                    'id' => 'cs_test_existing_refund',
                    'url' => 'https://checkout.stripe.test/existing-refund',
                    'status' => 'open',
                    'expires_at' => now()->addMinutes(45)->timestamp,
                ], 200);
            }

            if (str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds') && $request->method() === 'GET') {
                return Http::response([
                    'data' => [[
                        'id' => 're_test_existing_market_refund',
                        'status' => 'succeeded',
                        'payment_intent' => 'pi_market_existing_refund',
                        'amount' => 900,
                        'currency' => 'eur',
                        'metadata' => ['market_order_id' => (string) OnlineOrder::query()->value('id')],
                    ]],
                    'has_more' => false,
                ], 200);
            }

            if (str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds') && $request->method() === 'POST') {
                $refundPosts++;

                return Http::response([
                    'error' => ['message' => 'A second refund must not be created'],
                ], 500);
            }

            return Http::response(['error' => ['message' => 'Unexpected Stripe request']], 500);
        });

        $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 2]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $order = OnlineOrder::query()->firstOrFail();
        \App\Models\StockItem::query()
            ->where('product_id', $seller['product_id'])
            ->update(['quantity' => 1]);

        // Simulate a worker crash after it claimed refund_pending and Stripe
        // accepted the refund, but before the synchronous result was stored.
        \Illuminate\Support\Facades\DB::table('online_orders')
            ->where('id', $order->id)
            ->update([
                'status' => 'refund_pending',
                'stripe_payment_intent_id' => 'pi_market_existing_refund',
                'updated_at' => now(),
            ]);

        $event = [
            'id' => 'evt_market_checkout_existing_refund',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_existing_refund',
                'object' => 'checkout.session',
                'payment_status' => 'paid',
                'currency' => 'eur',
                'amount_total' => 900,
                'payment_intent' => 'pi_market_existing_refund',
                'metadata' => [
                    'market_order_id' => (string) $order->id,
                    'vendor_id' => (string) $order->vendor_id,
                ],
            ]],
        ];

        // Ensure the fake list response is tied to this exact order.
        $eventPayload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$eventPayload, 'whsec_market_checkout');

        // An early Stripe retry must remain retryable while the original
        // worker claim is recent. It must not be acknowledged and lost.
        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $eventPayload)->assertStatus(500);

        \Illuminate\Support\Facades\DB::table('online_orders')
            ->where('id', $order->id)
            ->update(['updated_at' => now()->subMinutes(5)]);

        // Once the claim is stale, recover the refund already accepted by Stripe.
        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $eventPayload)->assertOk();

        $this->assertSame(0, $refundPosts);
        $this->assertDatabaseHas('online_orders', [
            'id' => $order->id,
            'status' => 'refunded',
            'stripe_payment_intent_id' => 'pi_market_existing_refund',
        ]);
        Http::assertSentCount(3);
    }

    public function test_checkout_refund_transport_failure_can_be_retried_with_the_same_stripe_idempotency_key(): void
    {
        $seller = $this->publishedSellerProduct();
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.frontend_url' => 'http://localhost:5173',
            'services.stripe.webhook_secret' => 'whsec_market_checkout',
            'services.stripe.platform_fee_percent' => 10,
        ]);

        $refundAttempts = 0;
        $refundKeys = [];
        Http::fake(function ($request) use (&$refundAttempts, &$refundKeys) {
            if ($request->url() === 'https://api.stripe.com/v1/accounts/acct_market_checkout_test') {
                return Http::response([
                    'id' => 'acct_market_checkout_test',
                    'charges_enabled' => true,
                    'payouts_enabled' => true,
                ], 200);
            }

            if ($request->url() === 'https://api.stripe.com/v1/checkout/sessions') {
                return Http::response([
                    'id' => 'cs_test_refund_retry',
                    'url' => 'https://checkout.stripe.test/refund-retry',
                    'status' => 'open',
                    'expires_at' => now()->addMinutes(45)->timestamp,
                ], 200);
            }

            if (str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds') && $request->method() === 'GET') {
                return Http::response(['data' => [], 'has_more' => false], 200);
            }

            if (str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds') && $request->method() === 'POST') {
                $refundAttempts++;
                $refundKeys[] = $request->header('Idempotency-Key')[0] ?? null;

                if ($refundAttempts === 1) {
                    throw new \Illuminate\Http\Client\ConnectionException('Temporary connection interruption.');
                }

                return Http::response([
                    'id' => 're_test_market_refund_retry',
                    'status' => 'succeeded',
                    'payment_intent' => 'pi_market_checkout_refund_retry',
                    'amount' => 900,
                    'currency' => 'eur',
                ], 200);
            }

            return Http::response(['error' => ['message' => 'Unexpected Stripe request']], 500);
        });

        $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 2]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $order = OnlineOrder::query()->firstOrFail();
        \App\Models\StockItem::query()
            ->where('product_id', $seller['product_id'])
            ->update(['quantity' => 1]);

        $event = [
            'id' => 'evt_market_checkout_refund_retry',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_refund_retry',
                'object' => 'checkout.session',
                'payment_status' => 'paid',
                'currency' => 'eur',
                'amount_total' => 900,
                'payment_intent' => 'pi_market_checkout_refund_retry',
                'metadata' => [
                    'market_order_id' => (string) $order->id,
                    'vendor_id' => (string) $order->vendor_id,
                ],
            ]],
        ];

        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_market_checkout');
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ];

        $this->call('POST', '/api/webhooks/stripe', [], [], [], $headers, $payload)
            ->assertStatus(500);
        $this->assertDatabaseHas('online_orders', [
            'id' => $order->id,
            'status' => 'refund_required',
            'stripe_payment_intent_id' => 'pi_market_checkout_refund_retry',
        ]);

        // A transport interruption is ambiguous: before retrying, the
        // service checks Stripe's refund list, then safely reuses the same key.
        $this->call('POST', '/api/webhooks/stripe', [], [], [], $headers, $payload)
            ->assertOk();
        $this->assertDatabaseHas('online_orders', [
            'id' => $order->id,
            'status' => 'refunded',
            'stripe_payment_intent_id' => 'pi_market_checkout_refund_retry',
        ]);
        $this->assertSame(2, $refundAttempts);
        $this->assertSame([
            'market-order-refund-'.$order->id,
            'market-order-refund-'.$order->id,
        ], $refundKeys);
        Http::assertSentCount(5);
    }

    public function test_scheduled_refund_recovery_reconciles_existing_refund_without_posting_another(): void
    {
        $seller = $this->publishedSellerProduct();
        config(['services.stripe.secret' => 'sk_test_market_connect']);
        $paymentIntent = 'pi_market_scheduler_existing';
        $order = $this->createStaleRefundOrder($seller, $paymentIntent);
        $refundPosts = 0;

        Http::fake(function ($request) use ($order, $paymentIntent, &$refundPosts) {
            if (str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds') && $request->method() === 'GET') {
                return Http::response([
                    'data' => [[
                        'id' => 're_market_scheduler_existing',
                        'status' => 'succeeded',
                        'payment_intent' => $paymentIntent,
                        'amount' => 900,
                        'currency' => 'eur',
                        'metadata' => ['market_order_id' => (string) $order->id],
                    ]],
                    'has_more' => false,
                ], 200);
            }

            if (str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds') && $request->method() === 'POST') {
                $refundPosts++;

                return Http::response(['error' => ['message' => 'Duplicate refund must not be sent']], 500);
            }

            return Http::response(['error' => ['message' => 'Unexpected Stripe request']], 500);
        });

        $exitCode = Artisan::call('marche:checkout-refunds:recover', ['--limit' => 50]);

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('online_orders', [
            'id' => $order->id,
            'status' => 'refunded',
            'stripe_payment_intent_id' => $paymentIntent,
        ]);
        $this->assertSame(0, $refundPosts);
        Http::assertSentCount(1);
        $this->assertStringContainsString('1', Artisan::output());
    }

    public function test_scheduled_refund_recovery_submits_one_refund_for_an_abandoned_claim(): void
    {
        $seller = $this->publishedSellerProduct();
        config(['services.stripe.secret' => 'sk_test_market_connect']);
        $paymentIntent = 'pi_market_scheduler_new';
        $order = $this->createStaleRefundOrder($seller, $paymentIntent);
        $refundPosts = 0;

        Http::fake(function ($request) use ($paymentIntent, &$refundPosts) {
            if (str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds') && $request->method() === 'GET') {
                return Http::response(['data' => [], 'has_more' => false], 200);
            }

            if (str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds') && $request->method() === 'POST') {
                $refundPosts++;

                return Http::response([
                    'id' => 're_market_scheduler_new',
                    'status' => 'succeeded',
                    'payment_intent' => $paymentIntent,
                    'amount' => 900,
                    'currency' => 'eur',
                ], 200);
            }

            return Http::response(['error' => ['message' => 'Unexpected Stripe request']], 500);
        });

        $exitCode = Artisan::call('marche:checkout-refunds:recover', ['--limit' => 50]);

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('online_orders', [
            'id' => $order->id,
            'status' => 'refunded',
            'stripe_payment_intent_id' => $paymentIntent,
        ]);
        $this->assertSame(1, $refundPosts);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool =>
            str_starts_with($request->url(), 'https://api.stripe.com/v1/refunds')
            && $request->method() === 'POST'
            && ($request->header('Idempotency-Key')[0] ?? null) === 'market-order-refund-'.$order->id
        );
    }

    public function test_scheduled_refund_recovery_skips_recent_and_manual_review_orders(): void
    {
        $seller = $this->publishedSellerProduct();
        $vendor = Vendor::query()->findOrFail($seller['vendor_id']);
        $recent = $vendor->onlineOrders()->create([
            'public_reference' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'stripe_payment_intent_id' => 'pi_market_scheduler_recent',
            'customer_name' => 'Client récent',
            'customer_email' => 'recent@example.test',
            'subtotal' => 9,
            'platform_fee' => 0,
            'total' => 9,
            'currency' => 'eur',
            'status' => 'refund_pending',
            'expires_at' => now()->addMinutes(10),
        ]);
        $manual = $vendor->onlineOrders()->create([
            'public_reference' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'stripe_payment_intent_id' => 'pi_market_scheduler_manual',
            'customer_name' => 'Client contrôle',
            'customer_email' => 'manual@example.test',
            'subtotal' => 9,
            'platform_fee' => 0,
            'total' => 9,
            'currency' => 'eur',
            'status' => 'refund_required',
            'expires_at' => now()->addMinutes(10),
        ]);
        config(['services.stripe.secret' => 'sk_test_market_connect']);
        Http::preventStrayRequests();

        $exitCode = Artisan::call('marche:checkout-refunds:recover', ['--limit' => 50]);

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('online_orders', ['id' => $recent->id, 'status' => 'refund_pending']);
        $this->assertDatabaseHas('online_orders', ['id' => $manual->id, 'status' => 'refund_required']);
    }

    public function test_late_checkout_and_refund_events_do_not_regress_paid_or_actionable_states(): void
    {
        $seller = $this->publishedSellerProduct();
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.webhook_secret' => 'whsec_market_checkout',
        ]);

        $order = OnlineOrder::query()->create([
            'vendor_id' => $seller['vendor_id'],
            'public_reference' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'stripe_checkout_session_id' => 'cs_test_late_expired',
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'subtotal' => 9,
            'platform_fee' => 0,
            'total' => 9,
            'currency' => 'eur',
            'stripe_payment_intent_id' => 'pi_test_late_refund',
            'status' => 'paid',
            'expires_at' => now()->addMinutes(10),
            'paid_at' => now(),
        ]);

        $sendEvent = function (array $event): void {
            $payload = json_encode($event, JSON_THROW_ON_ERROR);
            $timestamp = (string) time();
            $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_market_checkout');

            $this->call('POST', '/api/webhooks/stripe', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => $signature,
            ], $payload)->assertOk()->assertJsonPath('received', true);
        };

        $sendEvent([
            'id' => 'evt_late_checkout_expired',
            'object' => 'event',
            'type' => 'checkout.session.expired',
            'data' => ['object' => [
                'id' => 'cs_test_late_expired',
                'object' => 'checkout.session',
                'metadata' => ['market_order_id' => (string) $order->id],
            ]],
        ]);
        $this->assertDatabaseHas('online_orders', ['id' => $order->id, 'status' => 'paid']);

        $order->update(['status' => 'refund_required']);
        $sendEvent([
            'id' => 'evt_wrong_payment_intent_refund',
            'object' => 'event',
            'type' => 'refund.updated',
            'data' => ['object' => [
                'id' => 're_wrong_payment_intent',
                'object' => 'refund',
                'status' => 'succeeded',
                'payment_intent' => 'pi_not_this_order',
                'amount' => 900,
                'currency' => 'eur',
                'metadata' => ['market_order_id' => (string) $order->id],
            ]],
        ]);
        $this->assertDatabaseHas('online_orders', ['id' => $order->id, 'status' => 'refund_required']);

        $sendEvent([
            'id' => 'evt_late_refund_pending',
            'object' => 'event',
            'type' => 'refund.updated',
            'data' => ['object' => [
                'id' => 're_test_late_refund',
                'object' => 'refund',
                'status' => 'pending',
                'payment_intent' => 'pi_test_late_refund',
                'amount' => 900,
                'currency' => 'eur',
                'metadata' => ['market_order_id' => (string) $order->id],
            ]],
        ]);
        $this->assertDatabaseHas('online_orders', ['id' => $order->id, 'status' => 'refund_required']);

        $sendEvent([
            'id' => 'evt_refund_succeeded',
            'object' => 'event',
            'type' => 'refund.updated',
            'data' => ['object' => [
                'id' => 're_test_late_refund',
                'object' => 'refund',
                'status' => 'succeeded',
                'payment_intent' => 'pi_test_late_refund',
                'amount' => 900,
                'currency' => 'eur',
                'metadata' => ['market_order_id' => (string) $order->id],
            ]],
        ]);
        $this->assertDatabaseHas('online_orders', ['id' => $order->id, 'status' => 'refunded']);
    }


    public function test_connected_account_refund_webhook_cannot_mutate_a_platform_checkout_order(): void
    {
        $seller = $this->publishedSellerProduct();
        config(['services.stripe.webhook_secret' => 'whsec_market_checkout']);

        $order = OnlineOrder::query()->create([
            'vendor_id' => $seller['vendor_id'],
            'public_reference' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'stripe_checkout_session_id' => 'cs_test_platform_refund_account',
            'stripe_payment_intent_id' => 'pi_test_platform_refund_account',
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'subtotal' => 9,
            'platform_fee' => 0,
            'total' => 9,
            'currency' => 'eur',
            'status' => 'refund_pending',
            'expires_at' => now()->addMinutes(10),
        ]);

        $event = [
            'id' => 'evt_connected_account_refund_for_checkout',
            'object' => 'event',
            'type' => 'refund.updated',
            'account' => 'acct_market_checkout_test',
            'data' => ['object' => [
                'id' => 're_connected_account_refund',
                'object' => 'refund',
                'status' => 'succeeded',
                'payment_intent' => 'pi_test_platform_refund_account',
                'amount' => 900,
                'currency' => 'eur',
                'metadata' => ['market_order_id' => (string) $order->id],
            ]],
        ];

        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_market_checkout');

        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload)->assertOk()->assertJsonPath('received', true);

        $this->assertDatabaseHas('online_orders', [
            'id' => $order->id,
            'status' => 'refund_pending',
        ]);
    }


    public function test_vendor_order_timeline_and_notification_read_state_are_persisted(): void
    {
        $seller = $this->publishedSellerProduct();
        $this->fakeStripeCheckout('cs_test_order_timeline');

        $this->withHeaders(['Authorization' => 'Bearer '.$seller['token']])
            ->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
                'customer_name' => 'Client Chronologie',
                'customer_email' => 'timeline@example.test',
                'items' => [['product_id' => $seller['product_id'], 'quantity' => 1]],
                'idempotency_key' => (string) Str::uuid(),
            ])->assertCreated();

        $order = OnlineOrder::query()->firstOrFail();

        $feed = $this->withHeaders(['Authorization' => 'Bearer '.$seller['token']])
            ->getJson('/api/vendor/'.$seller['vendor_id'].'/online-order-events')
            ->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonPath('data.0.event_type', 'checkout.session_created');

        $this->withHeaders(['Authorization' => 'Bearer '.$seller['token']])
            ->getJson('/api/vendor/'.$seller['vendor_id'].'/online-orders')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.events.0.event_type', 'checkout.session_created')
            ->assertJsonPath('data.0.events.1.event_type', 'order.created');

        $eventId = $feed->json('data.0.id');
        $this->withHeaders(['Authorization' => 'Bearer '.$seller['token']])
            ->postJson('/api/vendor/'.$seller['vendor_id'].'/online-order-events/'.$eventId.'/read')
            ->assertOk();

        $this->assertDatabaseHas('online_order_events', [
            'id' => $eventId,
            'online_order_id' => $order->id,
        ]);
        $this->assertNotNull(\App\Models\OnlineOrderEvent::query()->findOrFail($eventId)->read_at);
        $this->assertDatabaseHas('online_orders', ['id' => $order->id, 'status' => 'pending']);
    }

    public function test_vendor_can_acknowledge_an_order_problem_without_overriding_payment_status(): void
    {
        $seller = $this->publishedSellerProduct();
        $this->fakeStripeCheckout('cs_test_order_issue_ack');

        $this->withHeaders(['Authorization' => 'Bearer '.$seller['token']])
            ->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
                'customer_name' => 'Client Incident',
                'customer_email' => 'incident@example.test',
                'items' => [['product_id' => $seller['product_id'], 'quantity' => 1]],
                'idempotency_key' => (string) Str::uuid(),
            ])->assertCreated();

        $order = OnlineOrder::query()->firstOrFail();
        $order->update(['status' => 'refund_required']);

        $this->withHeaders(['Authorization' => 'Bearer '.$seller['token']])
            ->postJson('/api/vendor/'.$seller['vendor_id'].'/online-orders/'.$order->id.'/acknowledge', [
                'note' => 'Dossier vérifié, suivi en cours auprès de Stripe.',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'La prise en charge est enregistrée. Le statut du paiement n’a pas été modifié.');

        $this->assertDatabaseHas('online_orders', [
            'id' => $order->id,
            'status' => 'refund_required',
            'issue_acknowledgement_note' => 'Dossier vérifié, suivi en cours auprès de Stripe.',
        ]);
        $this->assertDatabaseHas('online_order_events', [
            'online_order_id' => $order->id,
            'event_type' => 'issue.acknowledged',
            'severity' => 'info',
        ]);
    }

    public function test_vendor_cannot_read_another_vendors_order_notifications(): void
    {
        $firstSeller = $this->publishedSellerProduct();
        $this->fakeStripeCheckout('cs_test_notification_owner');

        $this->withHeaders(['Authorization' => 'Bearer '.$firstSeller['token']])
            ->postJson('/api/marketplace/vendors/'.$firstSeller['vendor_id'].'/checkout', [
                'customer_name' => 'Client Privé',
                'customer_email' => 'private@example.test',
                'items' => [['product_id' => $firstSeller['product_id'], 'quantity' => 1]],
                'idempotency_key' => (string) Str::uuid(),
            ])->assertCreated();

        $event = \App\Models\OnlineOrderEvent::query()->firstOrFail();
        $secondRegistration = $this->postJson('/api/auth/register', [
            'name' => 'Autre Vendeur',
            'email' => 'another-seller@example.test',
            'password' => 'market-connect-strong-password',
            'password_confirmation' => 'market-connect-strong-password',
            'business_name' => 'Autre Commerce',
            'city' => 'Lille',
        ])->assertCreated();
        $secondVendorId = $secondRegistration->json('vendors.0.id');

        $this->withHeaders(['Authorization' => 'Bearer '.$secondRegistration->json('token')])
            ->postJson('/api/vendor/'.$secondVendorId.'/online-order-events/'.$event->id.'/read')
            ->assertNotFound();

        $this->assertNull($event->fresh()->read_at);
    }

    private function createStaleRefundOrder(array $seller, string $paymentIntent): OnlineOrder
    {
        $vendor = Vendor::query()->findOrFail($seller['vendor_id']);
        $order = $vendor->onlineOrders()->create([
            'public_reference' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'stripe_checkout_session_id' => 'cs_test_refund_recovery_'.Str::lower(Str::random(8)),
            'stripe_payment_intent_id' => $paymentIntent,
            'customer_name' => 'Client remboursement',
            'customer_email' => 'refund-recovery@example.test',
            'subtotal' => 9,
            'platform_fee' => 0,
            'total' => 9,
            'currency' => 'eur',
            'status' => 'refund_pending',
            'expires_at' => now()->addMinutes(10),
        ]);

        \Illuminate\Support\Facades\DB::table('online_orders')
            ->where('id', $order->id)
            ->update(['updated_at' => now()->subMinutes(5)]);

        return $order->fresh();
    }

    public function test_customer_tracking_requires_a_valid_temporary_signature_and_hides_internal_events(): void
    {
        $seller = $this->publishedSellerProduct();
        $this->fakeStripeCheckout();

        $response = $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $trackingUrl = (string) $response->json('tracking_url');
        parse_str((string) parse_url($trackingUrl, PHP_URL_QUERY), $tracking);
        $reference = $tracking['track'];
        $expires = (int) $tracking['track_expires'];
        $signature = $tracking['track_signature'];
        $order = OnlineOrder::query()->where('public_reference', $reference)->firstOrFail();

        $order->events()->create([
            'vendor_id' => $seller['vendor_id'],
            'event_type' => 'issue.acknowledged',
            'from_status' => 'pending',
            'to_status' => 'pending',
            'title' => 'Note interne',
            'description' => 'Cette note ne doit jamais être visible par le client.',
            'severity' => 'info',
            'metadata' => ['actor' => 'vendor'],
        ]);

        $path = '/api/marketplace/orders/'.$reference.'/tracking';
        $this->getJson($path.'?expires='.$expires.'&signature='.$signature)
            ->assertOk()
            ->assertJsonPath('data.reference', $reference)
            ->assertJsonPath('data.fulfillment_status', 'awaiting_payment')
            ->assertJsonMissingPath('data.customer_email')
            ->assertJsonMissing(['description' => 'Cette note ne doit jamais être visible par le client.']);

        $this->getJson($path.'?expires='.$expires.'&signature='.str_repeat('0', 64))
            ->assertForbidden();

        $expired = now()->subMinute()->timestamp;
        $this->getJson($path.'?expires='.$expired.'&signature='.$signature)
            ->assertForbidden();
    }

    public function test_seller_fulfilment_moves_sequentially_and_appears_in_customer_timeline(): void
    {
        $seller = $this->publishedSellerProduct('fulfillment');
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.frontend_url' => 'http://localhost:5173',
            'services.stripe.platform_fee_percent' => 0,
        ]);
        Http::fake([
            'https://api.stripe.com/v1/accounts/acct_market_checkout_test_fulfillment' => Http::response([
                'id' => 'acct_market_checkout_test_fulfillment',
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ], 200),
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_market_fulfillment',
                'url' => 'https://checkout.stripe.test/fulfillment',
                'status' => 'open',
                'expires_at' => now()->addMinutes(45)->timestamp,
            ], 200),
        ]);

        $checkout = $this->postJson('/api/marketplace/vendors/'.$seller['vendor_id'].'/checkout', [
            'customer_name' => 'Alex Client',
            'customer_email' => 'alex@example.test',
            'items' => [['product_id' => $seller['product_id'], 'quantity' => 1]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $order = OnlineOrder::query()->firstOrFail();
        $order->update(['status' => 'paid', 'fulfillment_status' => 'confirmed']);
        $headers = ['Authorization' => 'Bearer '.$seller['token']];
        $endpoint = '/api/vendor/'.$seller['vendor_id'].'/online-orders/'.$order->id.'/fulfillment';

        $this->withHeaders($headers)->patchJson($endpoint, ['status' => 'ready'])->assertStatus(422);
        $this->withHeaders($headers)->patchJson($endpoint, ['status' => 'preparing'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'preparing');
        $this->withHeaders($headers)->patchJson($endpoint, ['status' => 'preparing'])->assertOk();
        $this->withHeaders($headers)->patchJson($endpoint, ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'ready');
        $this->withHeaders($headers)->patchJson($endpoint, ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'completed');

        $this->assertSame(1, $order->events()->where('event_type', 'fulfillment.preparing')->count());
        $trackingUrl = (string) $checkout->json('tracking_url');
        parse_str((string) parse_url($trackingUrl, PHP_URL_QUERY), $tracking);
        $this->getJson('/api/marketplace/orders/'.$order->public_reference.'/tracking?expires='.$tracking['track_expires'].'&signature='.$tracking['track_signature'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.fulfillment_status', 'completed')
            ->assertJsonFragment(['event_type' => 'fulfillment.preparing'])
            ->assertJsonFragment(['event_type' => 'fulfillment.ready'])
            ->assertJsonFragment(['event_type' => 'fulfillment.completed']);
    }

}
