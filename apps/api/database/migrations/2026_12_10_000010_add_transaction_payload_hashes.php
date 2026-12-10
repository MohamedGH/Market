<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales', 'losses', 'expenses', 'terminal_payment_sessions', 'online_orders'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->char('payload_hash', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['online_orders', 'terminal_payment_sessions', 'expenses', 'losses', 'sales'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('payload_hash');
            });
        }
    }
};
