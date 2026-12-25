<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\ReadForFacts;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the next call of one file for facts, or the next part of a long one (App\Services\Madad\Reading\ReadForFacts). It
 * carries ids and nothing that was said, and one of a file runs at a time. Its own queue: a question to the model can take
 * five minutes, and nobody's transcript waits behind it.
 *
 * @phpstan-import-type Going from CallReader
 */
final class ReadForFactsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** The connection and the queue on it (config/queue.php), with their own worker (routes/console.php). */
    public const QUEUE = 'madad-reading';

    /**
     * This goes before every new call: the next part of a long one, for what was read of it is paid and must not wait too
     * long; and corrected words, for nothing of their call is shown until code has looked at them, which takes a moment.
     */
    public const NEXT = 'madad-reading-next';

    /** A question may take 300 s; no job runs longer than this. */
    public const SECONDS = 420;

    /** Behind another job of the same file it only waits; an error of its own ends it (it is caught, so there is none). */
    public int $tries = 40;

    public int $maxExceptions = 1;

    public int $timeout = self::SECONDS;

    /** A lock that a lost job left behind ends by itself. */
    public int $uniqueFor = 3600;

    /**
     * @param  Going|null  $going  a call that is being read, and its next part
     * @param  bool  $look  only for corrected words: nothing is asked or paid
     */
    public function __construct(public readonly string $clientId, public readonly int $workspaceId, public readonly int $userId, public readonly ?array $going = null, public readonly bool $look = false)
    {
        $this->onConnection(self::QUEUE)->onQueue($going === null && ! $look ? self::QUEUE : self::NEXT);
    }

    /** One job that looks for the next call is enough for a file. A next part and corrected words are never left out for it. */
    public function uniqueId(): string
    {
        return $this->going['key'] ?? $this->clientId.($this->look ? ':look' : '');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // The door locks the file while a look is saved; it need not wait for a question that is being answered.
        return $this->look ? [] : [(new WithoutOverlapping($this->clientId))->releaseAfter(30)->expireAfter($this->timeout + 30)];
    }

    public function handle(ReadForFacts $reading): void
    {
        try {
            $reading->next($this->clientId, $this->workspaceId, $this->userId, $this->going, $this->look);
        } catch (Throwable $e) {
            // An error can hold a line of the call: only its kind is written down, and the job does not count as failed.
            Log::warning('Reading for facts stopped', ['file' => $this->clientId, 'error' => $e::class]);
        }
    }
}
