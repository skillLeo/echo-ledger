<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Madad\Agreed\Draft\PageMaker;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The next step of a page after a call that somebody waits for: read, write or check, and never two of them in one job. It
 * carries an id and nothing that was said. It goes before every new call of the reading queue, because its owner looks at the
 * screen meanwhile.
 */
final class MakePageDraftJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 40;

    public int $maxExceptions = 1;

    public int $timeout = ReadForFactsJob::SECONDS;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $draftId)
    {
        $this->onConnection(ReadForFactsJob::QUEUE)->onQueue(ReadForFactsJob::NEXT);
    }

    public function uniqueId(): string
    {
        return $this->draftId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->draftId))->releaseAfter(15)->expireAfter($this->timeout + 30)];
    }

    public function handle(PageMaker $maker): void
    {
        try {
            $seconds = $maker->step($this->draftId);
        } catch (Throwable $e) {
            // An error can hold a line of the call: only its kind is written down.
            Log::warning('A page after a call was not prepared', ['draft' => $this->draftId, 'error' => $e::class]);
            $maker->gaveUp($this->draftId);

            return;
        }
        $seconds === null ? null : self::dispatch($this->draftId)->delay($seconds === 0 ? null : now()->addSeconds($seconds));
    }
}
