<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VendorWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function registerVendor(): array
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Camille Marchand',
            'email' => 'camille@example.test',
            'password' => 'market-connect-strong-password',
            'password_confirmation' => 'market-connect-strong-password',
            'business_name' => 'Les Jardins du Marché',
            'city' => 'Lille',
        ]);

        $response->assertCreated();

        return [
            'token' => $response->json('token'),
            'vendor_id' => $response->json('vendors.0.id'),
            'user_id' => $response->json('user.id'),
        ];
    }

    public function test_registration_creates_a_seller_and_an_api_token(): void
    {
        $account = $this->registerVendor();

        $this->assertDatabaseHas('users', ['id' => $account['user_id'], 'email' => 'camille@example.test']);
        $this->assertDatabaseHas('vendors', ['id' => $account['vendor_id'], 'owner_user_id' => $account['user_id']]);

        $this->withToken($account['token'])
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $account['user_id']);
    }

    public function test_registration_and_login_normalize_email_case_and_whitespace(): void
    {
        $payload = [
            'name' => 'Camille Marchand',
            'email' => '  CAMILLE@Example.Test  ',
            'password' => 'market-connect-strong-password',
            'password_confirmation' => 'market-connect-strong-password',
            'business_name' => 'Les Jardins du Marché',
        ];

        $this->postJson('/api/auth/register', $payload)
            ->assertCreated()
            ->assertJsonPath('user.email', 'camille@example.test');

        $this->assertDatabaseHas('users', ['email' => 'camille@example.test']);

        $this->postJson('/api/auth/register', array_merge($payload, [
            'email' => 'camille@example.test',
            'business_name' => 'Deuxième stand',
        ]))->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/api/auth/login', [
            'email' => ' CAMILLE@EXAMPLE.TEST ',
            'password' => 'market-connect-strong-password',
        ])->assertOk()->assertJsonPath('user.email', 'camille@example.test');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_expense_creation_requires_an_idempotency_key(): void
    {
        $account = $this->registerVendor();

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$account['vendor_id'].'/expenses', [
                'category' => 'Transport',
                'label' => 'Carburant',
                'amount' => 12.50,
                'spent_on' => now()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_vendor_endpoints_require_authentication_and_enforce_ownership(): void
    {
        $account = $this->registerVendor();
        $otherVendor = User::create([
            'name' => 'Autre vendeur',
            'email' => 'other@example.test',
            'password' => 'another-strong-password',
        ])->vendors()->create([
            'business_name' => 'Autre stand',
            'slug' => 'autre-stand',
            'status' => 'pending',
        ]);

        $this->getJson('/api/vendor/'.$account['vendor_id'].'/products')->assertUnauthorized();

        $this->withToken($account['token'])
            ->getJson('/api/vendor/'.$otherVendor->id.'/products')
            ->assertNotFound();
    }

    public function test_vendor_can_manage_products_stock_sales_losses_and_profitability(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];

        $productResponse = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Tomates anciennes',
            'sku' => 'TOM-001',
            'category' => 'Fruits et légumes',
            'price' => 4.50,
            'cost_price' => 1.20,
            'unit' => 'kg',
            'initial_stock' => 10,
            'alert_threshold' => 2,
        ]);

        $productResponse->assertCreated()->assertJsonPath('data.stock_quantity', 10);
        $productId = $productResponse->json('data.id');

        $this->withHeaders($headers)->getJson('/api/vendor/'.$account['vendor_id'].'/products?search=TOMATES')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->withHeaders($headers)->patchJson('/api/vendor/'.$account['vendor_id'].'/products/'.$productId, [
            'price' => 4.75,
        ])->assertOk()->assertJsonPath('data.price', 4.75);

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/sales', [
            'items' => [['product_id' => $productId, 'quantity' => 2]],
            'payment_method' => 'cash',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.total', '9.50');

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/losses', [
            'product_id' => $productId,
            'loss_type' => 'spoiled',
            'quantity' => 1,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.unit_cost', '1.20');

        $this->withHeaders($headers)->patchJson('/api/vendor/'.$account['vendor_id'].'/products/'.$productId, [
            'cost_price' => 3.00,
        ])->assertOk();

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/expenses', [
            'category' => 'Emplacement',
            'label' => 'Droit de place',
            'amount' => 5,
            'spent_on' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $this->withHeaders($headers)->getJson('/api/vendor/'.$account['vendor_id'].'/stock')
            ->assertOk()->assertJsonPath('data.0.quantity', 7);

        $this->withHeaders($headers)->getJson('/api/vendor/'.$account['vendor_id'].'/dashboard')
            ->assertOk()
            ->assertJsonPath('revenue', 9.5)
            ->assertJsonPath('cost_of_goods', 2.4)
            ->assertJsonPath('losses_cost', 1.2)
            ->assertJsonPath('expenses', 5)
            ->assertJsonPath('estimated_result', 0.9);
    }


    public function test_offline_sale_keeps_the_checkout_price_and_original_timestamp_when_synchronized(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Poires',
            'price' => 4.50,
            'cost_price' => 1.20,
            'unit' => 'kg',
            'initial_stock' => 5,
        ])->assertCreated()->json('data');

        $soldAt = '2026-12-08T09:30:00.000Z';
        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/sales', [
            'items' => [[
                'product_id' => $product['id'],
                'quantity' => 2,
                'unit_price' => 4.25,
                'cost_price' => 1.10,
            ]],
            'payment_method' => 'cash',
            'sold_at' => $soldAt,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('data.items.0.unit_price', '4.25')
            ->assertJsonPath('data.items.0.cost_price', '1.10')
            ->assertJsonPath('data.total', '8.50');

        $this->assertDatabaseHas('sales', [
            'vendor_id' => $account['vendor_id'],
            'sold_at' => '2026-12-08 09:30:00',
        ]);
    }

    public function test_stock_movement_idempotency_prevents_duplicate_offline_receipts(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Carottes',
            'price' => 2.50,
            'cost_price' => 0.80,
            'unit' => 'kg',
            'initial_stock' => 4,
        ])->assertCreated()->json('data');

        $payload = [
            'product_id' => $product['id'],
            'movement_type' => 'receipt',
            'quantity' => 3,
            'reason' => 'Réapprovisionnement saisi hors connexion',
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', $payload)->assertCreated();
        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', $payload)->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseHas('stock_items', ['product_id' => $product['id'], 'quantity' => 7]);
    }


    public function test_offline_expense_sync_is_idempotent(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $key = (string) Str::uuid();
        $payload = [
            'category' => 'Transport',
            'label' => 'Carburant du marché',
            'amount' => 18.40,
            'spent_on' => '2026-12-08',
            'idempotency_key' => $key,
        ];

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/expenses', $payload)
            ->assertCreated()->assertJsonPath('data.amount', '18.40');
        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/expenses', $payload)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/expenses', array_merge($payload, ['amount' => 19.40]))
            ->assertStatus(409);

        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_offline_loss_keeps_the_original_occurrence_time_and_does_not_repeat_stock_deduction(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Salades',
            'price' => 2.00,
            'cost_price' => 0.60,
            'unit' => 'piece',
            'initial_stock' => 6,
        ])->assertCreated()->json('data');
        $key = (string) Str::uuid();
        $payload = [
            'product_id' => $product['id'],
            'loss_type' => 'unsold',
            'quantity' => 2,
            'unit_cost' => 0.60,
            'notes' => 'Invendus en fin de marché',
            'occurred_at' => '2026-12-08T14:15:00.000Z',
            'idempotency_key' => $key,
        ];

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/losses', $payload)->assertCreated();
        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/losses', $payload)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/losses', array_merge($payload, ['quantity' => 3]))
            ->assertStatus(409);

        $this->assertDatabaseCount('losses', 1);
        $this->assertDatabaseHas('stock_items', ['product_id' => $product['id'], 'quantity' => 4]);
        $this->assertDatabaseHas('losses', [
            'idempotency_key' => $key,
            'occurred_at' => '2026-12-08 14:15:00',
        ]);
    }

    public function test_multi_item_sale_uses_each_item_price_and_updates_all_stock_items(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $first = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Pommes',
            'price' => 3.00,
            'cost_price' => 1.00,
            'unit' => 'kg',
            'initial_stock' => 5,
        ])->assertCreated()->json('data');
        $second = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Poires',
            'price' => 4.00,
            'cost_price' => 1.50,
            'unit' => 'kg',
            'initial_stock' => 3,
        ])->assertCreated()->json('data');

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/sales', [
            'items' => [
                ['product_id' => $first['id'], 'quantity' => 2, 'unit_price' => 2.80, 'cost_price' => 0.90],
                ['product_id' => $second['id'], 'quantity' => 1, 'unit_price' => 3.80, 'cost_price' => 1.40],
            ],
            'discount_total' => 0.60,
            'payment_method' => 'cash',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('data.subtotal', '9.40')
            ->assertJsonPath('data.total', '8.80')
            ->assertJsonCount(2, 'data.items');

        $this->assertDatabaseHas('stock_items', ['product_id' => $first['id'], 'quantity' => 3]);
        $this->assertDatabaseHas('stock_items', ['product_id' => $second['id'], 'quantity' => 2]);
    }


    public function test_stripe_status_explains_when_server_credentials_are_missing(): void
    {
        $account = $this->registerVendor();
        config(['services.stripe.secret' => null]);

        $this->withToken($account['token'])
            ->getJson('/api/vendor/'.$account['vendor_id'].'/payments/stripe/status')
            ->assertOk()
            ->assertJsonPath('configured', false)
            ->assertJsonPath('account', null);
    }

    public function test_vendor_can_start_stripe_express_onboarding(): void
    {
        $account = $this->registerVendor();
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.frontend_url' => 'http://localhost:5173',
        ]);

        Http::fake([
            'https://api.stripe.com/v1/accounts' => Http::response([
                'id' => 'acct_market_test_123',
                'object' => 'account',
            ], 200),
            'https://api.stripe.com/v1/account_links' => Http::response([
                'url' => 'https://connect.stripe.test/onboarding/session',
            ], 200),
        ]);

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$account['vendor_id'].'/payments/stripe/onboarding')
            ->assertOk()
            ->assertJsonPath('url', 'https://connect.stripe.test/onboarding/session');

        $this->assertDatabaseHas('vendors', [
            'id' => $account['vendor_id'],
            'stripe_account_id' => 'acct_market_test_123',
        ]);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.stripe.com/v1/accounts'
                && str_contains($request->body(), 'type=express')
                && str_contains($request->body(), 'country=FR')
                && str_contains($request->body(), 'capabilities%5Bcard_payments%5D%5Brequested%5D=true');
        });

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.stripe.com/v1/account_links'
                && str_contains($request->body(), 'type=account_onboarding')
                && str_contains($request->body(), 'acct_market_test_123');
        });
    }

    public function test_terminal_payment_starts_on_connected_reader_without_creating_a_paid_sale_early(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        config(['services.stripe.secret' => 'sk_test_market_connect']);

        $vendor = \App\Models\Vendor::query()->findOrFail($account['vendor_id']);
        $vendor->update([
            'stripe_account_id' => 'acct_market_terminal_test',
            'stripe_terminal_reader_id' => 'tmr_market_terminal_test',
            'stripe_charges_enabled' => true,
        ]);

        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Fraises',
            'price' => 4.00,
            'cost_price' => 1.50,
            'unit' => 'barquette',
            'initial_stock' => 5,
        ])->assertCreated()->json('data');

        Http::fake([
            'https://api.stripe.com/v1/payment_intents' => Http::response([
                'id' => 'pi_market_terminal_test',
                'status' => 'requires_payment_method',
            ], 200),
            'https://api.stripe.com/v1/payment_intents/pi_market_terminal_test' => Http::response([
                'id' => 'pi_market_terminal_test',
                'status' => 'requires_payment_method',
            ], 200),
            'https://api.stripe.com/v1/terminal/readers/tmr_market_terminal_test' => Http::response([
                'id' => 'tmr_market_terminal_test',
                'status' => 'online',
                'action' => ['status' => 'in_progress'],
            ], 200),
            'https://api.stripe.com/v1/terminal/readers/tmr_market_terminal_test/process_payment_intent' => Http::response([
                'id' => 'tmr_market_terminal_test',
                'action' => [
                    'type' => 'process_payment_intent',
                    'status' => 'in_progress',
                    'process_payment_intent' => ['payment_intent' => 'pi_market_terminal_test'],
                ],
            ], 200),
        ]);

        $key = (string) Str::uuid();
        $payload = [
            'items' => [['product_id' => $product['id'], 'quantity' => 2]],
            'discount_total' => 0,
            'idempotency_key' => $key,
        ];

        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/payments/terminal/sessions', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.total', 8);

        // Reusing the cashier key returns the existing reader session without a second charge.
        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/payments/terminal/sessions', $payload)
            ->assertOk()
            ->assertJsonPath('data.id', 1);
        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/payments/terminal/sessions', array_merge($payload, [
                'items' => [['product_id' => $product['id'], 'quantity' => 3]],
            ]))->assertStatus(409);

        Http::assertSentCount(4);
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.stripe.com/v1/payment_intents'
                && $request->hasHeader('Stripe-Account', 'acct_market_terminal_test')
                && str_contains($request->body(), 'amount=800')
                && str_contains($request->body(), 'capture_method=manual')
                && str_contains($request->body(), 'card_present');
        });

        $this->assertDatabaseCount('terminal_payment_sessions', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('stock_items', ['product_id' => $product['id'], 'quantity' => 5]);
    }

    public function test_terminal_payment_rejects_a_payment_intent_with_a_different_amount_before_capture(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        config(['services.stripe.secret' => 'sk_test_market_connect']);

        $vendor = \App\Models\Vendor::query()->findOrFail($account['vendor_id']);
        $vendor->update([
            'stripe_account_id' => 'acct_market_terminal_test',
            'stripe_terminal_reader_id' => 'tmr_market_terminal_test',
            'stripe_charges_enabled' => true,
        ]);

        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Poires',
            'price' => 4,
            'cost_price' => 1,
            'unit' => 'kg',
            'initial_stock' => 2,
        ])->assertCreated()->json('data');

        $session = $vendor->terminalPaymentSessions()->create([
            'idempotency_key' => (string) Str::uuid(),
            'stripe_payment_intent_id' => 'pi_market_terminal_mismatch',
            'items' => [[
                'product_id' => $product['id'],
                'label' => 'Poires',
                'quantity' => 1,
                'unit_price' => 4,
                'cost_price' => 1,
                'line_total' => 4,
            ]],
            'subtotal' => 4,
            'discount_total' => 0,
            'total' => 4,
            'currency' => 'eur',
            'status' => 'in_progress',
        ]);

        $metadata = [
            'market_connect_vendor_id' => (string) $vendor->id,
            'market_connect_terminal_session_id' => (string) $session->id,
            'market_connect_market_id' => '',
        ];
        Http::fake([
            'https://api.stripe.com/v1/payment_intents/pi_market_terminal_mismatch' => Http::response([
                'id' => 'pi_market_terminal_mismatch',
                'status' => 'requires_capture',
                'amount' => 399,
                'amount_capturable' => 399,
                'currency' => 'eur',
                'metadata' => $metadata,
            ], 200),
            'https://api.stripe.com/v1/terminal/readers/tmr_market_terminal_test' => Http::response([
                'id' => 'tmr_market_terminal_test',
                'action' => ['status' => 'succeeded'],
            ], 200),
        ]);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/payments/terminal/sessions/'.$session->id)
            ->assertServerError();

        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/capture'));
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('stock_items', ['product_id' => $product['id'], 'quantity' => 2]);
    }

    public function test_terminal_stock_conflict_does_not_claim_a_pending_refund_is_already_refunded(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        config([
            'services.stripe.secret' => 'sk_test_market_connect',
            'services.stripe.webhook_secret' => 'whsec_market_terminal',
        ]);

        $vendor = \App\Models\Vendor::query()->findOrFail($account['vendor_id']);
        $vendor->update([
            'stripe_account_id' => 'acct_market_terminal_test',
            'stripe_terminal_reader_id' => 'tmr_market_terminal_test',
            'stripe_charges_enabled' => true,
        ]);

        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Fraises',
            'price' => 4,
            'cost_price' => 1.5,
            'unit' => 'barquette',
            'initial_stock' => 0,
        ])->assertCreated()->json('data');

        $session = $vendor->terminalPaymentSessions()->create([
            'idempotency_key' => (string) Str::uuid(),
            'stripe_payment_intent_id' => 'pi_market_terminal_stock_conflict',
            'items' => [[
                'product_id' => $product['id'],
                'label' => 'Fraises',
                'quantity' => 1,
                'unit_price' => 4,
                'cost_price' => 1.5,
                'line_total' => 4,
            ]],
            'subtotal' => 4,
            'discount_total' => 0,
            'total' => 4,
            'currency' => 'eur',
            'status' => 'in_progress',
        ]);

        $metadata = [
            'market_connect_vendor_id' => (string) $vendor->id,
            'market_connect_terminal_session_id' => (string) $session->id,
            'market_connect_market_id' => '',
        ];
        Http::fake([
            'https://api.stripe.com/v1/payment_intents/pi_market_terminal_stock_conflict' => Http::response([
                'id' => 'pi_market_terminal_stock_conflict',
                'status' => 'succeeded',
                'amount' => 400,
                'amount_received' => 400,
                'currency' => 'eur',
                'metadata' => $metadata,
            ], 200),
            'https://api.stripe.com/v1/terminal/readers/tmr_market_terminal_test' => Http::response([
                'id' => 'tmr_market_terminal_test',
                'action' => ['status' => 'succeeded'],
            ], 200),
            'https://api.stripe.com/v1/refunds' => Http::response([
                'id' => 're_market_terminal_pending',
                'status' => 'pending',
                'payment_intent' => 'pi_market_terminal_stock_conflict',
            ], 200),
        ]);

        $path = '/api/vendor/'.$account['vendor_id'].'/payments/terminal/sessions/'.$session->id;
        $this->withHeaders($headers)
            ->getJson($path)
            ->assertOk()
            ->assertJsonPath('data.status', 'refund_pending');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('terminal_payment_sessions', [
            'id' => $session->id,
            'status' => 'refund_pending',
        ]);

        $event = [
            'id' => 'evt_market_terminal_refund_succeeded',
            'object' => 'event',
            'type' => 'refund.updated',
            'account' => 'acct_market_terminal_test',
            'data' => ['object' => [
                'id' => 're_market_terminal_pending',
                'object' => 'refund',
                'status' => 'succeeded',
                'payment_intent' => 'pi_market_terminal_stock_conflict',
                'metadata' => [
                    'market_connect_terminal_session_id' => (string) $session->id,
                    'market_connect_vendor_id' => (string) $vendor->id,
                ],
            ]],
        ];
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_market_terminal');

        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload)->assertOk()->assertJsonPath('received', true);

        $this->assertDatabaseHas('terminal_payment_sessions', [
            'id' => $session->id,
            'status' => 'refunded',
        ]);
        $this->assertDatabaseHas('stock_items', ['product_id' => $product['id'], 'quantity' => 0]);
        Http::assertSent(fn ($request): bool =>
            $request->url() === 'https://api.stripe.com/v1/refunds'
            && str_contains($request->body(), 'metadata%5Bmarket_connect_terminal_session_id%5D='.$session->id)
        );
    }

    public function test_terminal_payment_requires_a_stripe_connected_reader(): void
    {
        $account = $this->registerVendor();
        config(['services.stripe.secret' => 'sk_test_market_connect']);

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$account['vendor_id'].'/payments/terminal/sessions', [
                'items' => [['product_id' => 1, 'quantity' => 1]],
                'discount_total' => 0,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['terminal']);
    }

    public function test_sale_idempotency_prevents_duplicate_stock_decrements(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Pommes',
            'price' => 3,
            'cost_price' => 1,
            'unit' => 'kg',
            'initial_stock' => 5,
        ])->assertCreated()->json('data');

        $key = (string) Str::uuid();
        $payload = [
            'items' => [['product_id' => $product['id'], 'quantity' => 1]],
            'payment_method' => 'cash',
            'idempotency_key' => $key,
        ];

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/sales', $payload)->assertCreated();
        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/sales', $payload)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/sales', array_merge($payload, [
            'items' => [['product_id' => $product['id'], 'quantity' => 2]],
        ]))->assertStatus(409);

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('stock_items', ['product_id' => $product['id'], 'quantity' => 4]);
    }

    public function test_sale_rejects_quantities_below_the_stock_precision(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
            'name' => 'Pommes de précision',
            'price' => 3,
            'cost_price' => 1,
            'unit' => 'kg',
            'initial_stock' => 5,
        ])->assertCreated()->json('data');

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/sales', [
            'items' => [['product_id' => $product['id'], 'quantity' => 0.0004]],
            'payment_method' => 'cash',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('stock_items', ['product_id' => $product['id'], 'quantity' => 5]);
    }

}