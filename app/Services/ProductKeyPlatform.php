<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ProductKeyPlatform
{
    public static function idFor(string $platform): int
    {
        $matchingPlatform = DB::table('product_key_platforms')->where('name', $platform);
        $id = $matchingPlatform->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        DB::table('product_key_platforms')->insertOrIgnore(['name' => $platform]);

        // See a platform inserted by a concurrent transaction even if our snapshot predates it.
        return (int) $matchingPlatform->lockForUpdate()->soleValue('id');
    }
}
