<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use SensitiveParameter;

class PasswordResetService
{
    public function sendLink(string $email): void
    {
        $email = Str::lower($email);

        $this->withLockedAccount($email, fn () => Password::sendResetLink(['email' => $email]));
    }

    public function reset(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): bool
    {
        $email = Str::lower($email);
        $credentials = ['email' => $email, 'token' => $token, 'password' => $password];

        $status = $this->withLockedAccount($email, function () use ($credentials): string {
            return Password::reset($credentials, function (User $user, string $password): void {
                $user->password = Hash::make($password);
                $user->setRememberToken(Str::random(60));
                $user->save();

                event(new PasswordReset($user));
            });
        });

        return $status === Password::PasswordReset;
    }

    private function withLockedAccount(string $email, Closure $operation): string
    {
        return DB::transaction(function () use ($email, $operation): string {
            // Serialize reset token issuance and consumption for the same account.
            User::where('email', $email)->lockForUpdate()->first(['id']);

            return $operation();
        });
    }
}
