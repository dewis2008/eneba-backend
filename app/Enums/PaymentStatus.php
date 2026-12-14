<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Failed = 'failed';
    case Expired = 'expired';
    case Paid = 'paid';
    case Review = 'review';
}
