<?php

namespace App\Models;

use App\Policies\BuyerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;

// Apply buyer ownership rules to cart reads //
#[UsePolicy(BuyerResourcePolicy::class)]
class Cart extends Model {}
