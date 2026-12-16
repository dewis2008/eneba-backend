<?php

namespace Database\Seeders;

use App\Enums\OfferStatus;
use App\Enums\SellerStatus;
use App\Models\Product;
use App\Models\Seller;
use App\Services\ProductKeyFingerprint;
use App\Services\ProductKeyPlatform;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MarketplaceSeeder extends Seeder
{
    public function run(): void
    {
        $secret = ProductKeyFingerprint::secret()
            ?? throw new RuntimeException('Configure PRODUCT_KEY_HMAC_SECRET before seeding demo keys.');

        DB::transaction(function () use ($secret): void {
            $sellers = collect([
                'pixel-vault' => 'Pixel Vault',
                'northstar-keys' => 'Northstar Keys',
                'checkpoint-digital' => 'Checkpoint Digital',
            ])->map(fn (string $name, string $slug) => Seller::firstOrCreate(['slug' => $slug], [
                'display_name' => $name,
                'status' => SellerStatus::Active,
            ]));

            $steamAppIds = [
                'hades' => 1145360,
                'hollow-knight' => 367520,
                'stardew-valley' => 413150,
                'celeste' => 504230,
                'disco-elysium' => 632470,
                'cyberpunk-2077' => 1091500,
                'doom-eternal' => 782330,
                'outer-wilds' => 753640,
                'elden-ring' => 1245620,
                'baldurs-gate-3' => 1086940,
                'the-witcher-3' => 292030,
                'red-dead-redemption-2' => 1174180,
                'grand-theft-auto-v' => 271590,
                'sekiro' => 814380,
                'dark-souls-iii' => 374320,
                'god-of-war' => 1593500,
                'horizon-zero-dawn' => 1151640,
                'ghost-of-tsushima' => 2215430,
                'death-stranding' => 1190460,
                'resident-evil-4' => 2050650,
                'resident-evil-village' => 1196590,
                'the-last-of-us-part-i' => 1888930,
                'spider-man-remastered' => 1817070,
                'god-of-war-ragnarok' => 2322010,
                'assassins-creed-odyssey' => 812140,
                'assassins-creed-valhalla' => 2208920,
                'far-cry-6' => 2369390,
                'control' => 870780,
                'a-plague-tale-requiem' => 1182900,
                'metro-exodus' => 412020,
                'dying-light-2' => 534380,
                'subnautica' => 264710,
                'terraria' => 105600,
                'palworld' => 1623730,
                'valheim' => 892970,
                'raft' => 648800,
                'cult-of-the-lamb' => 1313140,
                'dead-cells' => 588650,
                'cuphead' => 268910,
                'ori-and-the-will-of-the-wisps' => 1057090,
                'undertale' => 391540,
                'slay-the-spire' => 646570,
                'balatro' => 2379780,
                'vampire-survivors' => 1794680,
                'civilization-vi' => 289070,
                'age-of-empires-iv' => 1466860,
                'cities-skylines' => 255710,
                'planet-coaster' => 493340,
                'sea-of-thieves' => 1172620,
            ];

            $alanWakeImage = 'https://cdn2.unrealengine.com/egs-alanwake2deluxeedition-remedyentertainment-editions-s2-1200x1600-fde9ea5b88a2.jpg';
            foreach ([
                ['hades', 'Hades', 'Steam', 'Global', 'Standard', 1299, 'Battle through the Underworld as the son of Hades.'],
                ['hollow-knight', 'Hollow Knight', 'Steam', 'Global', 'Standard', 849, 'Explore a forgotten kingdom beneath Dirtmouth.'],
                ['stardew-valley', 'Stardew Valley', 'Steam', 'Global', 'Standard', 999, 'Restore a family farm and get to know Pelican Town.'],
                ['celeste', 'Celeste', 'Steam', 'Europe', 'Standard', 749, 'Climb a mountain in a precision platformer about perseverance.'],
                ['disco-elysium', 'Disco Elysium', 'GOG', 'Global', 'The Final Cut', 1199, 'Investigate a murder as a detective in the city of Revachol.'],
                ['cyberpunk-2077', 'Cyberpunk 2077', 'GOG', 'Europe', 'Ultimate Edition', 3699, 'Explore Night City in an open-world role-playing game.'],
                ['doom-eternal', 'DOOM Eternal', 'Xbox', 'Europe', 'Deluxe Edition', 1799, 'Fight your way through a demonic invasion on Earth.'],
                ['outer-wilds', 'Outer Wilds', 'Steam', 'Global', 'Archaeologist Edition', 1499, 'Explore a solar system caught in a repeating time loop.'],
                ['elden-ring', 'ELDEN RING', 'Steam', 'Global', 'Standard', 3299, 'Explore the Lands Between and become the Elden Lord.'],
                ['baldurs-gate-3', 'Baldur’s Gate 3', 'Steam', 'Global', 'Standard', 3999, 'Gather your party for a story of adventure and choices.'],
                ['the-witcher-3', 'The Witcher 3: Wild Hunt', 'Steam', 'Global', 'Standard', 1299, 'Hunt monsters across a war-torn fantasy world.'],
                ['red-dead-redemption-2', 'Red Dead Redemption 2', 'Steam', 'Global', 'Standard', 2499, 'Experience an outlaw story across the American frontier.'],
                ['grand-theft-auto-v', 'Grand Theft Auto V', 'Steam', 'Global', 'Standard', 1499, 'Explore Los Santos and Blaine County.'],
                ['sekiro', 'Sekiro: Shadows Die Twice', 'Steam', 'Global', 'Standard', 2999, 'Master the blade in a challenging action adventure.'],
                ['dark-souls-iii', 'DARK SOULS III', 'Steam', 'Global', 'Standard', 2499, 'Face formidable enemies in a fading kingdom.'],
                ['god-of-war', 'God of War', 'Steam', 'Global', 'Standard', 2499, 'Journey through the Norse realms as Kratos and Atreus.'],
                ['horizon-zero-dawn', 'Horizon Zero Dawn', 'Steam', 'Global', 'Standard', 1999, 'Explore a world ruled by mysterious machines.'],
                ['ghost-of-tsushima', 'Ghost of Tsushima', 'Steam', 'Global', 'Standard', 3999, 'Defend Tsushima in an open-world samurai adventure.'],
                ['death-stranding', 'Death Stranding', 'Steam', 'Global', 'Standard', 1999, 'Reconnect a fractured world on a perilous journey.'],
                ['resident-evil-4', 'Resident Evil 4', 'Steam', 'Global', 'Standard', 2499, 'Survive a rescue mission in a remote European village.'],
                ['resident-evil-village', 'Resident Evil Village', 'Steam', 'Global', 'Standard', 1799, 'Search for your daughter in a village filled with horrors.'],
                ['the-last-of-us-part-i', 'The Last of Us Part I', 'Steam', 'Global', 'Standard', 3499, 'Follow Joel and Ellie across a devastated America.'],
                ['spider-man-remastered', 'Marvel’s Spider-Man Remastered', 'Steam', 'Global', 'Standard', 2999, 'Swing through New York as Spider-Man.'],
                ['god-of-war-ragnarok', 'God of War Ragnarök', 'Steam', 'Global', 'Standard', 3999, 'Journey through the Nine Realms as Ragnarök approaches.'],
                ['assassins-creed-odyssey', 'Assassin’s Creed Odyssey', 'Steam', 'Global', 'Standard', 1499, 'Forge your own path through ancient Greece.'],
                ['assassins-creed-valhalla', 'Assassin’s Creed Valhalla', 'Steam', 'Global', 'Standard', 1999, 'Lead a Viking clan in a journey across England.'],
                ['far-cry-6', 'Far Cry 6', 'Steam', 'Global', 'Standard', 1499, 'Join a revolution on the island of Yara.'],
                ['control', 'Control', 'Steam', 'Global', 'Standard', 1299, 'Uncover the mysteries of the Federal Bureau of Control.'],
                ['alan-wake-2', 'Alan Wake 2', 'Steam', 'Global', 'Standard', 2999, 'Investigate a series of ritualistic murders in Bright Falls.'],
                ['a-plague-tale-requiem', 'A Plague Tale: Requiem', 'Steam', 'Global', 'Standard', 1999, 'Follow Amicia and Hugo on a desperate journey.'],
                ['metro-exodus', 'Metro Exodus', 'Steam', 'Global', 'Standard', 999, 'Travel across post-apocalyptic Russia in search of a new life.'],
                ['dying-light-2', 'Dying Light 2 Stay Human', 'Steam', 'Global', 'Standard', 1999, 'Survive and explore a city overrun by infected.'],
                ['subnautica', 'Subnautica', 'Steam', 'Global', 'Standard', 1299, 'Dive into an alien ocean and uncover its secrets.'],
                ['terraria', 'Terraria', 'Steam', 'Global', 'Standard', 699, 'Dig, build and battle in a sandbox adventure.'],
                ['palworld', 'Palworld', 'Steam', 'Global', 'Standard', 1999, 'Explore an open world and befriend mysterious creatures.'],
                ['valheim', 'Valheim', 'Steam', 'Global', 'Standard', 1299, 'Build and survive in a Viking-inspired world.'],
                ['raft', 'Raft', 'Steam', 'Global', 'Standard', 1199, 'Survive an ocean adventure aboard your own raft.'],
                ['cult-of-the-lamb', 'Cult of the Lamb', 'Steam', 'Global', 'Standard', 1499, 'Build a loyal following in a charming and dark world.'],
                ['dead-cells', 'Dead Cells', 'Steam', 'Global', 'Standard', 1299, 'Fight through a changing castle in a fast-paced roguelite.'],
                ['cuphead', 'Cuphead', 'Steam', 'Global', 'Standard', 1299, 'Face imaginative bosses in a hand-drawn adventure.'],
                ['ori-and-the-will-of-the-wisps', 'Ori and the Will of the Wisps', 'Steam', 'Global', 'Standard', 1499, 'Explore a beautiful world in a moving platform adventure.'],
                ['undertale', 'UNDERTALE', 'Steam', 'Global', 'Standard', 699, 'Meet memorable characters in an unconventional RPG.'],
                ['slay-the-spire', 'Slay the Spire', 'Steam', 'Global', 'Standard', 1299, 'Build a deck and climb an ever-changing spire.'],
                ['balatro', 'Balatro', 'Steam', 'Global', 'Standard', 999, 'Create powerful card combinations in a poker-inspired roguelike.'],
                ['vampire-survivors', 'Vampire Survivors', 'Steam', 'Global', 'Standard', 399, 'Survive waves of monsters and collect powerful upgrades.'],
                ['civilization-vi', 'Sid Meier’s Civilization VI', 'Steam', 'Global', 'Standard', 999, 'Build an empire that stands the test of time.'],
                ['age-of-empires-iv', 'Age of Empires IV', 'Steam', 'Global', 'Standard', 1999, 'Lead historic civilizations through the ages.'],
                ['cities-skylines', 'Cities: Skylines', 'Steam', 'Global', 'Standard', 999, 'Plan and build a thriving modern city.'],
                ['planet-coaster', 'Planet Coaster', 'Steam', 'Global', 'Standard', 999, 'Create and manage the theme park of your dreams.'],
                ['sea-of-thieves', 'Sea of Thieves', 'Steam', 'Global', 'Standard', 1999, 'Sail with your crew in a shared-world pirate adventure.'],
            ] as [$slug, $name, $platform, $region, $edition, $price, $description]) {
                $imageUrl = $slug === 'alan-wake-2'
                    ? $alanWakeImage
                    : "https://cdn.cloudflare.steamstatic.com/steam/apps/{$steamAppIds[$slug]}/library_600x900.jpg";

                $product = Product::firstOrCreate(['slug' => $slug], [
                    ...compact('name', 'platform', 'region', 'edition', 'description'),
                    'image_url' => $imageUrl,
                ]);

                if ($product->image_url === null) {
                    $product->update(['image_url' => $imageUrl]);
                }
                $platformId = ProductKeyPlatform::idFor($product->platform);

                foreach ($sellers->values() as $index => $seller) {
                    $offer = $seller->offers()->firstOrCreate(['product_id' => $product->id], [
                        'price_minor' => $price + $index * 175,
                        'currency' => 'EUR',
                        'status' => OfferStatus::Active,
                    ]);

                    for ($number = 1; $number <= 4 + $index; $number++) {
                        $key = strtoupper("DEMO-{$slug}-{$seller->slug}-{$number}");
                        $fingerprint = ProductKeyFingerprint::make($platformId, $key, $secret);

                        if (! $offer->keys()->where('key_fingerprint', $fingerprint)->exists()) {
                            $offer->keys()->make()->forceFill([
                                'encrypted_key' => Crypt::encryptString($key),
                                'key_fingerprint' => $fingerprint,
                            ])->save();
                        }
                    }
                }
            }
        }, attempts: 3);
    }
}
