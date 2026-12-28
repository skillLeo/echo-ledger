<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\Agreed\Draft\DraftWords;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\ProjectFacts;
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
 *  - A line gives a deal only when it is still as code made it from words of a call, letter by letter (Body::isAsMade). Then its topic is
 *    the one it was made from. What a person typed, called something else or changed is only quoted: no code guesses what it is about.
 *  - Beside a line that a person wrote, nothing older is sure, whatever it is about: the person looks at the page. So a deal can be
 *    missing, and a wrong one is never sure. The same is true for one topic when a page has two lines for it, or none that can be compared.
 *  - Only a page as strong takes the place of a deal (Strength).
 *  - The newest page is the one that was sent last. A late yes to an older one is an open change, because one side alone never turns
 *    a deal back.
 *  - What somebody said after it in a call is an open change beside it, also a yes. What was said before it is behind it.
 *
 * No clock, no database, no network and no AI inside.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 *
 * @phpstan-type Topic array{slug: string, kind: string, names: array<string, string>, ...}
 * @phpstan-type Line array{id: string, page: string, version: int, line: string, group: string, topic: ?string, by: 'me'|'them'|null, at: Carbon, time: string, sent: Carbon, strength: Strength, recording_id: ?string, values: list<array<string, mixed>>, isLater: bool, due: ?string, label: array<string, string>, words: array<string, array{0: string, 1: string}>, quote: string, lang: string, yes: string}
 * @phpstan-type Change array{topic_id: string, line: Line, fact: FactRow|null, page: Line|null}
 * @phpstan-type Known array{facts: list<FactRow>, doubts: list<FactRow>, deals: array<string, FactRow>, changes: list<Change>, look: array<string, Line>}
 */
final readonly class AgreedMemory
{
    /** So long after its day a promise of a page stays among the open ones, when no fact of a call can be answered for it. */
    private const LATE_DAYS = 14;

    /** What a line of a page can say about a topic of this kind, the first one first. A price is never a day. */
    private const SAYS = [
        'price' => ['amount', 'percent'],
        'payment' => ['percent', 'amount', 'date'],
        'date' => ['date', 'time'],
        'promise' => ['date', 'amount', 'percent'],
        'quantity' => ['number', 'duration', 'percent'],
        'other' => ['amount', 'percent', 'date', 'time', 'number', 'duration'],
    ];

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
        foreach ($pages as $page) {
            array_push($lines, ...self::linesOf($page, $topics, $now, $lang));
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
    private static function linesOf(AgreedPage $agreed, array $topics, Carbon $now, string $lang): array
    {
        $page = $agreed->page;
        $body = $page->agreedBody();
        $shown = PageCard::of($body, $page->owner);
        $words = PeopleWords::in($lang);
        $yes = $words->w($agreed->strength() === Strength::Signed ? 'agreed.proof.signed' : 'agreed.proof.confirmed', ['n' => $page->version(), 'names' => implode($words->rtl ? '، ' : ', ', $agreed->names($lang))]);
        $lang = isset($shown[$lang]) ? $lang : (isset($shown['en']) ? 'en' : (string) array_key_first($shown));
        $at = Carbon::createFromTimestamp($agreed->at());
        $lines = [];
        // What somebody does has a sentence of its own, so there it is enough to know what it was made from.
        $about = array_map(static fn (array $line): ?string => isset($topics[$line['topic'] ?? '']) && ($line['group'] === 'tasks' || Body::isAsMade($body, $line)) ? $line['topic'] : null, $body['points']);
        $prices = array_count_values(array_filter(array_intersect_key($about, array_filter($body['points'], static fn (array $line): bool => $line['group'] === 'price_dates'))));
        $first = array_column($page->versions()[0]['points'], null, 'id');
        foreach ($body['points'] as $n => $line) {
            $topic = $about[$n];
            // Words beside a price can change it, and of two lines for one thing nobody knows which one counts.
            $isClear = $topic !== null && ($line['group'] !== 'price_dates' || (($line['text'] ?? []) === [] && $prices[$topic] === 1));
            // The words that stand beside the number belong to it: "plus VAT", "a month".
            $says = array_map(static fn (array $in, string $of): array => [$in['points'][$n][0], implode(' · ', array_filter([$in['points'][$n][1], $line['note'][$of] ?? '']))], $shown, array_keys($shown));
            $words = array_combine(array_keys($shown), $says);
            [$name, $says] = $words[$lang];
            $lines[] = [
                'id' => "{$agreed->id}.{$line['id']}", 'page' => $agreed->id, 'version' => $page->version(), 'line' => $line['id'], 'group' => $line['group'], 'topic' => $topic,
                'by' => isset($line['who']) ? ($line['who'] === $page->owner ? 'me' : 'them') : null, 'at' => $at, 'time' => $at->copy()->setTimezone($now->getTimezone())->toIso8601String(), 'sent' => Carbon::createFromTimestamp($agreed->sentAt() ?? $agreed->at()), 'strength' => $agreed->strength(),
                'recording_id' => $agreed->recordingId, 'values' => $isClear ? self::values($line, $topics[$topic]) : [], 'isLater' => ! isset($line['made']) && ! Body::same($line, $first[$line['id']] ?? null), 'due' => $line['value']['date'] ?? null,
                'label' => $line['label'] ?? $line['text'] ?? [], 'words' => $words, 'quote' => $name === $says ? $says : "{$name}: {$says}", 'lang' => $lang, 'yes' => $yes,
            ];
        }

        return $lines;
    }

    /**
     * The value of a line as facts have one, each way it can be compared, the one its topic is about first. Nothing is added to it from a
     * call. A note that code cannot read makes it none.
     *
     * @param  array<string, mixed>  $line
     * @param  Topic|null  $topic
     * @return list<array<string, mixed>>
     */
    private static function values(array $line, ?array $topic): array
    {
        $value = $line['value'] ?? [];
        $note = self::note($line['note'] ?? []);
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

        return array_values(array_filter(array_map(static fn (string $of): ?array => $all[$of] ?? null, self::saysOf($topic))));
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
     * What another version of its page said in the place of [$line], or null when it had no such line or no value.
     *
     * @param  array<string, mixed>  $body
     * @param  Line  $line
     * @return array<string, mixed>|null
     */
    public function saidIn(array $body, array $line): ?array
    {
        $was = array_column($body['points'], null, 'id')[$line['line']] ?? [];

        return $was === [] ? null : self::values($was, $this->topics[$line['topic'] ?? ''] ?? null)[0] ?? null;
    }

    /**
     * @param  Topic|null  $topic
     * @return non-empty-list<string>
     */
    private static function saysOf(?array $topic): array
    {
        return self::SAYS[$topic['kind'] ?? 'other'] ?? self::SAYS['other'];
    }

    /**
     * Whether no page that was agreed later says anything about prices and days: what a person wrote on it could be over since, and no
     * code can tell.
     *
     * @param  Line  $line
     */
    public function isLastWord(array $line): bool
    {
        return ! array_any($this->lines, static fn (array $other): bool => $other['group'] === 'price_dates' && $other['page'] !== $line['page'] && ($other['sent'] > $line['sent'] || $other['at'] > $line['at']));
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
        $lines = array_filter($this->lines, static fn (array $line): bool => $line['group'] === 'price_dates'); // The newest page first.
        foreach (array_reverse($lines) as $line) {
            $topic = $line['topic'];
            if ($topic === null) {
                continue;
            }
            $last[$topic] = isset($last[$topic]) && $last[$topic]['at'] > $line['at'] ? $last[$topic] : $line;
            if ($line['values'] === []) {
                continue;
            }
            $said[$topic][] = $line;
            $was = $stands[$topic] ?? null;
            if ($was === null || ($this->isComparedWith($line, $was['values'][0]) && $was['strength']->canBeReplacedBy($line['strength']))) {
                $stands[$topic] = $line;
            }
        }
        foreach ($lines as $line) {
            foreach ($line['topic'] === null ? array_keys($stands + $deals) : [$line['topic']] as $topic) {
                if ($this->leavesOpen($line, $stands[$topic] ?? null, $deals[$topic] ?? null)) {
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
     * Whether nothing is sure any more about a topic because of [$line]: it is newer than what stands, and a person wrote it, or it is about
     * this topic and cannot be compared with that. What was typed into a later version of a page is newer than its other lines. A yes in a
     * call never stands against what a person wrote on a page, however late it came: a call does not change a page.
     *
     * @param  Line  $line  of the topic, or one that nobody knows the topic of
     * @param  Line|null  $stands  what a page says about the topic
     * @param  FactRow|null  $deal  what both sides said yes to in a call
     */
    private function leavesOpen(array $line, ?array $stands, ?array $deal): bool
    {
        if ($stands === null) {
            return true;
        }
        $isNewer = $line['page'] === $stands['page'] ? $line['topic'] !== null || $line['isLater'] : $line['sent'] >= $stands['sent'] || $line['at'] > $stands['at'];

        return $isNewer && ($line['topic'] === null || $line['values'] === [] || ! $this->isComparedWith($line, $stands['values'][0])
            || ($deal !== null && self::when($deal) <= $line['at'] && ! $this->isComparedWith($line, $deal['value'] ?? [])));
    }

    /**
     * Whether a line says something about the same as [$value], how much or when, or the very kind of thing its topic is about.
     *
     * @param  Line  $line
     * @param  array<string, mixed>  $value
     */
    private function isComparedWith(array $line, array $value): bool
    {
        return $line['values'][0]['kind'] === self::saysOf($this->topics[$line['topic'] ?? ''] ?? null)[0] || self::isComparable($line, $value);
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
