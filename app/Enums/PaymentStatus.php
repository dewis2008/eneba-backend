<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Failed = 'failed';
    case Expired = 'expired';
    case Paid = 'paid';
    // Mark captures that need reconciliation before an order can be fulfilled //
    case Review = 'review';
}
