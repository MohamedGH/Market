<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('supplier_sku', 100)->nullable();
            $table->decimal('unit_price', 12, 4)->nullable();
            $table->decimal('minimum_order_quantity', 12, 3)->default(1);
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->boolean('is_preferred')->default(false);
            $table->timestamps();
            $table->unique(['vendor_id', 'supplier_id', 'product_id'], 'supplier_products_vendor_supplier_product_unique');
            $table->index(['vendor_id', 'product_id', 'is_preferred'], 'supplier_products_vendor_product_preferred_idx');
        });

        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('market_id')->nullable()->constrained('markets')->nullOnDelete();
            $table->string('reference', 60)->unique();
            $table->string('status', 30)->default('draft');
            $table->char('currency', 3)->default('EUR');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->date('ordered_at')->nullable();
            $table->date('expected_delivery_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('idempotency_key')->unique();
            $table->char('payload_hash', 64);
            $table->timestamps();
            $table->index(['vendor_id', 'status', 'created_at'], 'purchase_orders_vendor_status_created_idx');
            $table->index(['vendor_id', 'market_id', 'status'], 'purchase_orders_vendor_market_status_idx');
        });

        Schema::create('purchase_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_name', 160);
            $table->string('sku', 100)->nullable();
            $table->string('unit', 30)->default('piece');
            $table->decimal('ordered_quantity', 12, 3);
            $table->decimal('received_quantity', 12, 3)->default(0);
            $table->decimal('unit_price', 12, 4);
            $table->timestamps();
            $table->index(['purchase_order_id', 'product_id'], 'purchase_order_items_order_product_idx');
        });

        Schema::create('purchase_order_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 60)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->char('payload_hash', 64);
            $table->text('notes')->nullable();
            $table->timestamp('received_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['purchase_order_id', 'received_at'], 'purchase_order_receipts_order_received_idx');
        });

        Schema::create('purchase_price_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('receipt_id')->constrained('purchase_order_receipts')->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 4);
            $table->timestamp('received_at');
            $table->timestamps();
            $table->index(['vendor_id', 'product_id', 'received_at'], 'purchase_price_vendor_product_time_idx');
            $table->index(['supplier_id', 'product_id', 'received_at'], 'purchase_price_supplier_product_time_idx');
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->foreignId('purchase_order_id')->nullable()->after('supplier_id')->constrained()->nullOnDelete();
            $table->foreignId('purchase_order_receipt_id')->nullable()->after('purchase_order_id')->constrained('purchase_order_receipts')->nullOnDelete();
            $table->index(['vendor_id', 'purchase_order_id'], 'stock_movements_vendor_purchase_order_idx');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropIndex('stock_movements_vendor_purchase_order_idx');
            $table->dropConstrainedForeignId('purchase_order_receipt_id');
            $table->dropConstrainedForeignId('purchase_order_id');
        });

        Schema::dropIfExists('purchase_price_histories');
        Schema::dropIfExists('purchase_order_receipts');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('supplier_products');
    }
};
