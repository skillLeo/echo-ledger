<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\Views\TranscriptViews;
use App\Stt\KeytermPolicy;
use App\Support\NumberWords;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    public const MAX_SPEAKER_CHARS = 60;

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
        $changed = $this->change($transcript, TranscriptRevision::REPLACE, $author, function (array $segments) use ($pattern, $replace, &$count): array {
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

            return self::withEdits($segments, $edits);
        });

        return [$changed, $count];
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

    /** Puts the provider's original text back (a revision records it); a transcript never edited is unchanged. */
    public function restoreOriginal(Transcript $transcript, ?string $author = null): Transcript
    {
        $original = $transcript->revisions()->where('source', TranscriptRevision::ORIGINAL)->first();
        if (! $original instanceof TranscriptRevision) {
            return $transcript;
        }
        DB::transaction(function () use ($transcript, $original, $author): void {
            $transcript->newQueryWithoutScopes()->whereKey($transcript->getKey())->lockForUpdate()->firstOrFail();
            $transcript->update(['segments' => $original->segments, 'text' => $original->text, 'edited_at' => null]);
            $transcript->revisions()->create([
                'source' => TranscriptRevision::RESTORE, 'segments' => $original->segments, 'text' => $original->text, 'author' => $author,
            ]);
        });

        return $transcript->refresh();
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
     * Saves what [$make] makes of the segments as they are now, read under the transcript's row lock, with a revision: two
     * edits at the same moment follow each other, and neither takes the other's words back.
     *
     * @param  Closure(list<array<string, mixed>>): list<array<string, mixed>>  $make
     */
    private function change(Transcript $transcript, string $source, ?string $author, Closure $make, bool $onlyFinished = true): Transcript
    {
        $saved = DB::transaction(function () use ($transcript, $source, $author, $make, $onlyFinished): bool {
            $now = $transcript->newQueryWithoutScopes()->whereKey($transcript->getKey())->lockForUpdate()->firstOrFail();
            if ($onlyFinished) {
                $this->assertEditable($now);
            }
            $segments = $make($now->segments ?? []);
            if ($segments === ($now->segments ?? [])) {
                return false;
            }
            $transcript->setRawAttributes($now->getAttributes(), true);
            if (! $transcript->revisions()->where('source', TranscriptRevision::ORIGINAL)->exists()) {
                $transcript->revisions()->create([
                    'source' => TranscriptRevision::ORIGINAL, 'segments' => $transcript->segments ?? [], 'text' => $transcript->text,
                ]);
            }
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
