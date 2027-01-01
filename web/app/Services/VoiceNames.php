<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TranscriptKind;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Stt\TranscriptNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Whose voice is whose, for each version of a recording's text (docs/API.md "Editing transcripts"). "Me" and "Client" are the
 * recording's own two tracks: their names are right in every version. The voices of one track ("Speaker 1", "Speaker 2") are
 * counted by an engine, and another one can count them the other way round: their names belong to the version they were given
 * in, and nothing puts them on the voices of another one but a person.
 *
 * `capture_sessions.speaker_names` has the names for the version that the recording shows. A voice can stand there without one:
 * null while nobody has said whose it is (its page asks, [question]), '' when nobody could say. The name that the project
 * remembers does not count for it then. A version that is not shown keeps its own names (`meta`), and one that came after
 * another the names that stood there before, as answers.
 */
final class VoiceNames
{
    /** In the notes of a version that the recording does not show: its voices with their names, as [CaptureSession] had them. */
    private const KEPT = 'voice_names';

    /** In the notes of a version that came after another one: the names that were read there. */
    private const OFFERED = 'voice_names_before';

    /** A line says enough to know a voice by with this many words; of a shorter one the longest is shown. */
    private const WORDS = 5;

    private const LETTERS = 140;

    /**
     * The recording shows [$now] from here on, no longer [$before]. For the transaction that makes it so, which has both rows.
     */
    public static function follow(CaptureSession $session, ?Transcript $before, Transcript $now): void
    {
        [$old, $new] = [self::voices($before), self::voices($now)];
        if ($before === null || ($old === [] && $new === [])) {
            return;
        }
        // Read again: this transaction may have changed them since.
        $notes = Transcript::query()->whereKey([$before->id, $now->id])->lockForUpdate()->get(['id', 'meta'])
            ->mapWithKeys(static fn (Transcript $version): array => [$version->id => $version->meta ?? []])->all() + [$before->id => [], $now->id => []];
        $recording = $session->newQueryWithoutScopes()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
        $own = $recording->speaker_names ?? [];
        $names = self::namesOf($own, ofTracks: false);
        // What stood at a voice of the one before, what the project's memory would put at one of this, and what waited there.
        $read = app(TranscriptEditor::class)->speakerNames($recording);
        $offered = array_values(array_unique([...array_filter(array_map(static fn (string $voice): ?string => $read[$voice] ?? null, [...$old, ...$new])),
            ...($notes[$before->id][self::OFFERED] ?? [])]));
        $kept = $notes[$now->id][self::KEPT] ?? null;
        if ($names === [] && $offered === [] && $kept === null && ! isset($notes[$before->id][self::KEPT])) {
            return; // nobody ever named a voice
        }
        self::note($before->id, [...$notes[$before->id], self::KEPT => $names]);
        if ($kept === null) {
            // One voice then and one now: it is the same one, whatever an engine calls it.
            $isOne = count($old) === 1 && count($new) === 1 && isset($read[$old[0]]);
            $kept = $isOne ? [$new[0] => $read[$old[0]]] : array_fill_keys($new, $offered === [] ? '' : null);
            self::note($now->id, [...$notes[$now->id], self::OFFERED => $offered]);
        }
        $names = self::namesOf($own, ofTracks: true) + $kept;
        $recording->update(['speaker_names' => $names === [] ? null : $names]);
    }

    /**
     * "Who is who?": the voices that nobody has named since another version took the place of the one with the names, each with
     * something it says, and those names. Null when there is nothing to ask.
     *
     * @param  Transcript|null  $shown  the recording's transcript
     * @return array{voices: list<array{label: string, text: string, at_ms: int}>, names: list<string>}|null
     */
    public static function question(CaptureSession $session, ?Transcript $shown): ?array
    {
        $own = $session->speaker_names ?? [];
        $names = array_values($shown->meta[self::OFFERED] ?? []);
        $open = array_values(array_filter(self::voices($shown), static fn (string $voice): bool => array_key_exists($voice, $own) && $own[$voice] === null));
        if ($shown === null || $names === [] || $open === []) {
            return null;
        }

        return ['voices' => array_map(static fn (string $voice): array => ['label' => $voice, ...self::says($shown, $voice)], $open), 'names' => $names];
    }

    /**
     * The recording's own names for the lines of [$version]. For one that it does not show they are in its notes; who the voices
     * of a version are that was never shown nobody has said.
     *
     * @return array<string, string|null>
     */
    public static function in(CaptureSession $session, Transcript $version): array
    {
        $own = $session->speaker_names ?? [];
        if ($version->kind === TranscriptKind::Final || $version->kind === TranscriptKind::Live) {
            return $own;
        }

        return self::namesOf($own, ofTracks: true) + ($version->meta[self::KEPT] ?? array_fill_keys(self::voices($version), null));
    }

    /** Whether a name that is taken away from [$label] in [$shown] leaves it without one: the project's did not count there. */
    public static function staysWithout(string $label, ?Transcript $shown): bool
    {
        return ! self::isTrack($label) && isset($shown->meta[self::OFFERED]);
    }

    /**
     * The notes of a version for a copy that somebody else gets: whose names they are is not theirs to read.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function without(array $meta): array
    {
        return array_diff_key($meta, [self::KEPT => true, self::OFFERED => true]);
    }

    /** @return list<string> the voices that an engine counted in a version, in the order they first speak */
    private static function voices(?Transcript $version): array
    {
        $labels = array_map(static fn (array $line): string => (string) ($line['speaker'] ?? ''), $version->segments ?? []);

        return array_values(array_filter(array_unique($labels), static fn (string $label): bool => $label !== '' && ! self::isTrack($label)));
    }

    /** Whether [$label] is one of the recording's own two tracks, which are the same in every version. */
    private static function isTrack(string $label): bool
    {
        return in_array($label, [TranscriptNormalizer::speakerFor(1, 2), TranscriptNormalizer::speakerFor(2, 2)], true);
    }

    /**
     * @param  array<string, string|null>  $names
     * @return array<string, string|null> those of the two tracks, or those of the voices
     */
    private static function namesOf(array $names, bool $ofTracks): array
    {
        return array_filter($names, static fn (int|string $label): bool => self::isTrack((string) $label) === $ofTracks, ARRAY_FILTER_USE_KEY);
    }

    /** @return array{text: string, at_ms: int} the first line of [$voice] that says something, else its longest one */
    private static function says(Transcript $version, string $voice): array
    {
        $lines = array_values(array_filter($version->segments ?? [], static fn (array $line): bool => ($line['speaker'] ?? '') === $voice));
        $words = static fn (array $line): int => count(preg_split('/\s+/u', trim((string) ($line['text'] ?? ''))) ?: []);
        usort($lines, static fn (array $a, array $b): int => min($words($b), self::WORDS) <=> min($words($a), self::WORDS) ?: (int) ($a['start_ms'] ?? 0) <=> (int) ($b['start_ms'] ?? 0));

        return ['text' => Str::limit(trim((string) ($lines[0]['text'] ?? '')), self::LETTERS, '…'), 'at_ms' => (int) ($lines[0]['start_ms'] ?? 0)];
    }

    /** @param  array<string, mixed>  $meta */
    private static function note(string $version, array $meta): void
    {
        DB::table('transcripts')->where('id', $version)->update(['meta' => json_encode($meta, JSON_THROW_ON_ERROR)]);
    }
}
