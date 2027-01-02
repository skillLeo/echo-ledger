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
 * `capture_sessions.speaker_names` has the names for the version that the recording shows. A voice that nobody has named does
 * not stand there (its page asks when there are names to choose from, [question]), and one of which nobody could say whose it is
 * stands there with ''. A version that is not shown keeps its own names (`meta`), and one that came after another the names that
 * stood there before, as answers.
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
            $kept = $isOne ? [$new[0] => $read[$old[0]]] : [];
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
     * What the project of [$session] remembers once somebody kept the names of this recording for it: everybody who stands in it.
     * A name that is new here takes its label, and whoever had that in another recording stays beside it, because two people can
     * both have been "Speaker 1". One that was there before is only added, it can be old; when no name was changed, the box alone
     * was meant, and all of them take their labels. One that was corrected or taken away here goes again, unless another recording
     * has it. At a track of a file ([hasOwnTracks]) everybody is just somebody the project knows, and never the person's own name.
     *
     * @param  array<string, string>  $stood  the names that stood in this recording
     * @param  array<string, string>  $stands  those that stand in it now
     * @return array<string, string>
     */
    public static function remembered(CaptureSession $session, array $stood, array $stands): array
    {
        $known = self::known($session);
        $isPlace = static fn (int|string $label): bool => self::hasOwnTracks($session) || ! self::isTrack((string) $label);
        $isMine = static fn (int|string $label): bool => $label === self::me() && $isPlace($label);
        $isUnchanged = array_diff_assoc($stood, $stands) === [] && array_diff_assoc($stands, $stood) === [];
        foreach (array_diff_assoc($stood, $stands) as $label => $gone) {
            if (! $isMine($label) && self::isInAnother($gone, $session)) {
                continue;
            }
            // Wherever it is kept, but at a track only when it stood at that one here.
            $known = array_filter($known, static fn (string $name, int|string $at): bool => $name !== $gone || self::isTrack((string) $at), ARRAY_FILTER_USE_BOTH);
            if ($isPlace($label) && ($known[$label] ?? null) === $gone) {
                unset($known[$label]);
            }
        }
        foreach ($stands as $label => $name) {
            $last = $known[$label] ?? null;
            $beside = $name;
            if ($isPlace($label) && ($last === null || $isUnchanged || ($stood[$label] ?? null) !== $name)) {
                $known[$label] = $name;
                $beside = $last;
            }
            if ($beside !== null && ! $isMine($label) && ! in_array($beside, $known, true) && self::names([$beside]) !== [] && count($known) < self::PEOPLE) {
                $known[$beside] = $beside;
            }
        }

        return $known;
    }

    /** Whether another recording of the project has [$name], in the text it shows or in another version: then it is known from there. */
    private static function isInAnother(string $name, CaptureSession $session): bool
    {
        $others = $session->newQueryWithoutScopes()->where('client_id', $session->client_id)->whereKeyNot($session->getKey());
        $isThere = static fn (mixed $names): bool => in_array($name, (array) json_decode((string) $names, true), true);

        return array_any($others->clone()->whereNotNull('speaker_names')->toBase()->pluck('speaker_names')->all(), $isThere)
            || array_any(DB::table('transcripts')->whereIn('capture_session_id', $others->clone()->select('id'))->whereNotIn('kind', [TranscriptKind::Final->value, TranscriptKind::Live->value])
                ->whereNotNull('meta->'.self::KEPT)->pluck('meta->'.self::KEPT.' as names')->all(), $isThere);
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

        return self::namesOf($own, ofTracks: true) + ($version->meta[self::KEPT] ?? []);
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
