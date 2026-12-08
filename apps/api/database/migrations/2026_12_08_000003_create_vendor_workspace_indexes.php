<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_items', function (Blueprint $table): void {
            $table->index(['location_type', 'location_id', 'product_id'], 'stock_items_vendor_lookup_index');
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->index(['vendor_id', 'sold_at', 'payment_status'], 'sales_vendor_date_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropIndex('sales_vendor_date_status_index');
        });

        Schema::table('stock_items', function (Blueprint $table): void {
            $table->dropIndex('stock_items_vendor_lookup_index');
        });
    }
};