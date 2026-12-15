<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['seller_id', 'released_at'])]
// Keep a per-seller record of the transfer hold tied to a dispute //
class SellerTransferHold extends Model {}
