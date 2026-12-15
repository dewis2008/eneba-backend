<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BrowserSessionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const API = 'http://localhost:8000';

    private const FRONTEND = 'http://localhost:5173';

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database', 'session.domain' => null, 'session.secure' => false]);
    }

    public function test_cross_origin_preflight_allows_credentials_for_the_configured_frontend(): void
    {
        // Simulate a browser preflight from the configured frontend origin //
        $cookies = [];
        $preflight = [
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token',
        ];

        $this->browserRequest($cookies, 'OPTIONS', '/api/login', headers: $preflight)
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', self::FRONTEND)
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $otherOrigin = 'http://localhost:5555';
        $response = $this->browserRequest($cookies, 'OPTIONS', '/api/login', headers: [
            ...$preflight,
            'HTTP_ORIGIN' => $otherOrigin,
        ]);
        $this->assertNotSame($otherOrigin, $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_browser_uses_csrf_and_a_session_cookie_to_read_its_cart_and_log_out(): void
    {
        // Keep a browser cookie jar so the test observes actual session and CSRF behavior //
        $user = User::factory()->create(['password' => 'original-password']);
        $cartId = $this->createCart($user);
        $cookies = [];
        $credentials = ['email' => $user->email, 'password' => 'original-password'];

        $this->browserRequest($cookies, 'GET', '/sanctum/csrf-cookie')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', self::FRONTEND)
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertCookie('XSRF-TOKEN', encrypted: false)
            ->assertCookie(config('session.cookie'), encrypted: false);
        $this->browserRequest($cookies, 'POST', '/api/login', $credentials, sendCsrfToken: false)
            ->assertStatus(419);
        $this->browserRequest($cookies, 'POST', '/api/login', $credentials)->assertNoContent();

        $this->browserRequest($cookies, 'GET', '/api/me')->assertOk()->assertJsonPath('id', $user->id);
        $this->browserRequest($cookies, 'GET', '/api/carts/'.$cartId)->assertOk()->assertJsonPath('id', $cartId);

        $this->browserRequest($cookies, 'POST', '/api/logout', [])->assertNoContent();
        $this->browserRequest($cookies, 'GET', '/api/carts/'.$cartId)->assertUnauthorized();
    }

    public function test_password_reset_invalidates_an_existing_browser_session(): void
    {
        // Open a session before resetting the password so the old cookies can be checked afterward //
        Notification::fake();
        $user = User::factory()->create(['password' => 'original-password']);
        $cartId = $this->createCart($user);
        $existingSession = [];
        $resetSession = [];

        $this->browserRequest($existingSession, 'GET', '/sanctum/csrf-cookie')->assertNoContent();
        $this->browserRequest($existingSession, 'POST', '/api/login', [
            'email' => $user->email,
            'password' => 'original-password',
        ])->assertNoContent();
        $this->browserRequest($existingSession, 'GET', '/api/carts/'.$cartId)->assertOk();

        $this->browserRequest($resetSession, 'GET', '/sanctum/csrf-cookie')->assertNoContent();
        $this->browserRequest($resetSession, 'POST', '/api/forgot-password', [
            'email' => $user->email,
        ])->assertAccepted();
        $notification = Notification::sent($user, ResetPassword::class)->sole();
        $this->browserRequest($resetSession, 'POST', '/api/reset-password', [
            'email' => $user->email,
            'token' => $notification->token,
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ])->assertNoContent();

        $this->browserRequest($existingSession, 'GET', '/api/carts/'.$cartId)->assertUnauthorized();
    }

    private function createCart(User $user): int
    {
        // Create an owned cart for exercising the stateful route through the browser helper //
        return DB::table('carts')->insertGetId([
            'user_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // Send requests through the HTTP kernel to exercise browser middleware and cookies //
    private function browserRequest(
        array &$cookies,
        string $method,
        string $path,
        ?array $payload = null,
        array $headers = [],
        bool $sendCsrfToken = true,
    ): TestResponse {
        Auth::forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');

        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => self::FRONTEND,
            'HTTP_SEC_FETCH_SITE' => 'same-site',
            ...$headers,
        ];

        if ($payload !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            if ($sendCsrfToken && isset($cookies['XSRF-TOKEN'])) {
                $server['HTTP_X_XSRF_TOKEN'] = $cookies['XSRF-TOKEN'];
            }
        }

        // Laravel skips CSRF validation in the testing environment //
        $environment = $this->app->environment();
        $this->app->instance('env', 'local');
        try {
            $response = $this->call($method, self::API.$path, cookies: $cookies, server: $server,
                content: $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        } finally {
            $this->app->instance('env', $environment);
        }

        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    }
}
