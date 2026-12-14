<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ProductKeyPlatform
{
    public static function idFor(string $platform): int
    {
        // Resolve the platform using the same collation as the catalog //
        $matchingPlatform = DB::table('product_key_platforms')->where('name', $platform);
        $id = $matchingPlatform->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        DB::table('product_key_platforms')->insertOrIgnore(['name' => $platform]);

        // Read a concurrently inserted platform even when the transaction snapshot predates it //
        return (int) $matchingPlatform->lockForUpdate()->soleValue('id');
    }
}
