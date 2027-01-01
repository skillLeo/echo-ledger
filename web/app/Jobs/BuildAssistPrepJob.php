<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AssistPrep;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Assist\AssistPrepWork;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Get ready (V23-14): one structured call builds a prep's preparation, or updates it after a correction. On its own
 * queue and connection (config/queue.php `assist-prep`, its own worker in routes/console.php), never the default one,
 * whose single worker also runs 900 s jobs: a prep is ready in seconds.
 */
final class BuildAssistPrepJob implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'assist-prep';

    public int $tries = 2;

    /** Longer than one model request (150 s), so the worker never cuts one off. */
    public int $timeout = 180;

    /**
     * @param  string  $mode  `build` or `correct`
     * @param  string|null  $build  the build it runs (`assist_preps.prep_build_id`): another id means a later Get ready
     *                              took over, and this job does nothing
     * @param  int|null  $accountId  whose prep it is: the job, with what they typed, goes when their account is erased (WhoseJob)
     */
    public function __construct(public readonly string $prepId, public readonly string $mode, public readonly ?string $correction = null, public readonly ?string $build = null, public readonly ?int $accountId = null)
    {
        $this->onConnection(self::QUEUE)->onQueue(self::QUEUE);
    }

    public function handle(AssistPrepWork $work): void
    {
        // Without the workspace scope only (no request here); a deleted prep stays out.
        $prep = AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->find($this->prepId);
        if (! $prep instanceof AssistPrep || $prep->prep_status !== 'building' || $prep->prep_build_id !== $this->build) {
            return;
        }
        $work->build($prep, $this->mode, $this->correction, $this->build);
    }

    public function failed(?Throwable $e): void
    {
        AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->whereKey($this->prepId)->where('prep_status', 'building')->where('prep_build_id', $this->build)
            ->update(['prep_status' => 'failed', 'prep_error' => 'prep_unavailable']);
    }
}
