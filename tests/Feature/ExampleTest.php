<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_root_redirects_to_the_frontend(): void
    {
        // Set a distinct frontend URL so the redirect target is observable //
        config(['app.frontend_url' => 'https://frontend.example.test']);

        $this->get('/')->assertRedirect('https://frontend.example.test');
    }
}
