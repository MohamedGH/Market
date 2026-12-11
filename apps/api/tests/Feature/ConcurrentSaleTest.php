<?php

namespace Tests\Feature;

use App\Models\Market;
use App\Models\StockItem;
use App\Models\Vendor;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $workers = [];

        foreach ($payloads as $payload) {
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
                    if (fread($childSocket, 1) !== '1') {
                        throw new \RuntimeException('Le signal de départ concurrent est absent.');
                    }

                    // Do not reuse the parent process PDO connection after fork.
                    try {
                        DB::disconnect();
                    } catch (Throwable) {
                        // The child boots a fresh Laravel application below.
                    }

                    $apiRoot = dirname(__DIR__, 2);
                    $app = require $apiRoot.'/bootstrap/app.php';
                    $kernel = $app->make(Kernel::class);
                    $request = Request::create($path, 'POST', [], [], [], [
                        'HTTP_ACCEPT' => 'application/json',
                        'CONTENT_TYPE' => 'application/json',
                        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                        'HTTP_HOST' => 'localhost',
                    ], json_encode($payload, JSON_THROW_ON_ERROR));
                    $response = $kernel->handle($request);
                    $kernel->terminate($request, $response);

                    $result = [
                        'status' => $response->getStatusCode(),
                        'body' => json_decode((string) $response->getContent(), true) ?: [],
                    ];
                    fwrite($childSocket, json_encode($result, JSON_THROW_ON_ERROR)."\n");
                    fflush($childSocket);
                    fclose($childSocket);
                    exit(0);
                } catch (Throwable $exception) {
                    fwrite($childSocket, json_encode([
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

        // Every child is blocked on its private socket until all have forked.
        foreach ($workers as $worker) {
            fwrite($worker['socket'], '1');
            fflush($worker['socket']);
        }

        $responses = [];
        foreach ($workers as $worker) {
            stream_set_timeout($worker['socket'], 30);
            $line = fgets($worker['socket']);
            fclose($worker['socket']);
            pcntl_waitpid($worker['pid'], $status);

            if (! is_string($line) || $line === '') {
                $this->fail('Un processus concurrent n’a pas retourné de réponse HTTP.');
            }

            $response = json_decode($line, true);
            $this->assertIsArray($response);
            $this->assertSame(0, pcntl_wexitstatus($status), $response['body']['error'] ?? 'Le processus concurrent a échoué.');
            $responses[] = $response;
        }

        return $responses;
    }
}
