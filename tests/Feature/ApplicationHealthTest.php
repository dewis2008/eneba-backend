<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class ApplicationHealthTest extends TestCase
{
    public function test_health_endpoint_returns_ok(): void
    {
        // Exercise Laravel's health endpoint through the HTTP kernel //
        $this->get('/up')->assertOk();
    }

    public function test_redis_cache_reads_back_a_stored_value(): void
    {
        // Exercise the real Redis store even though the default test cache is an array //
        $cache = Cache::store('redis');
        $key = 'health-check:'.Str::uuid();

        try {
            $cache->put($key, 'healthy', 60);

            $this->assertSame('healthy', $cache->get($key));
        } finally {
            // Remove the unique health-check key even if the assertion fails //
            $cache->forget($key);
        }
    }
}
