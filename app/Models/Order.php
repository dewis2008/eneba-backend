<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Policies\BuyerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Apply the same buyer ownership rules to order reads //
#[UsePolicy(BuyerResourcePolicy::class)]
#[Fillable(['user_id', 'status', 'currency', 'total_minor', 'expires_at', 'fulfilled_at', 'idempotency_key_hash', 'checkout_request_hash', 'confirmed_payment_id'])]
// Keep checkout request hashes out of model serialization //
#[Hidden(['idempotency_key_hash', 'checkout_request_hash'])]
class Order extends Model
{
    protected function casts(): array
    {
        return ['status' => OrderStatus::class, 'expires_at' => 'immutable_datetime', 'fulfilled_at' => 'immutable_datetime'];
    }

    public function canAcceptPayment(): bool
    {
        return $this->status === OrderStatus::Pending && $this->expires_at->isFuture();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function sellerOrders(): HasMany
    {
        return $this->hasMany(SellerOrder::class);
    }
}
