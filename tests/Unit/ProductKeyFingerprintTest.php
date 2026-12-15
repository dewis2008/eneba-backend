<?php

namespace Tests\Unit;

use App\Services\ProductKeyFingerprint;
use PHPUnit\Framework\TestCase;

class ProductKeyFingerprintTest extends TestCase
{
    public function test_fingerprints_match_case_insensitively_on_the_same_platform(): void
    {
        $secret = str_repeat('a', 32);
        $fingerprint = ProductKeyFingerprint::make(1, 'DEMO-KEY', $secret);

        $this->assertSame(32, strlen($fingerprint));
        $this->assertSame($fingerprint, ProductKeyFingerprint::make(1, 'demo-key', $secret));
        $this->assertNotSame($fingerprint, ProductKeyFingerprint::make(2, 'demo-key', $secret));
        $this->assertNotSame($fingerprint, ProductKeyFingerprint::make(1, 'demo-key', str_repeat('b', 32)));
    }
}
