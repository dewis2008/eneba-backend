<?php

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthenticatedSessionController
{
    // Return the account fields needed by the signed-in frontend //
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            ...$user->only(['id', 'name', 'email', 'email_verified_at', 'is_admin']),
            'is_seller' => $user->sellers()->exists(),
        ]);
    }

    public function store(LoginRequest $request): Response
    {
        $credentials = $request->validated();

        // Normalize email the same way as registration //
        $credentials['email'] = Str::lower($credentials['email']);

        // Authenticate using the browser session //
        if (! Auth::guard('web')->attempt($credentials)) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        return response()->noContent();
    }

    public function destroy(Request $request): Response
    {
        Auth::guard('web')->logout();

        // Clear the session and rotate the CSRF token after logout //
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
