<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/**
 * What stands on a page, as plain data, and the only ways it may change. A line has an id, a group, what it is about, who does
 * it, its words by language and its value. Every method gives a new page and leaves the old one as it was.
 *
 * What comes in here can come from a browser, so nothing is taken for granted: only known fields, whole coins, real days.
 *
 * @phpstan-type Line array<string, mixed>
 * @phpstan-type Value array<string, int|string>
 * @phpstan-type Change array{id: string, kind: 'add'|'change'|'remove', why: 'said'|'want', only_if?: list<string>, line: string|array<string, mixed>, text?: array<string, string>, value?: Value}
 */
final class Body
{
    /** The line that says who an agreement to sign is between: only names, companies and cities stand in it. */
    public const BETWEEN = 'sign-between';

    public const GROUPS = ['price_dates', 'tasks', 'not_included', 'open', 'terms'];

    public const LANGUAGES = ['en', 'ar', 'ur'];

    /** Where the other side may write a line. A standard sentence is never theirs. */
    private const THEIR_GROUPS = ['price_dates', 'tasks', 'not_included'];

    /** No topic: nobody sees it on the page, and our memory and our AI would take a stranger's word for it. Our own code finds one. */
    private const THEIR_FIELDS = ['id', 'group', 'who', 'label', 'text', 'value'];

    /** A sentence we wrote. With other words, or with a value, it is somebody's own. */
    private const STANDARD = 'standard sentence';

    /** When the call was. Nothing else of it stands on a page. */
    private const CALL = ['day', 'time', 'zone', 'other_zone'];

    /** The fields of a line that may leave the owner's account, by what they hold. A list of what may, never of what may not. */
    private const LINE = [
        'id' => 'word', 'group' => 'word', 'topic' => 'word', 'who' => 'word', 'label' => 'words', 'text' => 'words', 'value' => 'value',
        'note' => 'words', 'asks' => 'word', 'offered' => 'values', 'goes_to' => 'word', 'tag' => 'word', 'made' => 'word',
    ];

    /** What a value can be from a browser, and what else code writes: percent of a line, the rest of it, a part of it in fixed money. */
    private const VALUE = ['money', 'unit', 'date', 'time', 'percent'];

    private const COUNTED = ['of', 'rest_of', 'part_of'];

    private const MOST_LETTERS = 500;

    private const MOST_CHANGES = 20;

    private const ID = '/^(?=.*[a-z])[a-z0-9_-]{1,64}$/iD'; // with a letter: PHP makes a number of a field called "12"

    /**
     * A page to begin with, or the owner's next one: only what may be on one, everything counted.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $was  the page before, when there is one
     * @param  bool  $isAgreement  its line BETWEEN is then what its owner typed as names, and a name may sound like a price: "Two
     *                             Dollars Shop". It is not read, and no later version has another one
     * @return array<string, mixed>
     */
    public static function checked(array $body, array $was = [], bool $isAgreement = false): array
    {
        if (! is_array($body['points'] ?? null) || $body['points'] === []) {
            throw new Refused(Reason::EmptyPage);
        }
        $people = self::people($body);
        $page = [
            'title' => self::publicWords($body['title'] ?? null),
            'call' => is_array($body['call'] ?? null) ? array_filter(array_intersect_key($body['call'], array_flip(self::CALL)), is_string(...)) : null,
            'people' => array_map(static fn (array $one): array => array_filter(['id' => $one['id'], 'name' => self::publicWords($one['name'] ?? null)]), array_values(array_filter($body['people'] ?? [], static fn (mixed $one): bool => is_array($one) && self::isId($one['id'] ?? null)))),
        ];
        $points = [];
        $before = array_column($was['points'] ?? [], null, 'id');
        foreach ($body['points'] as $line) {
            $line = self::publicLine(is_array($line) ? $line : []);
            if (! self::isId($line['id'] ?? null) || ! in_array($line['group'] ?? null, self::GROUPS, true) || (! isset($line['label']) && ! isset($line['text']))
                || in_array($line['goes_to'] ?? 'tasks', ['open', 'terms'], true) || ! in_array($line['goes_to'] ?? 'tasks', self::GROUPS, true)
                || array_diff(array_intersect_key($line, ['who' => 0, 'asks' => 0]), $people) !== []) {
                throw new Refused(Reason::BadLine);
            }
            if (isset($points[$line['id']])) {
                throw new Refused(Reason::LineIsThere);
            }
            foreach ([...(isset($line['value']) ? [$line['value']] : []), ...($line['offered'] ?? [])] as $value) {
                if (! self::fitsTogether(self::value($value, [...self::VALUE, ...self::COUNTED]))) {
                    throw new Refused(Reason::BadValue);
                }
            }
            if (($line['tag'] ?? null) === self::STANDARD && $before !== [] && ! self::saysTheSame($line, $before[$line['id']] ?? [], ['tag' => 0])) {
                unset($line['tag']);
            }
            if ($before !== [] && ($line['made'] ?? null) !== ($before[$line['id']]['made'] ?? null)) {
                unset($line['made']); // only the first page of our own code can have one
            }
            $words = ['label' => 0, 'text' => 0, 'note' => 0];
            if (isset($before[$line['id']]) && (isset($line['value']) || isset($before[$line['id']]['value'])) && ! self::same(array_intersect_key($line, $words), array_intersect_key($before[$line['id']], $words))) {
                throw new Refused(Reason::WordsDiffer); // the owner takes such a line out and writes a new one
            }
            $points[$line['id']] = $line;
        }

        if (PageSays::money($page['title'] ?? [])) {
            throw new Refused(Reason::WordsDiffer);
        }

        if (isset($before[self::BETWEEN]) && ! self::saysTheSame($points[self::BETWEEN] ?? [], $before[self::BETWEEN])) {
            throw new Refused(Reason::BadLine); // the signatures are of these two people: with a wrong name it is taken back and made again
        }
        $names = array_filter(array_intersect_key($isAgreement ? $points : $before, [self::BETWEEN => 0]), static fn (array $line): bool => ! isset($line['value']));

        // As its exact text says it, so a page that was saved and read again is the same one.
        return json_decode(PageText::of(self::settledValues([...array_filter($page), 'points' => array_values($points)], $names)), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * A line with only what may leave the account: no quote, no minute, no private rule, no score, also not inside a value.
     *
     * @param  Line  $line
     * @return Line
     */
    public static function publicLine(array $line): array
    {
        $public = [];
        foreach (self::LINE as $field => $holds) {
            $is = $line[$field] ?? null;
            $public[$field] = match ($holds) {
                'word' => is_string($is) ? $is : null,
                'words' => self::publicWords($is),
                'value' => is_array($is) ? self::publicValue($is) : null,
                'values' => is_array($is) ? array_values(array_filter(array_map(self::publicValue(...), array_filter($is, is_array(...))))) : null,
            };
        }

        return array_filter($public, static fn (mixed $is): bool => ! in_array($is, [null, '', []], true));
    }

    /**
     * The page with everything counted, when the words of each line still say what its value says. A line that is as it was is
     * not read again: our reader learns new words, and a page that was sent before must still take an answer.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, Line>  $was  the lines before, by id
     * @return array<string, mixed>
     */
    private static function settledValues(array $body, array $was = []): array
    {
        $body = self::recalculated($body);
        foreach ($body['points'] as $line) {
            if (isset($was[$line['id']]) && self::saysTheSame($line, $was[$line['id']])) {
                continue;
            }
            $value = $line['value'] ?? [];
            // The words of a question stay when it is answered, so they must fit every answer that is offered.
            $values = [$value, ...array_map(static fn (array $one): array => [...$value, ...$one], $line['offered'] ?? [])];
            if (array_any($values, static fn (array $value): bool => PageSays::another($line['text'] ?? [], $value)) || PageSays::another($line['label'] ?? [], $value, isName: true) || PageSays::another($line['note'] ?? [], $value, isName: true)) {
                throw new Refused(Reason::WordsDiffer);
            }
        }

        return $body;
    }

    /**
     * Half of the price and "the rest" are always counted again, by code. A percent goes to the nearest coin, half a one up; the
     * rest is what is left, so the parts together are exactly the price. Without a line for the rest they are never more than it.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function recalculated(array $body): array
    {
        $lines = &$body['points'];
        foreach ($lines as &$line) {
            if (isset($line['value']['percent'], $line['value']['of'])) {
                $price = self::price($body, $line['value']['of']);
                $line['value'] = [...$line['value'], 'money' => intdiv($price['money'] * $line['value']['percent'] * 2 + 100, 200), 'unit' => $price['unit']];
            }
        }
        unset($line);
        $ofPrice = static fn (array $line): ?string => array_values(array_intersect_key($line['value'] ?? [], array_flip(self::COUNTED)))[0] ?? null;
        foreach (array_unique(array_filter(array_map($ofPrice, $lines))) as $id) {
            $price = self::price($body, $id);
            $left = $price['money'];
            [$rest, $percents, $percent] = [null, [], 0];
            foreach (array_filter($lines, static fn (array $line): bool => $ofPrice($line) === $id) as $at => $part) {
                $value = $part['value'];
                if (isset($value['rest_of']) ? $rest !== null : $value['unit'] !== $price['unit']) {
                    throw new Refused(Reason::BadValue); // two lines cannot both be the rest, and riyals are not taken from dollars
                }
                if (isset($value['rest_of'])) {
                    $rest = $at;

                    continue;
                }
                $left -= $value['money'];
                if (isset($value['percent'])) {
                    $percents[] = $at;
                    $percent += $value['percent'];
                }
            }
            // Two halves of an odd price are one coin more than it: the last one is what is left.
            if ($percent <= 100 && $percents !== [] && (($left < 0 && -$left < count($percents)) || ($rest === null && $percent === 100 && abs($left) < count($percents)))) {
                $lines[end($percents)]['value']['money'] += $left;
                $left = 0;
            }
            if ($left < 0) {
                throw new Refused(Reason::PartsAreMore);
            }
            if ($rest !== null) {
                $lines[$rest]['value'] = [...$lines[$rest]['value'], 'money' => $left, 'unit' => $price['unit']];
            }
        }

        return $body;
    }

    /**
     * The open questions to which somebody picked one of the offered answers become normal lines.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, Value>  $picks  by the id of the question
     * @return array<string, mixed>
     */
    public static function withPicks(array $body, array $picks): array
    {
        $before = array_column($body['points'], null, 'id');
        foreach ($picks as $question => $value) {
            $at = self::at($body, $question);
            $line = $body['points'][$at];
            if (! isset($line['offered'])) {
                throw new Refused(Reason::UnknownLine);
            }
            if (! array_any($line['offered'], static fn (array $one): bool => self::same($one, $value))) {
                throw new Refused(Reason::IsAChange); // another day than the offered ones: the owner must say yes to it
            }
            $body['points'][$at] = self::settled([...$line, 'value' => self::changed($line['value'] ?? [], $value)]);
        }

        return $picks === [] ? $body : self::settledValues($body, $before);
    }

    /**
     * The page somebody asks for. The same changes always give the same page.
     *
     * @param  array<string, mixed>  $body
     * @param  list<Change>  $changes  from changes()
     * @return array<string, mixed>
     */
    public static function withChanges(array $body, array $changes): array
    {
        $before = array_column($body['points'], null, 'id');
        foreach ($changes as $change) {
            if (is_array($change['line'])) {
                $body['points'][] = self::added($body, $change['line'], $change['why']);

                continue;
            }
            $at = self::at($body, $change['line']);
            if ($change['line'] === self::BETWEEN) {
                throw new Refused(Reason::BadLine);
            }
            if ($change['kind'] === 'remove') {
                if (array_any($body['points'], static fn (array $line, int $n): bool => $n !== $at && in_array($change['line'], array_intersect_key($line['value'] ?? [], array_flip(self::COUNTED)), true))) {
                    throw new Refused(Reason::PriceIsNeeded);
                }
                array_splice($body['points'], $at, 1);

                continue;
            }
            $line = [...$body['points'][$at], ...array_intersect_key($change, ['text' => 0])];
            if (($line['tag'] ?? null) === self::STANDARD) {
                unset($line['tag']);
            }
            if (isset($change['value'])) {
                $line['value'] = self::changed($line['value'] ?? [], $change['value']);
            }
            // An open question with an answer is open no more. Asked in other words only, it still is, if it has no place to go to.
            $body['points'][$at] = isset($change['value']) || isset($line['goes_to']) ? self::settled($line) : array_diff_key($line, ['offered' => 0, 'asks' => 0]);
        }
        if ($body['points'] === []) {
            throw new Refused(Reason::EmptyPage);
        }
        // A line that has a value in the end, from whichever of these changes, keeps its words: "5,000 SAR" with "that wasnt agreed"
        // beside it is no price.
        $reworded = array_flip(array_column(array_filter($changes, static fn (array $change): bool => isset($change['text'])), 'line'));
        if (array_any($body['points'], static fn (array $line): bool => isset($reworded[$line['id']], $line['value']))) {
            throw new Refused(Reason::WordsDiffer);
        }

        return self::settledValues(self::sameDays($body, $before, $changes), $before);
    }

    /**
     * The lines whose price this one is a percent, the rest or a part of.
     *
     * @param  Line  $line
     * @return list<string>
     */
    public static function countedFrom(array $line): array
    {
        return array_values(array_intersect_key($line['value'] ?? [], array_flip(self::COUNTED)));
    }

    /**
     * What a line has as `made` when code wrote it from words of the call: the mark of its thing, its name, its words, its value and
     * its note. Any other of them has another mark. Money that is counted from another line is not in it: code counts it again.
     *
     * @param  Line  $line
     */
    public static function mark(array $line): string
    {
        $line = array_intersect_key(self::publicLine($line), ['group' => 0, 'topic' => 0, 'label' => 0, 'text' => 0, 'value' => 0, 'note' => 0]);
        if (isset($line['value']['of']) || isset($line['value']['rest_of'])) {
            $line['value'] = array_diff_key($line['value'], ['money' => 0, 'unit' => 0]);
        }

        return PageText::fingerprint($line);
    }

    /**
     * Whether a line is still as code wrote it, letter by letter: nobody typed it, gave it another name or changed it. What it is counted
     * from has to be so too.
     *
     * @param  array<string, mixed>  $body
     * @param  Line  $line
     */
    public static function isAsMade(array $body, array $line): bool
    {
        return isset($line['topic'], $line['made']) && $line['made'] === self::mark($line)
            && array_all(array_intersect_key(array_column($body['points'], null, 'id'), array_flip(self::countedFrom($line))), static fn (array $from): bool => self::isAsMade($body, $from));
    }

    /**
     * A list of changes as it came from a browser, with only what a change can have.
     *
     * @param  array<mixed>  $changes
     * @return list<Change>
     */
    public static function changes(array $changes): array
    {
        if (count($changes) > self::MOST_CHANGES) {
            throw new Refused(Reason::TooMuch);
        }
        $list = [];
        foreach ($changes as $change) {
            $kind = is_array($change) ? $change['kind'] ?? null : null;
            if (! is_array($change) || ! in_array($kind, ['add', 'change', 'remove'], true) || ! in_array($change['why'] ?? null, ['said', 'want'], true) || ! self::isId($change['id'] ?? null)) {
                throw new Refused(Reason::UnknownChange);
            }
            $only = $change['only_if'] ?? [];
            if (is_array($only) && count($only) > self::MOST_CHANGES) {
                throw new Refused(Reason::TooBig);
            }
            if (! is_array($only) || ! array_all($only, self::isId(...))) {
                throw new Refused(Reason::BadCondition);
            }
            $clean = ['id' => $change['id'], 'kind' => $kind, 'why' => $change['why'], ...($only === [] ? [] : ['only_if' => array_values(array_unique($only))])];
            $line = $change['line'] ?? null;
            if ($kind === 'add') {
                $list[] = [...$clean, 'line' => is_array($line) ? self::theirs($line) : throw new Refused(Reason::BadLine)];

                continue;
            }
            $clean['line'] = is_string($line) ? $line : throw new Refused(Reason::UnknownLine);
            if ($kind === 'change') {
                $clean += [...(isset($change['text']) ? ['text' => self::words($change['text'])] : []), ...(array_key_exists('value', $change) ? ['value' => self::value($change['value'])] : [])];
                if (! isset($clean['text']) && ! isset($clean['value'])) {
                    throw new Refused(Reason::NothingChanged);
                }
            }
            $list[] = $clean;
        }

        return $list;
    }

    /**
     * What somebody picked, by the id of the question, as it came from a browser.
     *
     * @param  array<mixed>  $picks
     * @return array<string, Value>
     */
    public static function picks(array $picks): array
    {
        $clean = [];
        foreach ($picks as $question => $value) {
            $clean[self::isId($question) ? (string) $question : throw new Refused(Reason::UnknownLine)] = self::value($value);
        }
        ksort($clean, SORT_STRING);

        return $clean;
    }

    /**
     * A value from outside, with known fields only, whole coins and a real day; a browser never says what a percent is of.
     *
     * @param  list<string>  $fields
     * @return Value
     */
    public static function value(mixed $value, array $fields = self::VALUE): array
    {
        $isRight = is_array($value) && $value !== [] && array_diff(array_keys($value), $fields) === []
            && array_all($value, static fn (mixed $is, string $field): bool => match ($field) {
                'money' => is_int($is) && $is >= 0 && $is <= PageMoney::MOST,
                'percent' => is_int($is) && $is >= 0 && $is <= 100,
                'unit' => is_string($is) && PageMoney::isUnit($is),
                'date' => is_string($is) && PageDay::isDay($is),
                'time' => is_string($is) && PageDay::isTime($is),
                default => self::isId($is),
            });

        return $isRight ? $value : throw new Refused(Reason::BadValue);
    }

    /** Whether two parts of a page say the same, whatever the order of their fields. */
    public static function same(mixed $one, mixed $other): bool
    {
        return PageText::of($one) === PageText::of($other);
    }

    /**
     * Whether a line has the same words and the same value as it had.
     *
     * @param  Line  $line
     * @param  Line  $was
     * @param  array<string, int>  $also  what else must be as it was
     */
    private static function saysTheSame(array $line, array $was, array $also = []): bool
    {
        $says = ['id' => 0, 'label' => 0, 'text' => 0, 'note' => 0, 'value' => 0, ...$also];

        return self::same(array_intersect_key($line, $says), array_intersect_key($was, $says));
    }

    public static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match(self::ID, $id) === 1;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<string> the ids of the people on the page
     */
    public static function people(array $body): array
    {
        return array_values(array_filter(array_map(static fn (mixed $one): mixed => is_array($one) ? $one['id'] ?? null : null, is_array($body['people'] ?? null) ? $body['people'] : []), self::isId(...)));
    }

    /** @param  array<string, mixed>  $body */
    private static function at(array $body, string $id): int
    {
        return array_find_key($body['points'], static fn (array $line): bool => $line['id'] === $id) ?? throw new Refused(Reason::UnknownLine);
    }

    /**
     * The price a percent or a rest is counted from: a line with money of its own, never one that is counted itself.
     *
     * @param  array<string, mixed>  $body
     * @return array{money: int, unit: string}
     */
    private static function price(array $body, mixed $id): array
    {
        $value = is_string($id) ? $body['points'][self::at($body, $id)]['value'] ?? [] : [];
        if (! isset($value['money'], $value['unit']) || isset($value['percent']) || isset($value['rest_of'])) {
            throw new Refused(Reason::BadValue);
        }

        return ['money' => $value['money'], 'unit' => $value['unit']];
    }

    /**
     * What a line's value is after a change. "2,000 first" instead of "50% first" is still a part of the price, so the rest is
     * counted from it; "40%" after that is a percent of the same price again. A line never says a price and another percent.
     *
     * @param  Value  $old
     * @param  Value  $new
     * @return Value
     */
    private static function changed(array $old, array $new): array
    {
        if (isset($new['unit']) !== isset($new['money'])) {
            throw new Refused(Reason::BadValue); // the same coins of other money are another price
        }
        $price = $old['of'] ?? $old['part_of'] ?? $old['rest_of'] ?? null;
        if (isset($new['percent'])) {
            $old = [...array_diff_key($old, ['money' => 0, 'unit' => 0, 'part_of' => 0, 'rest_of' => 0]), ...($price === null ? [] : ['of' => $price])];
        } elseif (isset($new['money'])) {
            $old = [...array_diff_key($old, ['percent' => 0, 'of' => 0, 'rest_of' => 0]), ...($price === null ? [] : ['part_of' => $price])];
        }
        $value = [...$old, ...$new];

        return self::fitsTogether($value) ? $value : throw new Refused(Reason::BadValue);
    }

    /**
     * Money has its unit. A line is a percent, the rest or a fixed part of a price, and only one of them.
     *
     * @param  Value  $value
     */
    private static function fitsTogether(array $value): bool
    {
        return isset($value['money']) === isset($value['unit']) && (! isset($value['of']) || isset($value['percent'])) && (! isset($value['part_of']) || isset($value['money']))
            && (! isset($value['percent'], $value['money']) || isset($value['of'])) && count(array_intersect_key($value, ['percent' => 0, 'rest_of' => 0, 'part_of' => 0])) <= 1;
    }

    /**
     * "First payment, 5 January" and "James sends the first payment, 5 January" are one day in two lines: one moves, and the
     * other goes with it, unless it got a day of its own. They are about one topic and had the same day.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, Line>  $before  the lines before the changes, by id
     * @param  list<Change>  $changes
     * @return array<string, mixed>
     */
    private static function sameDays(array $body, array $before, array $changes): array
    {
        $changed = array_flip(array_column(array_filter($changes, static fn (array $change): bool => isset($change['value']['date']) && is_string($change['line'])), 'line'));
        foreach ($changes as $change) {
            $old = is_string($change['line']) ? $before[$change['line']] ?? [] : [];
            if (! isset($change['value']['date'], $old['value']['date'], $old['topic'])) {
                continue;
            }
            foreach ($body['points'] as &$line) {
                if (! isset($changed[$line['id']]) && ($line['topic'] ?? null) === $old['topic'] && ($line['value']['date'] ?? null) === $old['value']['date']) {
                    $line['value']['date'] = $change['value']['date'];
                }
            }
            unset($line);
        }

        return $body;
    }

    /**
     * An open question that has its answer: a normal line.
     *
     * @param  Line  $line
     * @return Line
     */
    private static function settled(array $line): array
    {
        $group = $line['goes_to'] ?? ($line['group'] === 'open' ? 'tasks' : $line['group']);

        return [...array_diff_key($line, ['offered' => 0, 'asks' => 0, 'goes_to' => 0]), 'group' => $group];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  Line  $line  from theirs()
     * @return Line
     */
    private static function added(array $body, array $line, string $why): array
    {
        if (array_any($body['points'], static fn (array $one): bool => $one['id'] === $line['id'])) {
            throw new Refused(Reason::LineIsThere);
        }
        if (isset($line['who']) && ! in_array($line['who'], self::people($body), true)) {
            throw new Refused(Reason::BadLine);
        }
        if (isset($line['value'])) {
            $line['value'] = self::changed([], $line['value']);
        }

        return [...$line, ...($why === 'want' ? ['tag' => 'added after the call'] : [])]; // both sides see that nobody said it in the call
    }

    /**
     * A line the other side wrote.
     *
     * @param  array<mixed>  $line
     * @return Line
     */
    private static function theirs(array $line): array
    {
        $line = array_intersect_key($line, array_flip(self::THEIR_FIELDS));
        if (! self::isId($line['id'] ?? null) || ! in_array($line['group'] ?? null, self::THEIR_GROUPS, true)
            || (isset($line['who']) && ! self::isId($line['who'])) || (! isset($line['label']) && ! isset($line['text']))) {
            throw new Refused(Reason::BadLine);
        }
        $value = array_key_exists('value', $line) ? ['value' => self::value($line['value'])] : [];

        return [...array_map(self::words(...), array_intersect_key($line, ['label' => 0, 'text' => 0])), ...$value, ...array_diff_key($line, ['label' => 0, 'text' => 0, 'value' => 0])];
    }

    /** @return array<string, string> words that somebody typed, by language */
    public static function words(mixed $words): array
    {
        if (! is_array($words) || $words === [] || array_diff(array_keys($words), self::LANGUAGES) !== [] || array_filter($words, is_string(...)) !== $words) {
            throw new Refused(Reason::BadText);
        }
        $words = array_map(PageText::typed(...), $words);
        if (in_array('', $words, true)) {
            throw new Refused(Reason::BadText);
        }

        return array_all($words, static fn (string $text): bool => mb_strlen($text) <= self::MOST_LETTERS) ? $words : throw new Refused(Reason::TooMuch);
    }

    /** @return array<string, string>|null */
    private static function publicWords(mixed $words): ?array
    {
        return is_array($words) ? array_filter(array_map(static fn (mixed $text): string => is_string($text) ? PageText::typed($text) : '', array_intersect_key($words, array_flip(self::LANGUAGES))), static fn (string $text): bool => $text !== '') : null;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<string, mixed>
     */
    private static function publicValue(array $value): array
    {
        return array_filter(array_intersect_key($value, array_flip([...self::VALUE, ...self::COUNTED])), static fn (mixed $is): bool => $is !== null && $is !== '');
    }
}
