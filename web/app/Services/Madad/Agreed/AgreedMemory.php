<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\Agreed\Draft\DraftWords;
use App\Services\Madad\Facts\Line as SaidLine;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\Names;
use App\Services\Madad\Shown\PeopleWords;
use App\Services\Madad\TwoValues;
use Illuminate\Support\Carbon;

/**
 * What the pages that everybody said yes to mean for the facts of their project (docs/MADAD_PACK.md, section 6).
 *
 * Nothing of it is saved with a fact. It is worked out from the presses on the page each time somebody asks: so no fact ever says
 * "both confirmed" that a press does not say, and whatever ends or deletes a page ends this too.
 *
 *  - A line raises the fact of its own call that says the same: one thing, with the page as its first proof. A line without such a
 *    fact stands as one of its own.
 *  - A page gives a deal for a topic only when it has one line with exactly the name of the topic and a value that code read, and when
 *    no other line of a page that is as new speaks of the topic without such a value. In every other case there is no deal for it, not
 *    the older one either: the person looks at the page. So one can be missing, and a wrong one is never sure.
 *  - Only a page as strong takes the place of a deal (Strength).
 *  - The newest page is the one that was sent last. A late yes to an older one is an open change, because one side alone never turns
 *    a deal back.
 *  - What somebody said after it in a call is an open change beside it, also a yes. What was said before it is behind it.
 *
 * No clock, no database, no network and no AI inside.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 *
 * @phpstan-type Topic array{id: string, slug: string, kind: string, names: array<string, string>, words: array<string, list<string>>|null, ...}
 * @phpstan-type Line array{id: string, page: string, version: int, line: string, group: string, topic: ?string, by: 'me'|'them'|null, at: Carbon, time: string, sent: Carbon, strength: Strength, recording_id: ?string, values: list<array<string, mixed>>, open: list<string>, due: ?string, label: array<string, string>, words: array<string, array{0: string, 1: string}>, quote: string, lang: string, yes: string}
 * @phpstan-type Change array{topic_id: string, line: Line, fact: FactRow|null, page: Line|null}
 * @phpstan-type Known array{facts: list<FactRow>, doubts: list<FactRow>, deals: array<string, FactRow>, changes: list<Change>, look: array<string, Line>}
 */
final readonly class AgreedMemory
{
    /** So long after its day a promise of a page stays among the open ones, when no fact of a call can be answered for it. */
    private const LATE_DAYS = 14;

    /** What says how much; everything else that lasts says when. */
    private const HOW_MUCH = ['amount', 'percent', 'number'];

    private const WHEN = ['date', 'month', 'time', 'duration', 'day', 'weekday'];

    /** What a line of a page can say about a topic of this kind, the first one first. A price is never a day. */
    private const SAYS = [
        'price' => ['amount', 'percent'],
        'payment' => ['percent', 'amount', 'date'],
        'date' => ['date', 'time'],
        'promise' => ['date', 'amount', 'percent'],
        'quantity' => self::COUNTS,
        'other' => ['amount', 'percent', 'date', 'time', 'number', 'duration'],
    ];

    /** What the words of a line can count. */
    private const COUNTS = ['number', 'duration', 'percent'];

    /**
     * @param  list<Line>  $lines  of every agreed page, the one that was sent last first
     * @param  array<string, Topic>  $topics  by id
     * @param  string  $today  the day it is for the person, "2026-12-25"
     * @param  array<string, array{page: string, line: string, strength: Strength}>  $tasks  by topic and side (taskOf)
     */
    private function __construct(public array $lines, private array $topics, private string $today, private array $tasks) {}

    /**
     * @param  list<AgreedPage>  $pages
     * @param  array<string, Topic>  $topics  those of the same project, by id
     * @param  Carbon  $now  in the person's own zone: which day it is for them, and how the time of a yes is written
     * @param  string  $lang  the person's own, for the words of a proof
     */
    public static function of(array $pages, array $topics, Carbon $now, string $lang = 'en'): self
    {
        usort($pages, static fn (AgreedPage $a, AgreedPage $b): int => [$b->sentAt() ?? $b->at(), $b->at(), $b->id] <=> [$a->sentAt() ?? $a->at(), $a->at(), $a->id]);
        $lines = [];
        $names = new Names(array_map(static fn (array $topic): NamedTopic => NamedTopic::known([...$topic, 'words' => $topic['words'] ?? []]), $topics));
        foreach ($pages as $page) {
            array_push($lines, ...self::linesOf($page, $topics, $names, $now, $lang));
        }

        return new self($lines, $topics, $now->toDateString(), self::tasksOf($lines, $now->toDateString()));
    }

    /**
     * What each side does about each thing stands on one page: the newest one that is as strong as the one before. The same task on a
     * summary and on the agreement made from it is one promise. Of two such lines on that page the next one that is due speaks for both.
     *
     * @param  list<Line>  $lines
     * @return array<string, array{page: string, line: string, strength: Strength}>
     */
    private static function tasksOf(array $lines, string $today): array
    {
        $tasks = $due = [];
        foreach (array_reverse($lines) as $line) { // The oldest page first.
            $key = self::taskOf($line);
            $was = $tasks[$key ?? ''] ?? null;
            if ($key === null || ($was !== null && $was['page'] !== $line['page'] && ! $was['strength']->canBeReplacedBy($line['strength']))) {
                continue;
            }
            // First those whose day is still to come, the next one first; then those whose day is over, the last one first; then those without a day.
            $order = match (true) {
                $line['due'] === null => [2, ''],
                $line['due'] >= $today => [0, $line['due']],
                default => [1, implode(array_map(static fn (string $digit): string => ctype_digit($digit) ? (string) (9 - (int) $digit) : $digit, str_split($line['due'])))],
            };
            if ($was === null || $was['page'] !== $line['page'] || $order < $due[$key]) {
                $tasks[$key] = ['page' => $line['page'], 'line' => $line['line'], 'strength' => $line['strength']];
                $due[$key] = $order;
            }
        }

        return $tasks;
    }

    /** @param  Line  $line */
    private static function taskOf(array $line): ?string
    {
        return $line['group'] === 'tasks' && $line['topic'] !== null && $line['by'] !== null ? "{$line['topic']}|{$line['by']}" : null;
    }

    /**
     * Whether a task was taken over by a newer page.
     *
     * @param  Line  $line
     */
    public function isOldTask(array $line): bool
    {
        $task = $this->tasks[self::taskOf($line) ?? ''] ?? null;

        return $task !== null && $task['page'] !== $line['page'];
    }

    /**
     * @param  array<string, Topic>  $topics
     * @return list<Line>
     */
    private static function linesOf(AgreedPage $agreed, array $topics, Names $names, Carbon $now, string $lang): array
    {
        $page = $agreed->page;
        $body = $page->agreedBody();
        $shown = PageCard::of($body, $page->owner);
        $words = PeopleWords::in($lang);
        $yes = $words->w($agreed->strength() === Strength::Signed ? 'agreed.proof.signed' : 'agreed.proof.confirmed', ['n' => $page->version(), 'names' => implode($words->rtl ? '، ' : ', ', $agreed->names($lang))]);
        $lang = isset($shown[$lang]) ? $lang : (isset($shown['en']) ? 'en' : (string) array_key_first($shown));
        $at = Carbon::createFromTimestamp($agreed->at());
        $lines = [];
        $about = array_map(static fn (array $line): ?string => self::topicOf($line, $topics), $body['points']);
        $prices = array_count_values(array_filter(array_intersect_key($about, array_filter($body['points'], static fn (array $line): bool => $line['group'] === 'price_dates'))));
        foreach ($body['points'] as $n => $line) {
            $topic = $about[$n];
            $read = self::read($line, $topics[$topic ?? ''] ?? null);
            // What it leaves open: its own thing, when the page has a second line for it, and all it names without a value.
            $open = self::openIn($line, $read !== [], $topic, $topics, $names);
            if ($topic !== null && $line['group'] === 'price_dates' && $prices[$topic] > 1) {
                $open = array_values(array_unique([$topic, ...$open]));
            }
            // The words that stand beside the number belong to it: "plus VAT", "a month".
            $says = array_map(static fn (array $in, string $of): array => [$in['points'][$n][0], implode(' · ', array_filter([$in['points'][$n][1], $line['note'][$of] ?? '']))], $shown, array_keys($shown));
            $words = array_combine(array_keys($shown), $says);
            [$name, $says] = $words[$lang];
            $lines[] = [
                'id' => "{$agreed->id}.{$line['id']}", 'page' => $agreed->id, 'version' => $page->version(), 'line' => $line['id'], 'group' => $line['group'], 'topic' => $topic,
                'by' => isset($line['who']) ? ($line['who'] === $page->owner ? 'me' : 'them') : null, 'at' => $at, 'time' => $at->copy()->setTimezone($now->getTimezone())->toIso8601String(), 'sent' => Carbon::createFromTimestamp($agreed->sentAt() ?? $agreed->at()), 'strength' => $agreed->strength(),
                'recording_id' => $agreed->recordingId, 'values' => self::about($read, $topics[$topic ?? ''] ?? null), 'open' => $open, 'due' => $line['value']['date'] ?? null,
                'label' => $line['label'] ?? $line['text'] ?? [], 'words' => $words, 'quote' => $name === $says ? $says : "{$name}: {$says}", 'lang' => $lang, 'yes' => $yes,
            ];
        }

        return $lines;
    }

    /**
     * The topic of a line: the one whose name is the very name of the line, whatever it was made from. A line that somebody gave another
     * name is about another thing. What somebody does has a sentence and no such name, so there the topic it was made from is meant.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, Topic>  $topics
     */
    private static function topicOf(array $line, array $topics): ?string
    {
        $from = self::madeFrom($line, $topics);
        if ($line['group'] === 'tasks' && $from !== null) {
            return $from;
        }
        $fold = static fn (string $text): string => trim(Text::fold($text, KeyFacts::guessLang($text)));
        $is = array_filter($topics, static function (array $topic) use ($line, $fold): bool {
            $names = array_intersect_key($topic['names'], $line['label'] ?? []);

            return $names !== [] && array_all($names, static fn (string $name, string $lang): bool => $fold($name) === $fold($line['label'][$lang]));
        });

        return isset($is[$from ?? '']) ? $from : (count($is) === 1 ? (string) array_key_first($is) : null);
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, Topic>  $topics
     */
    private static function madeFrom(array $line, array $topics): ?string
    {
        $from = $line['topic'] ?? '';

        return isset($topics[$from]) ? $from : array_find_key($topics, static fn (array $topic): bool => $topic['slug'] === $from);
    }

    /**
     * The topics that a line speaks of without a value under their name: what was agreed about them is not sure beside it. A line that
     * has a value speaks of the thing it is called after, or of the day until which somebody does something, and of nothing else.
     *
     * @param  array<string, mixed>  $line
     * @param  string|null  $topic  its own
     * @param  array<string, Topic>  $topics
     * @return list<string>
     */
    private static function openIn(array $line, bool $hasValue, ?string $topic, array $topics, Names $names): array
    {
        if ($hasValue && ($line['group'] === 'tasks' || ($line['group'] === 'price_dates' && $topic !== null))) {
            return [];
        }
        $open = [$topic, self::madeFrom($line, $topics)];
        foreach (['label', 'text', 'note'] as $part) {
            foreach ($line[$part] ?? [] as $lang => $text) {
                foreach ($names->in(new SaidLine(ref: '', text: $text, language: $lang)) as $named) {
                    array_push($open, ...array_map(static fn (NamedTopic $one): ?string => $one->id, $named->topics));
                }
            }
        }

        return array_values(array_unique(array_filter($open)));
    }

    /**
     * What code reads in a line, by kind. Nothing is added to it from a call, and a price with words beside it that code did not write is
     * none. Only a number of something is read from the words, because a page has no other place for it.
     *
     * @param  array<string, mixed>  $line
     * @param  Topic|null  $topic
     * @return array<string, array<string, mixed>>
     */
    private static function read(array $line, ?array $topic): array
    {
        $value = $line['value'] ?? [];
        $note = self::note(array_filter($line['note'] ?? [], static fn (string $text): bool => trim($text) !== ''));
        if ($note === null) {
            return [];
        }
        $all = [];
        if (isset($value['money'], $value['unit'])) {
            $coins = 10 ** PageMoney::places($value['unit']);
            $all['amount'] = ['kind' => 'amount', 'value' => $value['money'] % $coins === 0 ? intdiv($value['money'], $coins) : $value['money'] / $coins, 'unit' => $value['unit'], ...$note];
        }
        if (isset($value['percent'])) {
            $all['percent'] = ['kind' => 'percent', 'value' => $value['percent']];
        }
        if (isset($value['date'])) {
            [$year, $month, $day] = explode('-', $value['date']);
            $all['date'] = ['kind' => 'date', 'value' => (int) $day.'-'.(int) $month, 'unit' => $year, 'due' => $value['date']];
        }
        if (isset($value['time'])) {
            [$hour, $minute] = array_map(intval(...), explode(':', $value['time']));
            $all['time'] = ['kind' => 'time', 'value' => ($hour % 12) * 60 + $minute, 'unit' => $hour < 12 ? 'am' : 'pm'];
        }
        if ($value === [] && $line['group'] === 'price_dates' && in_array($topic['kind'] ?? null, ['quantity', 'other'], true)) {
            $counts = array_map(static fn (string $text, string $lang): ?array => self::countIn($text, $topic['names'][$lang] ?? '', $lang), $line['text'] ?? [], array_keys($line['text'] ?? []));
            // In two languages it is the same number, or it is none.
            $all = $counts === [] || $counts[0] === null || array_any($counts, static fn (?array $one): bool => $one !== $counts[0]) ? [] : [$counts[0]['kind'] => $counts[0]];
        }

        return $all;
    }

    /**
     * What of it is about the topic, the kind its topic is about first.
     *
     * @param  array<string, array<string, mixed>>  $read
     * @param  Topic|null  $topic
     * @return list<array<string, mixed>>
     */
    private static function about(array $read, ?array $topic): array
    {
        return array_values(array_filter(array_map(static fn (string $of): ?array => $read[$of] ?? null, self::SAYS[$topic['kind'] ?? 'other'] ?? self::SAYS['other'])));
    }

    /**
     * What code wrote beside a price: for how long, and the tax. Null when one word of it is not from there.
     *
     * @param  array<string, string>  $note  by language
     * @return array{per?: string, tax?: string}|null
     */
    private static function note(array $note): ?array
    {
        $all = [];
        foreach ($note as $lang => $text) {
            $says = [];
            foreach (preg_split('/[,،]/u', $text) ?: [] as $part) {
                $isIt = static fn (array|string $words): bool => ($words[$lang] ?? null) === trim($part);
                $is = array_filter(['per' => array_find_key(DraftWords::said()['per'], $isIt), 'tax' => array_find_key(DraftWords::said()['tax'], $isIt)]);
                if ($is === [] || array_intersect_key($says, $is) !== []) {
                    return null;
                }
                $says += $is;
            }
            ksort($says);
            $all[] = $says;
        }

        return array_any($all, static fn (array $says): bool => $says !== $all[0]) ? null : $all[0] ?? [];
    }

    /**
     * The number in the words of a line, when they are this number and words of the name of its thing and nothing else: "25 pages" of
     * "Number of pages". A page has no other place for a quantity. Any other word can change the number, so no list says which ones do:
     * null for "5 more pages", "up to 25 pages", "25 pages if the menu fits".
     *
     * @return array<string, mixed>|null
     */
    private static function countIn(string $text, string $name, string $lang): ?array
    {
        $says = KeyFacts::read($text, $lang);
        $one = $says[0] ?? null;
        if ($one === null || count($says) > 1 || $one->start !== 0 || ! in_array($one->kind, self::COUNTS, true) || $one->soft || $one->maybe || $one->orTotal || $one->odd || $one->twoMeanings !== []
            || preg_match('/^(?:\s+[\p{L}\p{M}]+)*\s*$/u', $rest = mb_substr($text, $one->end, null, 'UTF-8')) !== 1 || array_diff(self::wordsOf($rest, $lang), self::wordsOf($name, $lang)) !== []
            || Words::has('limit_before', $name, $lang) || Words::has('limit_after', $name, $lang)) {
            return null;
        }

        return ['kind' => $one->kind, 'value' => $one->value, ...($one->unit === null ? [] : ['unit' => $one->unit])];
    }

    /** @return list<string> */
    private static function wordsOf(string $text, string $lang): array
    {
        return array_map(static fn (string $word): string => Text::fold($word, $lang), preg_split('/[^\p{L}\p{M}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * What another version of its page said in the place of [$line], or null when it had no such line or no value.
     *
     * @param  array<string, mixed>  $body
     * @param  Line  $line
     * @return array<string, mixed>|null
     */
    public function saidIn(array $body, array $line): ?array
    {
        $was = array_column($body['points'], null, 'id')[$line['line']] ?? [];

        $topic = $this->topics[$line['topic'] ?? ''] ?? null;

        return $was === [] ? null : self::about(self::read($was, $topic), $topic)[0] ?? null;
    }

    /** @return non-empty-list<string> */
    private function saysOf(?string $topic): array
    {
        return self::SAYS[$this->topics[$topic ?? '']['kind'] ?? 'other'] ?? self::SAYS['other'];
    }

    // ---- What is true with them ----------------------------------------------------------------------------------------

    /**
     * What is known with these pages: the facts with those of the pages in their place, the doubts that are left, the deal of
     * every topic, what is asked for since, and the line that leaves a topic without a deal: somebody has to look at its page.
     * Without a page everything is as it was given.
     *
     * @param  list<FactRow>  $facts  what stands and what stood before, newest said first
     * @param  list<FactRow>  $doubts
     * @param  array<string, FactRow>  $deals  by topic id, as the facts alone say
     * @param  list<array{topic_id: ?string, said_by: ?string, ...}>  $dismissed  promises that are "Not important" to the person
     * @return Known
     */
    public function over(array $facts, array $doubts, array $deals, array $dismissed = []): array
    {
        if ($this->lines === []) {
            return ['facts' => $facts, 'doubts' => $doubts, 'deals' => $deals, 'changes' => [], 'look' => []];
        }
        $rows = array_column([...$facts, ...$doubts], null, 'id');
        [$stands, $look, $later, $last] = $this->standing($rows, $deals);
        $raised = $own = $done = [];
        foreach ($this->lines as $line) {
            $fact = $this->factOf($line, array_diff_key($rows, $raised));
            $task = self::taskOf($line);
            if ($fact !== null && $task !== null && ! $this->isOldTask($line)) {
                $done[$task] = true;
            }
            // What the person put away in the call does not come back through its page.
            if ($fact === null && $line['group'] === 'tasks' && array_any($dismissed, static fn (array $one): bool => $one['topic_id'] === $line['topic'] && $one['said_by'] === $line['by'])) {
                continue;
            }
            if ($line['group'] === 'price_dates' && isset($look[$line['topic'] ?? ''])) {
                continue; // Nothing about it is confirmed any more.
            }
            $row = $this->rowOf($line, $fact, $stands[$line['topic'] ?? ''] ?? null, ($later[$line['topic'] ?? ''] ?? null) === $line);
            if ($row === null || ($fact === null && $task !== null && $this->tasks[$task]['line'] !== $line['line'])) {
                continue;
            }
            $fact === null ? $own[$row['id']] = $row : $raised[$fact['id']] = $row;
            if (($stands[$line['topic'] ?? ''] ?? null) === $line) {
                $deals[$line['topic']] = $row;
            }
        }
        // A promise of the call that its page says too is one promise.
        $own = array_values(array_filter($own, static fn (array $row): bool => $row['kind'] !== 'promise' || ! isset($done["{$row['topic_id']}|{$row['said_by']}"])));
        $left = array_diff_key($rows, $raised);
        foreach ($left as $id => $fact) {
            $topic = $fact['topic_id'] ?? '';
            $left[$id] = match (true) {
                isset($stands[$topic]) => self::beside($fact, $stands[$topic]),
                // A page has its own line for it, so nobody is asked about what was said before.
                isset($look[$topic], $last[$topic]) => self::behind($fact, $last[$topic]),
                default => $fact,
            };
        }
        $isDoubt = array_flip(array_column($doubts, 'id'));
        $known = [...$own, ...array_values($raised), ...array_values(array_diff_key($left, $isDoubt))];
        usort($known, static fn (array $a, array $b): int => OpenPoints::moment($b) <=> OpenPoints::moment($a));

        return [
            'facts' => $known,
            // One that says what the page says, or that is behind it, is in no doubt any more: nobody is asked about it.
            'doubts' => array_values(array_filter(array_intersect_key($left, $isDoubt), static fn (array $fact): bool => $fact === $rows[$fact['id']])),
            'deals' => array_diff_key($deals, $look),
            'changes' => self::changes($stands, $later, $left),
            'look' => $look,
        ];
    }

    /**
     * What a line is among the facts; null when it says nothing there: a question that is still open, or one that a newer page took
     * the place of with the same value.
     *
     * @param  Line  $line
     * @param  FactRow|null  $fact  that of its call
     * @param  Line|null  $stands  what stands for its topic
     * @return FactRow|null
     */
    private function rowOf(array $line, ?array $fact, ?array $stands, bool $isLater): ?array
    {
        $isDeal = ['value' => $line['values'] === [] ? null : $this->valueOf($line, $fact), 'status' => 'agreed', 'closed_by' => 'page'];

        return match (true) {
            $line['topic'] === null || $line['group'] === 'open' || ($fact === null && $this->isOldTask($line)) => null,
            $line['group'] === 'tasks' => $this->promise($line, $fact),
            $line['group'] === 'not_included' => $this->raise($line, $fact, ['kind' => 'scope', 'value' => $fact['value'] ?? ['kind' => 'scope', 'value' => 'not_included'], 'status' => 'said']),
            $stands === $line => $this->raise($line, $fact, $isDeal),
            $line['group'] !== 'price_dates' || $line['values'] === [] || $stands === null || $line['page'] === $stands['page'] || ! self::isComparable($line, $stands['values'][0]) => $fact === null ? null : $this->raise($line, $fact, []),
            // Both said yes to it on a page, but the one that stands is stronger, or was sent after it.
            $isLater => $fact === null ? null : $this->raise($line, $fact, $isDeal),
            self::saysSame($stands, $line['values'][0]) => null,
            // What stood before a newer page.
            default => [...$this->raise($line, $fact, $isDeal), 'replaced_at' => $stands['at']],
        };
    }

    /**
     * What is asked for since, one for each topic: the newest one.
     *
     * @param  array<string, Line>  $stands
     * @param  array<string, Line>  $later
     * @param  array<string, FactRow>  $left  what no page raised
     * @return list<Change>
     */
    private static function changes(array $stands, array $later, array $left): array
    {
        $changes = [];
        foreach ($stands as $topic => $line) {
            $asked = array_filter($left, static fn (array $fact): bool => $fact['topic_id'] === $topic && self::isChange($fact, $line));
            usort($asked, static fn (array $a, array $b): int => OpenPoints::moment($b) <=> OpenPoints::moment($a));
            $page = isset($later[$topic]) && ($asked === [] || self::when($asked[0]) <= $later[$topic]['at']) ? $later[$topic] : null;
            if ($asked !== [] || $page !== null) {
                $changes[] = ['topic_id' => (string) $topic, 'line' => $line, 'fact' => $page === null ? $asked[0] : null, 'page' => $page];
            }
        }
        usort($changes, static fn (array $a, array $b): int => ($b['page']['at'] ?? self::when($b['fact'] ?? [])) <=> ($a['page']['at'] ?? self::when($a['fact'] ?? [])));

        return $changes;
    }

    /**
     * The line that stands for each topic; the one that leaves a topic without any deal; a page that says something else and had its yes
     * later, or was sent later but is weaker; and the last line of prices and days that each topic has on a page.
     *
     * @param  array<string, FactRow>  $facts  by id
     * @param  array<string, FactRow>  $deals  of the calls, by topic
     * @return array{0: array<string, Line>, 1: array<string, Line>, 2: array<string, Line>, 3: array<string, Line>}
     */
    private function standing(array $facts, array $deals): array
    {
        $stands = $said = $last = $look = $later = [];
        foreach (array_reverse($this->lines) as $line) { // The oldest page first.
            $topic = $line['topic'];
            if ($topic === null || $line['group'] !== 'price_dates') {
                continue;
            }
            $last[$topic] = isset($last[$topic]) && $last[$topic]['at'] > $line['at'] ? $last[$topic] : $line;
            if ($line['open'] !== [] || $line['values'] === []) {
                continue;
            }
            $said[$topic][] = $line;
            $was = $stands[$topic] ?? null;
            if (($was === null || $was['strength']->canBeReplacedBy($line['strength'])) && $this->isAbout($line, $was, $facts)) {
                $stands[$topic] = $line;
            }
        }
        foreach ($this->lines as $line) { // The newest page first.
            foreach ($line['open'] as $topic) {
                $isNew = match (true) {
                    isset($stands[$topic]) => $line['sent'] >= $stands[$topic]['sent'] || $line['at'] > $stands[$topic]['at'],
                    $line['topic'] === $topic && $line['group'] === 'price_dates' => true,
                    default => isset($deals[$topic]) && self::when($deals[$topic]) <= $line['at'],
                };
                if ($isNew) {
                    $look[$topic] ??= $line;
                }
            }
        }
        foreach ($stands as $topic => $line) {
            if (array_any($facts, static fn (array $fact): bool => $fact['topic_id'] === $topic && self::isForAnotherTime($fact, $line))) {
                $look[$topic] ??= $line;
            }
        }
        $stands = array_diff_key($stands, $look);
        foreach ($stands as $topic => $line) {
            // The last word on any other page since: when it is the same again, nothing is open.
            $since = array_filter($said[$topic], static fn (array $other): bool => $other['page'] !== $line['page'] && self::isComparable($line, $other['values'][0]) && ($other['at'] > $line['at'] || $other['sent'] > $line['sent']));
            usort($since, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
            if ($since !== [] && ! self::saysSame($line, $since[0]['values'][0])) {
                $later[$topic] = $since[0];
            }
        }

        return [$stands, $look, $later, $last];
    }

    /**
     * Whether the same number was said "a month" before the yes to a page that has it without: nobody knows which one is meant.
     *
     * @param  FactRow  $fact
     * @param  Line  $line
     */
    private static function isForAnotherTime(array $fact, array $line): bool
    {
        $value = $fact['value'] ?? [];

        return isset($value['per']) && ! in_array($fact['verdict'], ['fixed', 'not_important'], true) && self::when($fact) <= $line['at']
            && ! self::saysSame($line, $value) && self::saysSame($line, array_diff_key($value, ['per' => 0]));
    }

    /**
     * Whether a line can be the deal of its topic. One that only has a day says nothing about the price that was agreed for the same
     * thing before, and the other way round.
     *
     * @param  Line  $line
     * @param  Line|null  $was  what an older page says
     * @param  array<string, FactRow>  $facts
     */
    private function isAbout(array $line, ?array $was, array $facts): bool
    {
        $kinds = array_column($line['values'], 'kind');
        if ($kinds[0] === $this->saysOf($line['topic'])[0]) {
            return true;
        }
        $missing = array_intersect($kinds, self::HOW_MUCH) === [] ? self::HOW_MUCH : ($line['due'] === null ? self::WHEN : []);

        return array_intersect(array_column($was['values'] ?? [], 'kind'), $missing) === []
            && ! array_any($facts, static fn (array $fact): bool => $fact['topic_id'] === $line['topic'] && $fact['replaced_at'] === null && $fact['kind'] !== 'promise'
            && in_array($fact['status'], ['accepted', 'agreed'], true) && in_array($fact['value']['kind'] ?? null, $missing, true) && self::when($fact) <= $line['at']);
    }

    // ---- One line and one fact -----------------------------------------------------------------------------------------

    /**
     * The fact of the page's own call that says what this line says. What the person fixed or put away is not raised by a page.
     *
     * @param  Line  $line
     * @param  array<string, FactRow>  $facts  by id
     * @return FactRow|null
     */
    private function factOf(array $line, array $facts): ?array
    {
        if ($line['recording_id'] === null || $line['topic'] === null) {
            return null;
        }
        $says = array_filter($facts, static fn (array $fact): bool => $fact['source']['recording_id'] === $line['recording_id'] && $fact['topic_id'] === $line['topic']
            && ! in_array($fact['verdict'], ['fixed', 'not_important'], true) && match ($line['group']) {
                'tasks' => $fact['kind'] === 'promise' && ($line['by'] === null || $fact['said_by'] === $line['by']),
                'not_included' => ($fact['value']['kind'] ?? null) === 'scope' && in_array($fact['value']['value'] ?? null, ['not_included', 'own_price'], true),
                default => $fact['kind'] !== 'promise' && ! OpenPoints::isCalledOff($fact)
                    && ($line['values'] === [] ? $fact['value'] === null : ($fact['value'] !== null && self::saysSame($line, $fact['value']))),
            });
        // Of a promise that was made twice in the call the one with the day of the page.
        usort($says, static fn (array $a, array $b): int => [($b['value']['due'] ?? null) === $line['due'], self::when($b), $b['id']] <=> [($a['value']['due'] ?? null) === $line['due'], self::when($a), $a['id']]);

        return $says[0] ?? null;
    }

    /**
     * [$fact] with the page as its proof, or the line as a fact of its own.
     *
     * @param  Line  $line
     * @param  FactRow|null  $fact
     * @param  array<string, mixed>  $is
     * @return FactRow
     */
    private function raise(array $line, ?array $fact, array $is): array
    {
        $proof = ['kind' => 'document', 'file_id' => $line['page'], 'name' => $line['yes'], 'quote' => $line['quote'], 'quote_lang' => $line['lang'], 'at' => $line['time'],
            'page_id' => $line['page'], 'version' => $line['version'], 'strength' => $line['strength']->value];
        $fact ??= [
            'id' => $line['id'], 'topic_id' => $line['topic'], 'kind' => $this->topics[$line['topic'] ?? '']['kind'] ?? 'other', 'value' => null, 'status' => 'said', 'closed_by' => null, 'outcome' => null, 'said_by' => null,
            'quote' => $line['quote'], 'answer' => null, 'language' => $line['lang'], 'happened_at' => $line['at'], 'in_doubt' => false,
            'source' => ['type' => 'page', 'recording_id' => null, 'transcript_id' => null, 'line' => null, 'start_ms' => null, 'end_ms' => null, 'file_id' => null, 'page' => null, 'line_ref' => null, 'url' => null, 'quote_start' => null, 'quote_end' => null],
            'proof' => [], 'second' => null, 'made_by' => 'page', 'verdict' => null, 'checked' => true, 'confirmed_at' => null, 'replaced_at' => null, 'replaced_by' => null, 'agreement_id' => null,
        ];

        // Its time is that of the yes on the page: before it, it was not agreed like this. A promise was made when the page went out: what was
        // done while it waited for the yes is done.
        return [...$fact, ...$is, 'happened_at' => $line['group'] === 'tasks' ? $line['sent'] : $line['at'], 'confirmed_at' => $line['at'], 'checked' => true, 'in_doubt' => false, 'replaced_at' => null, 'replaced_by' => null,
            'proof' => [$proof, ...$fact['proof']], 'strength' => $line['strength'], 'agreed_page' => ['id' => $line['page'], 'version' => $line['version'], 'line' => $line['line']]];
    }

    /**
     * What somebody does by a day. The day of the page counts: both said yes to it.
     *
     * @param  Line  $line
     * @param  FactRow|null  $fact
     * @return FactRow|null
     */
    private function promise(array $line, ?array $fact): ?array
    {
        if ($fact === null && ($line['by'] === null || ($line['due'] !== null && $line['due'] < Carbon::parse($this->today)->subDays(self::LATE_DAYS)->toDateString()))) {
            return null;
        }
        $day = array_find($line['values'], static fn (array $value): bool => $value['kind'] === 'date');
        $value = $day === null || ($fact['value']['due'] ?? null) === $line['due'] ? $fact['value'] ?? $day : $day;

        return $this->raise($line, $fact, ['kind' => 'promise', 'said_by' => $fact['said_by'] ?? $line['by'], 'value' => $value]);
    }

    /**
     * The value of the page as it is written there, the one that the call has too when there are two of them. Nothing is added from the call.
     *
     * @param  Line  $line
     * @param  FactRow|null  $fact
     * @return array<string, mixed>
     */
    private function valueOf(array $line, ?array $fact): array
    {
        return array_find($line['values'], static fn (array $one): bool => $one['kind'] === ($fact['value']['kind'] ?? null)) ?? $line['values'][0];
    }

    /**
     * A fact of the same topic that the page did not raise. One from before the page is behind it, and one that says the same is
     * answered: nobody is asked about either.
     *
     * @param  FactRow  $fact
     * @param  Line  $line
     * @return FactRow
     */
    private static function beside(array $fact, array $line): array
    {
        $isOff = OpenPoints::isCalledOff($fact);
        if ($fact['kind'] === 'promise' || (! $isOff && ! self::isComparable($line, $fact['value'] ?? []))) {
            return $fact;
        }
        if (self::isWhileItWaited($fact, $line)) {
            return $fact;
        }
        if (self::when($fact) <= $line['at']) {
            return self::behind($fact, $line);
        }

        return ! $isOff && self::saysSame($line, $fact['value'] ?? []) ? [...$fact, 'checked' => true, 'status' => $fact['status'] === 'agreed' ? 'agreed' : 'said'] : $fact;
    }

    /**
     * What was asked for or agreed on before the page, whatever it was, is over.
     *
     * @param  FactRow  $fact
     * @param  Line  $line
     * @return FactRow
     */
    private static function behind(array $fact, array $line): array
    {
        $isOnlySaid = $fact['status'] === 'said' && ! OpenPoints::isCalledOff($fact) && ! $fact['in_doubt'];

        return $fact['kind'] === 'promise' || $isOnlySaid || self::when($fact) > $line['at'] ? $fact : [...$fact, 'replaced_at' => $fact['replaced_at'] ?? $line['at']];
    }

    /**
     * Both said yes to something else in a call while the page was still waiting for its yes, or it was called off there. Nobody knows which
     * one the other side meant, so it is no more than an open change, and no less. What was only asked for is answered by the yes.
     *
     * @param  FactRow  $fact
     * @param  Line  $line
     */
    private static function isWhileItWaited(array $fact, array $line): bool
    {
        return self::when($fact) > $line['sent'] && self::when($fact) <= $line['at']
            && (OpenPoints::isCalledOff($fact) || (in_array($fact['status'], ['accepted', 'agreed'], true) && ! self::saysSame($line, $fact['value'] ?? [])));
    }

    /**
     * Something else was said after the page: an offer, a yes, or that it is off.
     *
     * @param  FactRow  $fact
     * @param  Line  $line
     */
    private static function isChange(array $fact, array $line): bool
    {
        return $fact['kind'] !== 'promise' && $fact['replaced_at'] === null && (self::when($fact) > $line['at'] || self::isWhileItWaited($fact, $line))
            && (OpenPoints::isCalledOff($fact) || (self::isComparable($line, $fact['value'] ?? []) && ! self::saysSame($line, $fact['value'] ?? [])));
    }

    /**
     * Whether both say how much, or both say when.
     *
     * @param  Line  $line
     * @param  array<string, mixed>  $value
     */
    public static function isComparable(array $line, array $value): bool
    {
        return in_array($value['kind'] ?? null, array_column($line['values'], 'kind'), true) || ($line['due'] !== null && isset($value['due']));
    }

    /**
     * @param  Line  $line
     * @param  array<string, mixed>  $value
     */
    private static function saysSame(array $line, array $value): bool
    {
        // "A month" makes it another price. Only a page that says it beside words that do not is more exact, and still the same.
        $bare = static fn (array $one): array => isset($value['per']) ? $one : array_diff_key($one, ['per' => 0]);
        $isOtherTax = static fn (array $one): bool => isset($one['tax'], $value['tax']) && $one['tax'] !== $value['tax'];

        return self::isSameDay($line, $value) || array_any($line['values'], static fn (array $one): bool => $one['kind'] === ($value['kind'] ?? null) && ! $isOtherTax($one) && TwoValues::isSame($bare($one), $value));
    }

    /**
     * "On Thursday" is the day of the page, when it is that Thursday.
     *
     * @param  Line  $line
     * @param  array<string, mixed>  $value
     */
    private static function isSameDay(array $line, array $value): bool
    {
        return $line['due'] !== null && ($value['due'] ?? null) === $line['due'] && in_array($value['kind'] ?? null, ['date', 'day', 'weekday', 'month'], true);
    }

    /** @param  FactRow  $fact */
    private static function when(array $fact): ?Carbon
    {
        return $fact['happened_at'] ?? $fact['confirmed_at'];
    }
}
