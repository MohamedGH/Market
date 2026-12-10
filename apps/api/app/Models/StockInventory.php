<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockInventory extends Model
{
    protected $fillable = [
        'vendor_id', 'market_id', 'reference', 'status', 'notes', 'started_at', 'posted_at',
    ];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'posted_at' => 'datetime'];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockInventoryItem::class, 'inventory_id');
    }
}
