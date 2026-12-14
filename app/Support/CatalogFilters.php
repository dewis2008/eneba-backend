<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

class CatalogFilters
{
    public const RULES = [
        'q' => ['sometimes', 'required', 'string', 'max:255'],
        'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
        'per_page' => ['sometimes', 'integer', 'between:1,100'],
    ];

    public static function search(Builder $query, string $term, string ...$columns): void
    {
        // Escape SQL wildcard characters so search treats user input as literal text //
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $grammar = $query->getQuery()->getGrammar();

        // Group the column alternatives so other filters apply to every search match //
        $query->where(function (Builder $search) use ($columns, $grammar, $pattern): void {
            foreach ($columns as $column) {
                $field = $grammar->wrap($column);
                $search->orWhereRaw("lower({$field}) like lower(?) escape '!'", [$pattern]);
            }
        });
    }
}
