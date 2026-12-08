<?php

namespace Database\\Seeders;

use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('markets')->updateOrInsert(
            ['slug' => 'marche-de-wazemmes'],
            [
                'name' => 'Marché de Wazemmes',
                'city' => 'Lille',
                'postal_code' => '59000',
                'address' => 'Place de la Nouvelle Aventure, Lille',
                'description' => 'Marché de démonstration — données fictives à confirmer avant publication.',
                'opening_days' => json_encode(['mardi', 'jeudi', 'dimanche']),
                'status' => 'published',
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }
}
