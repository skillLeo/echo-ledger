<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CaptureSession;
use App\Models\Screen;
use App\Services\Screens\ScreenDescriptions;
use App\Services\Usage\PaidCall;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads the text and a one-line description of a screen moment with Claude Haiku (v1.5). Once: a failure leaves both
 * empty. A copy ("Save to my library") names its original, whose answer it takes when there is one.
 */
final class DescribeScreenJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly string $screenId, public readonly ?string $copyOf = null) {}

    public function handle(ScreenDescriptions $descriptions): void
    {
        $screen = Screen::query()->withoutGlobalScopes()->find($this->screenId);
        if ($screen instanceof Screen && $screen->described_at === null) {
            // A try that may have cost without an answer is billed to the recording's owner (PaidCall).
            $session = CaptureSession::withTrashed()->withoutGlobalScopes()->find($screen->capture_session_id);
            PaidCall::forSession($session, fn () => $descriptions->describe($screen, $this->copyOf));
        }
    }
}
