<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            $table->string('stripe_account_id')->nullable()->unique();
            $table->boolean('stripe_charges_enabled')->default(false);
            $table->boolean('stripe_payouts_enabled')->default(false);
            $table->boolean('stripe_details_submitted')->default(false);
            $table->string('stripe_terminal_location_id')->nullable()->unique();
            $table->string('stripe_terminal_reader_id')->nullable()->unique();
            $table->string('stripe_terminal_reader_label', 100)->nullable();
        });

        Schema::create('terminal_payment_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->json('items');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount_total', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->string('currency', 3)->default('eur');
            $table->string('status', 30)->default('creating');
            $table->string('reader_action_status', 30)->nullable();
            $table->string('failure_code', 100)->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['vendor_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminal_payment_sessions');

        Schema::table('vendors', function (Blueprint $table): void {
            $table->dropUnique(['stripe_account_id']);
            $table->dropUnique(['stripe_terminal_location_id']);
            $table->dropUnique(['stripe_terminal_reader_id']);
            $table->dropColumn([
                'stripe_account_id',
                'stripe_charges_enabled',
                'stripe_payouts_enabled',
                'stripe_details_submitted',
                'stripe_terminal_location_id',
                'stripe_terminal_reader_id',
                'stripe_terminal_reader_label',
            ]);
        });
    }
};
