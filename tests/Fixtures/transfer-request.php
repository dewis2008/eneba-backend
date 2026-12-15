<?php

use App\Jobs\SubmitStripeTransfer;
use App\Models\User;
use App\Services\StripeConnectGateway;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (! $app->environment('testing')) {
    throw new RuntimeException('Run this transfer fixture only in the testing environment.');
}

[$owner, $seller] = array_slice($argv, 1);
$request = Request::create("/api/sellers/{$seller}/transfers", 'POST', server: [
    'HTTP_ACCEPT' => 'application/json',
    'CONTENT_TYPE' => 'application/json',
], content: '{"amount_minor":700,"currency":"EUR"}');

$app->instance('request', $request);
// Provide a transfer-capable account while the subprocess runs without Stripe //
$app->instance(StripeConnectGateway::class, new class extends StripeConnectGateway
{
    public function accountStatus(string $accountId): array
    {
        return ['account_id' => $accountId, 'transfers_enabled' => true];
    }
});
Queue::fake([SubmitStripeTransfer::class]);
Auth::guard('web')->setUser(User::findOrFail($owner));

// Signal when the request reaches the seller lock used to protect its balance //
DB::connection()->beforeExecuting(function (string $sql): void {
    if (str_contains($sql, 'from '.chr(96).'sellers'.chr(96)) && str_ends_with($sql, 'for update')) {
        fwrite(STDOUT, "seller-lock\n");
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
