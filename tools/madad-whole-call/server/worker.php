<?php

declare(strict_types=1);

// Reads finished calls and papers beside the server, as the live server's workers do. Only in the owner's own trial
// (MADAD_ALL_ON): a second program that writes into the same file, so no played call has it.

use App\Jobs\ReadForFactsJob;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/** @var Application $app */
$app = require __DIR__.'/start.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
while (true) {
    $kernel->call('queue:work', ['connection' => ReadForFactsJob::QUEUE, '--queue' => ReadForFactsJob::NEXT.','.ReadForFactsJob::QUEUE, '--stop-when-empty' => true, '--tries' => 1, '--timeout' => ReadForFactsJob::SECONDS]);
    $kernel->call('queue:work', ['--stop-when-empty' => true, '--tries' => 3, '--timeout' => 600]);
    sleep(3);
}
