<?php

namespace Database\Seeders;

use App\Models\Market;
use App\Models\Product;
use App\Models\StockItem;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            Market::query()->updateOrCreate(
                ['slug' => 'marche-de-wazemmes'],
                [
                    'name' => 'Marché de Wazemmes',
                    'city' => 'Lille',
                    'postal_code' => '59000',
                    'address' => 'Place de la Nouvelle Aventure, Lille',
                    'description' => 'Marché de démonstration — données fictives à confirmer avant publication.',
                    'opening_days' => ['mardi', 'jeudi', 'dimanche'],
                    'status' => 'published',
                ],
            );

            // Dedicated local demo owner. The random password is never exposed
            // and this account is not intended for production authentication.
            $owner = User::query()->firstOrCreate(
                ['email' => 'demo-vendeur@market.local'],
                [
                    'name' => 'Vendeur de démonstration',
                    'password' => Str::random(48),
                    'phone' => null,
                ],
            );

            $vendor = $owner->vendors()->updateOrCreate(
                ['slug' => 'les-saveurs-du-marche-demo'],
                [
                    'business_name' => 'Les Saveurs du Marché',
                    'business_type' => 'Alimentation',
                    'description' => 'Étal de démonstration proposant des produits frais et de saison.',
                    'status' => 'approved',
                    'city' => 'Lille',
                    'postal_code' => '59000',
                    // Never fake Stripe credentials: this seller is visible in
                    // the demo catalogue, but checkout stays disabled until Connect is configured.
                    'stripe_account_id' => null,
                    'stripe_charges_enabled' => false,
                    'stripe_payouts_enabled' => false,
                    'stripe_details_submitted' => false,
                ],
            );

            $products = [
                ['sku' => 'DEMO-FRU-001', 'name' => 'Pommes Golden', 'category' => 'Fruits', 'description' => 'Pommes françaises croquantes, idéales à croquer ou à cuisiner.', 'price' => 2.90, 'cost_price' => 1.40, 'unit' => 'kg', 'stock' => 24],
                ['sku' => 'DEMO-FRU-002', 'name' => 'Poires Conférence', 'category' => 'Fruits', 'description' => 'Poires fondantes et parfumées.', 'price' => 3.40, 'cost_price' => 1.70, 'unit' => 'kg', 'stock' => 16],
                ['sku' => 'DEMO-LEG-001', 'name' => 'Carottes nouvelles', 'category' => 'Légumes', 'description' => 'Carottes fraîches, vendues en vrac.', 'price' => 2.20, 'cost_price' => 0.90, 'unit' => 'kg', 'stock' => 30],
                ['sku' => 'DEMO-LEG-002', 'name' => 'Tomates anciennes', 'category' => 'Légumes', 'description' => 'Mélange de tomates colorées et savoureuses.', 'price' => 4.80, 'cost_price' => 2.60, 'unit' => 'kg', 'stock' => 12],
                ['sku' => 'DEMO-LEG-003', 'name' => 'Courgettes', 'category' => 'Légumes', 'description' => 'Courgettes de saison, origine France.', 'price' => 2.70, 'cost_price' => 1.20, 'unit' => 'kg', 'stock' => 18],
                ['sku' => 'DEMO-LEG-004', 'name' => 'Pommes de terre', 'category' => 'Légumes', 'description' => 'Pommes de terre polyvalentes, chair fondante.', 'price' => 1.90, 'cost_price' => 0.80, 'unit' => 'kg', 'stock' => 40],
                ['sku' => 'DEMO-FRO-001', 'name' => 'Fraises', 'category' => 'Fruits', 'description' => 'Barquette de fraises fraîches de 250 g.', 'price' => 4.50, 'cost_price' => 2.50, 'unit' => 'barquette', 'stock' => 14],
                ['sku' => 'DEMO-FRO-002', 'name' => 'Framboises', 'category' => 'Fruits', 'description' => 'Barquette de framboises de 125 g.', 'price' => 3.90, 'cost_price' => 2.10, 'unit' => 'barquette', 'stock' => 10],
                ['sku' => 'DEMO-FRO-003', 'name' => 'Bananes', 'category' => 'Fruits', 'description' => 'Bananes mûries naturellement.', 'price' => 2.40, 'cost_price' => 1.20, 'unit' => 'kg', 'stock' => 22],
                ['sku' => 'DEMO-EP-001', 'name' => 'Miel toutes fleurs', 'category' => 'Épicerie', 'description' => 'Pot de miel toutes fleurs de 250 g.', 'price' => 6.90, 'cost_price' => 3.80, 'unit' => 'pot', 'stock' => 9],
                ['sku' => 'DEMO-EP-002', 'name' => 'Confiture de fraises', 'category' => 'Épicerie', 'description' => 'Confiture artisanale, pot de 300 g.', 'price' => 5.20, 'cost_price' => 2.70, 'unit' => 'pot', 'stock' => 11],
                ['sku' => 'DEMO-FRO-004', 'name' => 'Jus de pomme', 'category' => 'Boissons', 'description' => 'Jus de pomme local en bouteille de 1 litre.', 'price' => 3.60, 'cost_price' => 1.80, 'unit' => 'liter', 'stock' => 15],
            ];

            foreach ($products as $item) {
                $product = Product::query()->updateOrCreate(
                    ['vendor_id' => $vendor->id, 'sku' => $item['sku']],
                    [
                        'name' => $item['name'],
                        'slug' => Str::slug($item['name']).'-'.Str::lower($item['sku']),
                        'category' => $item['category'],
                        'description' => $item['description'],
                        'price' => $item['price'],
                        'cost_price' => $item['cost_price'],
                        'unit' => $item['unit'],
                        'is_published' => true,
                        'is_active' => true,
                    ],
                );

                StockItem::query()->updateOrCreate(
                    [
                        'product_id' => $product->id,
                        'location_type' => 'vendor',
                        'location_id' => $vendor->id,
                    ],
                    [
                        'quantity' => $item['stock'],
                        'alert_threshold' => 3,
                    ],
                );
            }
        });
    }
}
