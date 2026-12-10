<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vendor extends Model
{
    protected $fillable = [
        'owner_user_id', 'business_name', 'slug', 'business_type',
        'description', 'status', 'city', 'postal_code',
        'stripe_account_id', 'stripe_charges_enabled', 'stripe_payouts_enabled',
        'stripe_details_submitted', 'stripe_terminal_location_id',
        'stripe_terminal_reader_id', 'stripe_terminal_reader_label',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function markets(): BelongsToMany
    {
        return $this->belongsToMany(Market::class)
            ->withPivot(['stall_id', 'valid_from', 'valid_until', 'status'])
            ->withTimestamps();
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function onlineOrders(): HasMany
    {
        return $this->hasMany(OnlineOrder::class);
    }

    public function losses(): HasMany
    {
        return $this->hasMany(Loss::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function stockInventories(): HasMany
    {
        return $this->hasMany(StockInventory::class);
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(Supplier::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function stockTransfers(): HasMany
    {
        return $this->hasMany(StockTransfer::class);
    }

    public function terminalPaymentSessions(): HasMany
    {
        return $this->hasMany(TerminalPaymentSession::class);
    }
}
