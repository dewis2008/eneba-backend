<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\Fluent\AssertableJson;
use Tests\TestCase;

class AccountAuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_registration_starts_an_unverified_buyer_session_and_sends_a_verification_link(): void
    {
        Notification::fake();

        $this->postJson('/api/register', [
            'name' => 'New Buyer',
            'email' => 'New-Buyer@example.test',
            'password' => 'account-password',
            'password_confirmation' => 'account-password',
            'is_admin' => true,
            'email_verified_at' => now()->toDateTimeString(),
        ])->assertCreated();

        $user = User::where('email', 'new-buyer@example.test')->sole();
        $this->assertSame('new-buyer@example.test', $user->email);
        $this->assertTrue(Hash::check('account-password', $user->password));
        $this->assertAuthenticatedAs($user, 'web');
        Notification::assertSentTo($user, VerifyEmail::class);

        $this->getJson('/api/me')->assertOk()->assertJson(fn (AssertableJson $json) => $json
            ->where('id', $user->id)
            ->where('name', 'New Buyer')
            ->where('email', 'new-buyer@example.test')
            ->where('email_verified_at', null)
            ->where('is_admin', false)
            ->where('is_seller', false)
        );
    }

    public function test_registration_rejects_an_existing_email_and_an_unconfirmed_password(): void
    {
        User::factory()->create(['email' => 'existing@example.test']);
        Notification::fake();

        $this->postJson('/api/register', [
            'name' => 'Second User',
            'email' => 'Existing@example.test',
            'password' => 'account-password',
            'password_confirmation' => 'different-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);

        $this->assertDatabaseCount('users', 1);
        $this->assertGuest('web');
        Notification::assertNothingSent();
    }

    public function test_a_signed_verification_link_confirms_the_email_without_starting_a_session(): void
    {
        $user = User::factory()->unverified()->create();
        $url = (new VerifyEmail)->toMail($user)->actionUrl;

        $this->getJson($url)->assertOk();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertGuest('web');
    }

    public function test_a_verification_link_opened_in_the_browser_redirects_to_the_frontend(): void
    {
        config(['app.frontend_url' => 'https://frontend.example.test/']);

        $user = User::factory()->unverified()->create();
        $url = (new VerifyEmail)->toMail($user)->actionUrl;

        $this->get($url)
            ->assertRedirect('https://frontend.example.test/email/verified')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertGuest('web');
    }

    public function test_tampered_expired_and_wrong_email_verification_links_are_rejected(): void
    {
        $user = User::factory()->unverified()->create();
        $url = (new VerifyEmail)->toMail($user)->actionUrl;
        $expired = URL::temporarySignedRoute('verification.verify', now()->subMinute(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
        $wrongEmail = URL::temporarySignedRoute('verification.verify', now()->addMinute(), [
            'id' => $user->id,
            'hash' => sha1('previous@example.test'),
        ]);

        $this->getJson($url.'&changed=1')->assertForbidden();
        $this->getJson($expired)->assertForbidden();
        $this->getJson($wrongEmail)->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_an_unverified_user_can_resend_their_verification_email(): void
    {
        $user = User::factory()->unverified()->create();
        Notification::fake();

        $this->actingAs($user, 'web')->postJson('/api/email/verification-notification')->assertNoContent();

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_login_regenerates_the_session_and_logout_ends_it(): void
    {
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

    public function test_a_password_reset_email_links_to_the_frontend_and_the_token_can_only_be_used_once(): void
    {
        config(['app.frontend_url' => 'https://frontend.example.test/']);

        $user = User::factory()->create([
            'email' => 'buyer+reset@example.test',
            'password' => 'original-password',
        ]);
        $anotherUser = User::factory()->create(['password' => 'different-original']);
        Notification::fake();

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertAccepted();

        $notification = Notification::sent($user, ResetPassword::class)->sole();
        $this->assertSame(
            'https://frontend.example.test/reset-password?token='.$notification->token.'&email=buyer%2Breset%40example.test',
            $notification->toMail($user)->actionUrl,
        );

        $payload = [
            'email' => $user->email,
            'token' => $notification->token,
            'password' => 'changed-password',
            'password_confirmation' => 'changed-password',
        ];

        $this->postJson('/api/reset-password', [...$payload, 'email' => $anotherUser->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
        $this->assertTrue(Hash::check('different-original', $anotherUser->fresh()->password));

        $this->postJson('/api/reset-password', $payload)->assertNoContent();
        $this->assertTrue(Hash::check('changed-password', $user->fresh()->password));

        $this->postJson('/api/reset-password', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
        $this->assertGuest('web');
    }

    public function test_password_reset_requests_use_the_same_response_for_known_and_unknown_accounts(): void
    {
        $user = User::factory()->create();
        Notification::fake();

        $known = $this->postJson('/api/forgot-password', ['email' => $user->email])->assertAccepted();
        $this->postJson('/api/forgot-password', ['email' => 'missing@example.test'])
            ->assertAccepted()
            ->assertExactJson($known->json());

        Notification::assertSentTimes(ResetPassword::class, 1);
    }
}
