<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\TranscriptKind;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Facts\ScopeGate;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\Reading\CallReader;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lines of a project's calls in which two engines heard another number, another day, another "not" or another "included". Madad
 * keeps nothing of such a line, so the page of the project shows the way to each of them, or it would be missing without a word.
 *
 * Nothing is saved for this and nothing else reads it: both hearings stand in the words of the call, and a line that the person has
 * put right is not here any more.
 */
final class UnclearLines
{
    /** The newest ones. A longer list helps nobody. */
    private const MAX = 20;

    /** So many calls with a second hearing are looked into, the newest first. In most of them both engines heard the same. */
    private const CALLS = 60;

    /** The words of a long call are half a megabyte. */
    private const AT_ONCE = 10;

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
        $texts = Transcript::query()->where('kind', TranscriptKind::Final)->whereIn('id', $read)->whereIn('capture_session_id', $calls->clone()->select('id'))
            ->where(static fn (Builder $q) => array_map(static fn (string $key) => $q->orWhere('segments', 'like', "%\"{$key}\"%"), self::KEPT_IN))
            ->orderByDesc($calls->clone()->select('started_at')->whereColumn('capture_sessions.id', 'transcripts.capture_session_id'))->orderByDesc('id')
            ->limit(self::CALLS)->pluck('id');

        $lines = [];
        foreach ($texts->chunk(self::AT_ONCE) as $ids) {
            $some = Transcript::query()->with('captureSession.primaryRecording')->findMany($ids)->keyBy('id');
            foreach ($ids as $id) {
                if (count($lines) >= self::MAX) {
                    break 2;
                }
                // One that is gone since a moment ago has nothing to show.
                $lines += isset($some[$id]) ? self::ofCall($some[$id], $zone) : [];
            }
        }

        return array_slice(array_values($lines), 0, self::MAX);
    }

    /** @return array<string, array{kind: string, recording_id: string, start_ms: int, end_ms: int, at: string, playable: bool}> */
    private static function ofCall(Transcript $text, string $zone): array
    {
        $call = $text->captureSession;
        $lines = [];
        foreach (array_filter(Lines::ofCall($text->segments ?? []), self::isHeardInTwoWays(...)) as $line) {
            $from = (int) $line->startMs;
            // Two people who began in the same moment: one place, one row.
            $lines["{$call->id} {$from}"] ??= [
                'kind' => CallReader::source($call, $text)['source_type'], 'recording_id' => $call->id, 'start_ms' => $from, 'end_ms' => (int) $line->endMs,
                'at' => CallReader::moment($call, $from)->setTimezone($zone)->toIso8601String(),
                'playable' => $call->audio_deleted_at === null && $call->primaryRecording?->isReady() === true,
            ];
        }

        return $lines;
    }

    /** Nothing is read from a line that is longer than any line can be, in one hearing or in the other. */
    private static function isHeardInTwoWays(Line $line): bool
    {
        if ($line->second === null || $line->isTooLong() || (new Line(ref: $line->ref, text: $line->second))->isTooLong()) {
            return false;
        }

        return KeyFacts::notHeardTwice($line->text, $line->second, $line->lang()) !== [] || ScopeGate::isHeardInTwoWays($line);
    }
}
