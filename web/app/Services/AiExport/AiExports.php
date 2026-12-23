<?php

declare(strict_types=1);

namespace App\Services\AiExport;

use App\Jobs\MakeAiExportJob;
use App\Models\AiExport;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * For AI exports of large recordings (AIX-01): made on the queue, kept encrypted for 24 hours. Asking again for the same
 * transcript and format while one is being made answers that one; `echoledger:prune-exports` removes old ones.
 */
final class AiExports
{
    /** An export whose worker died counts as failed after this long. */
    public const STALE_HOURS = 2;

    /** For AI exports one person may start a minute, from the console and all their devices together. */
    public const STARTS_PER_MINUTE = 10;

    public function __construct(private readonly AiExportBuilder $builder, private readonly RecordingFiles $files, private readonly SettingsRepository $settings) {}

    /**
     * Counts one start of a For AI export by [$userId], by the same value the caller then acts on; null when it may go
     * ahead, else the seconds to wait.
     */
    public static function startLimit(int $userId): ?int
    {
        $key = 'ai-export:'.$userId;
        if (RateLimiter::tooManyAttempts($key, self::STARTS_PER_MINUTE)) {
            return max(1, RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);

        return null;
    }

    public function start(int $userId, Transcript $transcript, string $format): AiExport
    {
        $making = AiExport::query()->where('user_id', $userId)->where('transcript_id', $transcript->id)->where('format', $format)
            ->where('status', 'making')->where('created_at', '>', now()->subHours(self::STALE_HOURS))->latest('created_at')->first();
        if ($making instanceof AiExport) {
            return $making;
        }
        /** @var CaptureSession $session */
        $session = $transcript->captureSession;
        $export = AiExport::query()->create([
            'user_id' => $userId, 'workspace_id' => $session->workspace_id, 'capture_session_id' => $session->id, 'transcript_id' => $transcript->id,
            'format' => $format, 'status' => 'making', 'filename' => AiExportBuilder::filename($session, $format),
        ]);
        MakeAiExportJob::dispatch($export->id);

        return $export->refresh();
    }

    /** Builds [$export] and stores it encrypted; a recording deleted meanwhile fails it. */
    public function make(AiExport $export): void
    {
        $transcript = Transcript::query()->with('captureSession')->find($export->transcript_id);
        $session = $transcript?->captureSession;
        if (! $transcript instanceof Transcript || ! $session instanceof CaptureSession || $session->trashed()) {
            $this->failed($export, null, 'The recording is no longer there.');

            return;
        }
        // Made with no request: its time in the zone of the person who asked for it.
        $file = $this->builder->build($transcript, $export->format, $this->settings->timezoneFor(User::query()->find($export->user_id)));
        try {
            $relative = 'exports/ai/'.$export->id.($export->format === 'ai_pdf' ? '.pdf' : '.zip').'.elr';
            $bytes = (int) filesize($file['path']);
            $this->files->encryptInto($file['path'], $relative, $export->id);
        } finally {
            @unlink($file['path']);
        }
        // Only an export still being made becomes ready: one given up on, pruned or erased meanwhile keeps no file.
        $done = $this->settle($export, ['status' => 'ready', 'path' => $relative, 'bytes' => $bytes, 'error' => null, 'completed_at' => now(),
            'expires_at' => now()->addHours(AiExport::HOURS)]);
        if (! $done) {
            $this->files->erase($relative);
        }
    }

    /** The export could not be made; an export no longer being made (ready, or failed already) is left as it is. */
    public function failed(AiExport $export, ?Throwable $e, string $message = AiExport::FAILED): void
    {
        if ($e !== null) {
            Log::warning('For AI export failed', ['export' => $export->id, 'error' => $e->getMessage()]);
        }
        $this->settle($export, ['status' => 'failed', 'error' => $message]);
    }

    /**
     * Sets [$values] on [$export] only while its row is still `making`; true when it did.
     *
     * @param  array<string, mixed>  $values
     */
    private function settle(AiExport $export, array $values): bool
    {
        $changed = AiExport::query()->whereKey($export->id)->where('status', 'making')->update([...$values, 'updated_at' => now()]) === 1;
        if ($changed) {
            $export->forceFill($values)->syncOriginal();
        }

        return $changed;
    }

    /** Ready exports past their 24 hours, failed ones after a day and ones whose worker died; how many were removed. */
    public function prune(): int
    {
        $old = AiExport::query()
            ->where(fn ($q) => $q->where('status', 'ready')->where('expires_at', '<=', now()))
            ->orWhere(fn ($q) => $q->where('status', 'failed')->where('updated_at', '<=', now()->subHours(AiExport::HOURS)))
            ->orWhere(fn ($q) => $q->where('status', 'making')->where('created_at', '<=', now()->subHours(self::STALE_HOURS)))
            ->get();
        $old->each(fn (AiExport $export) => $this->remove($export));

        return $old->count();
    }

    /** Every export of [$userId] (the account is being deleted). */
    public function removeAllOf(int $userId): void
    {
        AiExport::query()->where('user_id', $userId)->get()->each(fn (AiExport $export) => $this->remove($export));
    }

    private function remove(AiExport $export): void
    {
        if ($export->path !== null) {
            $this->files->erase($export->path);
        }
        $export->delete();
    }
}
