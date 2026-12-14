<?php

namespace App\Providers;

use App\Models\User;
use Closure;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Reserve catalog management for administrators //
        Gate::define('manage-finances', fn (User $user): bool => $user->is_admin);
        Gate::define('manage-catalog', fn (User $user): bool => $user->is_admin);
        // Send the reset link to the frontend with the token and email //
        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            $query = http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ], encoding_type: PHP_QUERY_RFC3986);

            return rtrim(Config::string('app.frontend_url'), '/').'/reset-password?'.$query;
        });

        // Limit login attempts by IP and by normalized account within that IP //
        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower($email) : '';

            return [
                Limit::perMinute(30)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('account:'.$email.'|'.$request->ip()),
            ];
        });

        // Share the byte-length and null-byte checks across new passwords //
        Password::defaults(fn () => Password::min(8)->rules([
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && (strlen($value) > 72 || str_contains($value, "\0"))) {
                    $fail(__('The password must be at most 72 bytes and contain no null bytes.'));
                }
            },
        ]));
    }
}
