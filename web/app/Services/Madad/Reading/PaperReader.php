<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Exceptions\ApiError;
use App\Jobs\ReadForFactsJob;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Documents\DocumentText;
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
use App\Services\Madad\Facts\Passed;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Services\Usage\PaidCall;
use App\Services\Usage\UnusableAnswer;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Reads one paper of a project that was taken for it, the same way as a call (CallReader): the model points, the gates look,
 * the saver saves. A paper is what a stranger wrote: nothing in it is ever a deal, and a number counts for sure only when two
 * readers saw it. A long one goes in parts, five pages or so many lines at a time, each with its own questions and its own
 * transaction. Whatever goes wrong ends here with a fixed word: an error can hold a line of the paper, so its text goes
 * nowhere.
 *
 * @phpstan-import-type Going from CallReader
 *
 * @phpstan-type Part array{why: string|null, lines: list<Line>, doubt: list<string>, sure: Closure(list<string>): list<Line>, from: int, to: int, last: bool, missed: bool}
 */
final class PaperReader
{
    /** So many lines, or so many letters, of a paper without pages are asked about at once: about five pages of a price list (CallReader::PART). */
    private const LINES = 200;

    private const LETTERS = 40_000;

    /** The most letters of five pages in one question, the heads of their tables said again with every row. */
    private const ON_PAGES = 100_000;

    /** So many lines before a part go with it: the heading over a price can stand on the page before. */
    private const BEFORE = 20;

    /** What was busy, or whose job never came back, is tried so often; after that somebody has to ask for it. */
    private const TRIES = 3;

    /** Seconds the pages may take before the long question is asked: it needs the rest of the job's time. */
    private const FOR_PAGES = 110;

    /**
     * Kinds that are always for the person to look at: that their words were read right does not say what they belong to. "4 visits" in one cell and
     * "a month" in the next one, "not included" over a list or behind the last of three things, "5 SAR" under "Price per word" or under a heading that
     * says "without tax".
     */
    private const TO_LOOK_AT = ['quantity', 'scope', 'price', 'payment'];

    /** Seconds after which nobody waits for a second reading of its pages any more: then their words are for the person to look at, and the paper is read all the same. */
    private const FOR_AGAIN = 100;

    /** Counted with what the gates drop: a part of the paper with a page or a line that could not be read. */
    private const NOT_SEEN = 'not_seen';

    /** Said to the parts behind it: a line of this part was not read the same two times. */
    private const IN_DOUBT = 'in_doubt';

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
        private readonly Paying $paying,
        private readonly ReadingCredits $credits,
        private readonly RecordingFiles $files,
        private readonly Saver $saver,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * How many pages may be read stands with its row: those the person saw the price of, or as many as go by themselves.
     *
     * @param  Going|null  $going  a part of a paper that is being read; null: from its beginning
     * @return string|null the fixed word why it was not read; null when it was, or when it is another job's by now
     */
    public function read(ProjectFacts $door, Client $file, User $person, ClientFile $paper, ?array $going): ?string
    {
        $start = now();
        $bytes = $this->bytes($paper);
        $taken = $going === null ? $door->takeToRead(self::source($paper), ['text_hash' => self::hash($bytes ?? ''), 'reader' => 'kf-'.Book::data()['version'], 'prompt' => $this->model->version()])
            : $door->takePart($going['taken'], ReadForFactsJob::SECONDS);
        if ($taken === null) {
            return null; // Another worker has it, or the very same paper is read already.
        }
        $part = $taken['part'];
        $count = null;
        $isPaid = false; // The pages were asked about: whoever begins again pays for them once more.
        $over = function (string $state, string $why, bool $asked = true) use ($door, $taken, $part, &$count): string {
            $door->wasRead($taken, $state, ['reason' => $why, 'asked' => $asked, 'pages' => $count], $part === 0);

            return $why;
        };
        $wait = static fn (string $why, bool $asked): string => $over(! $asked || $taken['try'] < self::TRIES ? 'waiting' : 'failed', $why, $asked);
        // Its worker died with this very question, maybe because of it, and it is paid: nobody asks it once more by himself.
        if ($taken['lost']) {
            return $over('failed', 'lost');
        }
        if (! ReadPapers::isOn()) {
            return $over('waiting', 'off', false); // It keeps its place and its parts, and what waits behind it goes on.
        }
        try {
            if ($bytes === null) {
                return $over('failed', 'gone');
            }
            if ($taken['text_hash'] !== self::hash($bytes)) {
                return $over('failed', 'changed'); // No screen changes a paper; half of one never stands beside half of another.
            }
            $not = static fn (string $why): string => match (true) {
                // Without the program that opens a PDF the server is not whole: once it is, the paper is read by itself.
                $why === 'no_reader' => $over('waiting', $why, false),
                // The server may only be busy.
                $why === 'slow' && $taken['try'] < self::TRIES => $over('waiting', $why),
                default => $over($why === 'kind' ? 'skipped' : 'failed', $why),
            };
            // The pages of a PDF and a photo are asked about first of all; whatever else there is becomes lines without a
            // question. Only the pages that were counted are ever asked about, and none when they could not be.
            $pages = [];
            $isPicture = DocumentText::isImage($paper->mime);
            if ($paper->mime === self::PDF || $isPicture) {
                $counted = $isPicture ? PaperPrice::ofPhoto($bytes) : $this->price->ofPdf($bytes);
                if ($counted['state'] !== PopplerTool::OK) {
                    return $not(self::why($counted['state']));
                }
                if ($counted['pages'] === []) {
                    return $over('skipped', 'empty');
                }
                ['pages' => $pages, 'count' => $count] = $counted;
                $why = ($part === 0 ? $this->tooMuch($file, $count, $taken['pages']) : null) ?? $this->paying->whyNot();
                if ($why !== null) {
                    return $over('waiting', $why, asked: false);
                }
            }
            $pay = function (array $worst, Closure $call) use ($file, &$isPaid): array {
                try {
                    $answer = $this->paying->pages($file, $worst, $call);
                } catch (Throwable $e) {
                    // It stays in the books although nobody can use it.
                    $isPaid = $isPaid || $e instanceof UnusableAnswer || PaidCall::lostOnTheWay($e);

                    throw $e;
                }
                $isPaid = true;

                return $answer;
            };
            $read = PaidCall::forProject($file, null, fn (): array => $this->part($paper->mime, $bytes, $part, $pages, $pay, $start->copy()->addSeconds(self::FOR_AGAIN)));
            if ($read['why'] !== null) {
                return $not($read['why']);
            }
            ['lines' => $lines, 'from' => $from, 'to' => $to, 'last' => $isLast] = $read;
            $own = array_slice($lines, $from, $to - $from);
            $hasWords = array_any(self::readable($own), static fn (Line $line): bool => $line->clear);
            $count ??= PaperPrice::pagesFor($lines, self::questions($lines));
            $why = $part === 0 && $pages === [] ? $this->tooMuch($file, $count, $taken['pages']) : null;
            if ($why !== null) {
                return $over('waiting', $why, asked: false);
            }
            $missed = $read['missed'] || count(self::readable($own)) < count($own);
            if (! $hasWords && $part === 0 && $isLast && ! $missed) {
                return $over('skipped', 'empty');
            }
            if ($hasWords && $start->diffInSeconds(now()) > self::FOR_PAGES) {
                throw new NotRead('time', later: true);
            }
            $near = max(0, $from - self::BEFORE);
            $claims = ! $hasWords ? new Claims([]) : PaidCall::forProject($file, null,
                fn (): Claims => $this->model->read('document', self::readable(array_slice($lines, $near, $to - $near)), $door->topics(), $this->paying->of($file, 'paper_facts')));
            $byRef = array_column($own, null, 'ref');
            $mine = array_values(array_filter($claims->claims, static fn (Claim $claim): bool => isset($byRef[$claim->ref])));
            $claims = (new Claims(array_map(static fn (Claim $claim): Claim => Cell::withHead(Cell::asRule($claim, $byRef[$claim->ref]), $byRef[$claim->ref]), $mine), $claims->topics))->where($lines);
            // Which numbers of a line are sure takes time, so only the lines that were pointed at are looked at for it.
            $passed = Gates::run('document', $read['sure'](array_column($claims->claims, 'ref')), $claims->claims, $paper->created_at->copy()->setTimezone($this->settings->timezoneFor($person))->shiftTimezone('UTC'));

            $doubt = array_flip($read['doubt']);
            // What was not read for certain can be the heading of what stands behind it, also on the first page of the next part.
            $before = $part === 0 ? null : $door->soFar($paper->id);
            $isBehind = array_intersect_key($before['dropped'] ?? [], [self::NOT_SEEN => true, self::IN_DOUBT => true]) !== [];
            $passed = new Passed(array_map(static fn (Found $found): Found => $missed || $isBehind || isset($doubt[$found->quote->line->ref]) || in_array($found->kind, self::TO_LOOK_AT, true) || $found->hasUnseenNumber() || self::hasNumber($found) ? $found->toLookAt() : $found, $passed->facts), [...$passed->dropped, ...($missed ? [self::NOT_SEEN => 1] : []), ...($doubt === [] ? [] : [self::IN_DOUBT => 1])]);
            $next = static fn (): mixed => ReadForFactsJob::dispatch($file->id, (int) $file->workspace_id, (int) $file->user_id, ['taken' => [...$taken, 'part' => $part + 1], 'key' => (string) Str::ulid()]);
            $this->saver->save($door, $taken, $claims, $passed, static fn (Found $found): array => ['client_file_id' => $paper->id, 'made_by' => 'import', 'happened_at' => $paper->created_at],
                first: $part === 0, last: $isLast, then: $isLast ? null : $next, reason: $isLast ? self::note($passed, $before) : null);

            return null;
        } catch (NotRead $e) {
            return $e->later ? $wait($e->why, $e->asked || $isPaid) : $over('failed', $e->why, $e->asked);
        } catch (ApiError $e) {
            // This question was not asked: no key, turned off, or the money of the month is used up. It waits for better days.
            return $wait($e->apiCode() === 'ai_budget_reached' ? 'money' : 'key', $isPaid);
        } catch (Throwable $e) {
            Log::warning('A paper was not read for facts', ['file' => $paper->id, 'error' => $e::class]);

            return $over('failed', 'error');
        }
    }

    /**
     * Said once for the whole paper when its last part is read: `pages` when something of it could not be read, `look` when
     * every number of it waits for the person.
     *
     * @param  array{dropped: array<string, int>, values: int, sure: int}|null  $before  what the parts before this one gave
     */
    private static function note(Passed $passed, ?array $before): ?string
    {
        $values = array_filter($passed->facts, static fn (Found $found): bool => $found->value !== null);
        $sure = array_filter($values, static fn (Found $found): bool => $found->isSure());

        return match (true) {
            isset($passed->dropped[self::NOT_SEEN]) || isset($before['dropped'][self::NOT_SEEN]) => 'pages',
            count($values) + ($before['values'] ?? 0) > 0 && count($sure) + ($before['sure'] ?? 0) === 0 => 'look',
            default => null,
        };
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
     *
     * @param  int|null  $allowed  so many pages may be read; null: as many as go by themselves
     */
    private function tooMuch(Client $file, int $pages, ?int $allowed): ?string
    {
        $budget = $this->workspace->budget((int) $file->workspace_id);
        $left = min($budget['budget_usd'] - $budget['spent_usd'], $this->credits->ofMonth($file));

        return match (true) {
            $pages > ($allowed ?? PaperPrice::BY_ITSELF) => 'long',
            PaperPrice::usd($pages) > $left => 'money',
            default => null,
        };
    }

    /**
     * The lines of a paper, those from [from] up to [to] being this part's own; [sure] gives them once more, those with these
     * places with the numbers that are sure in them; [doubt] names those whose words were read with doubt.
     *
     * @param  list<int>  $pages  of a PDF: the pages that may be asked about
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(): array<string, mixed>): array<string, mixed>  $pay
     * @return Part
     */
    private function part(string $mime, string $bytes, int $part, array $pages, Closure $pay, Carbon $until): array
    {
        if ($mime === self::PDF) {
            return $this->pages($bytes, array_slice($pages, $part * PageQuestion::PAGES, PageQuestion::PAGES), $pages, $pay, $until);
        }
        if (DocumentText::isImage($mime)) {
            return $this->photo($bytes, $pay, $until);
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
     * time. The pages before them that code can read stand before them, for what a line goes back to. Nobody pays for a look
     * at any other page.
     *
     * @param  list<int>  $own
     * @param  list<int>  $filled  all pages of the paper with something on them
     * @return Part
     */
    private function pages(string $pdf, array $own, array $filled, Closure $pay, Carbon $until): array
    {
        if ($own === []) {
            return self::not('broken');
        }
        $text = $this->pages->read($pdf, function (array $pages) use ($pdf, $own, $pay, $until): array {
            $mine = array_values(array_intersect($pages, $own));

            return $mine === [] ? [] : $this->words->of($pdf, $mine, $pay, $until);
        });
        if (! $text->ok()) {
            return self::not(self::why($text->state));
        }
        ['text' => $text, 'seen' => $seen] = $this->numbers->check($pdf, $text, $pay, $own);
        // Later pages come with their own part.
        $upTo = new PdfText($text->state, array_values(array_filter($text->pages, static fn (PdfPage $page): bool => $page->number <= max($own))));
        $lines = DocumentLines::ofPdf($upTo, $seen, []);
        $byModel = array_filter($upTo->pages, static fn (PdfPage $page): bool => $page->by === PdfPage::MODEL && $page->state === PdfPage::GOOD && preg_match('/\p{L}/u', $page->text) === 1 && in_array($page->number, $own, true));
        $from = count(array_filter($lines, static fn (Line $line): bool => (int) $line->page < $own[0]));
        if (self::letters(array_slice($lines, $from)) > self::ON_PAGES) {
            return self::not('large');
        }
        // A picture page without a letter is not read a second time, so nobody knows whether there is none.
        $once = array_filter($upTo->pages, static fn (PdfPage $page): bool => $page->by === PdfPage::MODEL && in_array($page->number, $own, true) && ! in_array($page, $byModel, true));
        $doubt = self::doubt($lines, [...array_values(array_map(static fn (PdfPage $page): string => "P{$page->number}", $once)), ...DocumentLines::inDoubt($upTo, $this->words->again($pdf, array_column($byModel, 'number'), $pay, $until))]);

        return ['why' => null, 'lines' => $lines, 'doubt' => $doubt, 'sure' => static fn (array $sure): array => DocumentLines::ofPdf($upTo, $seen, $sure), 'from' => $from, 'to' => count($lines), 'last' => max($own) === max($filled),
            'missed' => array_any($text->pages, static fn (PdfPage $page): bool => in_array($page->number, $own, true) && ($page->state === PdfPage::BROKEN || self::hasGaps($page)))];
    }

    /**
     * One line in doubt on a page that the model read, and all these pages wait. The name of a thing can stand far over its price, in the
     * heading of the page or on the page before: when it was misread, the price is one of something else.
     *
     * @param  list<Line>  $lines
     * @param  list<string>  $places  of the lines in doubt, and of the pages that were read only once
     * @return list<string>
     */
    private static function doubt(array $lines, array $places): array
    {
        return $places === [] ? [] : [...$places, ...array_column($lines, 'ref')];
    }

    /**
     * Whether its words have a number in them, in digits or not, or a word for money, whatever kind of fact the model calls it. Each of them can be a
     * sum: "PLN500", "Hosting | 120 | month", and "Rent | 5 January | 2,000" reads like a day of the year 2000. So there is no exception. One line
     * often mixes languages, and nobody can tell for certain which one a short line is in, so its words are read in all of them.
     */
    private static function hasNumber(Found $found): bool
    {
        $words = $found->quote->text();

        return preg_match('/\p{N}/u', $words) === 1 || array_any(Words::READINGS, static function (string $lang) use ($words): bool {
            $said = new Reader($words, $lang)->line();

            return $said->of(KeyFacts::COUNT) !== []
                || array_any(array_keys($said->toks), static fn (int $at): bool => $said->loose[$at] !== null || Book::for($lang)->at('currency', $said->toks, $at, strip: true) !== null);
        });
    }

    /** A word or a number of it stands under a stamp, or cannot be read: its line gives nothing, and the person hears of it. */
    private static function hasGaps(PdfPage $page): bool
    {
        return $page->by === PdfPage::MODEL && TwoReadings::hasGap($page->text);
    }

    /**
     * A photo of a paper, as its one page. Only one reader sees it, so every number of it waits for the person, who gets the
     * photo beside it (PagePicture).
     *
     * @return Part
     */
    private function photo(string $photo, Closure $pay, Carbon $until): array
    {
        try {
            $picture = DocumentText::scaledPhoto($photo, DocumentText::PHOTO_EDGE_PX);
        } catch (RuntimeException) {
            return self::not('broken'); // Its header says that it is a picture, and the rest of it is none.
        }
        $page = PageText::fromPicture(1, $this->words->ofPhoto($picture, $pay, $until));
        $text = new PdfText(PopplerTool::OK, [$page]);
        $lines = DocumentLines::ofPdf($text, [], []);
        if (self::letters($lines) > self::ON_PAGES) {
            return self::not('large');
        }
        $again = $lines === [] || PageWords::isLate($until) ? null : $this->words->photoAgain(DocumentText::scaledPhoto($photo, PageWords::LARGE), $pay, $until);

        return ['why' => null, 'lines' => $lines, 'doubt' => self::doubt($lines, DocumentLines::inDoubt($text, [1 => $again])), 'sure' => static fn (array $sure): array => DocumentLines::ofPdf($text, [], $sure), 'from' => 0, 'to' => count($lines), 'last' => true, 'missed' => $page->state === PdfPage::BROKEN || self::hasGaps($page)];
    }

    /**
     * @param  Closure(list<string>): list<Line>  $all  the lines of the whole file, those with these places with their sure numbers
     * @return Part
     */
    private static function ofLines(Closure $all, int $part): array
    {
        $lines = $all([]);
        // Without pages, all of it stands beside a line that is too long.
        if (self::letters($lines) > PaperPrice::MOST_LETTERS || count(self::readable($lines)) < count($lines)) {
            return self::not('large');
        }
        $from = 0;
        for ($n = 0; ; $n++) {
            $to = self::end($lines, $from);
            if ($n === $part || $to === count($lines)) {
                return ['why' => null, 'lines' => $lines, 'doubt' => [], 'sure' => $all, 'from' => $n === $part ? $from : $to, 'to' => $to, 'last' => $to === count($lines), 'missed' => false];
            }
            $from = $to;
        }
    }

    /**
     * Up to which line one question goes that begins with line [$from].
     *
     * @param  list<Line>  $lines
     */
    private static function end(array $lines, int $from): int
    {
        $to = $from;
        $letters = 0;
        while ($to < count($lines) && $to - $from < self::LINES && ($to === $from || $letters + mb_strlen($lines[$to]->text) <= self::LETTERS)) {
            $letters += mb_strlen($lines[$to++]->text);
        }

        return $to;
    }

    /**
     * How many questions the lines of a file without pages are.
     *
     * @param  list<Line>  $lines
     */
    public static function questions(array $lines): int
    {
        for ($n = $from = 0; $from < count($lines); $n++) {
            $from = self::end($lines, $from);
        }

        return $n;
    }

    /**
     * Without the pages on which a line is too long to be looked at: nobody knows what it hides, so the gates believe nothing
     * that stands beside it (Orders), and nobody pays for a question about it.
     *
     * @param  list<Line>  $lines
     * @return list<Line>
     */
    private static function readable(array $lines): array
    {
        $dark = array_column(array_filter($lines, static fn (Line $line): bool => $line->isTooLong()), 'page');

        return $dark === [] ? $lines : array_values(array_filter($lines, static fn (Line $line): bool => ! in_array($line->page, $dark, true)));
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
        return ['why' => $why, 'lines' => [], 'doubt' => [], 'sure' => static fn (): array => [], 'from' => 0, 'to' => 0, 'last' => true, 'missed' => false];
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
