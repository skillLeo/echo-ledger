<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use Throwable;

/**
 * A page after a call as one person reads it, in one language: from whom, about which call, its lines in their groups, and after
 * everybody said yes what this person does next. What they say yes to stands here whole: no part of a line is left out. Code
 * writes every amount, day and time. The class holds no question of who may read it (PageLinks) and changes nothing.
 *
 * @phpstan-type Shown array{id: string, who: string, about: string, says: string, more: string, note: string, added: bool, offered: list<string>, days: bool}
 * @phpstan-type Step array{id: string, says: string, day: string, date: string|null, time: string|null}
 */
final class PageLook
{
    /** The order of a page: what needs a yes first. */
    private const ORDER = ['price_dates', 'tasks', 'open', 'not_included', 'terms'];

    private const STANDARD = 'standard sentence';

    private const ADDED = 'added after the call';

    /** @var array<string, mixed> */
    private readonly array $body;

    /** @var array<string, string> */
    private readonly array $names;

    /** @var array<string, string> the page's own words in this language */
    private readonly array $words;

    /** @var list<string> the lines that were sent as an open question, by id */
    private readonly array $questions;

    /**
     * @param  string  $reader  by the id they have on the page
     * @param  array<string, array<string, int|string>>  $picks  what they picked and did not confirm yet, by the id of the question
     */
    public function __construct(private readonly Page $page, private readonly string $reader, private readonly string $lang, array $picks = [])
    {
        $this->body = $page->state()->isAgreed() ? $page->agreedBody() : Body::withPicks($page->body(), $picks);
        $this->questions = array_column(array_filter($page->body()['points'], static fn (array $line): bool => $line['group'] === 'open'), 'id');
        $this->names = array_map($this->in(...), array_column($this->body['people'] ?? [], 'name', 'id'));
        $all = require resource_path('views/agreement/words.php');
        $this->words = $all[$lang] ?? $all['en'];
    }

    /**
     * The answers of [$asked] (the number of an offered one, by question) that this page really offers.
     *
     * @return array<string, array<string, int|string>>
     */
    public static function picks(Page $page, mixed $asked): array
    {
        $picks = [];
        foreach (is_array($asked) ? $page->body()['points'] : [] as $line) {
            $number = $asked[$line['id']] ?? null;
            if (is_string($number) && ctype_digit($number) && isset($line['offered'][(int) $number])) {
                $picks[$line['id']] = $line['offered'][(int) $number];
            }
        }

        return $picks;
    }

    /**
     * The numbers of the offered answers [$picks], by question; the other way round of picks().
     *
     * @param  array<string, array<string, int|string>>  $picks
     * @return array<string, string>
     */
    public static function numbers(Page $page, array $picks): array
    {
        $numbers = [];
        foreach ($page->body()['points'] as $line) {
            $number = isset($picks[$line['id']]) ? array_find_key($line['offered'] ?? [], static fn (array $one): bool => $one == $picks[$line['id']]) : null;
            if ($number !== null) {
                $numbers[$line['id']] = (string) $number;
            }
        }

        return $numbers;
    }

    public function title(): string
    {
        return isset($this->body['title']) ? $this->in($this->body['title']) : '';
    }

    public function from(): string
    {
        return $this->names[$this->page->owner] ?? '';
    }

    public function reader(): string
    {
        return $this->names[$this->reader] ?? '';
    }

    /** "Tuesday 5 January 2027, 8:00 AM in London": where the other side is, because its owner wrote the time of their own clock. */
    public function call(): string
    {
        $call = $this->body['call'] ?? [];
        [$day, $time] = [(string) ($call['day'] ?? ''), (string) ($call['time'] ?? '')];
        $zone = self::zone($call['zone'] ?? null);
        if ($day !== '' && $time !== '' && $zone !== null) {
            return $this->moment(new DateTimeImmutable("{$day} {$time}", $zone), self::zone($call['other_zone'] ?? null) ?? $zone);
        }

        return $this->when($day, $time);
    }

    /** When something was pressed, on the clock of the other side, else on the owner's, else in [$zone]. */
    public function at(int $at, string $zone): string
    {
        $call = $this->body['call'] ?? [];

        return $this->moment((new DateTimeImmutable('@'.$at)), self::zone($call['other_zone'] ?? null) ?? self::zone($call['zone'] ?? null) ?? self::zone($zone) ?? new DateTimeZone('UTC'));
    }

    /**
     * The groups that have lines, in the order of a page. A standard sentence and somebody's own one stand under different names.
     *
     * @return list<array{group: string, title: string, lines: list<Shown>}>
     */
    public function groups(): array
    {
        $groups = [];
        foreach (self::ORDER as $group) {
            $lines = array_filter($this->body['points'], static fn (array $line): bool => $line['group'] === $group);
            $isStandard = static fn (array $line): bool => ($line['tag'] ?? null) === self::STANDARD;
            $parts = $group === 'terms' ? ['group_terms' => array_filter($lines, $isStandard), 'more_points' => array_filter($lines, static fn (array $line): bool => ! $isStandard($line))] : ['group_'.$group => $lines];
            foreach (array_filter($parts) as $title => $part) {
                $groups[] = ['group' => $group, 'title' => $this->words[$title], 'lines' => array_values(array_map($this->line(...), $part))];
            }
        }

        return $groups;
    }

    /**
     * What stands on the last look before a yes: the prices and dates, or every line when there are none.
     *
     * @return list<Shown>
     */
    public function big(): array
    {
        $groups = array_column($this->groups(), 'lines', 'group');

        return $groups['price_dates'] ?? array_merge(...array_values($groups));
    }

    /** Whether the page has more lines than the last look shows: the yes is for them too. */
    public function hasMore(): bool
    {
        return count($this->body['points']) > count($this->big());
    }

    /**
     * What this person does next, the nearest day first. A payment that stands on the page as an amount and as a task is one step, when
     * it is the only amount of its topic: with two of them nobody but the reader knows which one the task means.
     * Nothing before everybody said yes.
     *
     * @return list<Step>
     */
    public function steps(): array
    {
        if (! $this->page->state()->isAgreed()) {
            return [];
        }
        $asked = array_column(array_filter($this->page->body()['points'], fn (array $line): bool => ($line['asks'] ?? null) === $this->reader), 'id');
        $mine = array_filter($this->body['points'], fn (array $line): bool => in_array($line['group'], ['price_dates', 'tasks'], true) && (($line['who'] ?? null) === $this->reader || in_array($line['id'], $asked, true)));
        $steps = [];
        foreach ($mine as $n => $line) {
            if ($line['group'] === 'price_dates' && $this->isOnlyOne($line) && ($task = self::sameStep($line, $mine)) !== null) {
                $mine[$task]['value'] = [...$line['value'] ?? [], ...$mine[$task]['value'] ?? []];
                unset($mine[$n]);
            }
        }
        foreach ($mine as $line) {
            // Their own answer to a question: its name says what it is, the question is over.
            $steps[] = $this->step(isset($line['label']) && in_array($line['id'], $asked, true) ? array_diff_key($line, ['text' => 0]) : $line);
        }
        usort($steps, static fn (array $one, array $other): int => [$one['date'] ?? '9', $one['time'] ?? ''] <=> [$other['date'] ?? '9', $other['time'] ?? '']);

        return $steps;
    }

    /**
     * Their steps that have a day, and the days that are for everybody ("Go live"), for a calendar.
     *
     * @return list<Step>
     */
    public function days(): array
    {
        if (! $this->page->state()->isAgreed()) {
            return [];
        }
        $shared = array_filter($this->body['points'], static fn (array $line): bool => $line['group'] === 'price_dates' && ! isset($line['who']));
        $days = array_column([...$this->steps(), ...array_map($this->step(...), array_values($shared))], null, 'id');

        return array_values(array_filter($days, static fn (array $step): bool => $step['date'] !== null));
    }

    /** The zone of [$time] on a line; null when the clocks of the two sides differ then, because a line does not say which one it means. */
    public function zoneOf(string $day, string $time): ?DateTimeZone
    {
        $call = $this->body['call'] ?? [];
        $zone = self::zone($call['zone'] ?? null);
        if ($zone === null || ! isset($call['other_zone'])) {
            return $zone;
        }
        $at = new DateTimeImmutable(($day === '' ? (string) ($call['day'] ?? '') : $day).' '.$time, $zone);

        return self::zone($call['other_zone'])?->getOffset($at) === $zone->getOffset($at) ? $zone : null;
    }

    /** "4:00 PM", and "4:00 PM (Riyadh or London time?)" when the page does not know which one it is. */
    public function time(string $day, string $time): string
    {
        return $this->clock($time).$this->whose($day, $time);
    }

    private function whose(string $day, string $time): string
    {
        $call = $this->body['call'] ?? [];
        [$zone, $other] = [self::zone($call['zone'] ?? null), self::zone($call['other_zone'] ?? null)];
        if ($zone === null || $other === null || $this->zoneOf($day, $time) !== null) {
            return '';
        }
        $at = new DateTimeImmutable(($day === '' ? (string) ($call['day'] ?? '') : $day).' '.$time, $zone);

        return ' '.str_replace([':city', ':other'], [$this->city($zone, $at), $this->city($other, $at)], $this->words['whose_time']);
    }

    /** "4:00 PM" */
    private function clock(string $time): string
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $time));

        return $this->apart(sprintf('%d:%02d %s', ($hour + 11) % 12 + 1, $minute, $this->words[$hour < 12 ? 'am' : 'pm']));
    }

    /**
     * The lines of [$page] as the copy to keep has them (PageCard), with the days that were picked and the call as it is shown here.
     *
     * @param  non-empty-list<string>  $languages
     * @return array<string, array{from: string, when: string, points: list<array{0: string, 1: string}>}>
     */
    public static function copy(Page $page, string $reader, array $languages): array
    {
        $shown = PageCard::of($page->state()->isAgreed() ? $page->agreedBody() : $page->body(), $page->owner);

        return array_combine($languages, array_map(static function (string $lang) use ($page, $reader, $shown): array {
            $look = new self($page, $reader, $lang);
            $whose = array_map(static fn (array $line): string => isset($line['value']['time']) ? $look->whose((string) ($line['value']['date'] ?? ''), (string) $line['value']['time']) : '', $look->body['points']);

            return [...$shown[$lang], 'when' => $look->call(), 'points' => array_map(static fn (array $point, string $asks): array => [$point[0], $point[1].$asks], $shown[$lang]['points'], $whose)];
        }, $languages));
    }

    // ---- Inside -------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $line
     * @return Shown
     */
    private function line(array $line): array
    {
        $value = $line['value'] ?? [];
        [$money, $percent, $when] = $this->parts($value);
        [$label, $text] = [isset($line['label']) ? $this->in($line['label']) : '', isset($line['text']) ? $this->in($line['text']) : ''];
        $who = $this->names[$line['who'] ?? ''] ?? '';
        if ($line['group'] === 'price_dates') {
            // "First payment, 50%" is the name of an amount; without an amount the percent is what was agreed.
            $about = $this->join([$label !== '' ? $label : $text, $money === '' ? '' : $percent]);
            $says = $this->join([$money, $money === '' ? $percent : '', $when]);
            $more = $label === '' ? '' : $text;
            // A question that has its answer now stands before it. Under it, it would look open.
            if ($label !== '' && $says !== '' && in_array($line['id'], $this->questions, true)) {
                [$about, $more] = [implode(' · ', array_filter([$about, $text])), ''];
            }
            [$about, $says, $more] = $says !== '' ? [$about, $says, $more] : ($more !== '' ? [$label, $text, ''] : ['', $about, '']);
        } elseif ($line['group'] === 'tasks') {
            [$about, $says, $more] = ['', $this->join([$label, $text, $money, $percent, $when]), ''];
        } else {
            // "Logo, 800 SAR. Which day will you pay?"
            $who = $who !== '' ? $who : (($line['asks'] ?? $this->reader) === $this->reader ? '' : $this->names[$line['asks']] ?? '');
            $first = $this->join([$label, $money, $percent, $when]);
            [$about, $says, $more] = ['', $first === '' ? $text : $first.($text === '' ? '' : $this->words['stop'].' '.$text), ''];
        }

        return ['id' => $line['id'], 'who' => $who, 'about' => $about, 'says' => $says, 'more' => $more, 'note' => isset($line['note']) ? $this->in($line['note']) : '',
            'added' => ($line['tag'] ?? null) === self::ADDED, 'offered' => array_map(fn (array $one): string => $this->join($this->parts($one)), $line['offered'] ?? []),
            'days' => array_all($line['offered'] ?? [], static fn (array $one): bool => array_keys($one) === ['date'])];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return Step
     */
    private function step(array $line): array
    {
        [$money, $percent] = $this->parts($line['value'] ?? []);
        $words = array_map($this->in(...), array_filter([$line['label'] ?? null, $line['text'] ?? null]));

        return ['id' => $line['id'], 'says' => $this->join([...$words, $money !== '' ? $money : $percent]), 'day' => $this->when((string) ($line['value']['date'] ?? ''), (string) ($line['value']['time'] ?? '')),
            'date' => $line['value']['date'] ?? null, 'time' => $line['value']['time'] ?? null];
    }

    /**
     * Whether no other line of the page, whoever it is about, has a price or a day for the topic of [$line].
     *
     * @param  array<string, mixed>  $line
     */
    private function isOnlyOne(array $line): bool
    {
        return count(array_filter($this->body['points'], static fn (array $other): bool => $other['group'] === 'price_dates' && isset($line['topic']) && ($other['topic'] ?? null) === $line['topic'])) === 1;
    }

    /**
     * The one task of [$mine] that is the same thing as the amount [$line]: the same topic, no other day and no amount of its own.
     *
     * @param  array<string, mixed>  $line
     * @param  array<int, array<string, mixed>>  $mine
     */
    private static function sameStep(array $line, array $mine): ?int
    {
        $same = array_filter($mine, static fn (array $task): bool => $task['group'] === 'tasks' && isset($line['topic']) && ($task['topic'] ?? null) === $line['topic'] && ! isset($task['value']['money']) && ! isset($task['value']['percent'])
            && array_all(['date', 'time'], static fn (string $part): bool => ! isset($task['value'][$part], $line['value'][$part]) || $task['value'][$part] === $line['value'][$part]));

        return count($same) === 1 ? array_key_first($same) : null;
    }

    /**
     * @param  array<string, int|string>  $value
     * @return array{0: string, 1: string, 2: string} the amount, the percent and the day, each as it is written
     */
    private function parts(array $value): array
    {
        return [
            isset($value['money']) ? $this->apart(PageMoney::write((int) $value['money'], (string) $value['unit'], $this->lang)) : '',
            isset($value['percent']) ? $this->apart($value['percent'].'%') : '',
            $this->when((string) ($value['date'] ?? ''), (string) ($value['time'] ?? '')),
        ];
    }

    private function when(string $day, string $time): string
    {
        return $this->join([$day === '' ? '' : PageDay::write($day, $this->lang), $time === '' ? '' : $this->time($day, $time)]);
    }

    private function moment(DateTimeImmutable $at, DateTimeZone $zone): string
    {
        $local = $at->setTimezone($zone);

        return $this->join([PageDay::write($local->format('Y-m-d'), $this->lang), str_replace([':time', ':city'], [$this->clock($local->format('H:i')), $this->city($zone, $local)], $this->words['in_city'])]);
    }

    /** "London", and "GMT+3" for a zone that is no city. */
    private function city(DateTimeZone $zone, DateTimeImmutable $at): string
    {
        $isCity = str_contains($zone->getName(), '/') && ! str_starts_with($zone->getName(), 'Etc/');

        return $this->apart((string) (new IntlDateFormatter($this->lang, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $zone->getName(), IntlDateFormatter::GREGORIAN, $isCity ? 'VVV' : 'O'))->format($at));
    }

    private static function zone(mixed $name): ?DateTimeZone
    {
        try {
            return is_string($name) && $name !== '' ? new DateTimeZone($name) : null;
        } catch (Throwable) {
            return null; // no zone we know: then no city is named
        }
    }

    /** @param  array<int, string>  $parts */
    private function join(array $parts): string
    {
        return implode($this->lang === 'en' ? ', ' : '، ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /** A number, a name or a city in a page from right to left keeps its own direction: else "50%" and "3:00 PM" turn around. */
    private function apart(string $text): string
    {
        return $this->lang === 'en' || $text === '' ? $text : "\u{2068}{$text}\u{2069}";
    }

    /** @param  array<string, string>  $words */
    private function in(array $words): string
    {
        return $words[$this->lang] ?? $words['en'] ?? array_values($words)[0];
    }
}
