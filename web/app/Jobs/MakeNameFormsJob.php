<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Client;
use App\Services\Madad\Pack\NameForms;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Before a call: the new names of a project in the other two alphabets, for the engines that will hear it (NameForms). Runs once for each question. */
final class MakeNameFormsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    /** @param  int  $questions  how many may still follow: the 400 names of a call pack are ten */
    public function __construct(public readonly string $projectId, public readonly int $questions = 10) {}

    public function handle(NameForms $forms): void
    {
        $file = Client::query()->withoutGlobalScopes()->find($this->projectId);
        if ($file !== null && $forms->make($file) > 0 && $this->questions > 1 && NameForms::todo($file)['new'] !== []) {
            self::dispatch($this->projectId, $this->questions - 1); // a project with many names: the next question
        }
    }
}
