<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransfer extends Model
{
    protected $fillable = [
        'vendor_id', 'product_id', 'source_location_type', 'source_location_id', 'source_market_id',
        'destination_location_type', 'destination_location_id', 'destination_market_id',
        'quantity', 'reference', 'idempotency_key', 'reason', 'occurred_at',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'occurred_at' => 'datetime'];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function sourceMarket(): BelongsTo
    {
        return $this->belongsTo(Market::class, 'source_market_id');
    }

    public function destinationMarket(): BelongsTo
    {
        return $this->belongsTo(Market::class, 'destination_market_id');
    }
}
