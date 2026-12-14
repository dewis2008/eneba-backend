<?php

namespace App\Services;

use App\Enums\OfferStatus;
use App\Models\Offer;
use App\Models\Product;
use App\Models\ProductKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

class ProductKeyInventory
{
    public static function platformIdentifier(string $platform): string
    {
        return mb_strtoupper(Str::trim($platform), 'UTF-8');
    }

    public static function keyValue(#[SensitiveParameter] mixed $input): ?string
    {
        if (! is_string($input)) {
            return null;
        }

        $key = Str::trim($input);

        return $key !== '' && strlen($key) <= 255 && preg_match('/\p{Cc}/u', $key) === 0
            ? $key
            : null;
    }

    public function store(Offer $offer, #[SensitiveParameter] string $key): ProductKey
    {
        try {
            return $this->write($offer, fn (Offer $locked, string $platform, string $secret) => $this->create($locked, $platform, $secret, $key));
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This key is already in inventory for this platform.');
        }
    }

    /** @param array<int, string|null> $rows */
    public function import(Offer $offer, #[SensitiveParameter] array $rows): array
    {
        return $this->write($offer, function (Offer $locked, string $platform, string $secret) use ($rows): array {
            $imported = 0;
            $rejected = [];

            foreach ($rows as $number => $row) {
                $key = self::keyValue($row);

                if ($key === null) {
                    $rejected[] = ['row' => $number, 'reason' => 'invalid'];

                    continue;
                }

                try {
                    $this->create($locked, $platform, $secret, $key);
                    $imported++;
                } catch (UniqueConstraintViolationException) {
                    $rejected[] = ['row' => $number, 'reason' => 'duplicate'];
                }
            }

            return ['imported' => $imported, 'rejected' => $rejected];
        });
    }

    private function write(Offer $offer, Closure $insert): ProductKey|array
    {
        return DB::transaction(function () use ($offer, $insert): ProductKey|array {
            $product = Product::lockForUpdate()->findOrFail($offer->product_id);
            $locked = Offer::lockForUpdate()->findOrFail($offer->id);
            abort_if($locked->status === OfferStatus::Archived, 409, 'Archived offers cannot accept new keys.');

            $configured = config('inventory.hmac_secret');
            $secret = is_string($configured) && str_starts_with($configured, 'base64:')
                ? base64_decode(substr($configured, 7), strict: true)
                : false;
            abort_unless(
                $secret !== false && strlen($secret) === 32 && ! hash_equals(Crypt::getKey(), $secret),
                503,
                'Product key inventory writes are unavailable.',
            );

            return $insert($locked, self::platformIdentifier($product->platform), $secret);
        }, attempts: 3);
    }

    private function create(
        Offer $offer,
        string $platform,
        #[SensitiveParameter] string $secret,
        #[SensitiveParameter] string $key,
    ): ProductKey {
        $message = json_encode([$platform, mb_strtoupper($key, 'UTF-8')], JSON_THROW_ON_ERROR);
        $record = $offer->keys()->make();
        $record->encrypted_key = Crypt::encryptString($key);
        $record->key_fingerprint = hash_hmac('sha256', $message, $secret, binary: true);
        $record->save();

        return $record;
    }
}
