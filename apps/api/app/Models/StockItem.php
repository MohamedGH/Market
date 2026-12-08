<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockItem extends Model
{
    protected $fillable = [
        'product_id', 'location_type', 'location_id', 'quantity', 'alert_threshold',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'alert_threshold' => 'decimal:3'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}