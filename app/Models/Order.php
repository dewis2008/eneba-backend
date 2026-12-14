<?php

namespace App\Models;

use App\Policies\BuyerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;

// Apply the same buyer ownership rules to order reads //
#[UsePolicy(BuyerResourcePolicy::class)]
class Order extends Model {}
