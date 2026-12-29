<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Transcript;
use App\Services\ShortNoteCheck;
use App\Services\Views\TranscriptViews;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Double-check short notes (since v1.5, Phase 1C), then the views: they are made after the check, so a word the
 * engines disagree on reaches them marked unsure (they never translate a guess). Runs once: what was sent is billed. Sides for
 * which the engine had no room were not sent: another job, with a [$token], goes on with only them. The views do not wait for it, and
 * are made again when it marks a word.
 */
final class ShortNoteCheckJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /** Not in the constructor's list: a job that was queued before it had one has none, and is a first one. */
    public ?string $token = null;

    public function __construct(public readonly string $transcriptId, ?string $token = null)
    {
        $this->token = $token;
    }

    public function handle(ShortNoteCheck $check, TranscriptViews $views): void
    {
        $transcript = Transcript::query()->find($this->transcriptId);
        if ($transcript === null) {
            return;
        }
        $check->run($transcript, $this->token);
        $transcript->refresh();
        if (($transcript->meta['views'] ?? null) === ShortNoteCheck::OLD_VIEWS) {
            rescue(static fn (): array => $views->request($transcript), report: false); // also those that a person asked for by hand
        } elseif ($this->token === null) {
            $views->autoMake($transcript);
        }
    }
}
