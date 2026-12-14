<?php

namespace App\Support;

class CatalogFilters
{
    public const RULES = [
        'q' => ['sometimes', 'required', 'string', 'max:255'],
        'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
        'per_page' => ['sometimes', 'integer', 'between:1,100'],
    ];

    public static function pattern(string $query): string
    {
        return '%'.addcslashes($query, '\\%_').'%';
    }
}
