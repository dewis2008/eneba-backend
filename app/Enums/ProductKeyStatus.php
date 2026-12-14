<?php

namespace App\Enums;

enum ProductKeyStatus: string
{
    case Available = 'available';
    case Reserved = 'reserved';
    case Sold = 'sold';
    case Inactive = 'inactive';
}
