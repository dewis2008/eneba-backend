<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Closure;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class PasswordResetController
{
    public function send(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        $email = $request->string('email')->lower()->toString();

        $this->withLockedAccount($email, fn () => Password::sendResetLink(['email' => $email]));

        return response()->json([
            'message' => __('If an account exists for that email, a password reset link will be sent.'),
        ], 202);
    }

    public function store(Request $request): Response
    {
        $credentials = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        $credentials['email'] = Str::lower($credentials['email']);

        $status = $this->withLockedAccount($credentials['email'], function () use ($credentials): string {
            return Password::reset($credentials, function (User $user, string $password): void {
                $user->password = Hash::make($password);
                $user->setRememberToken(Str::random(60));
                $user->save();

                event(new PasswordReset($user));
            });
        });

        if ($status !== Password::PasswordReset) {
            throw ValidationException::withMessages(['email' => __('This password reset link is invalid or expired.')]);
        }

        return response()->noContent();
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
