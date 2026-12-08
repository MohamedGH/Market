<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Market extends Model
{
    protected $fillable = [
        'organizer_user_id',
        'name',
        'slug',
        'city',
        'postal_code',
        'address',
        'description',
        'opening_days',
        'status',
        'latitude',
        'longitude',
    ];

    protected function casts(): array
    {
        return [
            'opening_days' => 'array',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id');
    }

    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class)
            ->withPivot(['stall_id', 'valid_from', 'valid_until', 'status'])
            ->withTimestamps();
    }
}
