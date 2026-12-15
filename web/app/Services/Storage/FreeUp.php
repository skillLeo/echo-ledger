<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Free up space (STO-B, docs/PLAN_STORAGE.md §2, `POST /api/v1/storage/free-up`): the person's own recordings only,
 * in every workspace they are in. Each choice is counted first (preview) and applying it does exactly what the preview
 * counted:
 *
 * - old_audio: the audio of transcribed recordings older than N days goes to Trash; the transcript, notes and screens
 *   stay. Recordings marked Keep forever are left alone.
 * - large_imports: the same for imported files of at least N MB that are transcribed.
 * - empty_trash: everything in Trash is erased for good, now (deleted recordings and audio sent to Trash). Done first,
 *   so audio sent to Trash by the same request still waits its hours there.
 *
 * Moving audio to Trash frees nothing until Trash is emptied or its hours are over: the answer says so per choice
 * (`frees_now`).
 */
final class FreeUp
{
    public const OLD_AUDIO = 'old_audio';

    public const LARGE_IMPORTS = 'large_imports';

    public const EMPTY_TRASH = 'empty_trash';

    public const DEFAULT_DAYS = 30;

    public const DEFAULT_LARGE_MB = 20;

    public function __construct(private readonly AudioBin $audioBin, private readonly StorageMeter $meter) {}

    /**
     * What each chosen option would free.
     *
     * @param  array{old_audio_days?: int|null, large_imports?: bool, large_min_mb?: int|null, empty_trash?: bool}  $options
     * @return array{items: array<string, array{count: int, bytes: int, frees_now: bool, permanent: bool}>, total: array{count: int, bytes: int}}
     */
    public function preview(User $user, array $options): array
    {
        return $this->summary($this->plan($user, $options), $user);
    }

    /**
     * Does it: what preview() counts, then the work.
     *
     * @param  array{old_audio_days?: int|null, large_imports?: bool, large_min_mb?: int|null, empty_trash?: bool}  $options
     * @return array{items: array<string, array{count: int, bytes: int, frees_now: bool, permanent: bool}>, total: array{count: int, bytes: int}}
     */
    public function apply(User $user, array $options): array
    {
        $plan = $this->plan($user, $options);
        $summary = $this->summary($plan, $user);
        if (isset($plan[self::EMPTY_TRASH])) {
            CaptureSession::acrossPeople()->withTrashed()->whereIn('id', $plan[self::EMPTY_TRASH])->get()->each(function (CaptureSession $session): void {
                if ($session->trashed()) {
                    if ($session->media_erased_at === null) {
                        $session->purgeMedia();
                    }
                } else {
                    $this->audioBin->purge($session);
                }
            });
        }
        foreach ([self::OLD_AUDIO, self::LARGE_IMPORTS] as $option) {
            if (isset($plan[$option])) {
                CaptureSession::acrossPeople()->whereIn('id', $plan[$option])->get()
                    ->each(fn (CaptureSession $session) => $this->audioBin->trash($session));
            }
        }
        $this->meter->refresh($user->id);

        return $summary;
    }

    /**
     * The recordings each chosen option takes, by id; an import already in old_audio is not counted twice.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, list<string>>
     */
    private function plan(User $user, array $options): array
    {
        $plan = [];
        if (($options['empty_trash'] ?? false) === true) {
            $plan[self::EMPTY_TRASH] = $this->trashIds($user->id);
        }
        $days = $options['old_audio_days'] ?? null;
        if (is_int($days)) {
            $plan[self::OLD_AUDIO] = $this->transcribedAudio($user->id)->where('started_at', '<', now()->subDays(max(0, $days)))->pluck('id')->all();
        }
        if (($options['large_imports'] ?? false) === true) {
            $min = max(1, (int) ($options['large_min_mb'] ?? self::DEFAULT_LARGE_MB)) * 1024 * 1024;
            $plan[self::LARGE_IMPORTS] = array_values(array_diff(
                $this->transcribedAudio($user->id)->whereIn('origin', [CaptureSession::ORIGIN_IMPORTED, CaptureSession::ORIGIN_REQUESTED])
                    ->whereRaw('(SELECT COALESCE(SUM(COALESCE(r.stored_size_bytes, 0)), 0) FROM recordings r WHERE r.capture_session_id = capture_sessions.id AND r.stored_path IS NOT NULL) >= ?', [$min])
                    ->pluck('id')->all(),
                $plan[self::OLD_AUDIO] ?? [],
            ));
        }

        return $plan;
    }

    /**
     * The person's recordings whose audio can go: not in Trash, audio still there, transcribed, finished, not kept
     * forever.
     *
     * @return Builder<CaptureSession>
     */
    private function transcribedAudio(int $userId): Builder
    {
        return CaptureSession::acrossPeople()->where('user_id', $userId)->whereNull('audio_deleted_at')->where('keep_forever', false)
            ->whereNotIn('status', [SessionStatus::Recording->value, SessionStatus::Uploading->value])
            ->whereExists(fn ($q) => $q->from('recordings')->whereColumn('recordings.capture_session_id', 'capture_sessions.id')->whereNotNull('stored_path'))
            ->whereExists(fn ($q) => $q->from('transcripts')->whereColumn('transcripts.capture_session_id', 'capture_sessions.id')
                ->where('kind', TranscriptKind::Final->value)->where('status', TranscriptStatus::Completed->value))
            ->orderBy('id');
    }

    /** @return list<string> the person's Trash: deleted recordings not erased yet, and audio sent to Trash on its own */
    private function trashIds(int $userId): array
    {
        $deleted = CaptureSession::acrossPeople()->onlyTrashed()->where('user_id', $userId)->whereNull('media_erased_at')->pluck('id')->all();
        $audio = CaptureSession::acrossPeople()->where('user_id', $userId)->whereNotNull('audio_deleted_at')
            ->whereExists(fn ($q) => $q->from('recordings')->whereColumn('recordings.capture_session_id', 'capture_sessions.id'))->pluck('id')->all();

        return array_values(array_unique([...$deleted, ...$audio]));
    }

    /**
     * Counts and bytes per option: audio only for the audio options; everything Trash holds for empty_trash.
     *
     * @param  array<string, list<string>>  $plan
     * @return array{items: array<string, array{count: int, bytes: int, frees_now: bool, permanent: bool}>, total: array{count: int, bytes: int}}
     */
    private function summary(array $plan, User $user): array
    {
        $items = [];
        foreach ($plan as $option => $ids) {
            $bytes = $option === self::EMPTY_TRASH ? $this->meter->count($user->id)['trash'] : $this->audioBytes($ids);
            $items[$option] = ['count' => count($ids), 'bytes' => $bytes, 'frees_now' => $option === self::EMPTY_TRASH, 'permanent' => $option === self::EMPTY_TRASH];
        }

        return ['items' => $items, 'total' => [
            'count' => array_sum(array_column($items, 'count')),
            'bytes' => array_sum(array_column($items, 'bytes')),
        ]];
    }

    /** @param  list<string>  $ids */
    private function audioBytes(array $ids): int
    {
        $bytes = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $bytes += (int) DB::table('recordings')->whereIn('capture_session_id', $chunk)->whereNotNull('stored_path')->sum(DB::raw('COALESCE(stored_size_bytes, 0)'));
        }

        return $bytes;
    }
}
