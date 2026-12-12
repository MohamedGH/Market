<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table): void {
            $table->timestamp('issue_acknowledged_at')->nullable();
            $table->text('issue_acknowledgement_note')->nullable();
            $table->foreignId('issue_acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('online_order_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('online_order_id')->constrained('online_orders')->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('event_type', 60);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->string('severity', 16)->default('info');
            $table->json('metadata')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['vendor_id', 'read_at', 'created_at'], 'online_order_events_vendor_unread_idx');
            $table->index(['online_order_id', 'created_at'], 'online_order_events_order_timeline_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_order_events');

        Schema::table('online_orders', function (Blueprint $table): void {
            $table->dropForeign(['issue_acknowledged_by']);
            $table->dropColumn([
                'issue_acknowledged_at',
                'issue_acknowledgement_note',
                'issue_acknowledged_by',
            ]);
        });
    }
};
