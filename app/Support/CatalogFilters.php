<?php

namespace App\Support;

class CatalogFilters
{
    public const RULES = [
        'q' => ['sometimes', 'required', 'string', 'max:255'],
        'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        'per_page' => ['sometimes', 'integer', 'between:1,100'],
    ];
}
