<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table): void {
            $table->string('fulfillment_status', 30)->default('awaiting_payment')->after('status');
        });

        DB::table('online_orders')
            ->where('status', 'paid')
            ->update(['fulfillment_status' => 'confirmed']);
    }

    public function down(): void
    {
        Schema::table('online_orders', function (Blueprint $table): void {
            $table->dropColumn('fulfillment_status');
        });
    }
};
