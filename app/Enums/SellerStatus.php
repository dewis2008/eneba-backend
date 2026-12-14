<?php

namespace App\Enums;

// Share seller status values across validation and persistence //
enum SellerStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
    case Archived = 'archived';
}
