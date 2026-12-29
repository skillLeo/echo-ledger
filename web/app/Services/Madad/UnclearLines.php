<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\TranscriptKind;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\Reading\CallReader;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lines of a project's calls in which two engines heard another number, another day or another "not". Madad keeps nothing of
 * such a line, so the page of the project shows the way to each of them, or it would be missing without a word.
 *
 * Nothing is saved for this and nothing else reads it: both hearings stand in the words of the call, and a line that the person has
 * put right is not here any more.
 */
final class UnclearLines
{
    /** The newest ones. A longer list helps nobody. */
    private const MAX = 20;

    /** Where a line keeps the words of the second engine (Lines::ofCall reads them). */
    private const KEPT_IN = ['check', 'second_reading'];

    /**
     * @param  Client  $file  the project
     * @param  list<string>  $read  the texts of its calls that were read for facts: before that nothing is known of a call
     * @param  string  $zone  the person's time zone
     * @return list<array{kind: string, recording_id: string, start_ms: int, end_ms: int, at: string, playable: bool}> the newest call first
     */
    public static function of(Client $file, array $read, string $zone): array
    {
        $calls = CaptureSession::query()->where(['workspace_id' => $file->workspace_id, 'user_id' => $file->user_id, 'client_id' => $file->id]);
        $texts = Transcript::query()->where('kind', TranscriptKind::Final)
            ->whereIn('id', $read)
            ->whereIn('capture_session_id', $calls->clone()->select('id'))
            ->where(static fn (Builder $q) => array_map(static fn (string $key) => $q->orWhere('segments', 'like', "%\"{$key}\"%"), self::KEPT_IN))
            ->orderByDesc($calls->clone()->select('started_at')->whereColumn('capture_sessions.id', 'transcripts.capture_session_id'))->orderByDesc('id')
            ->limit(self::MAX)->with('captureSession.primaryRecording')->get();

        $lines = [];
        foreach ($texts as $text) {
            if (count($lines) >= self::MAX) {
                break; // the words of a long call are read only when there is still room
            }
            $call = $text->captureSession;
            foreach (Lines::ofCall($text->segments ?? []) as $line) {
                if ($line->second === null || KeyFacts::notHeardTwice($line->text, $line->second, $line->lang()) === []) {
                    continue;
                }
                // Two people who began in the same moment: one place, one row.
                $lines["{$call->id} {$line->startMs}"] ??= [
                    'kind' => CallReader::source($call, $text)['source_type'], 'recording_id' => $call->id, 'start_ms' => (int) $line->startMs, 'end_ms' => (int) $line->endMs,
                    'at' => $call->started_at->copy()->addMilliseconds((int) $line->startMs)->setTimezone($zone)->toIso8601String(),
                    'playable' => $call->audio_deleted_at === null && $call->primaryRecording?->isReady() === true,
                ];
            }
        }

        return array_slice(array_values($lines), 0, self::MAX);
    }
}
