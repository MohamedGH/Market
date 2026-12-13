<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OnlineOrder extends Model
{
    protected $fillable = [
        'vendor_id', 'sale_id', 'public_reference', 'idempotency_key', 'payload_hash',
        'stripe_checkout_session_id', 'stripe_payment_intent_id',
        'customer_name', 'customer_email', 'subtotal', 'platform_fee',
        'total', 'currency', 'status', 'fulfillment_status', 'expires_at', 'paid_at',
        'issue_acknowledged_at', 'issue_acknowledgement_note', 'issue_acknowledged_by',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'platform_fee' => 'decimal:2',
            'total' => 'decimal:2',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'issue_acknowledged_at' => 'datetime',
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

    public function items(): HasMany
    {
        return $this->hasMany(OnlineOrderItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OnlineOrderEvent::class, 'online_order_id');
    }
}
