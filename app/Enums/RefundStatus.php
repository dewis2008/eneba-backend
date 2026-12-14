<?php

namespace App\Enums;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public static function fromStripe(string $status): ?self
    {
        return $status === 'requires_action' ? self::Pending : self::tryFrom($status);
    }
}
