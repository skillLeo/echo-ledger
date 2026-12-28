<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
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
 *  - The deal of a topic is what its page says, and only a page as strong takes its place (Strength).
 *  - What somebody said after it in a call is an open change beside it, also a yes. What was said before it is behind it.
 *
 * No clock, no database, no network and no AI inside.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 *
 * @phpstan-type Topic array{slug: string, kind: string, names: array<string, string>, ...}
 * @phpstan-type Line array{id: string, page: string, version: int, line: string, group: string, topic: ?string, by: 'me'|'them'|null, at: Carbon, time: string, strength: Strength, recording_id: ?string, values: list<array<string, mixed>>, due: ?string, label: array<string, string>, words: array<string, array{0: string, 1: string}>, quote: string, lang: string, yes: string}
 * @phpstan-type Change array{topic_id: string, line: Line, fact: FactRow|null, page: Line|null}
 * @phpstan-type Known array{facts: list<FactRow>, doubts: list<FactRow>, deals: array<string, FactRow>, changes: list<Change>}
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
        'other' => ['amount', 'percent', 'date', 'time'],
    ];

    /**
     * @param  list<Line>  $lines  of every agreed page, the page of the last yes first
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
        usort($pages, static fn (AgreedPage $a, AgreedPage $b): int => [$b->at(), $b->id] <=> [$a->at(), $a->id]);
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
        foreach ($body['points'] as $n => $line) {
            $topic = self::topicOf($line, $topics);
            $value = $line['value'] ?? [];
            // The words that stand beside the number belong to it: "plus VAT", "a month".
            $says = array_map(static fn (array $in, string $of): array => [$in['points'][$n][0], implode(' · ', array_filter([$in['points'][$n][1], $line['note'][$of] ?? '']))], $shown, array_keys($shown));
            $words = array_combine(array_keys($shown), $says);
            [$about, $says] = $words[$lang];
            $lines[] = [
                'id' => "{$agreed->id}.{$line['id']}", 'page' => $agreed->id, 'version' => $page->version(), 'line' => $line['id'], 'group' => $line['group'], 'topic' => $topic,
                'by' => isset($line['who']) ? ($line['who'] === $page->owner ? 'me' : 'them') : null, 'at' => $at, 'time' => $at->copy()->setTimezone($now->getTimezone())->toIso8601String(), 'strength' => $agreed->strength(),
                'recording_id' => $agreed->recordingId, 'values' => self::values($value, $line['note'] ?? [], $topics[$topic ?? '']['kind'] ?? 'other'), 'due' => $value['date'] ?? null,
                'label' => $line['label'] ?? $line['text'] ?? [], 'words' => $words, 'quote' => $about === $says ? $says : "{$about}: {$says}", 'lang' => $lang, 'yes' => $yes,
            ];
        }

        return $lines;
    }

    /**
     * The topic of a line in this project. A line that the other side wrote has none: it gets one only when its name is the very
     * name of one topic. A topic of another project is none.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, Topic>  $topics
     */
    private static function topicOf(array $line, array $topics): ?string
    {
        $given = $line['topic'] ?? null;
        if ($given !== null && isset($topics[$given])) {
            return $given;
        }
        $fold = static fn (string $text): string => trim(Text::fold($text, KeyFacts::guessLang($text)));
        $labels = array_map($fold, $line['label'] ?? []);
        $is = array_filter($topics, static fn (array $topic): bool => $topic['slug'] === $given
            || array_any($topic['names'], static fn (string $name, string $lang): bool => isset($labels[$lang]) && $labels[$lang] === $fold($name)));

        return count($is) === 1 ? (string) array_key_first($is) : null;
    }

    /**
     * The value of a line as facts have one, each way it can be compared, the one its topic is about first.
     *
     * @param  array<string, mixed>  $value
     * @param  array<string, string>  $note
     * @return list<array<string, mixed>>
     */
    private static function values(array $value, array $note, string $kind): array
    {
        $all = [];
        if (isset($value['money'], $value['unit'])) {
            $coins = 10 ** PageMoney::places($value['unit']);
            $per = array_find(KeyFacts::read(AgreedPage::in($note, 'en')), static fn ($fact): bool => $fact->kind === 'per');
            $all['amount'] = ['kind' => 'amount', 'value' => $value['money'] % $coins === 0 ? intdiv($value['money'], $coins) : $value['money'] / $coins, 'unit' => $value['unit'], ...($per === null ? [] : ['per' => $per->value])];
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

        return array_values(array_filter(array_map(static fn (string $of): ?array => $all[$of] ?? null, self::SAYS[$kind] ?? self::SAYS['other'])));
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

        return self::values($was['value'] ?? [], $was['note'] ?? [], $this->topics[$line['topic'] ?? '']['kind'] ?? 'other')[0] ?? null;
    }

    /** @return non-empty-list<string> */
    private function saysOf(?string $topic): array
    {
        return self::SAYS[$this->topics[$topic ?? '']['kind'] ?? 'other'] ?? self::SAYS['other'];
    }

    // ---- What is true with them ----------------------------------------------------------------------------------------

    /**
     * What is known with these pages: the facts with those of the pages in their place, the doubts that are left, the deal of
     * every topic, and what is asked for since. Without a page everything is as it was given.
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
            return ['facts' => $facts, 'doubts' => $doubts, 'deals' => $deals, 'changes' => []];
        }
        $rows = array_column([...$facts, ...$doubts], null, 'id');
        [$stands, $unclear, $later] = $this->standing($rows);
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
            $left[$id] = isset($stands[$fact['topic_id'] ?? '']) ? self::beside($fact, $stands[$fact['topic_id']]) : $fact;
        }
        $isDoubt = array_flip(array_column($doubts, 'id'));
        $known = [...$own, ...array_values($raised), ...array_values(array_diff_key($left, $isDoubt))];
        usort($known, static fn (array $a, array $b): int => OpenPoints::moment($b) <=> OpenPoints::moment($a));

        return [
            'facts' => $known,
            // One that says what the page says, or that is behind it, is in no doubt any more: nobody is asked about it.
            'doubts' => array_values(array_filter(array_intersect_key($left, $isDoubt), static fn (array $fact): bool => $fact === $rows[$fact['id']])),
            'deals' => array_diff_key($deals, $unclear),
            'changes' => self::changes($stands, $later, $left),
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
            $line['group'] !== 'price_dates' || $line['values'] === [] || $stands === null || $line['page'] === $stands['page'] => $fact === null ? null : $this->raise($line, $fact, []),
            // Both said yes to it on a page, but the one that stands is stronger.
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
     * The line that stands for each topic; the topics of which a page says two things, so none of them is taken; and a page that
     * asks for something else but is weaker than the one that stands.
     *
     * @param  array<string, FactRow>  $facts  by id
     * @return array{0: array<string, Line>, 1: array<string, Strength>, 2: array<string, Line>}
     */
    private function standing(array $facts): array
    {
        $pages = $stands = $unclear = $later = [];
        foreach (array_reverse($this->lines) as $line) { // The oldest page first.
            if ($line['topic'] !== null && $line['group'] === 'price_dates' && $line['values'] !== []) {
                $pages[$line['page']][$line['topic']][] = $line;
            }
        }
        foreach ($pages as $page) {
            foreach ($page as $topic => $lines) {
                $line = $this->oneOf($lines, $facts);
                $was = $stands[$topic] ?? null;
                $strength = $was['strength'] ?? $unclear[$topic] ?? null;
                if ($strength !== null && ! $strength->canBeReplacedBy($lines[0]['strength'])) {
                    if ($was !== null && $line !== null && ! self::saysSame($was, $line['values'][0])) {
                        $later[$topic] = $line;
                    }
                } elseif ($line === null) {
                    unset($stands[$topic], $later[$topic]);
                    $unclear[$topic] = $lines[0]['strength'];
                } elseif ($this->isAbout($line, $facts)) {
                    unset($unclear[$topic], $later[$topic]);
                    $stands[$topic] = $line;
                }
            }
        }

        return [$stands, $unclear, $later];
    }

    /**
     * The one of these lines of one page that is about their topic; null when two of them say something else about it, unless one is
     * what was said in its call.
     *
     * @param  non-empty-list<Line>  $lines
     * @param  array<string, FactRow>  $facts
     * @return Line|null
     */
    private function oneOf(array $lines, array $facts): ?array
    {
        $order = $this->saysOf($lines[0]['topic']);
        usort($lines, static fn (array $a, array $b): int => array_search($a['values'][0]['kind'], $order, true) <=> array_search($b['values'][0]['kind'], $order, true));
        $same = array_values(array_filter($lines, static fn (array $line): bool => $line['values'][0]['kind'] === $lines[0]['values'][0]['kind']));
        if (array_all($same, static fn (array $line): bool => TwoValues::isSame($line['values'][0], $same[0]['values'][0]))) {
            return $same[0];
        }
        $said = array_values(array_filter($same, fn (array $line): bool => $this->factOf($line, $facts) !== null));

        return count($said) === 1 ? $said[0] : null;
    }

    /**
     * Whether a line can be the deal of its topic. One that only has a day says nothing about the price that was agreed for the same
     * thing before, and the other way round.
     *
     * @param  Line  $line
     * @param  array<string, FactRow>  $facts
     */
    private function isAbout(array $line, array $facts): bool
    {
        $kinds = array_column($line['values'], 'kind');
        if ($kinds[0] === $this->saysOf($line['topic'])[0]) {
            return true;
        }
        $missing = array_intersect($kinds, self::HOW_MUCH) === [] ? self::HOW_MUCH : ($line['due'] === null ? self::WHEN : []);

        return ! array_any($facts, static fn (array $fact): bool => $fact['topic_id'] === $line['topic'] && $fact['replaced_at'] === null && $fact['kind'] !== 'promise'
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

        // Its time is that of the yes on the page: before it, it was not agreed like this.
        return [...$fact, ...$is, 'happened_at' => $line['at'], 'confirmed_at' => $line['at'], 'checked' => true, 'in_doubt' => false, 'replaced_at' => null, 'replaced_by' => null,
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
     * The value of the page, as the call said it when it said the same: with its tax, and for how long.
     *
     * @param  Line  $line
     * @param  FactRow|null  $fact
     * @return array<string, mixed>
     */
    private function valueOf(array $line, ?array $fact): array
    {
        $value = $fact === null ? $line['values'][0] : array_find($line['values'], static fn (array $one): bool => $one['kind'] === ($fact['value']['kind'] ?? null)) ?? $line['values'][0];

        return [...array_intersect_key($fact['value'] ?? [], ['per' => 0, 'tax' => 0]), ...$value];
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
        if (self::when($fact) <= $line['at']) {
            return $fact['status'] === 'said' && ! $isOff && ! $fact['in_doubt'] ? $fact : [...$fact, 'replaced_at' => $fact['replaced_at'] ?? $line['at']];
        }

        return ! $isOff && self::saysSame($line, $fact['value'] ?? []) ? [...$fact, 'checked' => true, 'status' => $fact['status'] === 'agreed' ? 'agreed' : 'said'] : $fact;
    }

    /**
     * Something else was said after the page: an offer, a yes, or that it is off.
     *
     * @param  FactRow  $fact
     * @param  Line  $line
     */
    private static function isChange(array $fact, array $line): bool
    {
        return $fact['kind'] !== 'promise' && $fact['replaced_at'] === null && self::when($fact) > $line['at']
            && (OpenPoints::isCalledOff($fact) || (self::isComparable($line, $fact['value'] ?? []) && ! self::saysSame($line, $fact['value'] ?? [])));
    }

    /**
     * @param  Line  $line
     * @param  array<string, mixed>  $value
     */
    private static function isComparable(array $line, array $value): bool
    {
        return in_array($value['kind'] ?? null, array_column($line['values'], 'kind'), true) || ($line['due'] !== null && isset($value['due']));
    }

    /**
     * @param  Line  $line
     * @param  array<string, mixed>  $value
     */
    private static function saysSame(array $line, array $value): bool
    {
        // Another month's rent is another price, but a page that does not say "a month" says nothing against it.
        $bare = static fn (array $one, array $other): array => isset($other['per']) ? $one : array_diff_key($one, ['per' => 0]);

        return self::isSameDay($line, $value) || array_any($line['values'], static fn (array $one): bool => $one['kind'] === ($value['kind'] ?? null) && TwoValues::isSame($bare($one, $value), $bare($value, $one)));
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
