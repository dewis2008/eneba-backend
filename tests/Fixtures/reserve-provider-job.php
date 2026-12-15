<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')) {
    throw new RuntimeException('Run this queue fixture only in the testing environment.');
}

// Reserve an accepted webhook job in the database queue to simulate an interrupted worker //
$job = Queue::connection('database')->pop($argv[1]);

if ($job === null) {
    throw new RuntimeException('The worker found no accepted event to reserve.');
}

// Exit before handling or acknowledging the reserved job //
fwrite(STDOUT, $job->getJobId()."\n");
