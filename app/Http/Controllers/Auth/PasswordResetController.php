<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class PasswordResetController
{
    public function send(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        Password::sendResetLink(['email' => $request->string('email')->lower()->toString()]);

        return response()->json([
            'message' => __('If an account exists for that email, a password reset link will be sent.'),
        ], 202);
    }

    public function create(Request $request, string $token): View
    {
        $email = $request->query('email');

        return view('auth.reset-password', ['email' => is_string($email) ? $email : '', 'token' => $token]);
    }

    public function store(Request $request): Response|View
    {
        $credentials = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        $credentials['email'] = Str::lower($credentials['email']);

        $status = Password::reset($credentials, function (User $user, string $password): void {
            $user->password = $password;
            $user->setRememberToken(Str::random(60));
            $user->save();

            event(new PasswordReset($user));
        });

        if ($status !== Password::PasswordReset) {
            throw ValidationException::withMessages(['email' => __('This password reset link is invalid or expired.')]);
        }

        if ($request->expectsJson()) {
            return response()->noContent();
        }

        return view('auth.reset-password', ['reset' => true]);
    }
}
