<?php

use App\Services\ProductKeyFingerprint;
use App\Services\ProductKeyPlatform;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits schema changes separately, so a failed rehash must be retryable //
        if (! Schema::hasTable('product_key_platforms')) {
            // Reuse the catalog platform collation for duplicate detection //
            $platform = collect(Schema::getColumns('products'))->firstWhere('name', 'platform');

            Schema::create('product_key_platforms', function (Blueprint $table) use ($platform): void {
                $table->id();
                $table->string('name', 50)->collation($platform['collation'])->unique();
            });
        }

        $this->rehash(ProductKeyPlatform::idFor(...));
    }

    public function down(): void
    {
        // Restore the legacy fingerprint before dropping platform IDs //
        $this->rehash(fn (string $platform): string => mb_strtoupper(Str::trim($platform), 'UTF-8'));

        Schema::dropIfExists('product_key_platforms');
    }

    private function rehash(Closure $platformIdentifier): void
    {
        // Include every key status when rebuilding fingerprints //
        $keys = DB::table('product_keys')
            ->join('offers', 'offers.id', '=', 'product_keys.offer_id')
            ->join('products', 'products.id', '=', 'offers.product_id')
            ->select('product_keys.id', 'product_keys.encrypted_key', 'products.platform');

        if (! $keys->exists()) {
            return;
        }

        $secret = ProductKeyFingerprint::secret()
            ?? throw new RuntimeException('Configure the product key HMAC secret before migrating existing inventory.');

        try {
            // Roll back every fingerprint change if a duplicate is found //
            DB::transaction(function () use ($keys, $platformIdentifier, $secret): void {
                foreach ($keys->lazyById(500, 'product_keys.id', 'id') as $key) {
                    DB::table('product_keys')->where('id', $key->id)->update([
                        'key_fingerprint' => ProductKeyFingerprint::make(
                            $platformIdentifier($key->platform),
                            Crypt::decryptString($key->encrypted_key),
                            $secret,
                        ),
                    ]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('Existing inventory contains duplicate keys for the same platform. Resolve the duplicates before retrying the migration.');
        }
    }
};
