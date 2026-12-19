<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AssistLibraryFile;
use App\Models\AssistPrepItem;
use App\Services\Assist\AssistPrepWork;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a prep's PDF or photo, or a saved CV's (V23-14), through the model, on the prep's own queue.
 */
final class ReadAssistPrepItemJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(public readonly string $id, public readonly bool $library = false)
    {
        $this->onConnection(BuildAssistPrepJob::QUEUE)->onQueue(BuildAssistPrepJob::QUEUE);
    }

    public function handle(AssistPrepWork $work): void
    {
        if ($this->library) {
            $file = AssistLibraryFile::query()->withoutGlobalScopes()->find($this->id);
            if ($file instanceof AssistLibraryFile && $file->status === 'reading') {
                $work->readLibraryFile($file);
            }

            return;
        }
        $item = AssistPrepItem::query()->withoutGlobalScopes()->find($this->id);
        if ($item instanceof AssistPrepItem && $item->status === 'reading') {
            $work->readItem($item);
        }
    }
}
