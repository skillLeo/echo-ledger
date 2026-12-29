<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\ScopeGate;
use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Thing;
use App\Services\Madad\Facts\Value as SaidValue;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\KeyFacts\Text;
use Closure;

/**
 * Makes points for a page out of the facts that a finished call was read for. The call is not read again: a fact that passed the
 * gates of the reading (Facts\Gates) is looked at once more with the stricter eyes of a page (PointGate), and its value is put
 * into the form of a page by code. What does not pass is left out with its reason, or the owner is asked.
 *
 * Nothing in here knows a model, a clock or the database.
 *
 * @phpstan-import-type Value from Point
 * @phpstan-import-type Call from PointGate
 *
 * @phpstan-type Read array{id: string|null, topic_id: string|null, kind: string, value: array<string, mixed>|null, status: string, said_by: string|null, quote: string, answer: array<string, mixed>|null, line: int|null, start_ms: int|null, replaced: bool, verdict: string|null, in_doubt?: bool}
 * @phpstan-type About array{day: string, countries: list<string|null>, private: list<array{0: int, 1: string}>, topics: array<string, array<string, string>>, people?: list<array<string, string>>}
 */
final class Points
{
    /** More lines nobody reads on a phone. */
    public const MOST = 40;

    private const GROUPS = ['price' => 'price_dates', 'payment' => 'price_dates', 'date' => 'price_dates', 'quantity' => 'price_dates', 'promise' => 'tasks', 'condition' => 'terms', 'place' => 'terms'];

    /** Of these a thing has one, so two different ones are two answers. */
    private const ONE_FOR_A_THING = ['price', 'date'];

    /** They say nothing without their words. */
    private const NEED_WORDS = ['promise', 'condition'];

    /** What holds for longer than one day: a weekday in it is no day of the calendar. */
    private const RULES = ['condition', 'scope', 'quantity'];

    /** @var array<string, Line> */
    private array $lines;

    /** @var Call */
    private array $call;

    /** @var list<string>|null the money that the amounts of this call name */
    private ?array $named = null;

    /** @var list<Point> */
    public array $points = [];

    /** @var list<LeftOut> */
    public array $leftOut = [];

    /**
     * @param  list<Read>  $facts  what was read in this call
     * @param  list<Line>  $lines  the call
     * @param  About  $about
     */
    private function __construct(array $facts, array $lines, private readonly array $about)
    {
        $this->lines = array_combine(array_map(static fn (Line $line): string => $line->ref, $lines), $lines);
        $this->call = self::call($lines, $about);
        $made = [];
        foreach ($facts as $n => $fact) {
            if ($fact['verdict'] === 'not_important') {
                continue; // the owner said so
            }
            $point = $this->point($fact, 'p'.($n + 1));
            if ($point instanceof Problem) {
                $this->leave($fact, $point);

                continue;
            }
            $problems = $this->problems($point);
            if ($problems !== [] && $problems[0] === Problem::NoNumber && isset($point->value['money'], $point->value['unit'])) {
                $point = $this->inShortWords($point);
                $problems = $this->problems($point);
            }
            $stop = array_find($problems, static fn (Problem $problem): bool => $problem->stops());
            $stop === null ? $made[] = $point->with(asks: $problems) : $this->leaves($point, $stop);
        }
        usort($made, static fn (Point $a, Point $b): int => $a->place <=> $b->place);
        foreach ($this->partsOfPrices($this->oneAnswer($this->stillWanted($this->besideGifts($made)))) as $point) {
            count($this->points) < self::MOST ? $this->points[] = $point : $this->leaves($point, Problem::TooMany);
        }
    }

    /**
     * "The delivery is free. My boss must agree to it.": the rule right before or behind a gift waits too. A plain "okay" between them is none.
     *
     * @param  list<Point>  $points
     * @return list<Point>
     */
    private function besideGifts(array $points): array
    {
        [$at, $n] = [[], 0];
        foreach ($points === [] ? [] : $this->lines as $line) {
            for ($from = 0, $end = mb_strlen($line->text, 'UTF-8'); $from < $end; $from = max($from + 1, $to)) {
                $to = Sentences::around($line->text, $from, $from, clauses: false)[1];
                $n += Nearby::isOnly(['filler', 'yes_weak', 'yes_strong', 'thanks'], mb_substr($line->text, $from, $to - $from, 'UTF-8'), $line->lang()) ? 0 : 1;
                $at[$line->index][] = [$from, $n];
            }
        }
        $number = static fn (Point $point): int => array_find(array_reverse($at[$point->place[0]]), static fn (array $one): bool => $one[0] <= $point->place[1])[1] ?? 0;
        $gifts = array_map($number, array_filter($points, static fn (Point $point): bool => $point->says === 'included'));

        return array_map(static fn (Point $point): Point => in_array($point->kind, self::NEED_WORDS, true) && array_any($gifts, static fn (int $gift): bool => abs($gift - $number($point)) <= 1) ? $point->with(waits: true) : $point, $points);
    }

    /**
     * @param  list<Read>  $facts
     * @param  list<Line>  $lines
     * @param  About  $about
     */
    public static function of(array $facts, array $lines, array $about): self
    {
        return new self($facts, $lines, $about);
    }

    /**
     * What the gates need to know of the call.
     *
     * @param  list<Line>  $lines
     * @param  About  $about
     * @return Call
     */
    public static function call(array $lines, array $about): array
    {
        $said = [];
        foreach ($lines as $line) {
            $said[$line->ref] = ['side' => $line->side, 'lang' => $line->lang(), 'text' => $line->text, 'red' => ! $line->clear];
        }

        return ['day' => $about['day'], 'private' => $about['private'], 'people' => $about['people'] ?? [], 'lines' => $said, 'ordered' => PointGate::ordered($said)];
    }

    /**
     * Something of the call that no line holds, as the second reader names it: the reading did not find it, or held it back. All gates
     * look at it. Nobody knows what it is called in the memory, and that both said yes is only the word of a model: whoever makes a line
     * of it asks the owner. It never has an amount. What an amount is for, and what the words around it make of it ("from", "each",
     * "no, 900"), no rule of ours can tell here, so the owner writes it.
     *
     * @param  string  $kind  one of SecondReader::KINDS
     * @param  string  $label  what the second reader calls the thing
     */
    public function missed(string $id, string $ref, string $quote, string $kind, string $label): Point|Problem
    {
        $line = $this->lines[$ref] ?? null;
        $span = $line === null ? null : QuoteGate::find($line, $quote);
        if ($line === null || ! $span instanceof Span) {
            return Problem::NoQuote;
        }
        $scope = ['included' => 'included', 'not included' => 'not_included'][$kind] ?? null;
        // Who pays and what is no problem have a "not" too. So the page says "not included" only where our own rule reads just that.
        $said = $scope === null ? null : ScopeGate::find($span, []);
        if ($scope !== null && (! $said instanceof SaidValue || $said->value !== $scope)) {
            return Problem::Unsure;
        }
        $isPaid = in_array($kind, ['price', 'payment'], true);
        $make = fn (string $kind, ?array $value): Point|Problem => $this->point(['id' => null, 'topic_id' => null, 'kind' => $kind, 'value' => $value, 'status' => 'said', 'said_by' => $line->side,
            'quote' => $span->text(), 'answer' => null, 'line' => (int) $line->index, 'start_ms' => (int) $line->startMs, 'replaced' => false, 'verdict' => null], $id);
        $point = $scope === null ? $make($kind, null) : $make('scope', ['kind' => 'scope', 'value' => $scope]);
        if ($point instanceof Problem) {
            return $point;
        }
        if ($scope !== null && $this->isTurnedRound($span, $scope, $label)) {
            return Problem::Replaced;
        }
        // One of the owner's private numbers stands in no question, and what was taken back never comes back, with its money or without.
        // "700, not 900" takes the 900 back itself, and the 700 stands.
        $numbers = self::numbers($line, $span);
        $says = static fn (Problem $problem): Closure => static fn (array $problems): bool => in_array($problem, $problems, true);
        $of = array_map(fn (array $readings): array => array_merge(...array_map(fn (array $value): array => ($one = $make($value['kind'] === 'percent' ? 'payment' : 'price', $value)) instanceof Point ? $this->problems($one) : [], $readings)), $numbers);
        if (array_any($of, $says(Problem::Private))) {
            return Problem::Private;
        }
        if ($of !== [] && (Said::isNot($span->text(), $line->lang()) ? array_all($of, $says(Problem::Replaced)) : array_any($of, $says(Problem::Replaced)))) {
            return Problem::Replaced;
        }
        $problems = $this->problems($point);
        $stop = array_find($problems, static fn (Problem $problem): bool => $problem->stops());
        if ($stop !== null) {
            return $stop;
        }
        // Whether the other one said yes is asked as such. That our own rules found only one side of it is no other question.
        $point = $point->with(asks: array_values(array_filter($problems, static fn (Problem $problem): bool => $problem !== Problem::OneSide)));

        // How much of it is in the price, or for how long, stands in the quote only.
        return ($isPaid && $numbers !== []) || $scope === 'included' ? $point->with(asks: [Problem::MoreSaid]) : $point;
    }

    /**
     * Somebody says the other later: "the hosting is not included", "no, that is not in it". Only a sentence that clearly names another
     * thing says nothing about this one. In every other case it does not stand on the page again. The name of the line can stand in the
     * language of the owner, which nobody spoke in the call: then the words of the quote say what it is about.
     */
    private function isTurnedRound(Span $quote, string $scope, string $label): bool
    {
        [$in, $out] = [ScopeGate::listsOf(new SaidValue('scope', 'included')), ScopeGate::listsOf(new SaidValue('scope', 'not_included'))];
        $its = array_map(static fn (array $span): string => mb_substr($quote->line->text, $span[0], $span[1] - $span[0]), Thing::unknown($quote, self::scopeWords([...$in, ...$out], $quote->line)));
        foreach ($this->lines as $line) {
            $lang = $line->lang();
            foreach ($line->index < $quote->line->index ? [] : Sentences::parts($line->text) as [$start, $end]) {
                if ($line === $quote->line && $start < $quote->to) {
                    continue;
                }
                $part = new Span($line, $start, $end);
                $has = static fn (array $lists): bool => array_any($lists, static fn (string $list): bool => Words::has($list, $part->text(), $lang));
                $isNot = Said::isNot($part->text(), $lang);
                $said = ScopeGate::find($part, []);
                $isOther = match (true) {
                    $said instanceof SaidValue => $said->value !== $scope,
                    $scope === 'included' => $has($out) || ($has($in) && $isNot),
                    default => $has($in) && ! $isNot,
                };
                if (! $isOther) {
                    continue;
                }
                $names = Said::language($label, $lang) === $lang ? array_column(Text::tokens($label, $lang), 'word') : ($quote->line->lang() === $lang ? $its : []);
                $isNamed = array_any($names, static fn (string $name): bool => array_any(Thing::places([$name], $line), static fn (array $place): bool => $part->holds(...$place)));
                if ($isNamed || Thing::unknown($part, self::scopeWords([...$in, ...$out], $line)) === []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $lists
     * @return list<array{0: int, 1: int}> where the words stand that only say whether something is in the price
     */
    private static function scopeWords(array $lists, Line $line): array
    {
        return array_merge(...array_map(static fn (string $list): array => Words::spans($list, $line->text, $line->lang()), [...$lists, 'own_price', 'take_back']));
    }

    /**
     * The numbers of the quote, each with all that it can mean, to look for what may not be shown: "twenty six" can be the private
     * twenty six thousand.
     *
     * @return list<non-empty-list<array{kind: string, value: int|float, unit: string|null}>>
     */
    private static function numbers(Line $line, Span $quote): array
    {
        $out = [];
        foreach (array_filter($line->facts(), static fn (Fact $fact): bool => $quote->touches($fact->start, $fact->end)) as $fact) {
            $short = $fact->kind === 'number' && (is_int($fact->value) || is_float($fact->value)) && $fact->value < 1000 ? [['number', $fact->value * 1000]] : [];
            $readings = [];
            foreach ([[$fact->kind, $fact->value], ...$fact->also, ...$short] as [$as, $value]) {
                if (in_array($as, ['amount', 'number', 'percent'], true) && (is_int($value) || is_float($value))) {
                    $readings[] = ['kind' => $fact->kind, 'value' => $value, 'unit' => $fact->unit];
                }
            }
            if ($readings !== []) {
                $out[] = $readings;
            }
        }

        return $out;
    }

    /** @param  Read  $fact */
    private function point(array $fact, string $id): Point|Problem
    {
        $line = $this->lines['L'.((int) $fact['line'] + 1)] ?? null;
        $quote = $fact['line'] === null || $line === null ? null : QuoteGate::find($line, $fact['quote']);
        if ($line === null || ! $quote instanceof Span) {
            return Problem::NoQuote;
        }
        if ($fact['replaced']) {
            return Problem::Replaced;
        }
        $scope = ($fact['value']['kind'] ?? null) === 'scope' ? $fact['value']['value'] : null;
        $group = $fact['kind'] === 'scope' ? ($scope === 'included' ? 'price_dates' : 'not_included') : self::GROUPS[$fact['kind']] ?? null;
        if ($group === null) {
            return Problem::NotForPage;
        }
        if ($line->side === null) {
            return Problem::Unsure;
        }
        $value = $this->value($fact, $quote);
        if ($value instanceof Problem) {
            return $value;
        }
        $value = $this->withTime($value, $fact, $quote);
        $proof = [[$line->ref, $quote->text()]];
        $yes = $this->lines['L'.((int) ($fact['answer']['segment_index'] ?? -1) + 1)] ?? null;
        if ($yes !== null && is_string($fact['answer']['quote'] ?? null)) {
            $proof[] = [$yes->ref, $fact['answer']['quote']];
        }
        $isSpeaker = $group === 'tasks' && WhoDoes::isSpeaker($quote->sentence()->text(), $line->lang());
        $asks = $group === 'tasks' && ! $isSpeaker ? [...$value['asks'], Problem::Who] : $value['asks'];
        if (($fact['in_doubt'] ?? false) === true) {
            $asks[] = Problem::Doubt;
        }
        $code = DraftWords::said();
        $names = $this->about['topics'][$fact['topic_id'] ?? ''] ?? [];
        $waits = in_array($fact['kind'], self::NEED_WORDS, true) && GiftWords::isPlainIn($quote->sentence(PHP_INT_MAX));

        return new Point($id, $group, $fact['kind'], $isSpeaker ? $line->side : null, $names, $fact['topic_id'], $value['value'], $proof,
            [$quote->sentence()->text(), $line->lang()], (int) $line->startMs, (int) ($line->endMs ?? $line->startMs), [(int) $line->index, $this->at($fact, $quote)], needsYes: $group !== 'tasks' && $fact['kind'] !== 'place',
            note: self::joined([$code['per'][$value['per'] ?? ''] ?? [], $code['tax'][$fact['value']['tax'] ?? ''] ?? []]), asks: $asks, options: $value['options'], factId: $fact['id'], says: is_string($scope) ? $scope : null,
            accepted: count($proof) > 1 && in_array($fact['status'], ['accepted', 'agreed'], true),
            waits: $waits, later: $scope === 'included' || $waits ? GiftWords::later($quote, array_values($this->lines), array_values($names)) : []);
    }

    /**
     * The value in the form of a page. Only what the number reader found in the quote, never a word of a model.
     *
     * @param  Read  $fact
     * @return array{value: Value, asks: list<Problem>, options: list<Value>}|Problem
     */
    private function value(array $fact, Span $quote): array|Problem
    {
        $is = $fact['value'] ?? [];
        $kind = $is['kind'] ?? null;
        $number = $is['value'] ?? null;
        $asks = ($is['soft'] ?? false) === true ? [Problem::About] : [];
        if ($kind === 'amount' || ($kind === 'number' && in_array($fact['kind'], ['price', 'payment'], true))) {
            if (! is_int($number) && ! is_float($number)) {
                return Problem::Unsure;
            }
            $units = $this->units(is_string($is['unit'] ?? null) ? $is['unit'] : null);
            $options = [];
            foreach ($units as $unit) {
                $coins = round($number * 10 ** PageMoney::places($unit), 3);
                if ($coins < 0 || $coins > PageMoney::MOST || floor($coins) !== $coins) {
                    return Problem::Unsure; // a part of the smallest coin
                }
                $options[] = ['money' => (int) $coins, 'unit' => $unit];
            }

            return match (count($options)) {
                0 => Problem::Unsure,
                1 => ['value' => $options[0], 'asks' => isset($is['unit']) || $this->isOnlyMoney($options[0]['unit']) ? $asks : [...$asks, Problem::WhichMoney], 'options' => []],
                default => ['value' => $options[0], 'asks' => [...$asks, Problem::WhichMoney], 'options' => $options],
            };
        }
        if ($kind === 'percent' && $fact['kind'] === 'payment') {
            return is_numeric($number) && floor((float) $number) === (float) $number && $number > 0 && $number <= 100 ? ['value' => ['percent' => (int) $number], 'asks' => $asks, 'options' => []] : Problem::Unsure;
        }
        if ($kind === null && $fact['kind'] === 'price') {
            return ['value' => [], 'asks' => [...$asks, Problem::MoreSaid], 'options' => []]; // a day beside it is not the day of the price
        }
        if (in_array($fact['kind'], ['condition', 'promise'], true) && array_any($quote->line->facts(), static fn (Fact $said): bool => $said->kind === 'amount' && $quote->touches($said->start, $said->end))) {
            // "A lost day is 200 riyals": no page has an amount in its words, and no program knows what the amount of a rule is for. So the
            // rule stands there in its words, and the owner is told that more was said.
            $asks[] = Problem::MoreSaid;
        }
        // A line with a day has no "if" beside it: "on Sunday, if you pay" stays as it was said, in words.
        if (! Said::isIf($quote->sentence()->text(), $quote->line->lang())) {
            $days = DayOnPage::in($quote->line->text, $quote->from, $quote->to, $quote->line->lang(), $this->about['day'], PointGate::near($this->call['lines'], $quote->line->ref));
            if ($days === []) {
                return ['value' => [], 'asks' => $asks, 'options' => []];
            }
            if (array_all($days, fn (string $day): bool => $day < $this->about['day'])) {
                return Problem::OtherPerson;
            }

            // Code never prints a day by itself, not even "tomorrow": it offers days, and the owner taps the right one.
            return ['value' => [], 'asks' => [...$asks, Problem::TwoDays], 'options' => self::dates([...$days, ...$this->daysOfYes($fact)])];
        }

        return ['value' => [], 'asks' => $asks, 'options' => []];
    }

    /**
     * "The photos are 500 riyals until Thursday", "for one month", "in two days": the sentence says a time that the line does not
     * print. It never gets lost without a word, and who reads "in two days" later counts from another day. So the owner is asked.
     *
     * @param  array{value: Value, asks: list<Problem>, options: list<Value>}  $value
     * @param  Read  $fact
     * @return array{value: Value, asks: list<Problem>, options: list<Value>, per: string|null}
     */
    private function withTime(array $value, array $fact, Span $quote): array
    {
        $sentence = $quote->sentence();
        $isPriced = isset($value['value']['money']) || isset($value['value']['percent']);
        $per = $fact['value']['per'] ?? null;
        $each = array_values(array_filter(Times::each($sentence), static fn (array $one): bool => $one['per']->value === $per && $quote->touches($one['price']->start, $one['price']->end) && $one['price']->value == ($fact['value']['value'] ?? null)));
        $isEach = $per === null || $per === 'piece' || $each !== [];
        $ask = Times::ask($sentence, $fact['kind'], $isPriced, $each);
        $asks = $value['asks'];
        if ($ask === Problem::TwoDays && $value['options'] === [] && ! $isPriced && in_array($fact['kind'], self::RULES, true)) {
            // "Not on Fridays", "from Sunday to Thursday": the day belongs to the rule, and none of the calendar can be tapped for it.
            $asks[] = Problem::Fits;
        } elseif ($ask === Problem::TwoDays && ! in_array(Problem::TwoDays, $asks, true)) {
            $asks[] = Problem::TwoDays;
            $days = isset($value['value']['money']) && $value['options'] === [] ? DayOnPage::in($quote->line->text, $quote->from, $quote->to, $quote->line->lang(), $this->about['day'], PointGate::near($this->call['lines'], $quote->line->ref)) : [];
            $value['options'] = $days === [] ? $value['options'] : array_map(static fn (array $day): array => [...$value['value'], ...$day], self::dates($days));
        }
        if (! $isEach || ($ask === Problem::Time && ! in_array(Problem::TwoDays, $asks, true))) {
            $asks[] = Problem::Time;
        }

        return ['value' => $value['value'], 'asks' => $asks, 'options' => $value['options'], 'per' => $isEach ? $per : null];
    }

    /**
     * "Okay, but Friday is better": the days of the answer belong to the choice. A "but" is no yes, so without one it is the line
     * right behind, when the other side says it.
     *
     * @param  Read  $fact
     * @return list<string>
     */
    private function daysOfYes(array $fact): array
    {
        $line = $this->lines['L'.((int) $fact['line'] + 1)] ?? null;
        $behind = $this->lines['L'.((int) $fact['line'] + 2)] ?? null;
        $yes = $this->lines['L'.((int) ($fact['answer']['segment_index'] ?? -1) + 1)] ?? ($behind?->side === $line?->side ? null : $behind);

        return $yes === null ? [] : array_values(array_filter(PossibleDays::named($yes->text, $yes->lang(), $this->about['day']), fn (string $day): bool => $day >= $this->about['day']));
    }

    /**
     * The money of a page that these words can mean, the likely one first. "Riyals" are those of the country of one of the two,
     * or of an amount in this call that names it. Money that no page can write gives none.
     *
     * @return list<string>
     */
    private function units(?string $said): array
    {
        if ($said !== null && PageMoney::isUnit($said)) {
            return [$said];
        }
        $money = DraftWords::said()['countries'];
        $fits = static fn (string $unit): bool => $said === null || Lists::all()->sameMoney($said, $unit);
        $here = array_values(array_unique(array_filter(array_map(static fn (?string $country): ?string => $money[$country ?? ''] ?? null, $this->about['countries']))));
        $named = array_values(array_filter($here, $fits));
        if ($named === [] && $said !== null) {
            $named = array_values(array_filter(array_keys(PageWords::table()['money']['en']), $fits));
        }

        return array_values(array_filter($named, PageMoney::isUnit(...)));
    }

    /**
     * "Twenty six, then", after "twenty eight thousand": the reading knows from the lines before what was meant, and the words
     * themselves say another number. So the page prints none of the two, and the owner is asked with both.
     */
    private function inShortWords(Point $point): Point
    {
        $unit = $point->value['unit'] ?? '';
        $quote = QuoteGate::find($this->lines[$point->proof[0][0]], $point->proof[0][1]);
        $words = array_filter($quote instanceof Span ? $quote->line->facts() : [], static fn (Fact $fact): bool => $fact->kind === 'number' && (is_int($fact->value) || is_float($fact->value)) && $quote instanceof Span && $quote->touches($fact->start, $fact->end));
        $coins = array_unique([$point->value['money'] ?? 0, ...array_map(static fn (Fact $fact): int => (int) round((float) $fact->value * 10 ** PageMoney::places($unit)), array_values($words))]);
        $options = array_map(static fn (int $money): array => ['money' => $money, 'unit' => $unit], array_values($coins));

        return $point->with([], [Problem::TwoReadings], $options);
    }

    /** Every amount of this call that names its money names this one: "nine hundred" beside it is no other money. */
    private function isOnlyMoney(string $unit): bool
    {
        $this->named ??= array_values(array_unique(array_filter(array_map(static fn (Fact $fact): ?string => $fact->kind === 'amount' ? $fact->unit : null, array_merge([], ...array_map(static fn (Line $line): array => $line->facts(), array_values($this->lines)))))));

        return $this->named !== [] && array_all($this->named, static fn (string $named): bool => $named === $unit || Lists::all()->sameMoney($named, $unit));
    }

    /**
     * Where the value stands in the line: of two prices in one sentence the first one was said first.
     *
     * @param  Read  $fact
     */
    private function at(array $fact, Span $quote): int
    {
        $value = $fact['value']['value'] ?? null;

        return array_find($quote->line->facts(), static fn (Fact $said): bool => $said->value === $value && $quote->touches($said->start, $said->end))->start ?? $quote->from;
    }

    /**
     * "Cancel the kitchen": what was said about the kitchen before that is for nobody any more.
     *
     * @param  list<Point>  $points  in the order of the call
     * @return list<Point>
     */
    private function stillWanted(array $points): array
    {
        $out = [];
        foreach ($points as $n => $point) {
            $isGone = $point->topicId !== null && array_any(array_slice($points, $n + 1), static fn (Point $later): bool => $later->says === 'cancelled' && $later->topicId === $point->topicId);
            $isGone ? $this->leaves($point, Problem::Replaced) : $out[] = $point;
        }

        return $out;
    }

    /**
     * Of two different prices or days for one thing the last one that both said yes to holds. Where that is not sure the owner is
     * asked, with both to choose from: nobody said yes, both got a yes, or another one was named after the yes.
     *
     * @param  list<Point>  $points  in the order of the call
     * @return list<Point>
     */
    private function oneAnswer(array $points): array
    {
        $same = [];
        foreach ($points as $n => $point) {
            if ($point->topicId !== null && in_array($point->kind, self::ONE_FOR_A_THING, true)) {
                $same[json_encode([$point->topicId, $point->kind, $point->note], JSON_THROW_ON_ERROR)][] = $n;
            }
        }
        $gone = [];
        foreach ($same as $places) {
            $isYes = static fn (int $n): bool => count($points[$n]->proof) > 1;
            $stays = array_find(array_reverse($places), $isYes) ?? $places[count($places) - 1];
            $open = [];
            foreach (array_diff($places, [$stays]) as $n) {
                $gone[$n] = true;
                if ($points[$n]->value === $points[$stays]->value && $points[$n]->options === $points[$stays]->options) {
                    continue; // said again
                }
                if ($n > $stays || $isYes($n) || ! $isYes($stays)) {
                    $open[] = $n;
                } else {
                    $this->leaves($points[$n], Problem::Replaced);
                }
            }
            if ($open !== []) {
                $all = [...$open, $stays];
                sort($all);
                $values = array_merge(...array_map(static fn (int $n): array => $points[$n]->options ?: ($points[$n]->value === [] ? [] : [$points[$n]->value]), $all));
                $points[$stays] = $points[$stays]->with(asks: [Problem::TwoAnswers], options: array_values(array_unique($values, SORT_REGULAR)));
            }
        }

        return array_values(array_diff_key($points, $gone));
    }

    /**
     * "Half first": half of which price? Of the only one, else the owner says it. Without a price a percent says nothing.
     *
     * @param  list<Point>  $points
     * @return list<Point>
     */
    private function partsOfPrices(array $points): array
    {
        $prices = self::prices($points);
        $out = [];
        foreach ($points as $point) {
            if (! isset($point->value['percent'])) {
                $out[] = $point;

                continue;
            }
            if ($prices === []) {
                $this->leaves($point, Problem::Unsure);

                continue;
            }
            $out[] = $point->with([...$point->value, 'of' => $prices[0]->id], count($prices) > 1 ? [Problem::OfWhat] : [], count($prices) > 1 ? array_map(static fn (Point $price): array => [...$point->value, 'of' => $price->id], $prices) : []);
        }

        return $out;
    }

    /**
     * What a part can be a part of: a price that is paid once.
     *
     * @param  list<Point>  $points
     * @return list<Point>
     */
    public static function prices(array $points): array
    {
        return array_values(array_filter($points, static fn (Point $point): bool => $point->kind === 'price' && isset($point->value['money']) && $point->note === []));
    }

    /** @return list<Problem> what the gate says before there are words: its value, its yes, and how sure it was */
    private function problems(Point $point): array
    {
        $line = $this->lines[$point->proof[0][0]];
        $problems = PointGate::problems($point->asked(null, $line->lang()), $this->call);

        // Beside a price stands no "if": nobody reads it as a price that may never hold. So the owner is asked what goes with it.
        return isset($point->value['money']) && $point->group === 'price_dates' && Said::isIf($point->beside[0], $point->beside[1]) ? array_values(array_unique([...$problems, Problem::MoreSaid], SORT_REGULAR)) : $problems;
    }

    /** @param  Read  $fact */
    private function leave(array $fact, Problem $why): void
    {
        $line = $this->lines['L'.((int) $fact['line'] + 1)] ?? null;
        if ($line !== null && $why !== Problem::NoQuote) {
            $this->leftOut[] = new LeftOut($line->ref, $fact['quote'], $line->side, (int) $line->startMs, $why, $fact['id']);
        }
    }

    private function leaves(Point $point, Problem $why): void
    {
        $this->leftOut[] = new LeftOut($point->proof[0][0], $point->proof[0][1], $this->lines[$point->proof[0][0]]->side, $point->startMs, $why, $point->factId);
    }

    /**
     * @param  list<string>  $days
     * @return list<Value>
     */
    private static function dates(array $days): array
    {
        $days = array_values(array_unique($days));
        sort($days);

        return array_map(static fn (string $day): array => ['date' => $day], $days);
    }

    /**
     * @param  list<array<string, string>>  $parts  by language
     * @return array<string, string>
     */
    private static function joined(array $parts): array
    {
        $out = [];
        foreach (array_filter($parts) as $part) {
            foreach ($part as $lang => $text) {
                $out[$lang] = isset($out[$lang]) ? $out[$lang].($lang === 'en' ? ', ' : '، ').$text : $text;
            }
        }

        return $out;
    }
}
