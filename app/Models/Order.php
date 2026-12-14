<?php

namespace App\Models;

use App\Policies\BuyerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;

#[UsePolicy(BuyerResourcePolicy::class)]
class Order extends Model {}
