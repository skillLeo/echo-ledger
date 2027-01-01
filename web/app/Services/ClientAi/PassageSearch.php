<?php

declare(strict_types=1);

namespace App\Services\ClientAi;

use App\Enums\TranscriptStatus;
use App\Filament\Support\ConsoleDates;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Transcript;
use App\Services\SettingsRepository;
use App\Services\Views\TranscriptViews;
use App\Support\NotRead;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The passages of a client's transcripts and files that best match a question (v1.4, Ask): windows of 8 transcript
 * lines and paragraphs of files, scored by the question's words. Only these, not everything, go to Claude, so a
 * question costs about a cent and a half.
 *
 * A call is searched in its own words and in its stored translations (the "Show as" views), so a question in one language
 * finds what was said in another. What goes to Claude is always what was said, never a translation.
 *
 * A passage is: kind (call | file), id (session or file), label, title, blocks (the lines or paragraphs Claude can
 * cite), where (per block: the moment in ms of a call line, or the page of a file paragraph) and lines (per block: which
 * line of its transcript it is, from 0; none for a file).
 *
 * @phpstan-type Passage array{kind: string, id: string, label: string, title: string, blocks: list<string>, where: list<int>, lines: list<int>, score: float, order: int}
 */
final class PassageSearch
{
    private const WINDOW = 8;

    private const STEP = 6;

    private const PARAGRAPH_CHARS = 1200;

    /** Since 2.0.0-o: how many recordings Ask across recordings reads at a time. */
    public const BATCH = 10;

    /** How many of a project's latest recordings are searched. */
    public const PROJECT_RECORDINGS = 60;

    /** The transcript columns the search reads (never the text, meta or anything else of a large row). */
    public const TRANSCRIPT_COLUMNS = ['id', 'capture_session_id', 'kind', 'status', 'segments'];

    /** The same with what the stored translations need, for a transcript that has some. */
    public const TRANSLATED_COLUMNS = [...self::TRANSCRIPT_COLUMNS, 'language', 'completed_at', 'edited_at', 'meta'];

    private const STOP = ['the', 'and', 'for', 'was', 'what', 'when', 'did', 'does', 'are', 'with', 'that', 'this', 'from', 'have', 'has',
        'how', 'which', 'who', 'about', 'they', 'there', 'their', 'kya', 'hai', 'tha', 'thi', 'ki', 'ka', 'ke', 'ko', 'aur', 'mein', 'se'];

    /**
     * @var array<string, string> each recording that was searched: when its lines begin and end, in ms, two numbers a line,
     *                            packed, as a person can have a hundred long ones
     */
    private array $searched = [];

    /** @var array<int, int|string> the recordings of a project that top() looked at */
    private array $latest = [];

    public function __construct(private readonly SettingsRepository $settings) {}

    /** How many of [$client]'s recordings with a finished transcript are older than the ones that top() looked at. */
    public function olderOf(Client $client): int
    {
        return count($this->latest) < self::PROJECT_RECORDINGS ? 0 : self::recordingsOf($client)->whereNotIn('id', $this->latest)
            ->whereHas('finalTranscript', fn (Builder $q) => $q->where('status', TranscriptStatus::Completed->value))->count();
    }

    /** @return Builder<CaptureSession> */
    private static function recordingsOf(Client $client): Builder
    {
        return CaptureSession::query()->withoutGlobalScopes()->where('client_id', $client->id)->where('user_id', $client->user_id);
    }

    /**
     * What of the recordings that were searched is not in [$passages] (the additional field `not_read`); null: nothing.
     *
     * @param  list<Passage>  $passages  as the search gave them
     * @return array<string, mixed>|null
     */
    public function notRead(array $passages): ?array
    {
        $given = [];
        foreach ($passages as $passage) {
            if ($passage['kind'] === 'call') {
                $given[$passage['id']] = ($given[$passage['id']] ?? []) + array_fill_keys($passage['lines'], true);
            }
        }

        return NotRead::ofRecordings((function () use ($given): iterable {
            foreach ($this->searched as $id => $packed) {
                $times = array_chunk(array_values((array) unpack('V*', $packed)), 2);
                yield [$times, array_map(static fn (int $line): bool => isset($given[$id][$line]), array_keys($times))];
            }
        })());
    }

    /** @return list<Passage> the best [$count] passages, most recent first among equals */
    public function top(Client $client, string $question, int $count): array
    {
        $sessions = self::recordingsOf($client)->with('finalTranscript')->latest('started_at')->limit(self::PROJECT_RECORDINGS)->get();
        $this->latest = $sessions->modelKeys();
        $words = self::words($question);

        return self::best([...$this->calls($sessions, $words), ...$this->files($client, $words)], $count);
    }

    /**
     * The best [$count] passages of the given recordings' transcripts only (since 2.0.0-o: Ask about one recording, and
     * Ask across a person's recordings), most recent first among equals. The caller decides whose recordings they are.
     *
     * @param  iterable<CaptureSession>  $sessions  newest first, with their final transcript loaded
     * @return list<Passage>
     */
    public function topOfRecordings(iterable $sessions, string $question, int $count): array
    {
        return self::best($this->calls($sessions, self::words($question)), $count);
    }

    /**
     * The same search over many recordings, read [$batch] at a time (since 2.0.0-o, Ask across recordings): only the
     * best [$count] passages are kept from one batch to the next, so memory stays that of one batch however many
     * recordings, and however long, an account has. The answer is the one [topOfRecordings] gives for all of them.
     *
     * @param  list<string>  $sessionIds  newest first, already limited to the person's own recordings
     * @param  Closure(list<string>): iterable<CaptureSession>  $load  one batch of them with their final transcript
     *                                                                 (TRANSCRIPT_COLUMNS), in any order
     * @return list<Passage>
     */
    public function topOfManyRecordings(array $sessionIds, Closure $load, string $question, int $count, int $batch = self::BATCH): array
    {
        $words = self::words($question);
        $matching = [];
        $starts = [];
        foreach (array_chunk($sessionIds, max(1, $batch)) as $n => $ids) {
            $position = array_flip($ids);
            $sessions = [];
            foreach ($load($ids) as $session) {
                $sessions[$position[$session->id] ?? count($ids)] = $session;
            }
            ksort($sessions);
            foreach ($this->calls(array_values($sessions), $words, $n * max(1, $batch)) as $passage) {
                if ($passage['score'] > 0) {
                    $matching[] = $passage;
                } elseif ($matching === [] && $passage['where'] !== [] && $passage['order'] % 1000 === 0) {
                    $starts[] = $passage;
                }
            }
            unset($sessions);
            $matching = self::ranked($matching, $count);
            $starts = $matching === [] ? self::ranked($starts, $count) : [];
        }

        return $matching !== [] ? $matching : $starts;
    }

    /**
     * @param  list<Passage>  $passages
     * @return list<Passage>
     */
    private static function best(array $passages, int $count): array
    {
        $matching = array_values(array_filter($passages, fn (array $p): bool => $p['score'] > 0));
        // Nothing matches the words: the start of the latest calls still lets Claude say what it can (or that it cannot).
        if ($matching === []) {
            $matching = array_values(array_filter($passages, fn (array $p): bool => $p['kind'] === 'call' && $p['where'] !== [] && $p['order'] % 1000 === 0));
        }

        return self::ranked($matching, $count);
    }

    /**
     * The best [$count], most recent first among equals.
     *
     * @param  list<Passage>  $passages
     * @return list<Passage>
     */
    private static function ranked(array $passages, int $count): array
    {
        usort($passages, fn (array $a, array $b): int => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);

        return array_slice($passages, 0, $count);
    }

    /**
     * @param  iterable<CaptureSession>  $sessions  newest first; the first is ranked [$firstRank]
     * @param  list<string>  $words  the question's: each passage is scored by them
     * @return list<Passage>
     */
    private function calls(iterable $sessions, array $words, int $firstRank = 0): array
    {
        $zone = $this->settings->displayTimezone();
        $out = [];
        $rank = $firstRank - 1;
        foreach ($sessions as $session) {
            $rank++;
            $transcript = $session->finalTranscript;
            if ($transcript === null || $transcript->status !== TranscriptStatus::Completed) {
                continue;
            }
            $segments = $transcript->segments ?? [];
            if ($segments === []) {
                continue;
            }
            $this->searched[$session->id] = implode('', array_map(fn (array $s): string => pack('V2', $s['start_ms'] ?? 0, $s['end_ms'] ?? $s['start_ms'] ?? 0), $segments));
            $translations = self::translations($transcript);
            $label = self::label($session, $zone);
            for ($start = 0, $window = 0; $start < count($segments); $start += self::STEP, $window++) {
                $slice = array_slice($segments, $start, self::WINDOW);
                $blocks = array_map(self::line(...), $slice);
                $out[] = [
                    'kind' => 'call',
                    'id' => $session->id,
                    'label' => $label,
                    'title' => $label.' · '.ClientWorkspace::clock((int) ($slice[0]['start_ms'] ?? 0)),
                    'blocks' => $blocks,
                    'where' => array_map(fn (array $s): int => (int) ($s['start_ms'] ?? 0), $slice),
                    'lines' => range($start, $start + count($slice) - 1),
                    // As well as the best of its languages matches: each is a text of its own.
                    'score' => max(array_map(fn (array $lines): float => self::score($words, implode("\n", $lines)),
                        [$blocks, ...array_map(fn (array $lines): array => array_slice($lines, $start, self::WINDOW), $translations)])),
                    'order' => $rank * 1000 + $window,
                ];
                if ($start + self::WINDOW >= count($segments)) {
                    break;
                }
            }
        }

        return $out;
    }

    /** How a recording is named where an answer says what it rests on: its title and its day. */
    public static function label(CaptureSession $session, string $zone): string
    {
        return $session->displayTitle().' · '.ConsoleDates::day($session->started_at->copy()->setTimezone($zone), 'en');
    }

    /**
     * A line of a call as the AI reads it: "[2:05] Ali: ...".
     *
     * @param  array<string, mixed>  $segment
     */
    public static function line(array $segment): string
    {
        return '['.ClientWorkspace::clock((int) ($segment['start_ms'] ?? 0)).'] '.self::speaker($segment).': '.($segment['text'] ?? '');
    }

    /** @param  array<string, mixed>  $segment */
    public static function speaker(array $segment): string
    {
        return in_array($segment['speaker'] ?? '', ['Me', ''], true) ? 'You' : (string) $segment['speaker'];
    }

    /**
     * The stored translations of [$transcript], a text for each of its lines; none while they are being made, when they no
     * longer fit its words, or when the row was read without them (TRANSCRIPT_COLUMNS).
     *
     * @return list<list<string|null>>
     */
    private static function translations(Transcript $transcript): array
    {
        if (($transcript->getAttributes()['meta'] ?? null) === null || TranscriptViews::storedStatus($transcript) !== 'ready') {
            return [];
        }
        $state = app(TranscriptViews::class)->state($transcript);

        return array_values(array_filter(array_map(static fn (string $view): mixed => $state[$view] ?? null, array_keys(TranscriptViews::VIEWS)), is_array(...)));
    }

    /**
     * @param  list<string>  $words  the question's: each passage is scored by them
     * @return list<Passage>
     */
    private function files(Client $client, array $words): array
    {
        $out = [];
        $files = ClientFile::query()->withoutGlobalScopes()->where('client_id', $client->id)->where('status', 'ready')->latest()->get();
        foreach ($files as $rank => $file) {
            $page = 1;
            $blocks = [];
            $where = [];
            // Without "u", \R takes the second byte of the letter meem for the end of a line and cuts it in half. With it, one
            // broken byte in a text kept from before would leave the whole document out.
            foreach (preg_split('/\R{2,}|(?==== (?:Page \d+|Sheet .{0,300}) ===)/u', mb_scrub((string) $file->text, 'UTF-8')) ?: [] as $chunk) {
                if (preg_match('/^=== Page (\d+) ===/', $chunk, $m) === 1) {
                    $page = (int) $m[1];
                    $chunk = (string) preg_replace('/^=== Page \d+ ===\s*/u', '', $chunk);
                }
                foreach (self::pieces(trim($chunk)) as $piece) {
                    $blocks[] = $piece;
                    $where[] = $page;
                }
            }
            // Paragraphs go up four at a time, so one passage keeps its context.
            foreach (array_chunk(array_keys($blocks), 4) as $n => $keys) {
                $paragraphs = array_map(fn (int $k): string => $blocks[$k], $keys);
                $out[] = [
                    'kind' => 'file',
                    'id' => $file->id,
                    'label' => $file->name,
                    'title' => $file->name.' · page '.$where[$keys[0]],
                    'blocks' => $paragraphs,
                    'where' => array_map(fn (int $k): int => $where[$k], $keys),
                    'lines' => [],
                    'score' => self::score($words, implode("\n", $paragraphs)),
                    'order' => 500_000 + $rank * 1000 + $n,
                ];
            }
        }

        return $out;
    }

    /**
     * A paragraph in pieces of at most PARAGRAPH_CHARS, cut where a line ends, or else between two words: a number cut in
     * two would be two other numbers. Each further piece of a sheet says again which sheet it is and what stands in its
     * first row, the heads of its columns: "B120: 5,000" alone tells nobody what it is the price of.
     *
     * @return list<string>
     */
    private static function pieces(string $text): array
    {
        $heads = preg_match('/^=== Sheet [^\n]* ===\n[^\n]*\n/u', $text, $m) === 1 && mb_strlen($m[0]) <= self::PARAGRAPH_CHARS / 3 ? $m[0] : '';
        // From one letter to the last that still fits: before the end of a line, else before a space, else (one word longer
        // than a piece) anywhere. In one go over the text, which can be a million letters long.
        $most = self::PARAGRAPH_CHARS - mb_strlen($heads) - 2;
        $upTo = "\\S(?:.{0,{$most}}\\S)?";
        $search = "/{$upTo}(?=\\s*?(?:\\R|\\z))|{$upTo}(?=\\s)|{$upTo}/us";
        if (preg_match_all($search, $text, $m) === false) {
            // It gives up on a gap of some hundred thousand spaces: such a gap says no more than the end of a line does. On
            // whatever else it gives up, a text that is cut anywhere is better than none.
            $text = preg_replace('/(?<!\s)\s{1000,}+/u', "\n", $text) ?? $text;
            $m = preg_match_all($search, $text, $m) === false ? [mb_str_split($text, $most)] : $m;
        }
        $pieces = $m[0];
        for ($n = 1; $n < count($pieces); $n++) {
            $pieces[$n] = $heads.$pieces[$n];
        }

        return $pieces;
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower($text), $m);

        return array_values(array_unique(array_diff($m[0], self::STOP)));
    }

    /** How well a passage matches: each question word found counts, rarer long words more, longer passages a little less. */
    /** @param list<string> $words */
    public static function score(array $words, string $text): float
    {
        if ($words === []) {
            return 0.0;
        }
        $haystack = mb_strtolower($text);
        $score = 0.0;
        foreach ($words as $word) {
            $hits = mb_substr_count($haystack, $word);
            if ($hits > 0) {
                $score += (1 + log(1 + $hits)) * min(2.0, mb_strlen($word) / 4);
            }
        }

        return $score / (1 + log(1 + mb_strlen($haystack) / 2000));
    }
}
