<?php

namespace App\Models;

use App\Policies\SellerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['payout_provider', 'provider_account_id'])]
#[UsePolicy(SellerResourcePolicy::class)]
class Seller extends Model {}
