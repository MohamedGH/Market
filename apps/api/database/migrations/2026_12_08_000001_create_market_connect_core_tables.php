<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('phone', 40)->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('vendors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('business_name');
            $table->string('slug')->unique();
            $table->string('business_type', 80)->nullable();
            $table->text('description')->nullable();
            $table->string('status', 30)->default('pending');
            $table->string('city', 120)->nullable();
            $table->string('postal_code', 12)->nullable();
            $table->timestamps();
            $table->index(['status', 'city']);
        });

        Schema::create('markets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organizer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('city', 120);
            $table->string('postal_code', 12)->nullable();
            $table->string('address');
            $table->text('description')->nullable();
            $table->json('opening_days')->nullable();
            $table->string('status', 30)->default('draft');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamps();
            $table->index(['status', 'city']);
        });

        Schema::create('stalls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('market_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->decimal('surface_m2', 8, 2)->nullable();
            $table->decimal('daily_fee', 10, 2)->default(0);
            $table->string('status', 30)->default('available');
            $table->timestamps();
            $table->unique(['market_id', 'code']);
        });

        Schema::create('market_vendor', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('market_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stall_id')->nullable()->constrained('stalls')->nullOnDelete();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->string('status', 30)->default('pending');
            $table->timestamps();
            $table->unique(['market_id', 'vendor_id', 'valid_from']);
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('sku', 80)->nullable();
            $table->string('name');
            $table->string('slug');
            $table->string('category', 100)->nullable();
            $table->text('description')->nullable();
            $table->decimal('price', 12, 2);
            $table->string('unit', 30)->default('piece');
            $table->boolean('is_published')->default(false);
            $table->timestamps();
            $table->unique(['vendor_id', 'slug']);
            $table->index(['vendor_id', 'is_published']);
        });

        Schema::create('stock_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('location_type', 30)->default('vendor');
            $table->unsignedBigInteger('location_id')->nullable();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('alert_threshold', 12, 3)->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'location_type', 'location_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('movement_type', 30);
            $table->decimal('quantity', 12, 3);
            $table->string('reason', 120)->nullable();
            $table->uuid('idempotency_key')->unique();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['vendor_id', 'occurred_at']);
        });

        Schema::create('sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('market_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 60)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount_total', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->string('payment_method', 30)->default('cash');
            $table->string('payment_status', 30)->default('paid');
            $table->timestamp('sold_at');
            $table->timestamps();
            $table->index(['vendor_id', 'sold_at']);
        });

        Schema::create('sale_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('label');
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->timestamps();
        });

        Schema::create('losses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('market_id')->nullable()->constrained()->nullOnDelete();
            $table->string('loss_type', 40);
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['vendor_id', 'occurred_at']);
        });

        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('market_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 80);
            $table->string('label');
            $table->decimal('amount', 12, 2);
            $table->date('spent_on');
            $table->timestamps();
            $table->index(['vendor_id', 'spent_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('losses');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_items');
        Schema::dropIfExists('products');
        Schema::dropIfExists('market_vendor');
        Schema::dropIfExists('stalls');
        Schema::dropIfExists('markets');
        Schema::dropIfExists('vendors');
        Schema::dropIfExists('users');
    }
};
