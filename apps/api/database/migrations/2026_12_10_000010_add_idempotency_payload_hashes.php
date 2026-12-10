<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->char('payload_hash', 64)->nullable()->after('idempotency_key');
        });

        Schema::table('losses', function (Blueprint $table): void {
            $table->char('payload_hash', 64)->nullable()->after('idempotency_key');
        });

        Schema::table('expenses', function (Blueprint $table): void {
            $table->char('payload_hash', 64)->nullable()->after('idempotency_key');
        });

        Schema::table('online_orders', function (Blueprint $table): void {
            $table->char('payload_hash', 64)->nullable()->after('idempotency_key');
        });

        Schema::table('terminal_payment_sessions', function (Blueprint $table): void {
            $table->char('payload_hash', 64)->nullable()->after('idempotency_key');
        });
    }

    public function down(): void
    {
        Schema::table('terminal_payment_sessions', function (Blueprint $table): void {
            $table->dropColumn('payload_hash');
        });

        Schema::table('online_orders', function (Blueprint $table): void {
            $table->dropColumn('payload_hash');
        });

        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropColumn('payload_hash');
        });

        Schema::table('losses', function (Blueprint $table): void {
            $table->dropColumn('payload_hash');
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->dropColumn('payload_hash');
        });
    }
};
