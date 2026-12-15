<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

class ProductSearch
{
    public function apply(Builder $products, string $term): void
    {
        $term = mb_strtolower($term);
        $matches = [[], [], []];

        // Scan only the filtered demo catalog, then let the database sort and paginate the matches.
        $candidates = (clone $products)->select('products.id', 'products.name', 'products.slug')->cursor();
        foreach ($candidates as $product) {
            $rank = $this->rank($term, mb_strtolower($product->name), mb_strtolower($product->slug));
            if ($rank !== null) {
                $matches[$rank][] = (int) $product->id;
            }
        }

        $products->whereIntegerInRaw('products.id', array_merge(...$matches));
        $ranking = [];
        foreach ($matches as $rank => $ids) {
            if ($ids !== []) {
                $ranking[] = 'when products.id in ('.implode(',', $ids).') then '.$rank;
            }
        }

        if ($ranking !== []) {
            $products->orderByRaw('case '.implode(' ', $ranking).' end');
        }
    }

    private function rank(string $term, string $name, string $slug): ?int
    {
        if ($term === $name || $term === $slug) {
            return 0;
        }

        if (str_contains($name, $term) || str_contains($slug, $term)) {
            return 1;
        }

        if (mb_strlen($term) < 3 || ! preg_match('/\A[\p{L}\p{N}]+(?:[ -][\p{L}\p{N}]+)*\z/u', $term)) {
            return null;
        }

        $normalized = str_replace('-', ' ', $term);
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name.' '.$slug, flags: PREG_SPLIT_NO_EMPTY);

        foreach ([$name, str_replace('-', ' ', $slug), ...$words] as $candidate) {
            if ($this->oneEditAway($normalized, $candidate)) {
                return 2;
            }
        }

        return null;
    }

    private function oneEditAway(string $term, string $candidate): bool
    {
        $short = mb_str_split($term);
        $long = mb_str_split($candidate);
        if (count($short) > count($long)) {
            [$short, $long] = [$long, $short];
        }

        $difference = count($long) - count($short);
        if ($difference > 1) {
            return false;
        }

        $index = 0;
        while (isset($short[$index]) && $short[$index] === $long[$index]) {
            $index++;
        }

        if ($difference === 1) {
            return array_slice($short, $index) === array_slice($long, $index + 1);
        }

        if (array_slice($short, $index + 1) === array_slice($long, $index + 1)) {
            return true;
        }

        return isset($short[$index + 1])
            && $short[$index] === $long[$index + 1]
            && $short[$index + 1] === $long[$index]
            && array_slice($short, $index + 2) === array_slice($long, $index + 2);
    }
}
