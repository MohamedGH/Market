<?php

namespace Tests\Feature;

use App\Models\Market;
use App\Models\OnlineOrder;
use App\Models\StockItem;
use App\Models\TerminalPaymentSession;
use App\Models\Vendor;
use App\Services\OnlineCheckoutService;
use App\Services\TerminalPaymentService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

class ConcurrentSaleTest extends TestCase
{
    use DatabaseMigrations;

    public function test_simultaneous_market_tills_cannot_oversell_or_double_decrement_stock(): void
    {
        $this->requirePostgresProcessSupport();

        $account = $this->createSeller('parallel-market@example.test', 0);
        $vendor = Vendor::query()->findOrFail($account['vendor_id']);
        $market = Market::query()->create([
            'name' => 'Marché concurrent',
            'slug' => 'marche-concurrent-'.Str::lower(Str::random(8)),
            'city' => 'Lille',
            'address' => 'Place de la Nouvelle Aventure, Lille',
            'status' => 'active',
        ]);
        $vendor->markets()->attach($market->id, [
            'status' => 'approved',
            'valid_from' => now()->toDateString(),
        ]);

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$vendor->id.'/stock/movements', [
                'product_id' => $account['product_id'],
                'market_id' => $market->id,
                'movement_type' => 'receipt',
                'quantity' => 3,
                'reason' => 'Stock de départ pour les caisses',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertCreated();

        $payloads = [];
        for ($index = 0; $index < 10; $index++) {
            $payloads[] = [
                'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                'payment_method' => 'cash',
                'market_id' => $market->id,
                'idempotency_key' => (string) Str::uuid(),
            ];
        }

        $responses = $this->dispatchConcurrently(
            $account['token'],
            '/api/vendor/'.$vendor->id.'/sales',
            $payloads,
        );

        $statuses = array_column($responses, 'status');
        $this->assertSame(3, count(array_filter($statuses, fn (int $status): bool => $status === 201)));
        $this->assertSame(7, count(array_filter($statuses, fn (int $status): bool => $status === 422)));
        $this->assertSame([], array_values(array_filter($statuses, fn (int $status): bool => ! in_array($status, [201, 422], true))));

        $stock = StockItem::query()
            ->where('product_id', $account['product_id'])
            ->where('location_type', 'market')
            ->where('location_id', $market->id)
            ->firstOrFail();

        $saleIds = DB::table('sales')->where('vendor_id', $vendor->id)->pluck('id');
        $this->assertSame(3, $saleIds->count());
        $this->assertEquals(0.0, (float) $stock->quantity);
        $this->assertEquals(3.0, (float) DB::table('sale_items')->whereIn('sale_id', $saleIds)->sum('quantity'));
        $this->assertSame(3, DB::table('stock_movements')
            ->where('vendor_id', $vendor->id)
            ->where('market_id', $market->id)
            ->where('movement_type', 'sale')
            ->count());
        $this->assertEquals(-3.0, (float) DB::table('stock_movements')
            ->where('vendor_id', $vendor->id)
            ->where('market_id', $market->id)
            ->where('movement_type', 'sale')
            ->sum('quantity'));
    }

    public function test_simultaneous_retries_of_one_sale_key_create_only_one_sale_and_stock_movement(): void
    {
        $this->requirePostgresProcessSupport();

        $account = $this->createSeller('parallel-idempotency@example.test', 5);
        $key = (string) Str::uuid();
        $payload = [
            'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
            'payment_method' => 'cash',
            'idempotency_key' => $key,
        ];
        $payloads = array_fill(0, 6, $payload);

        $responses = $this->dispatchConcurrently(
            $account['token'],
            '/api/vendor/'.$account['vendor_id'].'/sales',
            $payloads,
        );

        $statuses = array_column($responses, 'status');
        $this->assertSame(1, count(array_filter($statuses, fn (int $status): bool => $status === 201)));
        $this->assertSame(5, count(array_filter($statuses, fn (int $status): bool => $status === 200)));
        foreach ($responses as $response) {
            $this->assertContains($response['status'], [200, 201]);
            if ($response['status'] === 200) {
                $this->assertTrue($response['body']['duplicate'] ?? false);
            }
        }

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('sales', ['idempotency_key' => $key]);
        $this->assertDatabaseHas('stock_items', [
            'product_id' => $account['product_id'],
            'location_type' => 'vendor',
            'location_id' => $account['vendor_id'],
            'quantity' => 4,
        ]);
        $this->assertSame(1, DB::table('stock_movements')
            ->where('vendor_id', $account['vendor_id'])
            ->where('movement_type', 'sale')
            ->count());
    }

    public function test_cash_and_stripe_terminal_sales_compete_for_the_same_stock_without_deadlocks(): void
    {
        $this->requirePostgresProcessSupport();

        $account = $this->createSeller('parallel-cash-stripe@example.test', 4);
        $vendor = Vendor::query()->findOrFail($account['vendor_id']);
        $vendor->update([
            'stripe_account_id' => 'acct_market_concurrent_test',
            'stripe_terminal_reader_id' => 'tmr_market_concurrent_test',
            'stripe_charges_enabled' => true,
        ]);

        $actions = [];
        for ($index = 0; $index < 6; $index++) {
            $actions[] = [
                'type' => 'cash',
                'token' => $account['token'],
                'path' => '/api/vendor/'.$vendor->id.'/sales',
                'payload' => [
                    'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                    'payment_method' => 'cash',
                    'idempotency_key' => (string) Str::uuid(),
                ],
            ];

            $session = $vendor->terminalPaymentSessions()->create([
                'idempotency_key' => (string) Str::uuid(),
                'stripe_payment_intent_id' => 'pi_market_concurrent_'.$index,
                'items' => [[
                    'product_id' => $account['product_id'],
                    'label' => 'Pommes simultanées',
                    'quantity' => 1,
                    'unit_price' => 3,
                    'cost_price' => 1,
                    'line_total' => 3,
                ]],
                'subtotal' => 3,
                'discount_total' => 0,
                'total' => 3,
                'currency' => 'eur',
                'status' => 'in_progress',
                'reader_action_status' => 'succeeded',
            ]);

            $actions[] = [
                'type' => 'stripe_terminal',
                'session_id' => $session->id,
                'payment_intent_id' => $session->stripe_payment_intent_id,
                'vendor_id' => $vendor->id,
                'connected_account_id' => $vendor->stripe_account_id,
                'reader_id' => $vendor->stripe_terminal_reader_id,
                'product_id' => $account['product_id'],
            ];
        }

        $responses = $this->dispatchActionsConcurrently($actions);
        $cashResponses = array_values(array_filter($responses, fn (array $response): bool => $response['type'] === 'cash'));
        $stripeResponses = array_values(array_filter($responses, fn (array $response): bool => $response['type'] === 'stripe_terminal'));

        $this->assertCount(6, $cashResponses);
        $this->assertCount(6, $stripeResponses);

        foreach ($cashResponses as $response) {
            $this->assertContains($response['status'], [201, 422], $response['body']['message'] ?? 'Unexpected cash response');
        }

        foreach ($stripeResponses as $response) {
            $this->assertSame(200, $response['status'], $response['body']['error'] ?? 'Stripe synchronization failed');
            $this->assertContains($response['body']['status'] ?? null, ['paid', 'cancelled']);
        }

        $acceptedCash = count(array_filter($cashResponses, fn (array $response): bool => $response['status'] === 201));
        $paidTerminalSessions = TerminalPaymentSession::query()->where('vendor_id', $vendor->id)->where('status', 'paid')->count();
        $cancelledTerminalSessions = TerminalPaymentSession::query()->where('vendor_id', $vendor->id)->where('status', 'cancelled')->count();

        $this->assertSame(6, $paidTerminalSessions + $cancelledTerminalSessions);
        $this->assertSame(4, $acceptedCash + $paidTerminalSessions);

        $this->assertSame(4, DB::table('sales')->where('vendor_id', $vendor->id)->count());
        $this->assertSame($acceptedCash, DB::table('sales')->where('vendor_id', $vendor->id)->where('payment_method', 'cash')->count());
        $this->assertSame($paidTerminalSessions, DB::table('sales')->where('vendor_id', $vendor->id)->where('payment_method', 'card')->count());

        $this->assertDatabaseHas('stock_items', [
            'product_id' => $account['product_id'],
            'location_type' => 'vendor',
            'location_id' => $vendor->id,
            'quantity' => 0,
        ]);
        $this->assertEquals(4.0, (float) DB::table('sale_items')
            ->whereIn('sale_id', DB::table('sales')->select('id')->where('vendor_id', $vendor->id))
            ->sum('quantity'));
        $this->assertSame(4, DB::table('stock_movements')
            ->where('vendor_id', $vendor->id)
            ->where('movement_type', 'sale')
            ->count());
        $this->assertEquals(-4.0, (float) DB::table('stock_movements')
            ->where('vendor_id', $vendor->id)
            ->where('movement_type', 'sale')
            ->sum('quantity'));
    }

    public function test_duplicate_stripe_terminal_synchronizations_racing_with_cash_create_only_one_sale(): void
    {
        $this->requirePostgresProcessSupport();

        $account = $this->createSeller('parallel-terminal-retry@example.test', 1);
        $vendor = Vendor::query()->findOrFail($account['vendor_id']);
        $vendor->update([
            'stripe_account_id' => 'acct_market_terminal_retry_test',
            'stripe_terminal_reader_id' => 'tmr_market_terminal_retry_test',
            'stripe_charges_enabled' => true,
        ]);

        $session = $vendor->terminalPaymentSessions()->create([
            'idempotency_key' => (string) Str::uuid(),
            'stripe_payment_intent_id' => 'pi_market_terminal_retry_race',
            'items' => [[
                'product_id' => $account['product_id'],
                'label' => 'Pommes simultanées',
                'quantity' => 1,
                'unit_price' => 3,
                'cost_price' => 1,
                'line_total' => 3,
            ]],
            'subtotal' => 3,
            'discount_total' => 0,
            'total' => 3,
            'currency' => 'eur',
            'status' => 'in_progress',
            'reader_action_status' => 'succeeded',
        ]);

        $stripeAction = [
            'type' => 'stripe_terminal',
            'session_id' => $session->id,
            'payment_intent_id' => $session->stripe_payment_intent_id,
            'vendor_id' => $vendor->id,
            'connected_account_id' => $vendor->stripe_account_id,
            'reader_id' => $vendor->stripe_terminal_reader_id,
            'product_id' => $account['product_id'],
        ];

        $responses = $this->dispatchActionsConcurrently([
            [
                'type' => 'cash',
                'token' => $account['token'],
                'path' => '/api/vendor/'.$vendor->id.'/sales',
                'payload' => [
                    'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                    'payment_method' => 'cash',
                    'idempotency_key' => (string) Str::uuid(),
                ],
            ],
            $stripeAction,
            $stripeAction,
        ]);

        $cash = collect($responses)->firstWhere('type', 'cash');
        $stripe = collect($responses)->where('type', 'stripe_terminal')->values();
        $this->assertNotNull($cash);
        $this->assertContains($cash['status'], [201, 422]);
        $this->assertCount(2, $stripe);
        foreach ($stripe as $response) {
            $this->assertSame(200, $response['status'], $response['body']['error'] ?? 'Stripe synchronization failed');
            $this->assertContains($response['body']['status'] ?? null, ['paid', 'cancelled']);
        }

        $session->refresh();
        $this->assertSame(1, DB::table('sales')->where('vendor_id', $vendor->id)->count());
        $this->assertEquals(0.0, (float) DB::table('stock_items')
            ->where('product_id', $account['product_id'])
            ->where('location_type', 'vendor')
            ->where('location_id', $vendor->id)
            ->value('quantity'));
        $this->assertSame(1, DB::table('stock_movements')
            ->where('vendor_id', $vendor->id)
            ->where('movement_type', 'sale')
            ->count());
        $this->assertContains($session->status, ['paid', 'cancelled']);
        $this->assertSame($session->status === 'paid', $session->sale_id !== null);
        if ($session->status === 'paid') {
            $this->assertDatabaseHas('sales', ['id' => $session->sale_id, 'payment_method' => 'card']);
            $this->assertSame(422, $cash['status']);
        } else {
            $this->assertSame('cancelled', $session->status);
            $this->assertSame(201, $cash['status']);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $actions
     * @return array<int, array{type:string, status:int, body:array<string, mixed>}>
     */
    public function test_cash_terminal_and_online_checkout_compete_for_the_same_stock_without_double_deduction(): void
    {
        $this->requirePostgresProcessSupport();

        $account = $this->createSeller('parallel-three-payments@example.test', 2);
        $vendor = Vendor::query()->findOrFail($account['vendor_id']);
        $vendor->update([
            'stripe_account_id' => 'acct_market_three_flow_test',
            'stripe_terminal_reader_id' => 'tmr_market_three_flow_test',
            'stripe_charges_enabled' => true,
        ]);

        $terminalSession = $vendor->terminalPaymentSessions()->create([
            'idempotency_key' => (string) Str::uuid(),
            'stripe_payment_intent_id' => 'pi_market_three_flow_terminal',
            'items' => [[
                'product_id' => $account['product_id'],
                'label' => 'Pommes simultanées',
                'quantity' => 1,
                'unit_price' => 3,
                'cost_price' => 1,
                'line_total' => 3,
            ]],
            'subtotal' => 3,
            'discount_total' => 0,
            'total' => 3,
            'currency' => 'eur',
            'status' => 'in_progress',
            'reader_action_status' => 'succeeded',
        ]);

        $checkoutOrder = $this->createPendingCheckoutOrder(
            $vendor,
            $account['product_id'],
            'cs_market_three_flow_checkout',
            'pi_market_three_flow_checkout',
        );

        $responses = $this->dispatchActionsConcurrently([
            [
                'type' => 'cash',
                'token' => $account['token'],
                'path' => '/api/vendor/'.$vendor->id.'/sales',
                'payload' => [
                    'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                    'payment_method' => 'cash',
                    'idempotency_key' => (string) Str::uuid(),
                ],
            ],
            [
                'type' => 'stripe_terminal',
                'session_id' => $terminalSession->id,
                'payment_intent_id' => $terminalSession->stripe_payment_intent_id,
                'vendor_id' => $vendor->id,
                'reader_id' => $vendor->stripe_terminal_reader_id,
            ],
            [
                'type' => 'stripe_checkout',
                'order_id' => $checkoutOrder->id,
                'checkout_session_id' => $checkoutOrder->stripe_checkout_session_id,
                'payment_intent_id' => 'pi_market_three_flow_checkout',
                'vendor_id' => $vendor->id,
            ],
        ]);

        $cash = collect($responses)->firstWhere('type', 'cash');
        $terminalResponse = collect($responses)->firstWhere('type', 'stripe_terminal');
        $checkoutResponse = collect($responses)->firstWhere('type', 'stripe_checkout');

        $this->assertNotNull($cash);
        $this->assertNotNull($terminalResponse);
        $this->assertNotNull($checkoutResponse);
        $this->assertContains($cash['status'], [201, 422]);
        $this->assertSame(200, $terminalResponse['status'], $terminalResponse['body']['error'] ?? 'Terminal synchronization failed');
        $this->assertContains($terminalResponse['body']['status'] ?? null, ['paid', 'cancelled']);
        $this->assertSame(200, $checkoutResponse['status'], $checkoutResponse['body']['error'] ?? 'Checkout webhook failed');
        $this->assertContains($checkoutResponse['body']['status'] ?? null, ['paid', 'refunded']);

        $terminalSession->refresh();
        $checkoutOrder->refresh();

        $acceptedCash = $cash['status'] === 201 ? 1 : 0;
        $paidTerminal = $terminalSession->status === 'paid' ? 1 : 0;
        $paidCheckout = $checkoutOrder->status === 'paid' ? 1 : 0;

        $this->assertContains($terminalSession->status, ['paid', 'cancelled']);
        $this->assertContains($checkoutOrder->status, ['paid', 'refunded']);
        $this->assertSame(2, $acceptedCash + $paidTerminal + $paidCheckout);

        $this->assertSame(2, DB::table('sales')->where('vendor_id', $vendor->id)->count());
        $this->assertSame($acceptedCash, DB::table('sales')
            ->where('vendor_id', $vendor->id)
            ->where('payment_method', 'cash')
            ->count());
        $this->assertSame($paidTerminal + $paidCheckout, DB::table('sales')
            ->where('vendor_id', $vendor->id)
            ->where('payment_method', 'card')
            ->count());

        $this->assertDatabaseHas('stock_items', [
            'product_id' => $account['product_id'],
            'location_type' => 'vendor',
            'location_id' => $vendor->id,
            'quantity' => 0,
        ]);
        $saleIds = DB::table('sales')->where('vendor_id', $vendor->id)->pluck('id');
        $this->assertEquals(2.0, (float) DB::table('sale_items')->whereIn('sale_id', $saleIds)->sum('quantity'));
        $this->assertSame(2, DB::table('stock_movements')
            ->where('vendor_id', $vendor->id)
            ->where('movement_type', 'sale')
            ->count());
        $this->assertEquals(-2.0, (float) DB::table('stock_movements')
            ->where('vendor_id', $vendor->id)
            ->where('movement_type', 'sale')
            ->sum('quantity'));
        $this->assertSame($checkoutOrder->status === 'paid', $checkoutOrder->sale_id !== null);
        $this->assertSame($terminalSession->status === 'paid', $terminalSession->sale_id !== null);
    }

    public function test_duplicate_checkout_paid_webhooks_racing_cash_create_only_one_sale_or_refund(): void
    {
        $this->requirePostgresProcessSupport();

        $account = $this->createSeller('parallel-checkout-webhook-retry@example.test', 1);
        $vendor = Vendor::query()->findOrFail($account['vendor_id']);
        $checkoutOrder = $this->createPendingCheckoutOrder(
            $vendor,
            $account['product_id'],
            'cs_market_duplicate_checkout',
            'pi_market_duplicate_checkout',
        );

        $checkoutAction = [
            'type' => 'stripe_checkout',
            'order_id' => $checkoutOrder->id,
            'checkout_session_id' => $checkoutOrder->stripe_checkout_session_id,
            'payment_intent_id' => 'pi_market_duplicate_checkout',
            'vendor_id' => $vendor->id,
        ];

        $responses = $this->dispatchActionsConcurrently([
            [
                'type' => 'cash',
                'token' => $account['token'],
                'path' => '/api/vendor/'.$vendor->id.'/sales',
                'payload' => [
                    'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                    'payment_method' => 'cash',
                    'idempotency_key' => (string) Str::uuid(),
                ],
            ],
            $checkoutAction,
            $checkoutAction,
        ]);

        $cash = collect($responses)->firstWhere('type', 'cash');
        $checkoutResponses = collect($responses)->where('type', 'stripe_checkout')->values();
        $this->assertNotNull($cash);
        $this->assertContains($cash['status'], [201, 422]);
        $this->assertCount(2, $checkoutResponses);
        foreach ($checkoutResponses as $response) {
            $this->assertSame(200, $response['status'], $response['body']['error'] ?? 'Checkout webhook failed');
            $this->assertContains($response['body']['status'] ?? null, ['paid', 'refunded', 'refund_pending']);
        }

        $checkoutOrder->refresh();
        $this->assertContains($checkoutOrder->status, ['paid', 'refunded']);
        $this->assertSame($checkoutOrder->status === 'paid', $checkoutOrder->sale_id !== null);
        $this->assertSame(1, DB::table('sales')->where('vendor_id', $vendor->id)->count());
        $this->assertSame(1, DB::table('stock_movements')
            ->where('vendor_id', $vendor->id)
            ->where('movement_type', 'sale')
            ->count());
        $this->assertEquals(0.0, (float) DB::table('stock_items')
            ->where('product_id', $account['product_id'])
            ->where('location_type', 'vendor')
            ->where('location_id', $vendor->id)
            ->value('quantity'));

        if ($checkoutOrder->status === 'paid') {
            $this->assertSame(422, $cash['status']);
            $this->assertDatabaseHas('sales', ['id' => $checkoutOrder->sale_id, 'payment_method' => 'card']);
        } else {
            $this->assertSame(201, $cash['status']);
            $this->assertDatabaseHas('sales', ['vendor_id' => $vendor->id, 'payment_method' => 'cash']);
        }
    }

    public function test_simultaneous_duplicate_checkout_webhooks_send_only_one_refund_request(): void
    {
        $this->requirePostgresProcessSupport();

        $account = $this->createSeller('parallel-checkout-refund-claim@example.test', 0);
        $vendor = Vendor::query()->findOrFail($account['vendor_id']);
        $order = $this->createPendingCheckoutOrder(
            $vendor,
            $account['product_id'],
            'cs_market_checkout_refund_claim',
            'pi_market_concurrent_checkout_refund',
        );
        $refundLogPath = tempnam(sys_get_temp_dir(), 'market-checkout-refunds-');
        if ($refundLogPath === false) {
            $this->fail('Impossible de créer le journal des appels Stripe simulés.');
        }

        $action = [
            'type' => 'stripe_checkout',
            'order_id' => $order->id,
            'checkout_session_id' => $order->stripe_checkout_session_id,
            'payment_intent_id' => 'pi_market_concurrent_checkout_refund',
            'vendor_id' => $vendor->id,
            'refund_log_path' => $refundLogPath,
        ];

        try {
            $responses = $this->dispatchActionsConcurrently(array_fill(0, 5, $action));

            $this->assertCount(5, $responses);
            foreach ($responses as $response) {
                $this->assertSame(200, $response['status'], $response['body']['error'] ?? 'Checkout webhook failed');
            }

            $refundRequests = file($refundLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $this->assertCount(1, $refundRequests, 'Une seule requête POST /refunds doit être émise pour cinq webhooks simultanés.');
            $this->assertSame('market-order-refund-'.$order->id, $refundRequests[0]);

            $order->refresh();
            $this->assertSame('refunded', $order->status);
            $this->assertNull($order->sale_id);
            $this->assertDatabaseCount('sales', 0);
            $this->assertDatabaseHas('stock_items', [
                'product_id' => $account['product_id'],
                'location_type' => 'vendor',
                'location_id' => $vendor->id,
                'quantity' => 0,
            ]);
        } finally {
            @unlink($refundLogPath);
        }
    }

    public function test_cash_terminal_and_checkout_reject_idempotency_keys_owned_by_another_flow(): void
    {
        $account = $this->createSeller('cross-flow-three-way@example.test', 5);
        $vendor = Vendor::query()->findOrFail($account['vendor_id']);
        $vendor->update([
            'stripe_account_id' => 'acct_market_checkout_cross_flow',
            'stripe_terminal_reader_id' => 'tmr_market_checkout_cross_flow',
            'stripe_charges_enabled' => true,
        ]);
        config([
            'services.stripe.secret' => 'sk_test_market_cross_flow',
            'services.stripe.frontend_url' => 'http://localhost:5173',
        ]);
        DB::table('products')->where('id', $account['product_id'])->update(['is_published' => true]);
        Http::fake([
            'https://api.stripe.com/v1/accounts/acct_market_checkout_cross_flow' => Http::response([
                'id' => 'acct_market_checkout_cross_flow',
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'details_submitted' => true,
            ], 200),
        ]);

        $onlineKey = (string) Str::uuid();
        $this->createPendingCheckoutOrder(
            $vendor,
            $account['product_id'],
            'cs_market_cross_flow_pending',
            'pi_market_cross_flow_pending',
            $onlineKey,
        );

        $cashPayload = [
            'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
            'payment_method' => 'cash',
            'idempotency_key' => $onlineKey,
        ];
        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$vendor->id.'/sales', $cashPayload)
            ->assertStatus(409);

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$vendor->id.'/payments/terminal/sessions', [
                'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                'idempotency_key' => $onlineKey,
            ])
            ->assertStatus(409);

        $terminalKey = (string) Str::uuid();
        $vendor->terminalPaymentSessions()->create([
            'idempotency_key' => $terminalKey,
            'items' => [[
                'product_id' => $account['product_id'],
                'label' => 'Pommes simultanées',
                'quantity' => 1,
                'unit_price' => 3,
                'cost_price' => 1,
                'line_total' => 3,
            ]],
            'subtotal' => 3,
            'discount_total' => 0,
            'total' => 3,
            'currency' => 'eur',
            'status' => 'creating',
        ]);

        $this->postJson('/api/marketplace/vendors/'.$vendor->id.'/checkout', [
            'customer_name' => 'Client en ligne',
            'customer_email' => 'client@example.test',
            'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
            'idempotency_key' => $terminalKey,
        ])->assertStatus(409);

        $cashKey = (string) Str::uuid();
        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$vendor->id.'/sales', [
                'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                'payment_method' => 'cash',
                'idempotency_key' => $cashKey,
            ])->assertCreated();

        $this->postJson('/api/marketplace/vendors/'.$vendor->id.'/checkout', [
            'customer_name' => 'Client en ligne',
            'customer_email' => 'client@example.test',
            'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
            'idempotency_key' => $cashKey,
        ])->assertStatus(409);

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('online_orders', 1);
        $this->assertDatabaseCount('terminal_payment_sessions', 1);
        $this->assertDatabaseHas('stock_items', [
            'product_id' => $account['product_id'],
            'location_type' => 'vendor',
            'location_id' => $vendor->id,
            'quantity' => 4,
        ]);
    }

    private function createPendingCheckoutOrder(
        Vendor $vendor,
        int $productId,
        string $checkoutSessionId,
        string $paymentIntentId,
        ?string $idempotencyKey = null,
    ): OnlineOrder {
        $order = $vendor->onlineOrders()->create([
            'public_reference' => (string) Str::uuid(),
            'idempotency_key' => $idempotencyKey ?? (string) Str::uuid(),
            'stripe_checkout_session_id' => $checkoutSessionId,
            'stripe_payment_intent_id' => $paymentIntentId,
            'customer_name' => 'Client Checkout',
            'customer_email' => 'checkout@example.test',
            'subtotal' => 3,
            'platform_fee' => 0,
            'total' => 3,
            'currency' => 'eur',
            'status' => 'pending',
            'expires_at' => now()->addMinutes(45),
        ]);

        $order->items()->create([
            'product_id' => $productId,
            'label' => 'Pommes simultanées',
            'unit' => 'kg',
            'quantity' => 1,
            'unit_price' => 3,
            'cost_price' => 1,
            'line_total' => 3,
        ]);

        return $order;
    }

    public function test_cash_and_terminal_flows_reject_cross_flow_idempotency_key_reuse(): void
    {
        $account = $this->createSeller('cross-flow-idempotency@example.test', 3);
        $vendor = Vendor::query()->findOrFail($account['vendor_id']);
        $vendor->update([
            'stripe_account_id' => 'acct_market_cross_flow_test',
            'stripe_terminal_reader_id' => 'tmr_market_cross_flow_test',
            'stripe_charges_enabled' => true,
        ]);
        config(['services.stripe.secret' => 'sk_test_market_cross_flow']);

        $terminalKey = (string) Str::uuid();
        $vendor->terminalPaymentSessions()->create([
            'idempotency_key' => $terminalKey,
            'items' => [[
                'product_id' => $account['product_id'],
                'label' => 'Pommes simultanées',
                'quantity' => 1,
                'unit_price' => 3,
                'cost_price' => 1,
                'line_total' => 3,
            ]],
            'subtotal' => 3,
            'discount_total' => 0,
            'total' => 3,
            'currency' => 'eur',
            'status' => 'creating',
        ]);

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$vendor->id.'/sales', [
                'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                'payment_method' => 'cash',
                'idempotency_key' => $terminalKey,
            ])
            ->assertStatus(409);

        $cashKey = (string) Str::uuid();
        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$vendor->id.'/sales', [
                'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                'payment_method' => 'cash',
                'idempotency_key' => $cashKey,
            ])
            ->assertCreated();

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$vendor->id.'/payments/terminal/sessions', [
                'items' => [['product_id' => $account['product_id'], 'quantity' => 1]],
                'discount_total' => 0,
                'idempotency_key' => $cashKey,
            ])
            ->assertStatus(409);

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('terminal_payment_sessions', 1);
        $this->assertDatabaseHas('stock_items', [
            'product_id' => $account['product_id'],
            'location_type' => 'vendor',
            'location_id' => $vendor->id,
            'quantity' => 2,
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $actions
     * @return array<int, array{type:string, status:int, body:array<string, mixed>}>
     */
    private function dispatchActionsConcurrently(array $actions): array
    {
        $workers = [];

        foreach ($actions as $action) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                $this->fail('Impossible de créer le canal de synchronisation des processus.');
            }

            [$parentSocket, $childSocket] = $pair;
            $pid = pcntl_fork();

            if ($pid === -1) {
                fclose($parentSocket);
                fclose($childSocket);
                $this->fail('Impossible de démarrer un processus de test concurrent.');
            }

            if ($pid === 0) {
                fclose($parentSocket);

                try {
                    // Forked workers must use independent PDO connections and boot
                    // the Laravel application before the common start signal.
                    DB::disconnect();
                    $apiRoot = dirname(__DIR__, 2);
                    $app = require $apiRoot.'/bootstrap/app.php';
                    $kernel = $app->make(Kernel::class);
                    $kernel->bootstrap();

                    fwrite($childSocket, 'R');
                    fflush($childSocket);
                    if (fread($childSocket, 1) !== '1') {
                        throw new \RuntimeException('Le signal de départ concurrent est absent.');
                    }

                    if ($action['type'] === 'stripe_terminal') {
                        config(['services.stripe.secret' => 'sk_test_market_concurrency']);

                        $paymentIntentId = $action['payment_intent_id'];
                        $vendorId = (int) $action['vendor_id'];
                        $sessionId = (int) $action['session_id'];
                        $readerId = $action['reader_id'];
                        $intentMetadata = [
                            'market_connect_vendor_id' => (string) $vendorId,
                            'market_connect_terminal_session_id' => (string) $sessionId,
                            'market_connect_market_id' => '',
                        ];

                        Http::fake(function ($request) use (
                            $paymentIntentId, $readerId, $intentMetadata
                        ) {
                            $url = $request->url();
                            if (str_contains($url, '/payment_intents/'.$paymentIntentId.'/capture')) {
                                return Http::response([
                                    'id' => $paymentIntentId,
                                    'status' => 'succeeded',
                                    'amount' => 300,
                                    'amount_received' => 300,
                                    'amount_capturable' => 0,
                                    'currency' => 'eur',
                                    'metadata' => $intentMetadata,
                                ], 200);
                            }

                            if (str_contains($url, '/payment_intents/'.$paymentIntentId.'/cancel')) {
                                return Http::response([
                                    'id' => $paymentIntentId,
                                    'status' => 'canceled',
                                    'amount' => 300,
                                    'amount_received' => 0,
                                    'currency' => 'eur',
                                    'metadata' => $intentMetadata,
                                ], 200);
                            }

                            if (str_contains($url, '/payment_intents/'.$paymentIntentId)) {
                                return Http::response([
                                    'id' => $paymentIntentId,
                                    'status' => 'requires_capture',
                                    'amount' => 300,
                                    'amount_capturable' => 300,
                                    'amount_received' => 0,
                                    'currency' => 'eur',
                                    'metadata' => $intentMetadata,
                                ], 200);
                            }

                            if (str_contains($url, '/terminal/readers/'.$readerId)) {
                                return Http::response([
                                    'id' => $readerId,
                                    'status' => 'online',
                                    'action' => ['status' => 'succeeded'],
                                ], 200);
                            }

                            return Http::response(['error' => ['message' => 'Unexpected Stripe request']], 500);
                        });

                        $session = TerminalPaymentSession::query()->findOrFail($sessionId);
                        $body = $app->make(TerminalPaymentService::class)->synchronize($session);
                        $result = ['type' => 'stripe_terminal', 'status' => 200, 'body' => $body];
                    } elseif ($action['type'] === 'stripe_checkout') {
                        config(['services.stripe.secret' => 'sk_test_market_concurrency']);
                        $refundLogPath = $action['refund_log_path'] ?? null;
                        Http::fake(function ($request) use ($refundLogPath) {
                            if (str_contains($request->url(), '/v1/refunds')) {
                                if ($request->method() === 'GET') {
                                    return Http::response(['data' => [], 'has_more' => false], 200);
                                }

                                if (is_string($refundLogPath) && $refundLogPath !== '') {
                                    file_put_contents(
                                        $refundLogPath,
                                        (string) ($request->header('Idempotency-Key')[0] ?? '')."\n",
                                        FILE_APPEND | LOCK_EX,
                                    );
                                }

                                return Http::response([
                                    'id' => 're_market_concurrent_checkout_refund',
                                    'status' => 'succeeded',
                                    'payment_intent' => 'pi_market_concurrent_checkout_refund',
                                    'amount' => 300,
                                    'currency' => 'eur',
                                ], 200);
                            }

                            return Http::response(['error' => ['message' => 'Unexpected Stripe request']], 500);
                        });

                        $checkoutObject = [
                            'id' => $action['checkout_session_id'],
                            'object' => 'checkout.session',
                            'payment_status' => 'paid',
                            'currency' => 'eur',
                            'amount_total' => 300,
                            'payment_intent' => $action['payment_intent_id'],
                            'metadata' => [
                                'market_order_id' => (string) $action['order_id'],
                                'vendor_id' => (string) $action['vendor_id'],
                            ],
                        ];

                        $app->make(OnlineCheckoutService::class)->handleCheckoutEvent(
                            'checkout.session.completed',
                            $checkoutObject,
                        );
                        $order = OnlineOrder::query()->findOrFail($action['order_id']);
                        $result = [
                            'type' => 'stripe_checkout',
                            'status' => 200,
                            'body' => ['status' => $order->status, 'sale_id' => $order->sale_id],
                        ];
                    } else {
                        $request = Request::create($action['path'], 'POST', [], [], [], [
                            'HTTP_ACCEPT' => 'application/json',
                            'CONTENT_TYPE' => 'application/json',
                            'HTTP_AUTHORIZATION' => 'Bearer '.$action['token'],
                            'HTTP_HOST' => 'localhost',
                        ], json_encode($action['payload'], JSON_THROW_ON_ERROR));
                        $response = $kernel->handle($request);
                        $kernel->terminate($request, $response);

                        $result = [
                            'type' => 'cash',
                            'status' => $response->getStatusCode(),
                            'body' => json_decode((string) $response->getContent(), true) ?: [],
                        ];
                    }

                    fwrite($childSocket, json_encode($result, JSON_THROW_ON_ERROR)."\n");
                    fflush($childSocket);
                    fclose($childSocket);
                    exit(0);
                } catch (Throwable $exception) {
                    fwrite($childSocket, json_encode([
                        'type' => $action['type'],
                        'status' => 0,
                        'body' => ['error' => $exception->getMessage()],
                    ], JSON_THROW_ON_ERROR)."\n");
                    fflush($childSocket);
                    fclose($childSocket);
                    exit(1);
                }
            }

            fclose($childSocket);
            $workers[] = ['pid' => $pid, 'socket' => $parentSocket];
        }

        // Wait until every process has booted Laravel, then release all workers.
        foreach ($workers as $worker) {
            stream_set_timeout($worker['socket'], 30);
            $ready = fread($worker['socket'], 1);
            if ($ready !== 'R') {
                $this->fail('Un processus concurrent n’a pas terminé son initialisation.');
            }
        }

        foreach ($workers as $worker) {
            fwrite($worker['socket'], '1');
            fflush($worker['socket']);
        }

        $responses = [];
        $workerErrors = [];

        // Always reap every child, even when one request fails. An early PHPUnit
        // assertion would leave the remaining workers writing into the database
        // while DatabaseMigrations starts cleaning up the next test.
        foreach ($workers as $worker) {
            stream_set_timeout($worker['socket'], 60);
            $line = fgets($worker['socket']);
            fclose($worker['socket']);
            pcntl_waitpid($worker['pid'], $status);

            if (! is_string($line) || $line === '') {
                $workerErrors[] = 'Un processus concurrent n’a pas retourné de réponse.';
                continue;
            }

            $response = json_decode($line, true);
            if (! is_array($response)) {
                $workerErrors[] = 'Un processus concurrent a retourné une réponse JSON invalide.';
                continue;
            }

            $exitCode = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            if ($exitCode !== 0) {
                $workerErrors[] = (string) ($response['body']['error'] ?? 'Un processus concurrent a échoué.');
            }

            $responses[] = $response;
        }

        $this->assertSame([], $workerErrors, implode("\n", $workerErrors));

        return $responses;
    }

    private function createSeller(string $email, int $initialStock): array
    {
        $registration = $this->postJson('/api/auth/register', [
            'name' => 'Vendeur Concurrent',
            'email' => $email,
            'password' => 'market-connect-strong-password',
            'password_confirmation' => 'market-connect-strong-password',
            'business_name' => 'Stand Concurrent',
            'city' => 'Lille',
        ])->assertCreated();

        $vendorId = (int) $registration->json('vendors.0.id');
        $product = $this->withToken($registration->json('token'))
            ->postJson('/api/vendor/'.$vendorId.'/products', [
                'name' => 'Pommes simultanées',
                'price' => 3,
                'cost_price' => 1,
                'unit' => 'kg',
                'initial_stock' => $initialStock,
            ])
            ->assertCreated()
            ->json('data');

        return [
            'token' => $registration->json('token'),
            'vendor_id' => $vendorId,
            'product_id' => (int) $product['id'],
        ];
    }

    private function requirePostgresProcessSupport(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Ce test de concurrence nécessite PostgreSQL, pcntl et les sockets Unix.');
        }
    }

    /**
     * Execute independent HTTP requests in separate PHP processes and release
     * them together so PostgreSQL exercises real row-lock contention.
     *
     * @param array<int, array<string, mixed>> $payloads
     * @return array<int, array{status:int, body:array<string, mixed>}>
     */
    private function dispatchConcurrently(string $token, string $path, array $payloads): array
    {
        return $this->dispatchActionsConcurrently(array_map(
            fn (array $payload): array => [
                'type' => 'cash',
                'token' => $token,
                'path' => $path,
                'payload' => $payload,
            ],
            $payloads,
        ));
    }


}
