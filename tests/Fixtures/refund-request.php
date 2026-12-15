<?php

use App\Jobs\SubmitStripeRefund;
use App\Models\User;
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
    throw new RuntimeException('Run this refund fixture only in the testing environment.');
}

[$admin, $order, $item, $key] = array_slice($argv, 1);
$request = Request::create("/api/admin/orders/{$order}/refunds", 'POST', server: [
    'HTTP_ACCEPT' => 'application/json',
    'CONTENT_TYPE' => 'application/json',
    'HTTP_IDEMPOTENCY_KEY' => $key,
], content: json_encode(['items' => [['order_item_id' => (int) $item, 'amount_minor' => 450]]], JSON_THROW_ON_ERROR));

$app->instance('request', $request);
config(['services.stripe.secret' => 'sk_test_fixture']);
// Observe the refund reservation without submitting it to the provider //
Queue::fake([SubmitStripeRefund::class]);
Auth::guard('web')->setUser(User::findOrFail($admin));

// Signal the parent test before this worker waits on the payment lock //
DB::connection()->beforeExecuting(function (string $sql): void {
    if (str_contains($sql, 'from '.chr(96).'payments'.chr(96)) && str_ends_with($sql, 'for update')) {
        fwrite(STDOUT, "payment-lock\n");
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
