<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class HomepageSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['featured', 'Recommended for you', 'Popular picks from the marketplace.', ['hades', 'cyberpunk-2077', 'outer-wilds', 'elden-ring', 'baldurs-gate-3', 'the-witcher-3', 'red-dead-redemption-2', 'god-of-war', 'horizon-zero-dawn', 'resident-evil-4', 'control', 'subnautica']],
            ['indie-favorites', 'Indie favorites', 'Explore standout games from independent studios.', ['hollow-knight', 'stardew-valley', 'celeste', 'hades', 'outer-wilds', 'terraria', 'cult-of-the-lamb', 'dead-cells', 'cuphead', 'undertale', 'slay-the-spire', 'balatro', 'vampire-survivors']],
            ['under-ten', 'Games under €10', 'Find games with offers below €10.', []],
        ] as $index => [$slug, $title, $description, $products]) {
            DB::table('homepage_blocks')->updateOrInsert(['slug' => $slug], [
                'title' => $title,
                'description' => $description,
                'position' => $index + 1,
                'product_slugs' => json_encode($products, JSON_THROW_ON_ERROR),
            ]);
        }
    }
}
