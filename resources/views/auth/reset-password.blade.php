<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Reset password</title>
</head>
<body>
    <main>
        <h1>Reset password</h1>
        @if ($reset ?? false)
            <p>Your password has been reset. You can now sign in with your new password.</p>
        @else
            @if ($errors->any())
                <ul role="alert">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
            <form method="post" action="{{ route('password.update') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <p>
                    <label for="email">Email address</label>
                    <input id="email" name="email" type="email" autocomplete="email" value="{{ old('email', $email) }}" required>
                </p>
                <p>
                    <label for="password">New password</label>
                    <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required>
                </p>
                <p>
                    <label for="password_confirmation">Confirm new password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" required>
                </p>
                <button type="submit">Reset password</button>
            </form>
        @endif
    </main>
</body>
</html>
