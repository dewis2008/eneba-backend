<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Expired = 'expired';
    case Confirmed = 'confirmed';
    case Fulfilled = 'fulfilled';
}
