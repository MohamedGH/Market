<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('contact_name', 120)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 500)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['vendor_id', 'is_active']);
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->foreignId('market_id')->nullable()->after('vendor_id')->constrained()->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->after('market_id')->constrained()->nullOnDelete();
            $table->string('location_type', 30)->default('vendor')->after('movement_type');
            $table->unsignedBigInteger('location_id')->nullable()->after('location_type');
            $table->string('transfer_reference', 60)->nullable()->after('reason');
            $table->index(['vendor_id', 'market_id', 'occurred_at'], 'stock_movements_vendor_market_time_idx');
            $table->index(['location_type', 'location_id'], 'stock_movements_location_idx');
            $table->index('transfer_reference');
        });

        Schema::create('stock_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('source_location_type', 30);
            $table->unsignedBigInteger('source_location_id');
            $table->foreignId('source_market_id')->nullable()->constrained('markets')->nullOnDelete();
            $table->string('destination_location_type', 30);
            $table->unsignedBigInteger('destination_location_id');
            $table->foreignId('destination_market_id')->nullable()->constrained('markets')->nullOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->string('reference', 60)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->string('reason', 120)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['vendor_id', 'occurred_at']);
        });

        Schema::create('stock_inventories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('market_id')->nullable()->constrained('markets')->nullOnDelete();
            $table->string('reference', 60)->unique();
            $table->string('status', 20)->default('draft');
            $table->text('notes')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->index(['vendor_id', 'market_id', 'status']);
        });

        Schema::create('stock_inventory_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_id')->constrained('stock_inventories')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('expected_quantity', 12, 3)->default(0);
            $table->decimal('counted_quantity', 12, 3)->nullable();
            $table->decimal('difference', 12, 3)->default(0);
            $table->timestamps();
            $table->unique(['inventory_id', 'product_id']);
        });

        Schema::table('terminal_payment_sessions', function (Blueprint $table): void {
            $table->foreignId('market_id')->nullable()->after('vendor_id')->constrained('markets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('terminal_payment_sessions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('market_id');
        });

        Schema::dropIfExists('stock_inventory_items');
        Schema::dropIfExists('stock_inventories');
        Schema::dropIfExists('stock_transfers');

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropIndex('stock_movements_vendor_market_time_idx');
            $table->dropIndex('stock_movements_location_idx');
            $table->dropIndex(['transfer_reference']);
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropConstrainedForeignId('market_id');
            $table->dropColumn(['location_type', 'location_id', 'transfer_reference']);
        });

        Schema::dropIfExists('suppliers');
    }
};
