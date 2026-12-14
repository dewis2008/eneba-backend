<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class ApplicationHealthTest extends TestCase
{
    public function test_health_endpoint_returns_ok(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_redis_cache_reads_back_a_stored_value(): void
    {
        $cache = Cache::store('redis');
        $key = 'health-check:'.Str::uuid();

        try {
            $cache->put($key, 'healthy', 60);

            $this->assertSame('healthy', $cache->get($key));
        } finally {
            $cache->forget($key);
        }
    }
}
