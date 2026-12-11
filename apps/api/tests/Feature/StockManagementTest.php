<?php

namespace Tests\Feature;

use App\Models\Market;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockManagementTest extends TestCase
{
    use RefreshDatabase;

    private function registerVendor(): array
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Camille Marchand',
            'email' => 'stock-'.Str::lower(Str::random(8)).'@example.test',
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

    private function createMarket(array $account, string $slug = 'marche-stock-test'): Market
    {
        $market = Market::query()->create([
            'organizer_user_id' => $account['user_id'],
            'name' => 'Marché de test',
            'slug' => $slug,
            'city' => 'Lille',
            'address' => 'Place de test, Lille',
            'status' => 'published',
        ]);

        Vendor::query()->findOrFail($account['vendor_id'])
            ->markets()
            ->attach($market->id, ['status' => 'active']);

        return $market;
    }

    private function createProduct(array $account, float $quantity = 5, float $threshold = 2): array
    {
        return $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$account['vendor_id'].'/products', [
                'name' => 'Pommes de test',
                'sku' => 'POM-'.Str::upper(Str::random(6)),
                'price' => 3.50,
                'cost_price' => 1.20,
                'unit' => 'kg',
                'initial_stock' => $quantity,
                'alert_threshold' => $threshold,
            ])
            ->assertCreated()
            ->json('data');
    }

    public function test_standard_sales_endpoint_rejects_card_without_a_confirmed_terminal_payment(): void
    {
        $account = $this->registerVendor();
        $product = $this->createProduct($account, 5, 1);

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$account['vendor_id'].'/sales', [
                'items' => [['product_id' => $product['id'], 'quantity' => 1]],
                'payment_method' => 'card',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('stock_items', [
            'product_id' => $product['id'],
            'quantity' => 5,
            'location_type' => 'vendor',
            'location_id' => $account['vendor_id'],
        ]);
    }

    public function test_stock_movement_requires_an_idempotency_key(): void
    {
        $account = $this->registerVendor();
        $product = $this->createProduct($account, 5, 1);

        $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', [
                'product_id' => $product['id'],
                'movement_type' => 'receipt',
                'quantity' => 2,
                'reason' => 'Réception sans clé',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $this->assertDatabaseHas('stock_items', [
            'product_id' => $product['id'],
            'quantity' => 5,
            'location_type' => 'vendor',
            'location_id' => $account['vendor_id'],
        ]);
        // The only movement is the initial stock created with the product.
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_supplier_receipts_and_stock_alerts_are_tracked(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->createProduct($account, 5, 2);

        $supplier = $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/suppliers', [
                'name' => 'Les Vergers du Nord',
                'contact_name' => 'Julie Fournier',
                'email' => 'commandes@vergers.example.test',
                'phone' => '0320000000',
            ])
            ->assertCreated()
            ->json('data');

        $receipt = [
            'product_id' => $product['id'],
            'movement_type' => 'receipt',
            'quantity' => 3,
            'supplier_id' => $supplier['id'],
            'reason' => 'Livraison du matin',
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', $receipt)
            ->assertCreated()
            ->assertJsonPath('stock_quantity', 8)
            ->assertJsonPath('data.supplier.id', $supplier['id']);

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', [
            'product_id' => $product['id'],
            'movement_type' => 'issue',
            'quantity' => 7,
            'reason' => 'Sortie pour vente',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('stock_quantity', 1);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock/alerts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.quantity', 1)
            ->assertJsonPath('data.0.suggested_reorder_quantity', 3);

        $movementResponse = $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock/movements')
            ->assertOk();
        $this->assertTrue(collect($movementResponse->json('data'))->contains(
            fn (array $movement): bool => ($movement['supplier']['id'] ?? null) === $supplier['id']
        ));

        $this->assertDatabaseHas('stock_items', ['product_id' => $product['id'], 'quantity' => 1]);
    }

    public function test_idempotency_key_cannot_be_reused_for_a_different_stock_movement(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->createProduct($account, 5, 1);
        $key = (string) Str::uuid();

        $payload = [
            'product_id' => $product['id'],
            'movement_type' => 'receipt',
            'quantity' => 2,
            'reason' => 'Réception initiale',
            'idempotency_key' => $key,
        ];

        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', $payload)
            ->assertCreated()
            ->assertJsonPath('stock_quantity', 7);

        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', array_merge($payload, ['quantity' => 4]))
            ->assertStatus(409);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock')
            ->assertOk()
            ->assertJsonPath('data.0.quantity', 7);

        $this->assertDatabaseCount('stock_movements', 2); // Initial product stock plus the single accepted receipt.
    }

    public function test_market_receipts_create_a_separate_stock_location_with_the_central_threshold(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->createProduct($account, 5, 2);
        $market = $this->createMarket($account, 'marche-stock-reception');

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', [
            'product_id' => $product['id'],
            'market_id' => $market->id,
            'movement_type' => 'receipt',
            'quantity' => 2,
            'reason' => 'Réception au stand',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('stock_quantity', 2);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock?market_id='.$market->id)
            ->assertOk()
            ->assertJsonPath('data.0.quantity', 2)
            ->assertJsonPath('data.0.alert_threshold', 2)
            ->assertJsonPath('data.0.is_low', true);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock')
            ->assertOk()
            ->assertJsonPath('data.0.quantity', 5);
    }

    public function test_stock_can_be_transferred_between_central_depot_and_associated_markets_idempotently(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->createProduct($account, 10, 2);
        $market = $this->createMarket($account);

        $payload = [
            'product_id' => $product['id'],
            'quantity' => 4,
            'source_market_id' => null,
            'destination_market_id' => $market->id,
            'reason' => 'Préparation du stand',
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/transfers', $payload)
            ->assertCreated()
            ->assertJsonPath('data.quantity', '4.000');

        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/transfers', $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock')
            ->assertOk()
            ->assertJsonPath('data.0.quantity', 6);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock?market_id='.$market->id)
            ->assertOk()
            ->assertJsonPath('data.0.quantity', 4);

        $this->assertDatabaseCount('stock_transfers', 1);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'transfer_out', 'market_id' => null]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'transfer_in', 'market_id' => $market->id]);
    }

    public function test_inventory_counts_reconcile_stock_and_cannot_be_posted_twice(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->createProduct($account, 8, 2);

        $inventory = $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/inventories', [
                'market_id' => null,
                'notes' => 'Inventaire de fin de journée',
            ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.expected_quantity', '8.000')
            ->json('data');

        $this->withHeaders($headers)
            ->patchJson('/api/vendor/'.$account['vendor_id'].'/stock/inventories/'.$inventory['id'].'/counts', [
                'items' => [['product_id' => $product['id'], 'counted_quantity' => 6]],
            ])
            ->assertOk()
            ->assertJsonPath('data.items.0.difference', '-2.000');

        $path = '/api/vendor/'.$account['vendor_id'].'/stock/inventories/'.$inventory['id'].'/finalize';
        $this->withHeaders($headers)->postJson($path)
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('already_posted', false);

        $this->withHeaders($headers)->postJson($path)
            ->assertOk()
            ->assertJsonPath('already_posted', true);
        $this->withHeaders($headers)
            ->patchJson('/api/vendor/'.$account['vendor_id'].'/stock/inventories/'.$inventory['id'].'/counts', [
                'items' => [['product_id' => $product['id'], 'counted_quantity' => 5]],
            ])
            ->assertStatus(409);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock')
            ->assertOk()
            ->assertJsonPath('data.0.quantity', 6);

        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product['id'],
            'movement_type' => 'inventory',
            'quantity' => -2,
        ]);
    }

    public function test_sales_and_losses_decrement_the_selected_market_not_the_central_depot(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->createProduct($account, 6, 1);
        $market = $this->createMarket($account, 'marche-stock-ventes');

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/stock/transfers', [
            'product_id' => $product['id'],
            'quantity' => 4,
            'destination_market_id' => $market->id,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/sales', [
            'market_id' => $market->id,
            'items' => [['product_id' => $product['id'], 'quantity' => 2]],
            'payment_method' => 'cash',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.market_id', $market->id);

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/losses', [
            'market_id' => $market->id,
            'product_id' => $product['id'],
            'loss_type' => 'damaged',
            'quantity' => 1,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.market_id', $market->id);

        $this->withHeaders($headers)->getJson('/api/vendor/'.$account['vendor_id'].'/stock')
            ->assertOk()->assertJsonPath('data.0.quantity', 2);

        $this->withHeaders($headers)->getJson('/api/vendor/'.$account['vendor_id'].'/stock?market_id='.$market->id)
            ->assertOk()->assertJsonPath('data.0.quantity', 1);

        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'sale', 'market_id' => $market->id]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'loss', 'market_id' => $market->id]);
    }

    public function test_inventory_cannot_overwrite_stock_movements_recorded_after_counting_started(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->createProduct($account, 8, 2);

        $inventory = $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/inventories', ['notes' => 'Inventaire en cours'])
            ->assertCreated()
            ->json('data');

        $this->withHeaders($headers)
            ->patchJson('/api/vendor/'.$account['vendor_id'].'/stock/inventories/'.$inventory['id'].'/counts', [
                'items' => [['product_id' => $product['id'], 'counted_quantity' => 7]],
            ])
            ->assertOk();

        $this->withHeaders($headers)->postJson('/api/vendor/'.$account['vendor_id'].'/stock/movements', [
            'product_id' => $product['id'],
            'movement_type' => 'receipt',
            'quantity' => 3,
            'reason' => 'Réception pendant le comptage',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('stock_quantity', 11);

        $this->withHeaders($headers)
            ->postJson('/api/vendor/'.$account['vendor_id'].'/stock/inventories/'.$inventory['id'].'/finalize')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock')
            ->assertOk()
            ->assertJsonPath('data.0.quantity', 11);

        $this->assertDatabaseHas('stock_inventories', ['id' => $inventory['id'], 'status' => 'draft']);
    }

    public function test_stock_threshold_updates_are_transactional_and_keep_locations_separate(): void
    {
        $account = $this->registerVendor();
        $product = $this->createProduct($account, 5, 2);
        $market = $this->createMarket($account, 'threshold-market-test');
        $base = '/api/vendor/'.$account['vendor_id'].'/stock/'.$product['id'].'/threshold';

        $this->withToken($account['token'])
            ->patchJson($base, [
                'market_id' => $market->id,
                'alert_threshold' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('data.quantity', 0)
            ->assertJsonPath('data.alert_threshold', 3)
            ->assertJsonPath('data.market_id', $market->id);

        $this->assertDatabaseHas('stock_items', [
            'product_id' => $product['id'],
            'location_type' => 'vendor',
            'location_id' => $account['vendor_id'],
            'quantity' => 5,
            'alert_threshold' => 2,
        ]);
        $this->assertDatabaseHas('stock_items', [
            'product_id' => $product['id'],
            'location_type' => 'market',
            'location_id' => $market->id,
            'quantity' => 0,
            'alert_threshold' => 3,
        ]);
    }

    public function test_vendor_cannot_access_an_unassociated_market_stock_location(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $this->createProduct($account, 4, 1);

        $otherMarket = Market::query()->create([
            'organizer_user_id' => $account['user_id'],
            'name' => 'Marché non associé',
            'slug' => 'marche-non-associe',
            'city' => 'Lille',
            'address' => 'Lille',
            'status' => 'published',
        ]);

        $this->withHeaders($headers)
            ->getJson('/api/vendor/'.$account['vendor_id'].'/stock?market_id='.$otherMarket->id)
            ->assertNotFound();
    }

    public function test_stock_idempotency_keys_are_isolated_across_vendors(): void
    {
        $first = $this->registerVendor();
        $second = $this->registerVendor();
        $firstHeaders = ['Authorization' => 'Bearer '.$first['token']];
        $secondHeaders = ['Authorization' => 'Bearer '.$second['token']];
        Auth::forgetGuards();
        $firstProduct = $this->withToken($first['token'])->postJson('/api/vendor/'.$first['vendor_id'].'/products', [
            'name' => 'Pommes du premier vendeur',
            'sku' => 'FIRST-'.Str::upper(Str::random(6)),
            'price' => 3.50,
            'cost_price' => 1.20,
            'unit' => 'kg',
            'initial_stock' => 5,
            'alert_threshold' => 1,
        ])->assertCreated()->json('data');
        Auth::forgetGuards();
        $secondProduct = $this->withToken($second['token'])->postJson('/api/vendor/'.$second['vendor_id'].'/products', [
            'name' => 'Pommes du second vendeur',
            'sku' => 'SECOND-'.Str::upper(Str::random(6)),
            'price' => 3.50,
            'cost_price' => 1.20,
            'unit' => 'kg',
            'initial_stock' => 5,
            'alert_threshold' => 1,
        ])->assertCreated()->json('data');
        $key = (string) Str::uuid();

        Auth::forgetGuards();
        $this->withToken($first['token'])->postJson('/api/vendor/'.$first['vendor_id'].'/stock/movements', [
            'product_id' => $firstProduct['id'],
            'movement_type' => 'receipt',
            'quantity' => 1,
            'reason' => 'Réception du premier vendeur',
            'idempotency_key' => $key,
        ])->assertCreated();

        Auth::forgetGuards();
        $this->withToken($second['token'])->postJson('/api/vendor/'.$second['vendor_id'].'/stock/movements', [
            'product_id' => $secondProduct['id'],
            'movement_type' => 'receipt',
            'quantity' => 1,
            'reason' => 'Réception du second vendeur',
            'idempotency_key' => $key,
        ])->assertStatus(409);

        $this->assertDatabaseHas('stock_items', ['product_id' => $firstProduct['id'], 'quantity' => 6]);
        $this->assertDatabaseHas('stock_items', ['product_id' => $secondProduct['id'], 'quantity' => 5]);
    }

}
