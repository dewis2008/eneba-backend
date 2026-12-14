<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use SensitiveParameter;

class ProductKeyFingerprint
{
    public static function secret(): ?string
    {
        $configured = config('inventory.hmac_secret');
        $secret = is_string($configured) && str_starts_with($configured, 'base64:')
            ? base64_decode(substr($configured, 7), strict: true)
            : false;

        // Require a 32-byte fingerprint secret distinct from the encryption key //
        return $secret !== false && strlen($secret) === 32 && ! hash_equals(Crypt::getKey(), $secret)
            ? $secret
            : null;
    }

    public static function make(
        int|string $platform,
        #[SensitiveParameter] string $key,
        #[SensitiveParameter] string $secret,
    ): string {
        // Include the platform and uppercase key in the fingerprint for platform-wide deduplication //
        $message = json_encode([$platform, mb_strtoupper($key, 'UTF-8')], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $message, $secret, binary: true);
    }
}
