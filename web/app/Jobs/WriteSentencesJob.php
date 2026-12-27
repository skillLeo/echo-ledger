<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Client;
use App\Services\Madad\Pack\Sentences;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Before a call: the sentences for the page of one project (Sentences). It asks once, and only when they are not there yet. */
final class WriteSentencesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public readonly string $projectId) {}

    public function handle(Sentences $sentences): void
    {
        $file = Client::query()->withoutGlobalScopes()->find($this->projectId);
        if ($file !== null) {
            $sentences->write($file);
        }
    }
}
