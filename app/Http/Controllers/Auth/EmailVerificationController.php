<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;

class EmailVerificationController
{
    public function verify(Request $request, int $id, string $hash): JsonResponse|RedirectResponse
    {
        // Resolve the user identified by the signed verification link //
        $user = User::query()->findOrFail($id);

        // Check that the link still matches the account email //
        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

        // Dispatch the verification event only when the account becomes verified //
        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        // Return JSON to API clients and redirect browser requests to the frontend //
        if ($request->expectsJson()) {
            return response()->json(['message' => __('Your email address is verified.')]);
        }

        return redirect()->away(
            rtrim(Config::string('app.frontend_url'), '/').'/email/verified',
            headers: ['Referrer-Policy' => 'no-referrer'],
        );
    }

    public function send(Request $request): Response
    {
        $user = $request->user();

        // Resend the verification link only while the email is unverified //
        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return response()->noContent();
    }
}
