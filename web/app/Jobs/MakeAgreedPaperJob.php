<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Madad\Papers\AgreedPapers;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Makes the PDF of a page after a call, once everybody said yes (AgreedPapers). It is sent after every answer and does nothing
 * for a page that is not agreed; sent twice it makes one file.
 */
final class MakeAgreedPaperJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    /** One of them waits for a page, however often it is asked for. One that began may have read the page before the last yes. */
    public int $uniqueFor = 600;

    /** @var list<int> */
    public array $backoff = [5, 60, 600, 3600];

    public function __construct(public readonly string $pageId, public readonly string $projectId, public readonly int $workspaceId, public readonly int $userId) {}

    public function uniqueId(): string
    {
        return $this->pageId;
    }

    public function handle(AgreedPapers $papers): void
    {
        $papers->make($this->pageId, $this->projectId, $this->workspaceId, $this->userId);
    }
}
