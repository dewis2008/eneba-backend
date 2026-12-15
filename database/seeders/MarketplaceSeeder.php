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

            foreach ([
                ['hades', 'Hades', 'Steam', 'Global', 'Standard', 1299, 'Battle through the Underworld as the son of Hades.'],
                ['hollow-knight', 'Hollow Knight', 'Steam', 'Global', 'Standard', 849, 'Explore a forgotten kingdom beneath Dirtmouth.'],
                ['stardew-valley', 'Stardew Valley', 'Steam', 'Global', 'Standard', 999, 'Restore a family farm and get to know Pelican Town.'],
                ['celeste', 'Celeste', 'Steam', 'Europe', 'Standard', 749, 'Climb a mountain in a precision platformer about perseverance.'],
                ['disco-elysium', 'Disco Elysium', 'GOG', 'Global', 'The Final Cut', 1199, 'Investigate a murder as a detective in the city of Revachol.'],
                ['cyberpunk-2077', 'Cyberpunk 2077', 'GOG', 'Europe', 'Ultimate Edition', 3699, 'Explore Night City in an open-world role-playing game.'],
                ['doom-eternal', 'DOOM Eternal', 'Xbox', 'Europe', 'Deluxe Edition', 1799, 'Fight your way through a demonic invasion on Earth.'],
                ['outer-wilds', 'Outer Wilds', 'Steam', 'Global', 'Archaeologist Edition', 1499, 'Explore a solar system caught in a repeating time loop.'],
            ] as [$slug, $name, $platform, $region, $edition, $price, $description]) {
                $product = Product::firstOrCreate(['slug' => $slug], compact('name', 'platform', 'region', 'edition', 'description'));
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
