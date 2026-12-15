<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AccountAuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_registration_starts_a_buyer_session(): void
    {
        $this->postJson('/api/register', [
            'name' => 'New Buyer',
            'email' => 'buyer@example.test',
            'password' => 'simple-password',
            'password_confirmation' => 'simple-password',
        ])->assertCreated();

        $user = User::where('email', 'buyer@example.test')->sole();
        $this->assertAuthenticatedAs($user, 'web');
        $this->getJson('/api/me')->assertExactJson([
            'id' => $user->id,
            'name' => 'New Buyer',
            'email' => 'buyer@example.test',
        ]);
    }

    public function test_registration_rejects_an_existing_email_and_an_unconfirmed_password(): void
    {
        // Start with an existing user to exercise email uniqueness and password confirmation //
        User::factory()->create(['email' => 'existing@example.test']);

        $this->postJson('/api/register', [
            'name' => 'Second User',
            'email' => 'Existing@example.test',
            'password' => 'account-password',
            'password_confirmation' => 'different-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);

        $this->assertDatabaseCount('users', 1);
        $this->assertGuest('web');
    }

    public function test_registration_hashes_the_exact_password_entered(): void
    {
        // Submit a password that already resembles a hash and verify registration still hashes it //
        $password = Hash::make('sample-password');

        $this->postJson('/api/register', [
            'name' => 'New Buyer',
            'email' => 'buyer@example.test',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertCreated();

        $user = User::where('email', 'buyer@example.test')->sole();
        $this->assertTrue(Hash::check($password, $user->password));
    }

    public function test_login_regenerates_the_session_and_logout_ends_it(): void
    {
        // Start with a known password so session changes can be observed through login and logout //
        $user = User::factory()->create(['password' => 'original-password']);
        $this->withSession(['initiated' => true]);
        $guestSessionId = session()->getId();

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'original-password',
        ])->assertNoContent();

        $this->assertNotSame($guestSessionId, session()->getId());
        $this->assertAuthenticatedAs($user, 'web');
        $this->getJson('/api/user')->assertOk()->assertJsonPath('id', $user->id);

        $signedInSessionId = session()->getId();
        $this->postJson('/api/logout')->assertNoContent();

        $this->assertNotSame($signedInSessionId, session()->getId());
        $this->assertGuest('web');
        $this->get('/api/me')->assertUnauthorized();
    }

    public function test_invalid_login_attempts_are_rate_limited(): void
    {
        // Repeat invalid credentials against the same account and client //
        $user = User::factory()->create(['email' => 'rate-limit@example.test']);
        $payload = ['email' => $user->email, 'password' => 'wrong-password'];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/login', $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('email');
        }

        $this->postJson('/api/login', $payload)->assertTooManyRequests();
        $this->assertGuest('web');
    }
}
