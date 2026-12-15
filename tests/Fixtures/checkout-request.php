<?php

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

// Restrict the subprocess to the test environment before submitting checkout //
if (! $app->environment('testing')) {
    throw new RuntimeException('Run this checkout fixture only in the testing environment.');
}

[$buyer, $token] = array_slice($argv, 1);
$request = Request::create('/api/orders', 'POST', server: [
    'HTTP_ACCEPT' => 'application/json',
    'CONTENT_TYPE' => 'application/json',
    'HTTP_IDEMPOTENCY_KEY' => 'checkout-race',
], content: json_encode(['quote_token' => $token], JSON_THROW_ON_ERROR));

$app->instance('request', $request);
Auth::guard('web')->setUser(User::findOrFail($buyer));

// Signal the parent test as soon as the worker reaches the shared product lock //
DB::connection()->beforeExecuting(function (string $sql): void {
    if (str_contains($sql, 'from `products`') && str_ends_with($sql, 'for update')) {
        fwrite(STDOUT, "product-lock\n");
        fflush(STDOUT);
    }
});

$response = $kernel->handle($request);
fwrite(STDOUT, 'status '.$response->getStatusCode()."\n");

if ($response->getStatusCode() >= 500) {
    fwrite(STDERR, $response->getContent());
    exit(1);
}

$kernel->terminate($request, $response);
