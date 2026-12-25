<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Exceptions\ApiError;
use App\Jobs\ReadForFactsJob;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Documents\PageText;
use App\Services\Documents\PdfPage;
use App\Services\Documents\PdfText;
use App\Services\Documents\PopplerTool;
use App\Services\Documents\SheetText;
use App\Services\Documents\WordFile;
use App\Services\Documents\WordText;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Services\Usage\PaidCall;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads one paper of a project that was taken for it, the same way as a call (CallReader): the model points, the gates look,
 * the saver saves. A paper is what a stranger wrote: nothing in it is ever a deal, and a number counts for sure only when two
 * readers saw it. A long one goes in parts, five pages or so many lines at a time, each with its own questions and its own
 * transaction. Whatever goes wrong ends here with a fixed word: an error can hold a line of the paper, so its text goes
 * nowhere.
 *
 * @phpstan-import-type Taken from ProjectFacts
 *
 * @phpstan-type Part array{why: string|null, lines: list<Line>, sure: Closure(list<string>): list<Line>, from: int, to: int, last: bool, missed: bool}
 * @phpstan-type GoingPaper array{taken: Taken, part: int, key: string, pages?: list<int>|null, missed?: bool, numbers?: int, sure?: int}
 */
final class PaperReader
{
    /** So many lines, or so many letters, of a paper without pages are asked about at once: about twelve pages. */
    private const LINES = 450;

    private const LETTERS = 40_000;

    /** The most letters of five pages in one question, the heads of their tables said again with every row. */
    private const ON_PAGES = 100_000;

    /** So many lines before a part go with it: the heading over a price can stand on the page before. */
    private const BEFORE = 20;

    /** What was busy, or whose job never came back, is tried so often; after that somebody has to ask for it. */
    private const TRIES = 3;

    /** Seconds the pages may take before the long question is asked: it needs the rest of the job's time. */
    private const FOR_PAGES = 110;

    private const PDF = 'application/pdf';

    private const WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private const SHEET = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** Why a file could not be read, in the fixed words of a source. */
    private const STATES = [PopplerTool::NOT_AVAILABLE => 'no_reader', PopplerTool::PASSWORD => 'password', PopplerTool::TOO_SLOW => 'slow', SheetText::TOO_LARGE => 'large', SheetText::OLD => 'old'];

    public function __construct(
        private readonly FactModel $model,
        private readonly PageWords $words,
        private readonly PageNumbers $numbers,
        private readonly PageText $pages,
        private readonly PaperPrice $price,
        private readonly ClientWorkspace $workspace,
        private readonly RecordingFiles $files,
        private readonly Saver $saver,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * @param  GoingPaper|null  $going  a part of a paper that is being read; null: from its beginning
     * @param  int  $allowed  so many pages may be read: what goes by itself, or what the person saw the price of
     * @return string|null the fixed word why it was not read; null when it was, or when it is another job's by now
     */
    public function read(ProjectFacts $door, Client $file, User $person, ClientFile $paper, ?array $going, int $allowed = PaperPrice::BY_ITSELF): ?string
    {
        $start = now();
        $bytes = $this->bytes($paper);
        $hash = self::hash($bytes ?? '');
        $part = $going['part'] ?? 0;
        $taken = $going === null ? $door->takeToRead(self::source($paper), ['text_hash' => $hash, 'reader' => 'kf-'.Book::data()['version'], 'prompt' => $this->model->version()]) : $going['taken'];
        if ($taken === null || ($bytes !== null && $taken['text_hash'] !== $hash)) {
            return null;
        }
        $over = function (string $state, string $why, bool $asked = true) use ($door, $taken, $part): string {
            $door->wasRead($taken, $state, ['reason' => $why, 'asked' => $asked], $part === 0);

            return $why;
        };
        // The first part is taken once (takeToRead); the job of another one may come twice.
        $isFirst = $going === null || Cache::add('madad-read:'.$going['key'], now()->getTimestamp(), now()->addDay());
        if (! $isFirst && now()->getTimestamp() - (int) Cache::get('madad-read:'.$going['key']) <= ReadForFactsJob::SECONDS) {
            return null; // Another worker has it.
        }
        try {
            // Its worker died with this very question, maybe because of it: never asked, and paid, over and over.
            if (! $isFirst || $taken['try'] > self::TRIES) {
                return $over('failed', 'lost');
            }
            if ($bytes === null) {
                return $over('failed', 'gone');
            }
            // Without the program that opens a PDF the server is not whole: once it is, the paper is read by itself.
            $not = static fn (string $why): string => $why === 'no_reader' ? $over('waiting', $why, false) : $over($why === 'kind' ? 'skipped' : 'failed', $why);
            // The pages of a PDF are asked about first of all; whatever else there is becomes lines without a question. Only
            // the pages that were counted are ever asked about, and none when they could not be.
            $pages = $going['pages'] ?? null;
            if ($paper->mime === self::PDF && $pages === null) {
                ['state' => $state, 'pages' => $pages, 'count' => $count] = $this->price->ofPdf($bytes);
                if ($state !== PopplerTool::OK) {
                    return $not(self::why($state));
                }
                if ($pages === []) {
                    return $over('skipped', 'empty');
                }
                $why = $this->tooMuch($file, $count, $allowed);
                if ($why !== null) {
                    return $over('waiting', $why, asked: false);
                }
            }
            $pay = fn (string $purpose): Closure => fn (array $worst, Closure $call): array => $this->spend($file, $purpose, $worst, $call);
            $read = PaidCall::forProject($file, null, fn (): array => $this->part($paper->mime, $bytes, $part, $pages ?? [], $pay('file')));
            if ($read['why'] !== null) {
                return $not($read['why']);
            }
            ['lines' => $lines, 'from' => $from, 'to' => $to, 'last' => $isLast] = $read;
            $own = array_slice($lines, $from, $to - $from);
            $hasWords = array_any($own, static fn (Line $line): bool => $line->clear);
            $why = $part === 0 && $paper->mime !== self::PDF ? $this->tooMuch($file, PaperPrice::pagesFor($lines), $allowed) : null;
            if ($why !== null) {
                return $over('waiting', $why, asked: false);
            }
            $missed = ($going['missed'] ?? false) || $read['missed'] || count(self::readable($own)) < count($own);
            if (! $hasWords && $part === 0 && $isLast && ! $missed) {
                return $over('skipped', 'empty');
            }
            if ($hasWords && $start->diffInSeconds(now()) > self::FOR_PAGES) {
                throw new NotRead('time', later: true);
            }
            $near = max(0, $from - self::BEFORE);
            $claims = ! $hasWords ? new Claims([]) : PaidCall::forProject($file, null,
                fn (): Claims => $this->model->read('document', self::readable(array_slice($lines, $near, $to - $near)), $door->topics(), $pay('paper_facts')));
            $refs = array_flip(array_column($own, 'ref'));
            $claims = (new Claims(array_values(array_filter($claims->claims, static fn (Claim $claim): bool => isset($refs[$claim->ref]))), $claims->topics))->where($lines);
            // Which numbers of a line are sure takes time, so only the lines that were pointed at are looked at for it.
            $passed = Gates::run('document', $read['sure'](array_column($claims->claims, 'ref')), $claims->claims, $paper->created_at->copy()->setTimezone($this->settings->timezoneFor($person))->shiftTimezone('UTC'));

            $soFar = [
                'missed' => $missed,
                'numbers' => ($going['numbers'] ?? 0) + count(array_filter($passed->facts, static fn (Found $found): bool => $found->value !== null)),
                'sure' => ($going['sure'] ?? 0) + count(array_filter($passed->facts, static fn (Found $found): bool => $found->value !== null && ! $found->value->check)),
            ];
            $next = static fn (): mixed => ReadForFactsJob::dispatch($file->id, (int) $file->workspace_id, (int) $file->user_id, ['taken' => $taken, 'part' => $part + 1, 'key' => (string) Str::ulid(), 'pages' => $pages, ...$soFar]);
            // Said once for the whole paper: some pages could not be read, or every number of it waits for the person's look.
            $reason = $soFar['missed'] ? 'pages' : ($soFar['numbers'] > 0 && $soFar['sure'] === 0 ? 'look' : null);
            $this->saver->save($door, $taken, $claims, $passed, static fn (Found $found): array => ['client_file_id' => $paper->id, 'made_by' => 'import', 'happened_at' => $paper->created_at],
                null, $part === 0, $isLast, $isLast ? null : $next, $isLast ? $reason : null);

            return null;
        } catch (NotRead $e) {
            return $over($e->later && $taken['try'] < self::TRIES ? 'waiting' : 'failed', $e->why);
        } catch (ApiError $e) {
            // Nothing was asked: no key, turned off, or the money of the month is used up. It waits for better days.
            return $over('waiting', $e->apiCode() === 'ai_budget_reached' ? 'money' : 'key', asked: false);
        } catch (Throwable $e) {
            Log::warning('A paper was not read for facts', ['file' => $paper->id, 'error' => $e::class]);

            return $over('failed', 'error');
        }
    }

    /**
     * The paper as the door names it. Nobody knows of which day it is: it counts from the moment it came.
     *
     * @return array{source_type: string, client_file_id: string, happened_at: Carbon}
     */
    public static function source(ClientFile $paper): array
    {
        return ['source_type' => 'document', 'client_file_id' => $paper->id, 'happened_at' => $paper->created_at];
    }

    /** The keyed hash of a file as it was sent, or of a pasted text: the same paper twice has it twice. */
    public static function hash(string $bytes): string
    {
        return hash_hmac('sha256', $bytes, 'client-fact-papers|'.config('app.key'));
    }

    /**
     * `long`: the person has to see the price of so many pages first. `money`: it does not fit into what is left of the month,
     * and half a paper helps nobody. Null for one that may be read.
     */
    private function tooMuch(Client $file, int $pages, int $allowed): ?string
    {
        $budget = $this->workspace->budget((int) $file->workspace_id);

        return match (true) {
            $pages > $allowed => 'long',
            PaperPrice::usd($pages) > $budget['budget_usd'] - $budget['spent_usd'] => 'money',
            default => null,
        };
    }

    /**
     * The lines of a paper, those from [from] up to [to] being this part's own; [sure] gives them once more, those with these
     * places with the numbers that are sure in them.
     *
     * @param  list<int>  $pages  of a PDF: the pages that may be asked about
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(): array<string, mixed>): array<string, mixed>  $pay
     * @return Part
     */
    private function part(string $mime, string $bytes, int $part, array $pages, Closure $pay): array
    {
        if ($mime === self::PDF) {
            return $this->pages($bytes, array_slice($pages, $part * PageQuestion::PAGES, PageQuestion::PAGES), $pages, $pay);
        }
        if ($mime === self::WORD || $mime === self::SHEET) {
            $file = $mime === self::WORD ? WordText::read($bytes) : SheetText::read($bytes);
            if (! $file->ok()) {
                return self::not(self::why($file->state));
            }

            return self::ofLines(static fn (array $sure): array => $file instanceof WordFile ? DocumentLines::ofWord($file, $sure) : DocumentLines::ofSheet($file, $sure), $part);
        }
        if (! str_starts_with($mime, 'text/')) {
            return self::not('kind');
        }

        return strlen($bytes) > 4 * PaperPrice::MOST_LETTERS || mb_strlen($bytes) > PaperPrice::MOST_LETTERS ? self::not('large') : self::ofLines(static fn (array $sure): array => DocumentLines::ofText($bytes, $sure), $part);
    }

    /**
     * Five pages: those that are not for code are read from their pictures, and the numbers of the others are seen a second
     * time. The pages before them that code can read stand before them, for what a line goes back to. A page that was counted
     * as one without anything on it is that here too: nobody pays for a look at it.
     *
     * @param  list<int>  $own
     * @param  list<int>  $filled  all pages of the paper with something on them
     * @return Part
     */
    private function pages(string $pdf, array $own, array $filled, Closure $pay): array
    {
        if ($own === []) {
            return self::not('broken');
        }
        $text = $this->pages->read($pdf, function (array $pages) use ($pdf, $own, $filled, $pay): array {
            $mine = array_values(array_intersect($pages, $own));

            return array_fill_keys(array_diff($pages, $filled), '') + ($mine === [] ? [] : $this->words->of($pdf, $mine, $pay));
        });
        if (! $text->ok()) {
            return self::not(self::why($text->state));
        }
        ['text' => $text, 'seen' => $seen] = $this->numbers->check($pdf, $text, $pay, $own);
        // Later pages come with their own part.
        $upTo = new PdfText($text->state, array_values(array_filter($text->pages, static fn (PdfPage $page): bool => $page->number <= max($own))));
        $lines = DocumentLines::ofPdf($upTo, $seen, []);
        $from = count(array_filter($lines, static fn (Line $line): bool => (int) $line->page < $own[0]));
        if (self::letters(array_slice($lines, $from)) > self::ON_PAGES) {
            return self::not('large');
        }

        return ['why' => null, 'lines' => $lines, 'sure' => static fn (array $sure): array => DocumentLines::ofPdf($upTo, $seen, $sure), 'from' => $from, 'to' => count($lines), 'last' => max($own) === max($filled),
            'missed' => array_any($text->pages, static fn (PdfPage $page): bool => in_array($page->number, $own, true) && $page->state === PdfPage::BROKEN)];
    }

    /**
     * @param  Closure(list<string>): list<Line>  $all  the lines of the whole file, those with these places with their sure numbers
     * @return Part
     */
    private static function ofLines(Closure $all, int $part): array
    {
        $lines = $all([]);
        if (self::letters($lines) > PaperPrice::MOST_LETTERS) {
            return self::not('large');
        }
        $from = 0;
        for ($n = 0; ; $n++) {
            $to = $from;
            $letters = 0;
            while ($to < count($lines) && $to - $from < self::LINES && ($to === $from || $letters + mb_strlen($lines[$to]->text) <= self::LETTERS)) {
                $letters += mb_strlen($lines[$to++]->text);
            }
            if ($n === $part || $to === count($lines)) {
                return ['why' => null, 'lines' => $lines, 'sure' => $all, 'from' => $n === $part ? $from : $to, 'to' => $to, 'last' => $to === count($lines), 'missed' => false];
            }
            $from = $to;
        }
    }

    /**
     * Without the lines that are too long to be looked at (DocumentLines::LONGEST).
     *
     * @param  list<Line>  $lines
     * @return list<Line>
     */
    private static function readable(array $lines): array
    {
        return array_values(array_filter($lines, static fn (Line $line): bool => mb_strlen($line->text) <= DocumentLines::LONGEST));
    }

    /** @param  list<Line>  $lines */
    private static function letters(array $lines): int
    {
        return (int) array_sum(array_map(static fn (Line $line): int => mb_strlen($line->text), $lines));
    }

    /** Why a file in this state is not read. */
    private static function why(string $state): string
    {
        return self::STATES[$state] ?? 'broken';
    }

    /** @return Part */
    private static function not(string $why): array
    {
        return ['why' => $why, 'lines' => [], 'sure' => static fn (): array => [], 'from' => 0, 'to' => 0, 'last' => true, 'missed' => false];
    }

    /**
     * @param  array{input_tokens: int, output_tokens: int, model: string}  $worst
     * @param  Closure(): array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private function spend(Client $file, string $purpose, array $worst, Closure $call): array
    {
        return $this->workspace->spend(['user' => (int) $file->user_id, 'workspace' => (int) $file->workspace_id, 'client' => $file->id, 'session' => null], $purpose, $worst, $call);
    }

    /** The file as it was sent, or the words of a pasted text. */
    private function bytes(ClientFile $paper): ?string
    {
        if ($paper->path === null) {
            return $paper->text;
        }
        if (! $this->files->exists($paper->path)) {
            return null;
        }
        $bytes = '';
        // No arrow function around it: that one would fill a copy of $bytes.
        $this->files->readDecrypted($paper->path, $paper->id, static function (callable $decrypt) use (&$bytes): int {
            return $decrypt(static function (string $part) use (&$bytes): void {
                $bytes .= $part;
            });
        });

        return $bytes;
    }
}
