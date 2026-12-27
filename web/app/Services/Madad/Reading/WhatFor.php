<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\PlainWords;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * What a value in a line is said for when the line names several things: "The app is 3,000 and the website is 5,000". Told
 * from where the names stand around the value and from the small words between them; what these do not tell stays open. Pure.
 */
final class WhatFor
{
    public const MONEY = ['price', 'payment'];

    /** What each thing has for itself: a cable has its own price, and is in the price or not without its printer. */
    private const OWNED = ['price', 'scope'];

    /** Between a value and the words before it: "is", "will be about". */
    public const JOINS = ['is_words', 'links', 'comes_to', 'becomes', 'before_thing', 'filler', 'roughly', 'in_front', 'for_thing'];

    /** Between a value and the thing behind it: "5,000 a month plus VAT for the website", «پانچ ہزار کی ویب سائٹ». */
    public const LEADS = ['for_thing', 'of_it', 'before_thing', 'piece_of', 'per_month', 'per_year', 'per_week', 'per_day', 'tax', 'tax_with', 'tax_without', 'is_words', 'was_words', 'filler'];

    /** Behind a value: what belongs to it, "3,000 a month plus VAT", and the "the" of the next thing. */
    private const ADDS = ['per_month', 'per_year', 'per_week', 'per_day', 'tax', 'tax_with', 'tax_without', 'each', 'piece', 'is_words', 'was_words', 'of_it', 'before_thing', 'filler'];

    /** With one of these the words about a thing are complete: "the app is ready and the website …". */
    private const CLOSES = ['is_words', 'comes_to', 'becomes', 'is_done'];

    /** Several things in one row. */
    private const ROW = ['just_and', 'or_words', 'before_thing', 'filler'];

    /**
     * Whether [$value] is said for [$topic]; null: the sentence does not tell.
     *
     * @param  string  $kind  of the claim
     * @param  list<Named>  $names  what its line names
     * @param  list<array{0: int, 1: int}>  $others  the other values of its kind in the line
     */
    public static function tells(Span $value, string $kind, array $names, array $others, NamedTopic $topic): ?bool
    {
        $line = $value->line;
        $in = $value->sentence(PHP_INT_MAX);
        $names = array_values(array_filter($names, static fn (Named $one): bool => $in->holds($one->from, $one->to)));
        if (in_array($kind, self::OWNED, true) && OtherThing::has($value, $names, $topic)) {
            return false;
        }
        $roles = self::roles($line, $names, $value, $kind);
        // "Three hours", "five shirts and one coat": the value counts the thing itself.
        $counted = array_find($names, static fn (Named $one): bool => $value->holds($one->from, $one->to) || ($kind === 'quantity' && $one->from >= $value->to && trim(self::text($line, $value->to, $one->from)) === ''))
            ?? self::counted($line, $roles, $value, $kind);
        if ($counted !== null) {
            return $counted->is($topic);
        }
        $heads = array_column(array_filter($roles, static fn (array $one): bool => $one[1] === Role::Head), 0);
        if (self::heading($value, $heads, $others)?->is($topic) === true) {
            return true;
        }
        $from = max([$in->from, ...array_filter(array_column($others, 1), static fn (int $to): bool => $to <= $value->from)]);
        $left = array_values(array_filter($heads, static fn (Named $one): bool => $one->from >= $from && $one->to <= $value->from && ! self::isTaken($line, $one, $names, $others, $kind)));
        $right = array_values(array_filter($heads, static fn (Named $one): bool => $one->from >= $value->to));
        $left = $left !== [] && self::isLinkedLeft($line, $left, $names, $value) ? $left : [];
        $right = $right !== [] && self::isLinkedRight($line, $value, $right[0], $names, $kind) ? self::withoutPriced($line, $right, $others) : [];
        if ($left !== [] && $right !== []) {
            $isLeft = self::isLeft($line, $value, $others, $heads, end($left), $right[0]);
            if ($isLeft === null) {
                return false;
            }
            [$left, $right] = $isLeft ? [$left, []] : [[], $right];
        }
        if ($left === [] && $right === []) {
            $own = array_filter($roles, static fn (array $one): bool => $one[0]->is($topic));

            return $own !== [] && array_all($own, static fn (array $one): bool => in_array($one[1], [Role::Not, Role::Which], true)) ? false : null;
        }
        [$group, $isRow] = self::group($line, $left === [] ? $right : $left, $left !== []);
        $isIt = array_map(static fn (Named $one): bool => $one->is($topic), $group);

        // A day can be that of two things, a price is for all of them together, unless it says "each".
        return ! in_array(false, $isIt, true) || ($isRow && in_array(true, $isIt, true) && ($kind === 'date' || self::isEach($value)));
    }

    /**
     * The name whose heading stands over [$here]: "Warranty: panels 12 years". No other value may stand between the two.
     *
     * @param  list<Named>  $names  those that are no more than a part of something left out: "the kitchen with the lights: 25,000"
     * @param  list<array{0: int, 1: int}>  $others  the other values of its kind in the line
     */
    public static function heading(Span $here, array $names, array $others): ?Named
    {
        $line = $here->line;
        $in = $here->sentence(PHP_INT_MAX);
        $name = array_find(array_reverse($names), static fn (Named $one): bool => $one->from >= $in->from && $one->to <= $here->from && preg_match('/^\s*[:：|]/u', self::text($line, $one->to, $here->from)) === 1);

        return $name === null || array_any($others, static fn (array $one): bool => $one[0] >= $name->to && $one[1] <= $here->from) ? null : $name;
    }

    /**
     * What each name of a sentence is there for.
     *
     * @param  list<Named>  $names  of one sentence
     * @param  Span|null  $value  the one that is looked at, when it stands in this sentence
     * @param  string  $kind  of the claim
     * @return list<array{0: Named, 1: Role}>
     */
    public static function roles(Line $line, array $names, ?Span $value, string $kind): array
    {
        $isMoney = in_array($kind, self::MONEY, true);
        $roles = [];
        $holds = $said = null;
        foreach ($names as $n => $name) {
            $before = $roles[$n - 1] ?? null;
            $isIn = self::stands('in_thing', $line, $name->from, true) || self::stands('in_thing_behind', $line, $name->to, false);
            $isWith = self::stands('with_thing', $line, $name->from, true) || self::stands('with_thing_behind', $line, $name->to, false);
            $isIncluded = self::isGiven($line, $name->to, $isMoney);
            $role = match (true) {
                self::stands('not_thing', $line, $name->from, true) || self::stands('not_thing_behind', $line, $name->to, false) => Role::Not,
                self::stands('when_thing', $line, $name->from, true) || self::stands('when_thing_behind', $line, $name->to, false) || ($kind !== 'date' && self::stands('goes_live', $line, $name->to, false)) => Role::When,
                $isMoney && $value !== null && self::isSpentOn($line, $name, $value) => Role::Head,
                $isIn || $isWith || $isIncluded => Role::Part,
                self::isCounted($line, $name, $value) || ($isMoney && self::isUnit($line, $name)) => Role::Counted,
                default => Role::Head,
            };
            // "The cable for the printer": what is said there is not said of the printer.
            $isOnlyWhich = in_array($kind, self::OWNED, true) && ($role === Role::Head || ($role === Role::Part && ! $isWith) || ($role === Role::Not && $kind === 'scope')) && OtherThing::isOnlyWhich($line, $name, $names, $name->topics[0]);
            $role = $isOnlyWhich ? Role::Which : $role;
            if ($role === Role::Head && $before !== null) {
                // "Without the app and the shop": what is said of the first is said of the next one too, but not "the drawers are
                // oak and the kitchen …".
                $isSaid = self::isSaidOf($line, $before[0], $name);
                $isCarried = ! $isSaid && $n !== $said && in_array($before[1], [Role::Not, Role::Part, Role::When], true) && self::isRow($line, $before[0], $name, false);
                $role = $isSaid ? Role::Part : ($isCarried ? $before[1] : $role);
                $said = $isSaid ? $n + 1 : $said;
            }
            $roles[] = [$name, $role];
            // "The logo is included in the website", "with the suit the alterations are free": the value is for what holds the other.
            if ($isIncluded && $holds !== null) {
                $roles[$holds][1] = Role::Head;
            } elseif (($isIn || $isWith) && $before !== null && self::isGiven($line, $before[0]->to, $isMoney)) {
                $roles[$n][1] = Role::Head;
            }
            $holds = $isIn || $isWith ? $n : null;
        }

        return $roles;
    }

    /**
     * The things that share what is said, from the name nearest to it: "the website and the app", but only the app in "the
     * website is ready and the app", only the logo in "the logo for the website".
     *
     * @param  non-empty-list<Named>  $heads  in the order they stand
     * @param  bool  $isLeft  they stand before it, so the last one is the nearest
     * @return array{0: non-empty-list<Named>, 1: bool} and whether nothing but "and", "or" and commas stands between them
     */
    public static function group(Line $line, array $heads, bool $isLeft): array
    {
        $heads = $isLeft ? array_reverse($heads) : $heads;
        $edge = array_shift($heads);
        [$group, $isRow] = [[$edge], true];
        foreach ($heads as $next) {
            $how = $isLeft ? self::join($line, $next, $edge, true) : self::join($line, $edge, $next, false);
            if ($how === Join::Apart || (! $isLeft && in_array($how, [Join::First, Join::Open], true))) {
                break;
            }
            [$group, $isRow] = match (true) {
                $how === Join::First => [[$next], true],
                $how === Join::Second => [$isLeft ? $group : [...array_slice($group, 0, -1), $next], $isRow],
                default => [[...$group, $next], $isRow && $how === Join::Row],
            };
            $edge = $next;
        }

        return [$group, $isRow];
    }

    /** How the words between two names join them. */
    private static function join(Line $line, Named $one, Named $next, bool $isLeft): Join
    {
        $lang = $line->lang();
        $gap = self::text($line, $one->to, $next->from);
        $isParted = (new Span($line, $one->from, $one->to))->clause()->to < $next->from;
        if (array_any(self::CLOSES, static fn (string $list): bool => Words::has($list, $gap, $lang))) {
            return Join::Apart;
        }
        if (self::isRow($line, $one, $next, true)) {
            // "5,000 for the website, the app comes later": the next one begins something new.
            $rest = $isLeft ? '' : self::text($line, $next->to, (new Span($line, $next->from, $next->to))->clause()->to);

            return ! $isLeft && (($isParted && trim($rest) !== '') || array_any(self::CLOSES, static fn (string $list): bool => Words::startsWith($list, $rest, $lang))) ? Join::Apart : Join::Row;
        }
        // "We put in the battery and do the brakes": two things that are done, no row.
        if ($isParted || self::isNew($line, $one->to, $next->from)) {
            return Join::Apart;
        }
        $isArabic = $lang === 'ar';
        if (trim($gap) === '') {
            return $isArabic ? Join::First : Join::Second;
        }

        return match (true) {
            Nearby::isOnly(['of_it', 'behind_thing', 'filler'], $gap, $lang) => Join::Second,
            Nearby::isOnly(['for_thing', 'which_of', 'before_thing', 'filler'], $gap, $lang) => Join::First,
            default => Join::Open,
        };
    }

    /**
     * Only "and", "or", "the" or a comma stands between two names, and at least one of the first two or the comma. Behind a
     * comma the next name must not begin a sentence of its own: "that is the photographer, the flowers are 1,800".
     */
    private static function isRow(Line $line, Named $one, Named $next, bool $withComma): bool
    {
        $lang = $line->lang();
        $gap = self::text($line, $one->to, $next->from);
        $end = (new Span($line, $one->from, $one->to))->clause()->to;
        $isAnd = Words::has('just_and', $gap, $lang) || Words::has('or_words', $gap, $lang) || Words::startsWithAnd(self::text($line, $next->from, $next->to), $lang);
        if (! Nearby::isOnly(self::ROW, $gap, $lang)) {
            return false;
        }
        if ($end >= $next->from) {
            return $isAnd;
        }
        $rest = self::text($line, $next->to, (new Span($line, $next->from, $next->to))->clause()->to);

        return $withComma && trim(self::text($line, $one->to, $end)) === '' && ($isAnd ? self::isValueNext($line, $next) : trim($rest) === '');
    }

    /** "…, and the logo are 8,000", but not "…, and the DJ I am still waiting for". */
    private static function isValueNext(Line $line, Named $name): bool
    {
        $end = (new Span($line, $name->from, $name->to))->clause()->to;
        $value = array_find($line->facts(), static fn (Fact $fact): bool => $fact->start >= $name->to);

        return Nearby::isOnly([...self::JOINS, 'was_words'], self::text($line, $name->to, $value === null ? $end : min($end, $value->start)), $line->lang());
    }

    /**
     * "5,000 for the website, and the app is 3,000": the website has its value.
     *
     * @param  list<Named>  $names
     * @param  list<array{0: int, 1: int}>  $others  the other values of the line
     */
    private static function isTaken(Line $line, Named $name, array $names, array $others, string $kind): bool
    {
        $before = array_values(array_filter($others, static fn (array $one): bool => $one[1] <= $name->from));
        $last = $before === [] ? null : new Span($line, ...end($before));

        return $last !== null && self::isForIt($line, $last->to, $name->from) && self::isLinkedRight($line, $last, $name, $names, $kind);
    }

    /** "For" stands between these two places, or in Arabic on the word at the second one: «خمسة آلاف للموقع». */
    private static function isForIt(Line $line, int $from, int $to): bool
    {
        return Words::has('for_thing', self::text($line, $from, $to), $line->lang()) || self::has($line, $to, ['ل', 'لل', 'ول', 'ولل']);
    }

    /**
     * "5,000 for the website and the app 3,000": the app has a value of its own, so the first one is not for both.
     *
     * @param  non-empty-list<Named>  $heads  behind the value
     * @param  list<array{0: int, 1: int}>  $others
     * @return non-empty-list<Named>
     */
    private static function withoutPriced(Line $line, array $heads, array $others): array
    {
        $first = array_find_key($heads, static fn (Named $one, int $n): bool => $n > 0 && self::hasOwn($line, $one, $heads[$n + 1] ?? null, $others));

        return $first === null ? $heads : array_slice($heads, 0, $first);
    }

    /**
     * A value stands right behind this name, and what follows it says neither that it is for something else ("… and the app 400
     * for the logo") nor that it is a share of the first one ("… and the app 1,000 now").
     *
     * @param  list<array{0: int, 1: int}>  $others
     */
    private static function hasOwn(Line $line, Named $name, ?Named $next, array $others): bool
    {
        $lang = $line->lang();
        $here = new Span($line, $name->from, $name->to);
        $own = array_find($others, static fn (array $one): bool => $one[0] >= $name->to);
        if ($own === null || ! $here->clause()->holds(...$own) || self::isNew($line, $name->to, $own[0]) || ! Nearby::isOnly(self::JOINS, self::text($line, $name->to, $own[0]), $lang)) {
            return false;
        }
        $ends = [$here->clause()->to, $next->from ?? PHP_INT_MAX, ...array_column(Words::spans('starts_new', $line->text, $lang), 0)];
        foreach ($lang === 'ar' ? Text::tokens($line->text, $lang) : [] as $token) {
            Words::startsWithAnd($token->text, $lang) && $ends[] = $token->start;
        }
        $end = min(array_filter($ends, static fn (int $at): bool => $at >= $own[1]));
        $rest = self::text($line, $own[1], $here->sentence(PHP_INT_MAX)->to);
        $pers = array_map(static fn (Fact $fact): array => [$fact->start - $own[1], $fact->end - $own[1]], array_values(array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'per' && $fact->start >= $own[1])));

        return ! ($next !== null && $end === $next->from && self::isForIt($line, $own[1], $next->from))
            && Nearby::isOnly(self::ADDS, self::text($line, $own[1], $end), $lang, $pers) && ! Words::has('share', $rest, $lang) && ! Words::has('own_money', $rest, $lang);
    }

    /**
     * The words between the last name and the value do not begin anything new.
     *
     * @param  non-empty-list<Named>  $heads  before the value
     * @param  list<Named>  $names  all of the sentence
     */
    private static function isLinkedLeft(Line $line, array $heads, array $names, Span $value): bool
    {
        $clause = $value->clause()->from;
        $last = max(array_map(static fn (Named $one): int => $one->to <= $value->from ? $one->to : 0, $names));
        $at = max($clause, $last);

        return ! self::isNew($line, $at, $value->from) && (end($heads)->to > $clause || Nearby::isOnly(self::JOINS, self::text($line, $at, $value->from), $line->lang()));
    }

    /**
     * "5,000 riyals a month for the website": nothing but such words between the value and the first name behind it.
     *
     * @param  list<Named>  $names
     */
    private static function isLinkedRight(Line $line, Span $value, Named $first, array $names, string $kind): bool
    {
        $free = array_map(static fn (Named $one): array => [$one->from - $value->to, $one->to - $value->to], array_values(array_filter($names, static fn (Named $one): bool => $one->from >= $value->to && $one->to <= $first->from)));

        if ($kind === 'quantity') {
            $what = Text::tokens(self::text($line, $value->to, $first->from), $line->lang())[0] ?? null; // "Ten pages for the website".
            $free = $what === null ? $free : [...$free, [$what->start, $what->end]];
        }

        return $value->clause()->to >= $first->to && ! self::isNew($line, $value->to, $first->from)
            && Nearby::isOnly(self::LEADS, self::text($line, $value->to, $first->from), $line->lang(), $free);
    }

    /**
     * The value stands between two things that it could be for. "The website 5,000 the app 3,000" begins with a thing and ends
     * with a value: each value is for the thing before it. "5,000 for the website 3,000 for the app" is the other way round.
     *
     * @param  list<array{0: int, 1: int}>  $others
     * @param  list<Named>  $heads
     * @return bool|null null: nobody can tell
     */
    private static function isLeft(Line $line, Span $value, array $others, array $heads, Named $left, Named $right): ?bool
    {
        $lang = $line->lang();
        $clause = $value->clause();
        $values = array_values(array_filter([[$value->from, $value->to], ...$others], static fn (array $one): bool => $clause->holds(...$one)));
        $things = array_values(array_filter($heads, static fn (Named $one): bool => $clause->holds($one->from, $one->to)));
        if ($things !== [] && $values !== []) {
            $begins = $things[0]->from < min(array_column($values, 0));
            $ends = end($things)->to > max(array_column($values, 1));
            if ($begins !== $ends) {
                return $begins;
            }
        }
        $tail = self::text($line, max($clause->from, $left->to), $value->from);
        $isLeft = array_any(self::CLOSES, static fn (string $list): bool => Words::has($list, $tail, $lang)) || self::stands('for_thing', $line, $left->from, true) || self::stands('for_thing_behind', $line, $left->to, false) || self::has($line, $value->from, ['ب', 'بال', 'وب', 'وبال']);
        $isRight = self::isForIt($line, $value->to, $right->from) || self::stands('of_it', $line, $right->to, false) || self::stands('for_thing_behind', $line, $right->to, false);

        return $isLeft === $isRight ? null : $isLeft;
    }

    /** "And", "but" or an Arabic word that has "and" on it stands between two places, or on the word at the second one. */
    public static function isNew(Line $line, int $from, int $to): bool
    {
        $lang = $line->lang();
        if (Words::has('starts_new', self::text($line, $from, $to), $lang)) {
            return true;
        }
        if ($lang !== 'ar') {
            return false;
        }

        return array_any(Text::tokens($line->text, $lang), static fn ($token): bool => $token->end > $from && $token->start <= $to && Words::startsWithAnd($token->text, $lang));
    }

    /**
     * "Six visits", "ست زيارات": how many there are is said, not what they cost. In Arabic what is counted never has "the" or
     * "and" on it: "الموقع خمسة آلاف والتطبيق ثلاثة آلاف".
     */
    private static function isCounted(Line $line, Named $name, ?Span $value): bool
    {
        $lang = $line->lang();
        $words = self::text($line, $name->from, $name->to);
        if ($lang === 'ar' && (Words::startsWithAnd($words, $lang) || PlainWords::hasArticle(Text::tokens($words, $lang)[0]->word ?? ''))) {
            return false;
        }

        return array_any($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['number', 'duration'], true)
            && ($value === null || $fact->end <= $value->from || $fact->start >= $value->to)
            && (($fact->start <= $name->from && $fact->end >= $name->to) || ($fact->end <= $name->from && trim(self::text($line, $fact->end, $name->from)) === '')));
    }

    /**
     * "Six waiters at 200 each": here the price is for what is counted.
     *
     * @param  list<array{0: Named, 1: Role}>  $roles
     */
    private static function counted(Line $line, array $roles, Span $value, string $kind): ?Named
    {
        $lang = $line->lang();
        $clause = $value->clause();
        [$name, $role] = array_find(array_reverse($roles), static fn (array $one): bool => $one[0]->to <= $value->from) ?? [null, null];
        if ($name === null || $role !== Role::Counted || $name->from < $clause->from || ! in_array($kind, self::MONEY, true)) {
            return null;
        }

        return self::isEach($value) && Nearby::isOnly(self::JOINS, self::text($line, $name->to, $value->from), $lang) ? $name : null;
    }

    /** "The drawers are oak": the second is no other thing. Urdu says "is" behind both. */
    private static function isSaidOf(Line $line, Named $one, Named $next): bool
    {
        $lang = $line->lang();
        $gap = self::text($line, $one->to, $next->from);

        return $lang === 'en' && (new Span($line, $one->from, $one->to))->clause()->to >= $next->from
            && Words::has('is_words', $gap, $lang) && Nearby::isOnly(['is_words', 'before_thing'], $gap, $lang);
    }

    /** «فرش پر نوے ہزار لگیں گے»: ninety thousand go into the floor. */
    private static function isSpentOn(Line $line, Named $name, Span $value): bool
    {
        $gap = self::text($line, $name->to, $value->from);

        return $name->to <= $value->from && Words::has('spent_on', $gap, $line->lang()) && Nearby::isOnly(['spent_on'], $gap, $line->lang());
    }

    /** "1,500 each", "95 riyals a person". */
    public static function isEach(Span $value): bool
    {
        $line = $value->line;
        $after = self::text($line, $value->to, $value->clause()->to);

        return array_any(['each', 'each_one', 'piece'], static fn (string $list): bool => Words::startsWith($list, $after, $line->lang()));
    }

    /** "A person" in "95 riyals a person", and "the price" of something: no thing that a sum of money could be for. */
    private static function isUnit(Line $line, Named $name): bool
    {
        $lang = $line->lang();
        $word = self::text($line, $name->from, $name->to);

        return array_any(Words::spans('piece', $line->text, $lang), static fn (array $span): bool => $span[0] < $name->to && $span[1] > $name->from)
            || Nearby::isOnly(['fee', 'before_thing'], $word, $lang);
    }

    /**
     * Right behind the name it is told to be in the price or free. Urdu says its "not" only behind that: "ڈلیوری مفت نہیں، 500" is what the
     * delivery costs.
     */
    private static function isGiven(Line $line, int $at, bool $isMoney): bool
    {
        $lang = $line->lang();
        $isNot = static fn (array $said): bool => array_any([...Nearby::nots(new Span($line, ...$said)), ...Words::spans('un_behind', $line->text, $lang)],
            static fn (array $not): bool => $not[0] >= $said[1] && Nearby::isOnly(['links', 'filler'], self::text($line, $said[1], $not[0]), $lang));

        return array_any($isMoney ? ['is_included', 'is_free'] : ['is_included'], static fn (string $list): bool => array_any(Words::spans($list, $line->text, $lang),
            static fn (array $said): bool => $said[0] >= $at && trim(self::text($line, $at, $said[0])) === '' && ! $isNot($said)));
    }

    /**
     * A phrase of [$list] stands right before or right behind this place, in the same part of the sentence. A list for before
     * has one for behind, with the same name and "_behind".
     */
    private static function stands(string $list, Line $line, int $at, bool $isBefore): bool
    {
        $lang = $line->lang();
        if (! $isBefore) {
            return array_any(Words::spans($list, $line->text, $lang), static fn (array $span): bool => $span[0] >= $at && trim(self::text($line, $at, $span[0])) === '');
        }
        // «ایپ کے بغیر ویب سائٹ»: these words belong to the name before them.
        $behind = Words::spans("{$list}_behind", $line->text, $lang);

        return array_any(Words::spans($list, $line->text, $lang), static fn (array $span): bool => $span[1] <= $at
            && (new Span($line, ...$span))->clause()->to >= $at && Nearby::isOnly(['before_thing', 'which_one'], self::text($line, $span[1], $at), $lang)
            && ! array_any($behind, static fn (array $other): bool => $other[0] <= $span[0] && $other[1] >= $span[1]));
    }

    /**
     * The word at this place has one of these in front of it: "بخمسة", "للموقع".
     *
     * @param  list<string>  $prefixes
     */
    private static function has(Line $line, int $at, array $prefixes): bool
    {
        $word = array_find(Text::tokens($line->text, $line->lang()), static fn ($token): bool => $token->end > $at)?->word;

        return $word !== null && in_array($line->lang(), ['ar', 'ur'], true) && array_any(Text::arabicPrefixes($word), static fn (array $one): bool => in_array($one[0], $prefixes, true));
    }

    private static function text(Line $line, int $from, int $to): string
    {
        return mb_substr($line->text, $from, max(0, $to - $from), 'UTF-8');
    }
}
