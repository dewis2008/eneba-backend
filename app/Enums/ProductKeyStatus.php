<?php

namespace App\Enums;

// Track key availability and assignment through the inventory lifecycle //
enum ProductKeyStatus: string
{
    case Available = 'available';
    case Reserved = 'reserved';
    case Sold = 'sold';
    case Inactive = 'inactive';
}
