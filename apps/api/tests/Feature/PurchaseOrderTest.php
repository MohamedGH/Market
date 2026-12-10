<?php

namespace Tests\Feature;

use App\Models\Market;
use App\Models\Product;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    private function registerVendor(): array
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Camille Marchand',
            'email' => 'purchases-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'market-connect-strong-password',
            'password_confirmation' => 'market-connect-strong-password',
            'business_name' => 'Les Jardins du Marché',
            'city' => 'Lille',
        ])->assertCreated();

        return [
            'token' => $response->json('token'),
            'vendor_id' => $response->json('vendors.0.id'),
            'user_id' => $response->json('user.id'),
        ];
    }

    private function createProduct(array $account, float $quantity = 1, float $threshold = 2): Product
    {
        $data = $this->withToken($account['token'])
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

        return Product::query()->findOrFail($data['id']);
    }

    private function createSupplier(array $account): array
    {
        return $this->withToken($account['token'])
            ->postJson('/api/vendor/'.$account['vendor_id'].'/suppliers', [
                'name' => 'Les Vergers du Nord',
                'email' => 'commandes@vergers.example.test',
            ])
            ->assertCreated()
            ->json('data');
    }

    public function test_replenishment_suggestions_and_partial_receipts_update_stock_and_price_history(): void
    {
        $account = $this->registerVendor();
        $token = $account['token'];
        $vendorId = $account['vendor_id'];
        $product = $this->createProduct($account, 1, 2);
        $supplier = $this->createSupplier($account);
        $headers = ['Authorization' => 'Bearer '.$token];
        $base = '/api/vendor/'.$vendorId;

        $this->withHeaders($headers)->putJson(
            $base.'/suppliers/'.$supplier['id'].'/products/'.$product->id,
            [
                'supplier_sku' => 'FOURN-POM-01',
                'unit_price' => 1.50,
                'minimum_order_quantity' => 2,
                'lead_time_days' => 2,
                'is_preferred' => true,
            ]
        )->assertOk()->assertJsonPath('data.is_preferred', true);

        $this->withHeaders($headers)->getJson($base.'/purchase-orders/suggestions')
            ->assertOk()
            ->assertJsonPath('data.0.product_id', $product->id)
            ->assertJsonPath('data.0.quantity', 1)
            ->assertJsonPath('data.0.suggested_order_quantity', 3)
            ->assertJsonPath('data.0.supplier_options.0.supplier_id', $supplier['id']);

        $idempotencyKey = (string) Str::uuid();
        $payload = [
            'supplier_id' => $supplier['id'],
            'market_id' => null,
            'expected_delivery_at' => now()->addDays(2)->toDateString(),
            'notes' => 'Livraison test',
            'idempotency_key' => $idempotencyKey,
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 3,
                'unit_price' => 1.55,
            ]],
        ];

        $order = $this->withHeaders($headers)->postJson($base.'/purchase-orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.items.0.ordered_quantity', '3.000')
            ->json('data');

        $this->withHeaders($headers)->getJson($base.'/purchase-orders/suggestions')
            ->assertOk()
            ->assertJsonPath('data.0.incoming_quantity', 0);

        $this->withHeaders($headers)->postJson($base.'/purchase-orders/'.$order['id'].'/order')
            ->assertOk()
            ->assertJsonPath('data.status', 'ordered');

        $this->withHeaders($headers)->getJson($base.'/purchase-orders/suggestions')
            ->assertOk()
            ->assertJsonPath('data.0.incoming_quantity', 3)
            ->assertJsonPath('data.0.suggested_order_quantity', 0);

        $receiptKey = (string) Str::uuid();
        $receiptPayload = [
            'idempotency_key' => $receiptKey,
            'notes' => 'Première livraison',
            'items' => [[
                'purchase_order_item_id' => $order['items'][0]['id'],
                'quantity' => 1,
                'unit_price' => 1.60,
            ]],
        ];

        $this->withHeaders($headers)->postJson($base.'/purchase-orders/'.$order['id'].'/receipts', $receiptPayload)
            ->assertCreated()
            ->assertJsonPath('purchase_order.status', 'partially_received')
            ->assertJsonPath('purchase_order.items.0.received_quantity', '1.000');

        $this->withHeaders($headers)->postJson($base.'/purchase-orders/'.$order['id'].'/receipts', $receiptPayload)
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertDatabaseHas('stock_items', [
            'product_id' => $product->id,
            'location_type' => 'vendor',
            'location_id' => $vendorId,
            'quantity' => 2,
        ]);
        $this->assertDatabaseCount('purchase_price_histories', 1);
        $this->assertDatabaseHas('purchase_price_histories', [
            'product_id' => $product->id,
            'supplier_id' => $supplier['id'],
            'unit_price' => 1.60,
        ]);

        $this->withHeaders($headers)->postJson($base.'/purchase-orders/'.$order['id'].'/receipts', [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [[
                'purchase_order_item_id' => $order['items'][0]['id'],
                'quantity' => 3,
            ]],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('purchase_price_histories', 1);

        $this->withHeaders($headers)->postJson($base.'/purchase-orders/'.$order['id'].'/receipts', [
            'idempotency_key' => (string) Str::uuid(),
            'notes' => 'Solde de livraison',
            'items' => [[
                'purchase_order_item_id' => $order['items'][0]['id'],
                'quantity' => 2,
                'unit_price' => 1.70,
            ]],
        ])->assertCreated()
            ->assertJsonPath('purchase_order.status', 'received')
            ->assertJsonPath('purchase_order.items.0.received_quantity', '3.000');

        $this->assertDatabaseHas('stock_items', [
            'product_id' => $product->id,
            'location_type' => 'vendor',
            'location_id' => $vendorId,
            'quantity' => 4,
        ]);
        $this->assertDatabaseCount('purchase_price_histories', 2);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'cost_price' => 1.70]);

        $priceHistory = $this->withHeaders($headers)->getJson($base.'/purchase-orders/price-history?product_id='.$product->id)
            ->assertOk()
            ->json('data');
        $this->assertCount(2, $priceHistory);
        $this->assertEquals(1.70, (float) $priceHistory[0]['unit_price']);

        $this->withHeaders($headers)->getJson($base.'/purchase-orders/'.$order['id'])
            ->assertOk()
            ->assertJsonCount(2, 'receipts');
    }

    public function test_purchase_orders_are_isolated_by_vendor_and_cannot_be_cancelled_after_receipt(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $vendorId = $account['vendor_id'];
        $product = $this->createProduct($account, 0, 1);
        $supplier = $this->createSupplier($account);
        $base = '/api/vendor/'.$vendorId;

        $order = $this->withHeaders($headers)->postJson($base.'/purchase-orders', [
            'supplier_id' => $supplier['id'],
            'idempotency_key' => (string) Str::uuid(),
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 1.25,
            ]],
        ])->assertCreated()->json('data');

        $this->withHeaders($headers)->postJson($base.'/purchase-orders/'.$order['id'].'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->withHeaders($headers)->postJson($base.'/purchase-orders/'.$order['id'].'/order')
            ->assertStatus(409);

        $other = $this->registerVendor();
        $this->withToken($other['token'])
            ->getJson('/api/vendor/'.$other['vendor_id'].'/purchase-orders/'.$order['id'])
            ->assertNotFound();
    }

    public function test_idempotency_key_reuse_with_a_different_purchase_payload_is_rejected(): void
    {
        $account = $this->registerVendor();
        $headers = ['Authorization' => 'Bearer '.$account['token']];
        $product = $this->createProduct($account);
        $supplier = $this->createSupplier($account);
        $base = '/api/vendor/'.$account['vendor_id'];
        $key = (string) Str::uuid();

        $payload = [
            'supplier_id' => $supplier['id'],
            'idempotency_key' => $key,
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 3,
                'unit_price' => 1.25,
            ]],
        ];

        $this->withHeaders($headers)->postJson($base.'/purchase-orders', $payload)->assertCreated();
        $this->withHeaders($headers)->postJson($base.'/purchase-orders', array_merge($payload, [
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 4,
                'unit_price' => 1.25,
            ]],
        ]))->assertStatus(409);
    }
}
