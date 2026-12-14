<?php

namespace App\Enums;

// Keep the stored offer states aligned with the API //
enum OfferStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Paused = 'paused';
    case Archived = 'archived';
}
