<?php

namespace App\Services;

use App\Enums\OfferStatus;
use App\Enums\ProductKeyStatus;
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
    public static function keyValue(#[SensitiveParameter] mixed $input): ?string
    {
        if (! is_string($input)) {
            return null;
        }

        // Normalize manual and CSV entries before applying the same byte and character checks //
        $key = Str::trim($input);

        return $key !== '' && strlen($key) <= 255 && preg_match('/\p{Cc}/u', $key) === 0
            ? $key
            : null;
    }

    public function store(Offer $offer, #[SensitiveParameter] string $key): ProductKey
    {
        try {
            return $this->write(
                $offer,
                fn (Offer $locked, int $platformId, string $secret) => $this->create($locked, $platformId, $secret, $key),
            );
        } catch (UniqueConstraintViolationException) {
            // Return a conflict when the fingerprint is already in inventory on this platform //
            abort(409, 'This key is already in inventory for this platform.');
        }
    }

    /** @param array<int, string|null> $rows */
    public function import(Offer $offer, #[SensitiveParameter] array $rows): array
    {
        return $this->write($offer, function (Offer $locked, int $platformId, string $secret) use ($rows): array {
            $imported = 0;
            $rejected = [];

            // Record per-row failures while continuing with the rest of the batch //
            foreach ($rows as $number => $row) {
                $key = self::keyValue($row);

                if ($key === null) {
                    $rejected[] = ['row' => $number, 'reason' => 'invalid'];

                    continue;
                }

                try {
                    $this->create($locked, $platformId, $secret, $key);
                    $imported++;
                } catch (UniqueConstraintViolationException) {
                    $rejected[] = ['row' => $number, 'reason' => 'duplicate'];
                }
            }

            return ['imported' => $imported, 'rejected' => $rejected];
        });
    }

    public function deactivate(Offer $offer, string $keyId): void
    {
        DB::transaction(function () use ($offer, $keyId): void {
            // Keep the lookup scoped to this offer and lock the key before checking its assignment //
            $record = $offer->keys()->lockForUpdate()->findOrFail($keyId);
            abort_if(
                $record->order_item_id !== null
                    || ! in_array($record->status, [ProductKeyStatus::Available, ProductKeyStatus::Inactive], true),
                409,
                'Only available, unassigned keys can be deactivated.',
            );

            // Skip the write if the key is already inactive //
            if ($record->status === ProductKeyStatus::Available) {
                $record->status = ProductKeyStatus::Inactive;
                $record->save();
            }
        }, attempts: 3);
    }

    private function write(Offer $offer, Closure $insert): ProductKey|array
    {
        return DB::transaction(function () use ($offer, $insert): ProductKey|array {
            // Lock the product before the offer to protect the platform used for the fingerprint //
            $product = Product::query()->lockForUpdate()->findOrFail($offer->product_id);
            $locked = Offer::query()->lockForUpdate()->findOrFail($offer->id);
            abort_if($locked->status === OfferStatus::Archived, 409, 'Archived offers cannot accept new keys.');

            // Require the independent fingerprint secret before inserting inventory //
            $secret = ProductKeyFingerprint::secret();
            abort_if($secret === null, 503, 'Product key inventory writes are unavailable.');

            return $insert($locked, ProductKeyPlatform::idFor($product->platform), $secret);
        }, attempts: 3);
    }

    private function create(
        Offer $offer,
        int $platformId,
        #[SensitiveParameter] string $secret,
        #[SensitiveParameter] string $key,
    ): ProductKey {
        // Store the encrypted key and its separate duplicate-check fingerprint //
        $record = $offer->keys()->make();
        $record->encrypted_key = Crypt::encryptString($key);
        $record->key_fingerprint = ProductKeyFingerprint::make($platformId, $key, $secret);
        $record->save();

        return $record;
    }
}
