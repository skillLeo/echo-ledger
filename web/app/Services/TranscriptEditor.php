<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SttProviderKey;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\Views\TranscriptViews;
use App\Stt\HindiLines;
use App\Stt\KeytermPolicy;
use App\Support\NumberWords;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Transcript editing (docs/API.md "Editing transcripts", since v1.1): segment text edits, find and replace,
 * restoring the provider's original, the revision list, and speaker names per session (remembered per client).
 * Timings never change: an edited segment keeps its start and end and drops its word timings. A replaced word takes the
 * time of the one it stands for, and all others stay as they were (ReplacedWords).
 */
final class TranscriptEditor
{
    /** Revisions kept per transcript besides the original. */
    public const MAX_REVISIONS = 50;

    public const MAX_SEGMENT_CHARS = 5000;

    public const MAX_SPEAKER_CHARS = 60;

    /** What a line knows about its words: how sure the engine was of each, and what a second one heard or could not hear there. An edit takes all of it away. */
    private const MARKS = ['words' => true, 'uncertain' => true, 'check' => true, DoubleCheck::SECOND_READING => true, DoubleCheck::NOT_HEARD => true];

    /**
     * Replaces the text of the given segments (index => text) and saves a revision.
     *
     * @param  array<int, string>  $edits
     */
    public function edit(Transcript $transcript, array $edits, ?string $author = null, string $source = TranscriptRevision::EDIT): Transcript
    {
        return $this->change($transcript, $source, $author, fn (array $segments): array => self::withEdits($segments, $edits));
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
     * Find and replace across every segment. Returns the number of replacements (0 saves nothing).
     *
     * @return array{0: Transcript, 1: int}
     */
    public function replace(Transcript $transcript, string $find, string $replace, bool $matchCase = false, bool $wholeWord = false, ?string $author = null): array
    {
        $this->assertEditable($transcript);
        if (trim($find) === '') {
            throw new ApiError(422, 'find_empty', 'Type the text to find.');
        }
        $pattern = self::pattern($find, $matchCase, $wholeWord);
        $count = 0;
        $changed = $this->change($transcript, TranscriptRevision::REPLACE, $author, function (array $segments, array $meta) use ($pattern, $replace, &$count): array {
            $edits = [];
            $count = 0;
            foreach ($segments as $index => $segment) {
                $text = (string) ($segment['text'] ?? '');
                $replaced = preg_replace_callback($pattern, static fn (): string => $replace, $text, -1, $n);
                if ($n > 0 && $replaced !== null && self::cleanText($replaced) !== '') {
                    $edits[$index] = $replaced;
                    $count += $n;
                }
            }

            return self::withReplaced($segments, $edits, $pattern, $replace, $meta);
        });

        return [$changed, $count];
    }

    /** As [edit], for a line in which [$replace] stands where [$find] stood first: one that has it no longer stays as it is. */
    public function replaceFirst(Transcript $transcript, int $index, string $find, string $replace, ?string $author = null): Transcript
    {
        return $this->change($transcript, TranscriptRevision::EDIT, $author, function (array $segments, array $meta) use ($index, $find, $replace): array {
            $text = (string) ($segments[$index]['text'] ?? '');
            $at = mb_strpos($text, $find);
            if ($at === false) {
                return $segments;
            }

            return self::withReplaced($segments, [$index => mb_substr($text, 0, $at).$replace.mb_substr($text, $at + mb_strlen($find))],
                '/\A(?s:.{'.$at.'})\K'.preg_quote($find, '/').'/u', $replace, $meta);
        });
    }

    /**
     * [$segments] with their [$edits], in which [$replace] stands wherever [$pattern] was found. Only the words that were replaced
     * are a person's now: what is known about all others stays.
     *
     * @param  list<array<string, mixed>>  $segments
     * @param  array<int, string>  $edits
     * @param  array<string, mixed>  $meta
     * @return list<array<string, mixed>>
     */
    private static function withReplaced(array $segments, array $edits, string $pattern, string $replace, array $meta): array
    {
        return array_map(static fn (array $line, array $new): array => $new === $line ? $line : ReplacedWords::in($line, $new, $pattern, $replace, $meta),
            $segments, self::withEdits($segments, $edits));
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
            $words = isset($marks['words']) ? self::leastSure($first['words'] ?? $marks['words'], $marks['words']) : null;
            if ($words !== ($marks['words'] ?? null)) {
                // Words were replaced, and are back: the doubts of the engine come back with them.
                return [...$first, ...$marks, 'words' => $words];
            }
            // A check takes nothing else away: the line was heard, or what the second engine heard there is a `check` now.
            $known = array_diff_key($first, [DoubleCheck::NOT_HEARD => true, ...(isset($marks['check']) ? [DoubleCheck::SECOND_READING => true] : [])]);

            return [...$known, ...$marks];
        }
        unset($marks['words']);
        // What was known already stands with the words of [$first]: only what was heard since is compared with them.
        $marks = array_filter($marks, static fn (mixed $mark, string $key): bool => $mark !== ($first[$key] ?? null), ARRAY_FILTER_USE_BOTH);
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

    /**
     * The words of a line as their engine wrote them ([$first]), with what a check has found out about them since ([$now]): it makes none
     * of them surer.
     *
     * @param  list<array<string, mixed>>  $first
     * @param  list<array<string, mixed>>  $now
     * @return list<array<string, mixed>>
     */
    private static function leastSure(array $first, array $now): array
    {
        if (count($first) !== count($now)) {
            return $first;
        }
        $sure = static fn (array $word): float => is_numeric($word['confidence'] ?? null) ? (float) $word['confidence'] : 1.0;

        return array_map(static fn (array $was, array $is): array => [...$was, ...array_intersect_key($is, ['alt' => true, 'alt_by' => true, 'probably' => true, 'tie_by' => true]),
            ...($sure($is) < $sure($was) ? ['confidence' => $is['confidence']] : [])], $first, $now);
    }

    /** @return Collection<int, TranscriptRevision> newest first */
    public function revisions(Transcript $transcript): Collection
    {
        return $transcript->revisions()->latest('created_at')->latest('id')->get();
    }

    /**
     * Speaker names of a session: the client's remembered names, overridden by the session's own.
     *
     * @return array<string, string> speaker label (as in the segments) → name
     */
    public function speakerNames(CaptureSession $session): array
    {
        return array_merge($session->client->speaker_names ?? [], $session->speaker_names ?? []);
    }

    /**
     * Renames speakers of a session; with [$rememberForClient] the names also become the client's defaults. A blank
     * name removes the rename.
     *
     * @param  array<string, string|null>  $names
     * @return array<string, string>
     */
    public function renameSpeakers(CaptureSession $session, array $names, bool $rememberForClient = false): array
    {
        DB::transaction(function () use ($session, $names, $rememberForClient): void {
            // The names as they are now, under the row's lock: two people naming two speakers at once keep both names.
            $now = $session->newQueryWithoutScopes()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
            $current = $now->speaker_names ?? [];
            foreach ($names as $label => $name) {
                $label = SessionMarkers::cleanText((string) $label);
                if ($label === null) {
                    continue;
                }
                $clean = SessionMarkers::cleanText($name);
                if ($clean === null || $clean === $label) {
                    unset($current[$label]);
                } else {
                    $current[$label] = mb_substr($clean, 0, self::MAX_SPEAKER_CHARS);
                }
            }
            $now->update(['speaker_names' => $current === [] ? null : $current]);
            $client = $rememberForClient ? $now->client()->lockForUpdate()->first() : null;
            if ($client !== null) {
                $remembered = array_merge($client->speaker_names ?? [], $current);
                foreach ($names as $label => $name) {
                    if (SessionMarkers::cleanText($name) === null) {
                        unset($remembered[(string) $label]);
                    }
                }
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
     * Saves what [$make] makes of the segments (and the `meta`) as they are now, read under the transcript's row lock, with a
     * revision: two edits at the same moment follow each other, and neither takes the other's words back.
     *
     * @param  Closure(list<array<string, mixed>>, array<string, mixed>): list<array<string, mixed>>  $make
     */
    private function change(Transcript $transcript, string $source, ?string $author, Closure $make, bool $onlyFinished = true): Transcript
    {
        $saved = DB::transaction(function () use ($transcript, $source, $author, $make, $onlyFinished): bool {
            $now = $transcript->newQueryWithoutScopes()->whereKey($transcript->getKey())->lockForUpdate()->firstOrFail();
            if ($onlyFinished) {
                $this->assertEditable($now);
            }
            $lines = $now->segments ?? [];
            $segments = $make($lines, $now->meta ?? []);
            if ($segments === $lines) {
                return false;
            }
            $transcript->setRawAttributes($now->getAttributes(), true);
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
     * `Speaker: text` per line, like the provider transcripts (`TranscriptNormalizer::plainText`). A Library row and a
     * notification show the start of it, so a line that came in Hindi letters has its marks in it (HindiLines::said).
     *
     * @param  list<array<string, mixed>>  $segments
     */
    public static function plainText(array $segments): string
    {
        return implode("\n", array_map(static fn (array $s): string => ((string) ($s['speaker'] ?? '')).': '.HindiLines::said($s), $segments));
    }

    /** Trimmed, line breaks and runs of spaces collapsed, at most [MAX_SEGMENT_CHARS] characters. */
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

    public static function cleanText(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, self::MAX_SEGMENT_CHARS);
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
