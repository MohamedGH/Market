<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TerminalPaymentSession extends Model
{
    protected $fillable = [
        'vendor_id', 'market_id', 'sale_id', 'idempotency_key', 'stripe_payment_intent_id',
        'items', 'payload_hash', 'retry_attempts', 'subtotal', 'discount_total', 'total', 'currency', 'status',
        'reader_action_status', 'failure_code', 'failure_message', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
