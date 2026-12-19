<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AssistLibraryFile;
use App\Models\AssistPrepItem;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Assist\AssistPrepWork;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads a prep's PDF or photo, or a saved CV's (V23-14), through the model, on the prep's own queue; or makes a long
 * bubble's digest ([$digest]).
 */
final class ReadAssistPrepItemJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(public readonly string $id, public readonly bool $library = false, public readonly bool $digest = false)
    {
        $this->onConnection(BuildAssistPrepJob::QUEUE)->onQueue(BuildAssistPrepJob::QUEUE);
    }

    public function handle(AssistPrepWork $work): void
    {
        if ($this->library) {
            $file = AssistLibraryFile::query()->withoutGlobalScope(WorkspaceScope::class)->find($this->id);
            if ($file instanceof AssistLibraryFile && $file->status === 'reading') {
                $work->readLibraryFile($file);
            }

            return;
        }
        $item = AssistPrepItem::query()->withoutGlobalScope(WorkspaceScope::class)->find($this->id);
        if (! $item instanceof AssistPrepItem) {
            return;
        }
        if ($this->digest) {
            $work->digestItem($item);
        } elseif ($item->status === 'reading') {
            $work->readItem($item);
        }
    }

    /** A read that failed for good (its tries used, or timed out) shows as unreadable, never as reading forever. */
    public function failed(?Throwable $e): void
    {
        if ($this->digest) {
            return;
        }
        $query = $this->library ? AssistLibraryFile::query() : AssistPrepItem::query();
        $row = $query->withoutGlobalScope(WorkspaceScope::class)->whereKey($this->id)->where('status', 'reading')->first();
        $row?->forceFill(['status' => 'failed', 'error' => 'file_unreadable'])->save();
    }
}
