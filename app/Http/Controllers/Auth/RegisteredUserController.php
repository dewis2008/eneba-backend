<?php

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class RegisteredUserController
{
    public function store(RegisterRequest $request): Response
    {
        $attributes = $request->validated();

        // Hash the password before creating the account //
        $attributes['password'] = Hash::make($attributes['password']);

        try {
            $user = User::create($attributes);
        } catch (UniqueConstraintViolationException) {
            // Map a concurrent duplicate registration to the email validation error //
            throw ValidationException::withMessages([
                'email' => __('validation.unique', ['attribute' => 'email']),
            ]);
        }

        // Start the browser session and dispatch the registration event //
        Auth::guard('web')->login($user);
        event(new Registered($user));

        return response()->noContent(201);
    }
}
