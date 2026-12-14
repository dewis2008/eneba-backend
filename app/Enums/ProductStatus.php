<?php

namespace App\Enums;

// Use catalog status names for the persisted active flag //
enum ProductStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
}
