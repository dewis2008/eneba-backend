<?php

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\SendPasswordResetLinkRequest;
use App\Services\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class PasswordResetController
{
    public function send(SendPasswordResetLinkRequest $request, PasswordResetService $passwordReset): JsonResponse
    {
        $validated = $request->validated();

        $passwordReset->sendLink($validated['email']);

        // Use the same accepted response for known and unknown accounts //
        return response()->json([
            'message' => __('If an account exists for that email, a password reset link will be sent.'),
        ], 202);
    }

    public function store(ResetPasswordRequest $request, PasswordResetService $passwordReset): Response
    {
        $credentials = $request->validated();

        // Return a validation error when the reset token is invalid or expired //
        if (! $passwordReset->reset($credentials['email'], $credentials['token'], $credentials['password'])) {
            throw ValidationException::withMessages(['email' => __('This password reset link is invalid or expired.')]);
        }

        return response()->noContent();
    }
}
