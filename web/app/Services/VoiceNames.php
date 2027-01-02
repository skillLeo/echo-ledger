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
 * null, or not at all, while nobody has said whose it is (its page asks when there are names to choose from, [question]), ''
 * when nobody could say. A version that is not shown keeps its own names (`meta`), and one that came after another the names
 * that stood there before, as answers.
 *
 * `clients.speaker_names`, what a project remembers, are people it knows, by the label each was last given at. "Speaker 1" is
 * whoever an engine hears first in a recording, and "Client" whoever calls: their names are answers too, and stand nowhere by
 * themselves ([byItself]).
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

    /** So many names of a project can be looked over. */
    private const OFFERS = 12;

    /** So many people a project remembers at most. */
    private const PEOPLE = 60;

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
        // What stood at a voice of the one before, and what waited there.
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
            $kept = $isOne ? [$new[0] => $read[$old[0]]] : array_fill_keys($new, null);
            self::note($now->id, [...$notes[$now->id], self::OFFERED => $offered]);
        }
        $names = self::namesOf($own, ofTracks: true) + $kept;
        $recording->update(['speaker_names' => $names === [] ? null : $names]);
    }

    /**
     * "Who is who?": the voices that nobody has named, each with something it says, and the names to choose from: those that stood
     * there before another version took the place of theirs, then the people that the project knows. Null when there is nothing to
     * ask, and so wherever no name is known ([isAsked]).
     *
     * @param  Transcript|null  $shown  the recording's transcript
     * @return array{voices: list<array{label: string, text: string, at_ms: int}>, names: list<string>, first?: true}|null first: no other version had names
     */
    public static function question(CaptureSession $session, ?Transcript $shown): ?array
    {
        $own = $session->speaker_names ?? [];
        $known = self::known($session);
        $before = array_values($shown->meta[self::OFFERED] ?? []);
        $open = array_values(array_filter(self::labels($shown), static fn (string $label): bool => ($own[$label] ?? null) === null && self::isAsked($label, $session)));
        $people = self::people($known);
        $me = self::names([$known[self::me()] ?? null]);
        // The person who recorded it can be a voice in a room, never the other side of their own call.
        $names = [...$before, ...array_diff($people, $me), ...($people !== [] && array_diff($open, [self::other()]) !== [] ? $me : [])];
        if ($shown === null || $names === [] || $open === []) {
            return null;
        }

        return ['voices' => array_map(static fn (string $voice): array => ['label' => $voice, ...self::says($shown, $voice)], $open), 'names' => array_values(array_unique($names)),
            ...($before === [] ? ['first' => true] : [])];
    }

    /**
     * Whether somebody can say who [$label] is, and misses a name there: every voice that an engine told apart, and the other side
     * of a call when the project remembers a name for it. "Speaker" without a number stands where nobody told the voices apart, and
     * the two tracks of a file are its left and its right side ([hasOwnTracks]): one name could stand at the words of two people.
     */
    private static function isAsked(string $label, CaptureSession $session): bool
    {
        return match ($label) {
            self::me(), TranscriptNormalizer::speakerFor(1, 1) => false,
            self::other() => self::hasOwnTracks($session) && isset(self::known($session)[$label]),
            default => true,
        };
    }

    /**
     * Of the names that the project remembers the one that stands in a recording by itself: the person's own, at their own
     * microphone. Who the other side is a call says itself (CallerMatcher), or nobody knows.
     *
     * @return array<string, string>
     */
    public static function byItself(CaptureSession $session): array
    {
        return self::hasOwnTracks($session) ? array_intersect_key(self::known($session), [self::me() => true]) : [];
    }

    /**
     * What the project of [$session] remembers, for everybody in here who reads it. Only names: an older server that was put back
     * for a while can leave a label without one.
     *
     * @return array<string, string>
     */
    private static function known(CaptureSession $session): array
    {
        return array_filter($session->client->speaker_names ?? [], static fn (mixed $name): bool => is_string($name) && filled($name));
    }

    /**
     * Whether the two tracks of a recording are the person's own microphone and the other side: one of our apps recorded it for
     * them. On those of a file that was imported, came through a link or is a teammate's copy anybody can speak.
     */
    private static function hasOwnTracks(CaptureSession $session): bool
    {
        return $session->origin === null;
    }

    /**
     * What the project of [$session] remembers once somebody kept the names of this recording for it. Each label has the name that
     * was given at it last; the one before stays too, under itself, because two people can both have been "Speaker 1" in two
     * recordings. Only a name that stood at the same voice of this recording goes, when it is corrected or taken away. Whoever is
     * named at a track of a file ([hasOwnTracks]) is somebody the project knows, and never the person's own name.
     *
     * @param  array<string, string>  $stood  the names that stood in this recording
     * @param  array<string, string>  $given  those that stand in it now
     * @param  list<string>  $blank  the labels whose field is empty now
     * @return array<string, string>
     */
    public static function remembered(CaptureSession $session, array $stood, array $given, array $blank): array
    {
        $known = self::known($session);
        $isNoPlace = static fn (string $label): bool => self::isTrack($label) && ! self::hasOwnTracks($session);
        $keep = static fn (array $known, string $name): array => self::names([$name]) === [] || count($known) >= self::PEOPLE ? $known : $known + [$name => $name];
        foreach ($blank as $label) {
            if (self::isTrack($label) && isset($stood[$label]) && ! $isNoPlace($label)) {
                unset($known[$label]);
            }
            $known = array_filter($known, static fn (string $name, int|string $at): bool => $name !== ($stood[$label] ?? null) || self::isTrack((string) $at), ARRAY_FILTER_USE_BOTH);
        }
        foreach ($given as $label => $name) {
            if ($isNoPlace((string) $label)) {
                $known = $keep($known, $name);

                continue;
            }
            $last = $known[$label] ?? $name;
            $known[$label] = $name;
            if ($last !== $name && $last !== ($stood[$label] ?? null)) {
                $known = $keep($known, $last);
            }
        }

        return $known;
    }

    /**
     * The people among what a project remembers, without the person themselves: those with a place first, then the others, the newest first.
     *
     * @param  array<string, string>  $known
     * @return list<string>
     */
    private static function people(array $known): array
    {
        $others = array_filter($known, static fn (string $name, int|string $at): bool => (string) $at === $name, ARRAY_FILTER_USE_BOTH);

        return array_slice(array_values(array_unique(self::names([...array_values(array_diff_key($known, $others, [self::me() => true])), ...array_reverse(array_values($others))]))), 0, self::OFFERS);
    }

    /**
     * @param  list<string|null>  $names
     * @return list<string> those that name somebody: "Speaker 2" typed as a name does not
     */
    private static function names(array $names): array
    {
        return array_values(array_filter($names, static fn (?string $name): bool => filled($name) && preg_match(Transcript::SPEAKER_LABEL, (string) $name) !== 1));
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

    /**
     * Whether it is kept that [$label] has no name once somebody left it without one: a voice that an engine counted, and the other
     * side of a call when they were [$asked] about it ([question]).
     */
    public static function staysWithout(string $label, CaptureSession $session, bool $asked): bool
    {
        return ! self::isTrack($label) || ($asked && self::isAsked($label, $session));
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

    /** @return list<string> who speaks in a version, in the order they first do */
    private static function labels(?Transcript $version): array
    {
        $labels = array_map(static fn (array $line): string => (string) ($line['speaker'] ?? ''), $version->segments ?? []);

        return array_values(array_filter(array_unique($labels), filled(...)));
    }

    /** @return list<string> the voices among them that an engine counted */
    private static function voices(?Transcript $version): array
    {
        return array_values(array_filter(self::labels($version), static fn (string $label): bool => ! self::isTrack($label)));
    }

    /** Whether [$label] is one of the recording's own two tracks, which are the same in every version. */
    private static function isTrack(string $label): bool
    {
        return in_array($label, [self::me(), self::other()], true);
    }

    /** The person's own microphone. */
    private static function me(): string
    {
        return TranscriptNormalizer::speakerFor(1, 2);
    }

    /** The other side of a call. */
    private static function other(): string
    {
        return TranscriptNormalizer::speakerFor(2, 2);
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
