<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class HomepageSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['featured', 'Featured games', 'Popular picks from the marketplace.', ['hades', 'cyberpunk-2077', 'outer-wilds']],
            ['indie-favorites', 'Indie favorites', 'Explore standout games from independent studios.', ['hollow-knight', 'stardew-valley', 'celeste']],
            ['under-ten', 'Games under €10', 'Find games with offers below €10.', ['celeste', 'hollow-knight', 'stardew-valley']],
        ] as $index => [$slug, $title, $description, $products]) {
            DB::table('homepage_blocks')->insertOrIgnore([
                'slug' => $slug,
                'title' => $title,
                'description' => $description,
                'position' => $index + 1,
                'product_slugs' => json_encode($products, JSON_THROW_ON_ERROR),
            ]);
        }
    }
}
