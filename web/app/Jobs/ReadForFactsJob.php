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

    /** The next part of a long call goes before every new one: what was read of it is paid, and it must not wait too long. */
    public const NEXT = 'madad-reading-next';

    /** A question may take 300 s; no job runs longer than this. */
    public const SECONDS = 420;

    /** Behind another job of the same file it only waits; an error of its own ends it (it is caught, so there is none). */
    public int $tries = 40;

    public int $maxExceptions = 1;

    public int $timeout = self::SECONDS;

    /** A lock that a lost job left behind ends by itself. */
    public int $uniqueFor = 3600;

    /** @param  Going|null  $going  a call that is being read, and its next part */
    public function __construct(public readonly string $clientId, public readonly int $workspaceId, public readonly int $userId, public readonly ?array $going = null)
    {
        $this->onConnection(self::QUEUE)->onQueue($going === null ? self::QUEUE : self::NEXT);
    }

    /** One job that looks for the next call is enough for a file. The next part of a call is never left out for it. */
    public function uniqueId(): string
    {
        return $this->going['key'] ?? $this->clientId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->clientId))->releaseAfter(30)->expireAfter($this->timeout + 30)];
    }

    public function handle(ReadForFacts $reading): void
    {
        try {
            $reading->next($this->clientId, $this->workspaceId, $this->userId, $this->going);
        } catch (Throwable $e) {
            // An error can hold a line of the call: only its kind is written down, and the job does not count as failed.
            Log::warning('Reading for facts stopped', ['file' => $this->clientId, 'error' => $e::class]);
        }
    }
}
