<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Http\Resources\TranscriptResource;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\Views\TranscriptViews;
use App\Stt\KeytermPolicy;
use App\Support\NumberWords;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Transcript editing (docs/API.md "Editing transcripts", since v1.1): segment text edits, find and replace,
 * restoring the provider's original, the revision list, and speaker names per session (remembered per client).
 * Timings never change: an edited segment keeps its start and end and drops its word timings.
 */
final class TranscriptEditor
{
    /** Revisions kept per transcript besides the original. */
    public const MAX_REVISIONS = 50;

    public const MAX_SEGMENT_CHARS = 5000;

    /** The words a person saw in a line (`was`): an engine writes longer lines than an edit may be. */
    public const MAX_SEEN_CHARS = 100_000;

    public const MAX_SPEAKER_CHARS = 60;

    /** The longest a line may get, or what it has when that is more. An app sends less as one (MAX_SEGMENT_CHARS), an engine often writes more. */
    public const MAX_LINE_CHARS = 100_000;

    /** The same for all lines of a call together when words in them are replaced: about 18 hours of talk, and still saved in one piece. */
    public const MAX_CALL_CHARS = 1_000_000;

    /** A suggested fix has less on each side. Up to 2.4.0 a longer one was cut to this, and would take letters out of its line. */
    private const MAX_FIX_CHARS = 100;

    /** What a person reads when words were not replaced in a line, or in none ([replace]). */
    public const STAYS = 'A line stays as it is when the text would get too long.';

    /** What a line knows about its words: how sure the engine was of each, and what a second one heard or could not hear there. An edit takes all of it away. */
    private const MARKS = ['words' => true, 'uncertain' => true, 'check' => true, DoubleCheck::SECOND_READING => true, DoubleCheck::NOT_HEARD => true];

    /**
     * Replaces the text of the given segments (index => text) and saves a revision. [$was]: the words that stood there in front
     * of the person; when other ones do by now, or the recording shows another version, nothing is saved ([assertSeen]).
     *
     * @param  array<int, string>  $edits
     * @param  array<int, string>  $was
     */
    public function edit(Transcript $transcript, array $edits, ?string $author = null, string $source = TranscriptRevision::EDIT, array $was = [], bool $isAndroid = false): Transcript
    {
        return $this->change($transcript, $source, $author, function (array $segments, Transcript $now) use ($edits, $was, $isAndroid): array {
            $edited = self::withEdits($segments, $edits);
            self::assertSeen($now, $segments, $edited, array_intersect_key($was, $edits), array_key_first($edits), $isAndroid);

            return $edited;
        });
    }

    /**
     * Refuses an edit of a version that the recording does not show any more ([replacedBy]), and one made over other words than
     * those that stand there now (docs/API.md "Editing transcripts"), with the transcript the recording shows now. Whether the
     * words are others only [$was] tells, which apps up to 2.4.0 do not send; empty ones count as not sent, unless the line is
     * empty. A line that says the new words already is no clash.
     *
     * @param  list<array<string, mixed>>  $lines  as they are now
     * @param  list<array<string, mixed>>  $edited
     * @param  array<int, string>  $was
     */
    private static function assertSeen(Transcript $now, array $lines, array $edited, array $was, ?int $first, bool $isAndroid): void
    {
        $says = static fn (array $line): string => self::words((string) ($line['text'] ?? ''));
        $seen = array_filter(array_map(self::words(...), $was), static fn (string $words, int $i): bool => $words !== '' || $says($lines[$i]) === '', ARRAY_FILTER_USE_BOTH);
        // Phones up to 2.4.0 send no words and are not refused: their sheet stays open, and its next press would hit another sentence of the newer version. From 2.4.1 on they send them.
        $newer = $isAndroid && $seen === [] ? null : self::replacedBy($now);
        if ($newer !== null) {
            throw new ApiError(409, 'transcript_replaced', "This recording has a newer version of its text now. What you typed wasn't saved.",
                ['index' => $first, 'transcript' => new TranscriptResource($newer)]);
        }
        foreach ($seen as $index => $words) {
            if ($words !== $says($lines[$index]) && $says($edited[$index]) !== $says($lines[$index])) {
                throw new ApiError(409, 'line_changed', "This line has a newer text now. What you typed wasn't saved.",
                    ['index' => $index, 'transcript' => new TranscriptResource($now)]);
            }
        }
    }

    /**
     * The version that the recording shows now instead of [$now] (an Improve or "Use this version" made it its transcript, or the
     * final words came after the captions); null while it is this one. Asked under the row's lock: whoever makes another version
     * the recording's transcript locks the row of this one too. Only the final words do not lock the captions' row: for those
     * the final transcript is locked here, so a change of the captions waits for words that are just being saved, and finds them.
     */
    public static function replacedBy(Transcript $now): ?Transcript
    {
        $shown = $now->kind === TranscriptKind::Final ? $now : self::shownBy($now->captureSession, isLocked: $now->kind === TranscriptKind::Live);

        return $shown === null || $shown->is($now) ? null : $shown;
    }

    /** Refuses a change of a version that nobody sees any more: the person would read that it is done, and the recording would show the old words. */
    private static function assertShown(Transcript $now): void
    {
        $newer = self::replacedBy($now);
        if ($newer !== null) {
            throw new ApiError(409, 'transcript_replaced', 'This recording has a newer version of its text now. Nothing was changed.', ['transcript' => new TranscriptResource($newer)]);
        }
    }

    /** The transcript a recording shows now: its final one, or its captions while that one has no words yet. */
    private static function shownBy(CaptureSession $session, bool $isLocked): ?Transcript
    {
        $asked = $session->finalTranscript();
        if ($isLocked) {
            $asked->lockForUpdate();
        }
        $final = $asked->first();

        return $final !== null && $final->segments ? $final : $session->liveTranscript()->first() ?? $final;
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     * @param  array<int, string>  $edits
     * @return list<array<string, mixed>>
     */
    private static function withEdits(array $segments, array $edits): array
    {
        foreach ($edits as $index => $text) {
            if (! array_key_exists($index, $segments)) {
                throw new ApiError(422, 'segment_not_found', 'There is no segment :index in this transcript.', values: ['index' => $index]);
            }
            $clean = self::cleanText($text);
            if ($clean === '') {
                throw new ApiError(422, 'segment_empty', 'A segment cannot be empty. Delete the words you do not want instead.');
            }
            // Never cut: the words at its end would be gone without a sign.
            $most = max(self::MAX_LINE_CHARS, mb_strlen((string) ($segments[$index]['text'] ?? '')));
            if (mb_strlen($clean) > $most) {
                throw new ApiError(422, 'validation_failed', 'Use at most :max characters.', values: ['max' => number_format($most)]);
            }
            if (($segments[$index]['text'] ?? null) === $clean) {
                continue;
            }
            $segment = $segments[$index];
            $segment['text'] = $clean;
            // The word timings no longer match the text, and the user's words are not unsure.
            unset($segment['words'], $segment['uncertain'], $segment['check'], $segment[DoubleCheck::SECOND_READING], $segment[DoubleCheck::NOT_HEARD]);
            // What the engine wrote stays beside a mended price (RiyalWords) while the price stands in the line.
            $mended = array_values(array_filter(RiyalWords::mendedIn($segment), fn (array $m): bool => str_contains($clean, $m['shown'])));
            unset($segment['mended']);
            $segments[$index] = $mended === [] ? $segment : [...$segment, 'mended' => $mended];
        }

        return $segments;
    }

    /**
     * Find and replace across every segment. Returns the number of replacements (0 saves nothing), and of the lines that stay
     * as they are because the text would get too long ([replaced]). When the words stand only in such lines it is refused.
     *
     * @return array{0: Transcript, 1: int, 2: int}
     */
    public function replace(Transcript $transcript, string $find, string $replace, bool $matchCase = false, bool $wholeWord = false, ?string $author = null): array
    {
        $this->assertEditable($transcript);
        if (trim($find) === '') {
            throw new ApiError(422, 'find_empty', 'Type the text to find.');
        }
        $pattern = self::pattern($find, $matchCase, $wholeWord);
        $count = $left = 0;
        $changed = $this->change($transcript, TranscriptRevision::REPLACE, $author, function (array $segments, Transcript $now) use ($pattern, $find, $replace, &$count, &$left): array {
            self::assertShown($now);
            $edits = [];
            $count = $left = 0;
            $room = self::roomIn($segments);
            foreach ($segments as $index => $segment) {
                $text = (string) ($segment['text'] ?? '');
                $replaced = self::replaced($text, $pattern, $find, $replace, mb_strlen($text), $room);
                if ($replaced === null) {
                    $left++;
                } elseif ($replaced[1] > 0 && self::cleanText($replaced[0]) !== '') {
                    $edits[$index] = $replaced[0];
                    $count += $replaced[1];
                }
            }
            if ($count === 0 && $left > 0) {
                throw new ApiError(422, 'validation_failed', self::STAYS);
            }

            return self::withEdits($segments, $edits);
        });

        return [$changed, $count, $left];
    }

    /**
     * [$text] with every match of [$pattern], as long as [$find] is, written as [$replace]; and how many there were. Null when
     * it would get too long, which is worked out before a word is written: one letter may stand in a line a thousand times. A
     * line may get to MAX_LINE_CHARS, one that had more ([$had]) no longer than that; and all lines of a call together have
     * [$room] (roomIn), of which this one takes what it needs.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function replaced(string $text, string $pattern, string $find, string $replace, int $had, int &$room): ?array
    {
        $matches = (int) preg_match_all($pattern, $text);
        $more = max(0, $matches * (mb_strlen($replace) - mb_strlen($find)));
        if ($more > $room || mb_strlen($text) + $more > max(self::MAX_LINE_CHARS, $had)) {
            return null;
        }
        $room -= $more;

        return [$matches === 0 ? $text : preg_replace_callback($pattern, static fn (): string => $replace, $text) ?? $text, $matches];
    }

    /** Whether a suggested fix is whole: one that had to be cut is never offered, and never made. */
    public static function isWholeFix(string $from, string $to): bool
    {
        return max(mb_strlen($from), mb_strlen($to)) < self::MAX_FIX_CHARS;
    }

    /**
     * How much longer all lines of a call may get together when words in them are replaced.
     *
     * @param  list<array<string, mixed>>  $segments
     */
    public static function roomIn(array $segments): int
    {
        return max(0, self::MAX_CALL_CHARS - array_sum(array_map(static fn (array $s): int => mb_strlen((string) ($s['text'] ?? '')), $segments)));
    }

    /**
     * "Always write X as Y for this client?" (since v1.4): the words a person changed in a line, when they look like a
     * mishearing to remember (1–4 words replaced by 1–4 words, not just punctuation). At most 3, none already a rule and none
     * that changes a number, a date or a time: 4,000 corrected to 5,000 is right in that line only (NumberWords).
     *
     * @param  array<int, string>  $before  index => the line before the edit
     * @param  array<int, string>  $after  index => the line after it
     * @param  list<array<string, mixed>>  $known  the rules the client already has
     * @return list<array{from: string, to: string}>
     */
    public static function learnable(array $before, array $after, array $known = []): array
    {
        $words = static fn (string $text): array => preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = static fn (string $text): string => trim((string) preg_replace('/[^\p{L}\p{N}\s]/u', '', $text));
        $taken = array_map(fn (array $rule): string => mb_strtolower((string) ($rule['from'] ?? '')), $known);
        $out = [];
        foreach ($after as $index => $text) {
            $old = $words($before[$index] ?? '');
            $new = $words($text);
            // Drop the words both versions share at the start and the end; what is left is what changed.
            while ($old !== [] && $new !== [] && $old[0] === $new[0]) {
                array_shift($old);
                array_shift($new);
            }
            while ($old !== [] && $new !== [] && end($old) === end($new)) {
                array_pop($old);
                array_pop($new);
            }
            if ($old === [] || $new === [] || count($old) > 4 || count($new) > 4) {
                continue;
            }
            $from = trim(implode(' ', $old), " \t.,;:!?\"'");
            $to = trim(implode(' ', $new), " \t.,;:!?\"'");
            // A pure punctuation fix teaches nothing; a word already ruled is not asked again.
            if ($from === '' || $to === '' || $letters($from) === $letters($to)) {
                continue;
            }
            if (in_array(mb_strtolower($from), $taken, true) || isset($out[mb_strtolower($from)]) || NumberWords::changedBy($from, $to)) {
                continue;
            }
            $out[mb_strtolower($from)] = ['from' => $from, 'to' => $to];
        }

        return array_slice(array_values($out), 0, 3);
    }

    /**
     * Puts the provider's original text back (a revision records it); a transcript never edited is unchanged. What a second engine heard
     * or could not hear stays with each line ([withKnown]): the button makes no line surer than it was.
     */
    public function restoreOriginal(Transcript $transcript, ?string $author = null): Transcript
    {
        $isRestored = DB::transaction(function () use ($transcript, $author): bool {
            $now = $transcript->newQueryWithoutScopes()->whereKey($transcript->getKey())->lockForUpdate()->firstOrFail();
            self::assertShown($now);
            $original = self::originalOf($now);
            if ($original === null) {
                return false;
            }
            $transcript->setRawAttributes($now->getAttributes(), true);
            [$lines, $meta] = [$now->segments ?? [], $now->meta ?? []];
            $isOlder = self::isOlder($original, $meta);
            $segments = [];
            foreach ($original->segments as $i => $first) {
                $line = self::withKnown($first, $lines[$i] ?? [], $meta, $isOlder);
                // That a line was heard again is only noted in the original ([keepOriginal]).
                $segments[$i] = ($line[DoubleCheck::NOT_HEARD] ?? null) === false ? array_diff_key($line, [DoubleCheck::NOT_HEARD => true]) : $line;
            }
            $transcript->update(['segments' => $segments, 'text' => $original->text, 'edited_at' => null]);
            $transcript->revisions()->create(['source' => TranscriptRevision::RESTORE, 'segments' => $segments, 'text' => $original->text, 'author' => $author]);

            return true;
        });

        return $isRestored ? $transcript->refresh() : $transcript;
    }

    /**
     * The words as their engine wrote them, or null when nothing has changed them. A device can send its captions once more into the same
     * transcript (SessionController::storeTranscript): what was kept before that belongs to other words. No engine of the server does that.
     */
    private static function originalOf(Transcript $transcript): ?TranscriptRevision
    {
        $kept = $transcript->revisions()->where('source', TranscriptRevision::ORIGINAL);
        if (($transcript->meta['source'] ?? null) === 'device' && $transcript->completed_at !== null) {
            $kept->where('created_at', '>=', $transcript->completed_at);
        }

        return $kept->latest('id')->first();
    }

    /**
     * Keeps the words of the engine before their first change. The lines that are about to change ([$segments]) forget what is known about
     * their words, so the original learns it first. There `not_heard_again` can also be false: a second engine has nothing more to say.
     *
     * @param  list<array<string, mixed>>  $lines  as they are now
     * @param  list<array<string, mixed>>  $segments
     */
    private static function keepOriginal(Transcript $transcript, array $lines, array $segments): void
    {
        $meta = $transcript->meta ?? [];
        $isGoingOn = isset($meta[ShortNoteCheck::LEFT]) || isset($meta[DoubleCheck::LEFT]);
        $isChecked = $isGoingOn || isset($meta['short_check']) || isset($meta['double_check']);
        $original = self::originalOf($transcript);
        if ($original !== null && ! $isChecked) {
            return;
        }
        $isOlder = self::isOlder($original, $meta);
        $kept = $original->segments ?? $lines;
        foreach ($isChecked ? $lines : [] as $i => $line) {
            if (! isset($kept[$i]) || ($segments[$i]['text'] ?? null) === ($line['text'] ?? null)) {
                continue;
            }
            $kept[$i] = self::withKnown($kept[$i], $line, $meta, $isOlder);
            if (config('madad.open') === true) {
                // A check that is going on leaves out a line that was changed before its answer.
                $kept[$i][DoubleCheck::NOT_HEARD] ??= $isGoingOn && ShortNoteCheck::wasToHear($kept[$i], $meta);
            }
        }
        ($original ?? $transcript->revisions()->make(['source' => TranscriptRevision::ORIGINAL, 'text' => $transcript->text]))->fill(['segments' => $kept])->save();
    }

    /**
     * Whether [$original] was kept before the check of its transcript was over, so that it cannot know what came out of it. Null: it is
     * kept only now.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function isOlder(?TranscriptRevision $original, array $meta): bool
    {
        if (isset($meta[ShortNoteCheck::LEFT]) || isset($meta[DoubleCheck::LEFT])) {
            return true;
        }

        return $original !== null && array_any([$meta['short_check']['at'] ?? null, $meta['double_check']['at'] ?? null],
            static fn (mixed $at): bool => is_string($at) && $original->created_at->lte($at));
    }

    /**
     * A line of the original ([$first]) with what is known by now about its words, from the same line of the transcript ([$now]). The same
     * words have the marks that stand there. Of other words (a rule of the vocabulary, an edit) the second engine's are compared with the
     * original ones as its check does it; and when nobody knows any more what it heard there, the line was not heard again.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $now
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private static function withKnown(array $first, array $now, array $meta, bool $isOlder): array
    {
        $marks = array_intersect_key($now, self::MARKS);
        if (($first['text'] ?? null) === ($now['text'] ?? null) && ($marks !== [] || array_intersect_key($first, self::MARKS) === [])) {
            // Without its words it was edited, written as before and heard after that: then the first engine's doubts stay as well.
            return [...(isset($first['words']) && ! isset($marks['words']) ? $first : array_diff_key($first, self::MARKS)), ...$marks];
        }
        unset($marks['words']);
        $isShort = isset($meta['short_check']) || isset($meta[ShortNoteCheck::LEFT]);
        $heard = $marks['check'] ?? ($isShort ? null : $marks[DoubleCheck::SECOND_READING] ?? null);
        $engine = SttProviderKey::tryFrom((string) ($heard['provider'] ?? ''));
        if ($engine !== null) {
            // An edit and the button never fail for this: then the marks stay as they are.
            $line = rescue(static fn (): array => $isShort ? ShortNoteCheck::compared($first, $marks, $engine) : DoubleCheck::compared($first, (string) ($heard['text'] ?? ''), $engine),
                [...$first, ...$marks]);

            return isset($marks[DoubleCheck::NOT_HEARD]) ? [...$line, DoubleCheck::NOT_HEARD => true] : $line;
        }
        $line = [...$first, ...$marks];
        $isKnown = ! $isOlder || isset($line['check']) || isset($line[DoubleCheck::NOT_HEARD]);

        return $isKnown || config('madad.open') !== true || ! ShortNoteCheck::wasToHear($first, $meta) ? $line : [...$line, DoubleCheck::NOT_HEARD => true];
    }

    /** @return Collection<int, TranscriptRevision> newest first */
    public function revisions(Transcript $transcript): Collection
    {
        return $transcript->revisions()->latest('created_at')->latest('id')->get();
    }

    /**
     * Speaker names of a session: its own, and of those that its client remembers the one that is right without asking
     * (VoiceNames::byItself). [$version]: for the lines of this version of its text, which can have names of its own.
     *
     * @return array<string, string> speaker label (as in the segments) → name
     */
    public function speakerNames(CaptureSession $session, ?Transcript $version = null): array
    {
        $own = $version === null ? $session->speaker_names ?? [] : VoiceNames::in($session, $version);

        return array_filter(array_replace(VoiceNames::byItself($session), $own), static fn (?string $name): bool => $name !== null && $name !== '');
    }

    /**
     * Renames speakers of a session; with [$rememberForClient] its client remembers them too (VoiceNames::remembered). A blank
     * name removes the rename. [$version]: the version of the text in front of the person. When the recording shows another one
     * by now, nothing is saved, and the refusal has that one. [$isAnswer]: they were asked about every voice here (VoiceNames), so
     * one that is left blank has no name, and nobody is asked about it again.
     *
     * @param  array<string, string|null>  $names
     * @return array<string, string>
     */
    public function renameSpeakers(CaptureSession $session, array $names, bool $rememberForClient = false, ?string $version = null, bool $isAnswer = false): array
    {
        DB::transaction(function () use ($session, $names, $rememberForClient, $version, $isAnswer): void {
            // The names as they are now, under the row's lock: two people naming two speakers at once keep both names.
            $now = $session->newQueryWithoutScopes()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
            $final = $now->finalTranscript()->first(['id', 'capture_session_id', 'meta']);
            $newer = $version !== null && $version !== $final?->id ? self::shownBy($now, isLocked: false) : null;
            if ($newer !== null && $newer->id !== $version) {
                throw new ApiError(409, 'transcript_replaced', 'This recording has a newer version of its text now. Nothing was changed.', ['transcript' => new TranscriptResource($newer)]);
            }
            $current = $before = $now->speaker_names ?? [];
            foreach ($names as $label => $name) {
                $label = SessionMarkers::cleanText((string) $label);
                if ($label === null) {
                    continue;
                }
                $clean = SessionMarkers::cleanText($name);
                if ($clean !== null && $clean !== $label) {
                    $current[$label] = mb_substr($clean, 0, self::MAX_SPEAKER_CHARS);
                } elseif (! VoiceNames::staysWithout($label, $now, $isAnswer)) {
                    unset($current[$label]);
                } elseif ($isAnswer || ($current[$label] ?? null) !== null) {
                    $current[$label] = '';
                }
            }
            $now->update(['speaker_names' => $current === [] ? null : $current]);
            $client = $rememberForClient ? $now->client()->lockForUpdate()->first() : null;
            if ($client !== null) {
                $stood = array_filter(array_replace(VoiceNames::byItself($now->setRelation('client', $client)), $before), filled(...));
                $blank = array_map(strval(...), array_keys(array_filter($names, static fn (?string $name): bool => SessionMarkers::cleanText($name) === null)));
                $remembered = VoiceNames::remembered($client->speaker_names ?? [], $stood, array_filter($current, filled(...)), $blank);
                $client->update(['speaker_names' => $remembered === [] ? null : $remembered]);
            }
        });

        return $this->speakerNames($session->refresh());
    }

    /**
     * Saves whole segments (vocabulary replacements on a new transcript) with a revision, keeping the original. They were
     * made from [$transcript]'s segments as it was read: when a person has edited it since, their words stay.
     *
     * @param  list<array<string, mixed>>  $segments
     */
    public function saveSegments(Transcript $transcript, array $segments, string $source, ?string $author): Transcript
    {
        $madeFrom = $transcript->segments ?? [];

        return $this->change($transcript, $source, $author, fn (array $now): array => $now === $madeFrom ? $segments : $now, onlyFinished: false);
    }

    /**
     * Saves what [$make] makes of the segments as they are now, read under the transcript's row lock, with a revision: two
     * edits at the same moment follow each other, and neither takes the other's words back.
     *
     * @param  Closure(list<array<string, mixed>>, Transcript): list<array<string, mixed>>  $make  gets the segments and their row
     */
    private function change(Transcript $transcript, string $source, ?string $author, Closure $make, bool $onlyFinished = true): Transcript
    {
        $saved = DB::transaction(function () use ($transcript, $source, $author, $make, $onlyFinished): bool {
            $now = $transcript->newQueryWithoutScopes()->whereKey($transcript->getKey())->lockForUpdate()->firstOrFail();
            if ($onlyFinished) {
                $this->assertEditable($now);
            }
            $lines = $now->segments ?? [];
            $segments = $make($lines, $now);
            $transcript->setRawAttributes($now->getAttributes(), true); // also with nothing to save: the answer shows the words of now
            if ($segments === $lines) {
                return false;
            }
            self::keepOriginal($transcript, $lines, $segments);
            unset($lines);
            $text = self::plainText($segments);
            $transcript->update(['segments' => $segments, 'text' => $text, 'edited_at' => now()]);
            $transcript->revisions()->create(['source' => $source, 'segments' => $segments, 'text' => $text, 'author' => $author]);
            $this->prune($transcript);

            return true;
        });
        if (! $saved) {
            return $transcript;
        }
        // The edit made the views stale: Roman Urdu (or the language's default view) is made again (plan A3), since launch
        // (2.3) once the edits stop for a while, so a run of edits makes them once.
        app(TranscriptViews::class)->autoMake($transcript->refresh(), afterEdit: true);

        return $transcript->refresh();
    }

    /** Keeps the original and the newest [MAX_REVISIONS] other revisions. */
    private function prune(Transcript $transcript): void
    {
        $keep = $transcript->revisions()->where('source', '!=', TranscriptRevision::ORIGINAL)
            ->latest('created_at')->latest('id')->limit(self::MAX_REVISIONS)->pluck('id');
        $transcript->revisions()->where('source', '!=', TranscriptRevision::ORIGINAL)->whereNotIn('id', $keep)->delete();
    }

    private function assertEditable(Transcript $transcript): void
    {
        if ($transcript->status !== TranscriptStatus::Completed) {
            throw new ApiError(409, 'transcript_not_ready', 'Only a finished transcript can be edited.');
        }
    }

    /**
     * `Speaker: text` per line, like the provider transcripts (`TranscriptNormalizer::plainText`).
     *
     * @param  list<array<string, mixed>>  $segments
     */
    public static function plainText(array $segments): string
    {
        return implode("\n", array_map(static fn (array $s): string => ((string) ($s['speaker'] ?? '')).': '.((string) ($s['text'] ?? '')), $segments));
    }

    /**
     * The words an edit of a line brought in that the vocabulary may want, as the apps offer them after an edit (player.ts
     * newTerms): new ones of 2 letters or more that start with a capital or hold a digit, at most 3. No bare number, date or
     * time: an engine leans towards its vocabulary and would hear 5,000 where 4,000 was said. While no engine is given a
     * word with a number (KeytermPolicy::toSend), none is offered: "it gets it right next time" would not be true.
     *
     * @param  bool  $neverNumbers  Madad ("Remember for Khalid:"): no word with a number, whatever the server's switch says
     * @param  bool  $noCurrencies  no engine is given a currency here either (ChangeSwitch::RIYALS)
     * @return list<string>
     */
    public static function newTerms(string $before, string $after, bool $neverNumbers = false, bool $noCurrencies = false): array
    {
        $clean = static fn (string $word): string => (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word);
        $old = array_map(fn (string $word): string => mb_strtolower($clean($word)), preg_split('/\s+/u', $before) ?: []);
        $terms = [];
        foreach (array_map($clean, preg_split('/\s+/u', $after) ?: []) as $word) {
            if (mb_strlen($word) < 2 || in_array(mb_strtolower($word), $old, true) || in_array($word, $terms, true) || NumberWords::only($word)) {
                continue;
            }
            if (preg_match('/^\p{Lu}|\d/u', $word) === 1 && ! ($noCurrencies && KeytermPolicy::isCurrency($word))
                && ($neverNumbers ? ! KeytermPolicy::carriesNumber($word) : KeytermPolicy::toSend([$word]) === KeytermPolicy::sanitize([$word]))) {
                $terms[] = $word;
            }
        }

        return array_slice($terms, 0, 3);
    }

    /** Trimmed, line breaks and runs of spaces collapsed. */
    public static function cleanText(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /**
     * A text as it is compared with another one, however long: spaces never count, and neither does what the framework takes off
     * both ends of all that an app sends (marks of direction, say).
     */
    private static function words(string $text): string
    {
        return Str::trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** A literal search pattern, optionally case-sensitive and whole-word (Unicode letters and digits). */
    public static function pattern(string $find, bool $matchCase, bool $wholeWord): string
    {
        $quoted = preg_quote($find, '/');
        if ($wholeWord) {
            $quoted = '(?<![\p{L}\p{N}_])'.$quoted.'(?![\p{L}\p{N}_])';
        }

        return '/'.$quoted.'/u'.($matchCase ? '' : 'i');
    }
}
