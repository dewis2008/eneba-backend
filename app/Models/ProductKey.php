<?php

namespace App\Models;

use App\Enums\ProductKeyStatus;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['encrypted_key', 'key_fingerprint'])]
class ProductKey extends Model
{
    protected $attributes = ['status' => ProductKeyStatus::Available->value];

    protected function casts(): array
    {
        return ['status' => ProductKeyStatus::class];
    }

    #[Scope]
    protected function available(Builder $query): void
    {
        $query->where('status', ProductKeyStatus::Available)->whereNull('order_item_id');
    }
}
