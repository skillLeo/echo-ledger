<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\ValueGate;
use App\Services\Madad\Facts\Words;

/**
 * What the lines of a source are about at each place: whether a claim is about the topic the model gives it. In a talk about a
 * price the last word is often an aside ("the wood is oak", "with the drawers"), so in the lines before a claim only things
 * count that have a value of its kind themselves.
 */
final class Talk
{
    /** Nobody means a topic any more that was last named so many lines before. */
    private const REMEMBERED = 40;

    /** "Sara said the website is ready" is not about Sara: these only count for a claim of their own kind. */
    private const ASIDE = ['person', 'place'];

    /** @var array<int, list<Named>> by the number of the line */
    private array $named = [];

    /** @var array<int, list<array{0: Span, 1: list<Named>}>> the sentences of a line that name something, the last one first */
    private array $sentences = [];

    /** @var array<int, list<array{0: string, 1: NamedTopic}>> what was found out: the kind of a claim in this line and its topic */
    private array $known = [];

    /** @var array<string, list<NamedTopic>> the topics that have a value of this kind */
    private array $having = [];

    /**
     * @param  list<Line>  $lines
     * @param  list<Claim>  $claims
     * @param  array<string, NamedTopic>  $topics
     */
    public function __construct(private readonly array $lines, private readonly Names $names, array $claims, array $topics)
    {
        foreach ($topics as $topic) {
            $this->having[$topic->kind][] = $topic;
        }
        foreach ($claims as $claim) {
            if (isset($topics[$claim->topic ?? '']) && ! in_array($topics[$claim->topic], $this->having[$claim->kind] ?? [], true)) {
                $this->having[$claim->kind][] = $topics[$claim->topic];
            }
        }
    }

    /** Whether [$claim], in the line with the number [$at], is about [$topic]. To be asked in the order of the lines. */
    public function isAbout(Claim $claim, NamedTopic $topic, int $at): bool
    {
        $quote = QuoteGate::find($this->lines[$at], $claim->quote);
        $isIt = $quote instanceof Span && $this->isSaidFor($quote, $claim->kind, $topic, $at);
        if ($isIt) {
            $this->known[$at][] = [$claim->kind, $topic];
        }

        return $isIt;
    }

    /** Some line speaks about work on [$topic], as "the translation of the contract" or "a course for the exam", and none gives a price to the thing itself. */
    public function isOnlyWork(NamedTopic $topic): bool
    {
        $isWork = false;
        foreach ($this->lines as $n => $line) {
            $names = $this->names($n, 'price', $topic);
            if (! array_any($names, static fn (Named $one): bool => $one->is($topic))) {
                continue;
            }
            $isWork = $isWork || array_any(['work_on', 'given_as', 'thing_words'], static fn (string $list): bool => Words::has($list, $line->text, $line->lang()));
            $values = ValueGate::places(new Span($line, 0, mb_strlen($line->text, 'UTF-8')), 'price')[0];
            if (array_any($values, static fn (array $value): bool => WhatFor::tells(new Span($line, ...$value), 'price', $names, array_values(array_filter($values, static fn (array $one): bool => $one !== $value)), $topic) === true)) {
                return false;
            }
        }

        return $isWork;
    }

    private function isSaidFor(Span $quote, string $kind, NamedTopic $topic, int $at): bool
    {
        [$values, $others] = ValueGate::places($quote, $kind);
        $names = $this->names($at, $kind, $topic);
        $says = array_map(static fn (array $value): ?bool => WhatFor::tells(new Span($quote->line, ...$value), $kind, $names, $others, $topic), $values);
        if (in_array(false, $says, true)) {
            return false;
        }
        $here = $values === [] ? $quote : new Span($quote->line, ...$values[0]);

        return in_array(true, $says, true) || ($this->isInQuote($quote, $here, $names, $kind, $topic) ?? $this->isInTalk($here, $kind, $topic, $at));
    }

    /**
     * What a claim stands on names what it is about: "The warranty is five years on the wood and the drawers". Null when it
     * names nothing.
     *
     * @param  Span  $here  the value in the quote, or the quote itself when what is claimed has none
     * @param  list<Named>  $names
     */
    private function isInQuote(Span $quote, Span $here, array $names, string $kind, NamedTopic $topic): ?bool
    {
        $roles = WhatFor::roles($quote->line, $names, $here, $kind);
        if (WhatFor::heading($quote, array_column(array_filter($roles, static fn (array $one): bool => $one[1] === Role::Head), 0), [])?->is($topic) === true) {
            return true;
        }
        $in = array_filter($roles, static fn (array $one): bool => $quote->holds($one[0]->from, $one[0]->to));

        return match (true) {
            array_any($in, static fn (array $one): bool => $one[0]->is($topic) && ($one[1] === Role::Head || ($here === $quote && ! in_array($one[1], [Role::When, Role::Which], true)))) => true,
            array_any($in, static fn (array $one): bool => $one[1] === Role::Head || ($one[1] === Role::Which && $one[0]->is($topic))) => false,
            default => null,
        };
    }

    /** The last thing named before [$here] is [$topic]; in the lines before only things count that have a value of this kind. */
    private function isInTalk(Span $here, string $kind, NamedTopic $topic, int $at): bool
    {
        $line = $this->lines[$at];
        $own = $here->sentence(PHP_INT_MAX);
        $names = $this->names($at, $kind, $topic);
        $isEach = ValueGate::isValue($kind) && WhatFor::isEach($here);
        // The sentence itself, up to the value; then behind it, when nothing new begins there.
        $found = $this->last($line, array_values(array_filter($names, static fn (Named $one): bool => $one->from >= $own->from && $one->to <= $here->from)), $kind, $topic, $here, true);
        if ($found !== null) {
            return $found;
        }
        $part = $here->clause()->to;
        $behind = array_find(WhatFor::roles($line, array_values(array_filter($names, static fn (Named $one): bool => $one->from >= $here->to && $one->to <= $part)), $here, $kind),
            static fn (array $one): bool => $one[1] === Role::Head || ($kind === 'date' && $one[1] === Role::Part))[0] ?? null; // "On the tenth, in the evening".
        if ($behind !== null && ! WhatFor::isNew($line, $here->to, $behind->from)) {
            return $behind->is($topic);
        }
        // "It is 5,000. For the website."
        $next = array_values(array_filter($names, static fn (Named $one): bool => $one->from >= $own->to));
        if ($next !== []) {
            $sentence = (new Span($line, $next[0]->from, $next[0]->to))->sentence(PHP_INT_MAX);
            if (trim(mb_substr($line->text, $own->to, max(0, $sentence->from - $own->to), 'UTF-8')) === '' && Nearby::isOnly(['for_thing', 'before_thing', 'filler', 'in_front'], mb_substr($line->text, $sentence->from, $next[0]->from - $sentence->from, 'UTF-8'), $line->lang())
                && trim(mb_substr($line->text, $next[0]->to, $sentence->to - $next[0]->to, 'UTF-8'), ' .!۔') === '') {
                return $next[0]->is($topic);
            }
        }
        foreach ($this->sentences($at) as [$sentence, $named]) {
            $found = $sentence->to <= $own->from ? $this->last($line, $this->without($named, $kind, $topic), $kind, $topic, isOwn: true, isEach: $isEach) : null;
            if ($found !== null) {
                return $found;
            }
        }
        // Nobody named lines ago in passing costs 5,000.
        $isAside = in_array($topic->kind, self::ASIDE, true) && $kind !== $topic->kind;
        for ($n = $at - 1; ! $isAside && $n >= max(0, $at - self::REMEMBERED); $n--) {
            foreach ($this->sentences($n) as [, $named]) {
                $found = $this->last($this->lines[$n], $this->without($named, $kind, $topic), $kind, $topic, isEach: $isEach);
                if ($found !== null) {
                    return $found;
                }
            }
            $known = array_filter($this->known[$n] ?? [], static fn (array $one): bool => $one[0] === $kind);
            if ($known !== []) {
                return array_all($known, static fn (array $one): bool => $one[1] === $topic || $topic->hasAny($one[1]->all()));
            }
        }

        return false;
    }

    /**
     * Whether [$topic] is what this sentence was about in the end; null when it names nothing that counts.
     *
     * @param  list<Named>  $names  of one sentence
     * @param  Span|null  $value  the one that is looked at, when it stands in this sentence
     * @param  bool  $isOwn  in the line of the claim everything counts that is named there
     * @param  bool  $isEach  the value is for each one of several things
     */
    private function last(Line $line, array $names, string $kind, NamedTopic $topic, ?Span $value = null, bool $isOwn = false, bool $isEach = false): ?bool
    {
        $isAll = $isOwn && ! in_array($topic->kind, self::ASIDE, true);
        $roles = array_filter(WhatFor::roles($line, $names, $value, $kind), fn (array $one): bool => $one[1] !== Role::Not
            && ($one[0]->is($topic) || ($isAll && $one[1] === Role::Head) || $this->isRival($one[0], $kind, $topic)));
        $heads = array_values(array_filter($roles, static fn (array $one): bool => $one[1] === Role::Head || ($value === null && $one[1] === Role::Counted)));
        if ($heads === []) {
            // "With the logo it is 5,000" and "after the launch, on Monday" say nothing of what the value is for.
            $isValue = $value !== null && ValueGate::isValue($kind);
            $isTold = static fn (Role $role): bool => ! $isValue || $role === Role::Counted || ($role === Role::Part && ! in_array($kind, WhatFor::MONEY, true));

            return array_any($roles, static fn (array $one): bool => $one[0]->is($topic) && $isTold($one[1])) ? true : null;
        }
        [$group, $isRow] = WhatFor::group($line, array_column($heads, 0), true);

        // "The whole system, panels, inverter, all together 5,000" is about the system: the others have no price themselves.
        return array_any($group, static fn (Named $one): bool => $one->is($topic)) && (($isRow && $isEach) || ! array_any($group, fn (Named $one): bool => $this->isRival($one, $kind, $topic)));
    }

    private function isRival(Named $name, string $kind, NamedTopic $topic): bool
    {
        return ! $name->is($topic) && array_any($name->topics, fn (NamedTopic $one): bool => in_array($one, $this->having[$kind] ?? [], true));
    }

    /** @return list<Named> what a line names, for a claim of [$kind] about [$topic] */
    private function names(int $n, string $kind, NamedTopic $topic): array
    {
        return $this->without($this->named[$n] ??= $this->names->in($this->lines[$n]), $kind, $topic);
    }

    /**
     * @param  list<Named>  $names
     * @return list<Named> without people and places, when the topic is none; and of what is paid without the word for it:
     *                     "the deposit for the website is 2,000" is about both
     */
    private function without(array $names, string $kind, NamedTopic $topic): array
    {
        $aside = [...(in_array($topic->kind, self::ASIDE, true) ? [] : self::ASIDE), ...($kind === 'payment' ? ['payment'] : [])];

        return array_values(array_filter($names, static fn (Named $one): bool => $one->is($topic) || ! $one->isOf(...$aside)));
    }

    /** @return list<array{0: Span, 1: list<Named>}> */
    private function sentences(int $n): array
    {
        if (! isset($this->sentences[$n])) {
            $by = [];
            foreach ($this->named[$n] ??= $this->names->in($this->lines[$n]) as $name) {
                [$from, $to] = Sentences::around($this->lines[$n]->text, $name->from, $name->to, clauses: false);
                $by[$from] ??= [new Span($this->lines[$n], $from, $to), []];
                $by[$from][1][] = $name;
            }
            krsort($by);
            $this->sentences[$n] = array_values($by);
        }

        return $this->sentences[$n];
    }
}
