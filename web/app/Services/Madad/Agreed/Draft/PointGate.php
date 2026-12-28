<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Facts\Change;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\Orders;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use Closure;

/**
 * May this point stand on the page? The words and the value of a point, in one language, are held against the very words of
 * the call. In doubt it may not. Nothing here believes a model: not its quote, not its number, not that the other side said yes.
 *
 * @phpstan-type Value array{money?: int, unit?: string, percent?: int, date?: string, time?: string, ...}
 * @phpstan-type Asked array{lang: string, text: string|null, value?: Value, proof: list<array{0: string, 1: string}>, both_yes?: bool, accepted?: bool, beside?: list<array{0: string, 1: string}>, options?: list<Value>}
 * @phpstan-type Call array{day: string, private?: list<array{0: int, 1: string}>, people?: list<array<string, string>>, lines: array<string, array{side: string|null, lang: string, text: string, red?: bool}>, ordered?: array<string, bool>}
 * @phpstan-type Quoted array{ref: string, side: string|null, quote: string, lang: string, line: string, around: non-empty-list<string>, sentence: non-empty-list<string>, days: list<string>, red: bool, answer: string|null, counts: bool, behind: string, accepted: bool, facts: list<Fact>}
 */
final class PointGate
{
    /** What the words of a line may not say when nobody said it in the call: numbers of any kind, and days of any kind. */
    private const NUMBERS = ['amount', 'percent', 'number', 'duration', 'time', 'code'];

    private const DAYS = ['date', 'weekday', 'day', 'month', 'event', 'prayer'];

    /** How an Arabic word for two of something ends: "صورتين", "ملفان". Some other words end so too, and then the owner is asked once more. */
    private const PAIR = '/^\p{L}{3,}(?:ين|ان)$/u';

    /**
     * `proof` begins with the words that say the point; a yes to it follows. `beside` are words of the call next to them, with
     * their language: the line may name a number or a day from there too ("8 pages"), and nothing else counts from them. Without
     * a `text` nothing is written yet, and only the value and the proof are looked at. `accepted`: the gate of the reading found
     * that the words behind the first ones are a yes to exactly this (Facts\AgreedGate); what stops a yes here stops it still.
     *
     * @param  Asked  $point
     * @param  Call  $call
     * @return list<Problem> empty: fine
     */
    public static function problems(array $point, array $call): array
    {
        if ($point['proof'] === []) {
            return [Problem::NoProof];
        }
        $ordered = $call['ordered'] ?? self::ordered($call['lines']);
        $said = [];
        foreach ($point['proof'] as $n => [$ref, $quote]) {
            if (($ordered[$ref] ?? false) === true) {
                return [Problem::Order];
            }
            $one = isset($call['lines'][$ref]) ? self::quoted($ref, $call['lines'][$ref], $quote, $call['day'], ! isset($ordered[$ref]), self::near($call['lines'], (string) $ref)) : Problem::NoQuote;
            if ($one instanceof Problem) {
                return [$one];
            }
            if ($point['accepted'] ?? false) {
                $one['accepted'] = true;
                // Not where it takes the yes back itself: "sold. No, wait".
                $one['answer'] ??= $n > 0 && self::isOpen($one) ? 'yes' : null;
            }
            $said[] = $one;
        }
        $text = $point['text'] === null ? null : Said::squeezed($point['text']);
        if ($text === '') {
            return [Problem::NoWords];
        }
        $facts = array_merge(...array_column($said, 'facts'));
        $value = $point['value'] ?? [];
        // A yes has no "not" and no "if" of the point in it: "no problem" is one. Where both have to say yes, words behind the point
        // that are no clear yes are asked about as such (OneSide), and their "not" is none of the point either. "No, not yet" is no yes.
        $isNo = static fn (array $one): bool => array_any([$one['quote'], $one['around'][0]], static fn (string $part): bool => Nearby::isRefusal($part, $one['lang']));
        $isItself = static fn (array $one, int $n): bool => $one['answer'] !== 'yes' && ($n === 0 || ! ($point['both_yes'] ?? false) || $isNo($one));
        $itself = array_values(array_filter($said, $isItself, ARRAY_FILTER_USE_BOTH)) ?: [$said[0]];
        $beside = array_merge([], ...array_map(static fn (array $one): array => KeyFacts::read($one[0], Said::language($one[0], $one[1])), $point['beside'] ?? []));
        $out = [...self::ofValue($value, $said, $facts, $call), ...$text === null ? [] : self::ofWords($text, $point['lang'], [...$facts, ...$beside], $itself, $value)];
        if (in_array(Problem::LostNot, $out, true) && ! array_any(array_slice($itself, 1), static fn (array $one): bool => Said::isNot($one['quote'], $one['lang'])) && self::isNotElsewhere($itself[0], $value === [] ? $point['options'] ?? [] : [$value])) {
            $out[array_search(Problem::LostNot, $out, true)] = Problem::MoreSaid;
        }
        $isMaybe = static fn (array $one): bool => array_any([...$one['sentence'], ...$one['answer'] === 'yes' ? [$one['line']] : []], static fn (string $part): bool => Said::isMaybe($part, $one['lang']));
        if (array_any($said, $isMaybe) && ($text === null || ! Said::isMaybe($text, $point['lang']))) {
            $out[] = Problem::Maybe;
        }
        if (isset($value['money'], $value['unit'])) {
            $money = static fn (array $one): array => array_filter($one['facts'], static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true) && self::isMoney($fact, $value['money'], $value['unit']));
            if (self::isTakenBack($itself[0], array_values($money($itself[0])), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true) && self::isMoney($fact, $value['money'], $value['unit']), $call['lines'])) {
                return [Problem::Replaced];
            }
        } elseif (isset($value['percent'])) {
            $isIt = static fn (Fact $fact): bool => in_array($fact->kind, ['percent', 'number'], true) && $fact->value == $value['percent'];
            // "The discount is not 50 percent" can be about another thing, so this is a question and nothing goes.
            if (self::isTakenBack($itself[0], array_values(array_filter($itself[0]['facts'], $isIt)), $isIt, $call['lines'])) {
                $out[] = Problem::MoreSaid;
            }
        }
        if (isset($money) && array_any($itself, static fn (array $one): bool => array_any($money($one), static fn (Fact $fact): bool => Said::isAbout(Said::around($one['line'], $fact->start, $fact->end), $one['lang'])))) {
            $out[] = Problem::About;
        }
        if (array_any($said, static fn (array $one): bool => $one['red'])) {
            $out[] = Problem::Red;
        }
        if (($point['both_yes'] ?? false) && ! array_all(['me', 'them'], static fn (string $side): bool => array_any($said, static fn (array $one, int $n): bool => $one['side'] === $side && self::says($one, $value, isFirst: $n === 0)))) {
            $out[] = Problem::OneSide;
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * Which lines speak to the machine, and which stand right behind such a line (Orders::among). Asked once for a call.
     *
     * @param  array<string, array{side: string|null, lang: string, text: string, red?: bool}>  $lines  in the order of the call
     * @return array<string, bool>
     */
    public static function ordered(array $lines): array
    {
        return Orders::among(array_map(static fn (string $ref, array $line): Line => new Line(ref: $ref, text: $line['text'], side: $line['side'], language: $line['lang']), array_keys($lines), array_values($lines)));
    }

    /**
     * The few lines around a line, for DayOnPage.
     *
     * @param  array<string, array{side: string|null, lang: string, text: string, red?: bool}>  $lines  in the order of the call
     * @return list<string>
     */
    public static function near(array $lines, string $ref): array
    {
        $at = array_search($ref, array_map(strval(...), array_keys($lines)), true);
        if ($at === false) {
            return [];
        }

        return array_column([...array_slice($lines, max(0, $at - DayOnPage::LINES), min($at, DayOnPage::LINES)), ...array_slice($lines, $at + 1, DayOnPage::LINES)], 'text');
    }

    /**
     * A quote with all that the line says about it. It is cut at whole words, so "5,000" is not found in "15,000", and its values
     * are read in the whole line. When it stands there more than once, every place counts.
     *
     * @param  array{side: string|null, lang: string, text: string, red?: bool}  $line
     * @param  bool  $counts  a yes in it is a yes to the point, and not to an order right before it
     * @param  list<string>  $near  the lines around it, for its day
     * @return Quoted|Problem
     */
    private static function quoted(string $ref, array $line, string $quote, string $callDay, bool $counts, array $near): array|Problem
    {
        $text = Said::squeezed($line['text']);
        $lang = Said::language($line['text'], $line['lang']);
        $places = QuoteGate::places(new Line(ref: '', text: $text, language: $lang), Said::squeezed($quote));
        if ($places === []) {
            return Problem::NoQuote;
        }
        $all = KeyFacts::read($text, $lang);
        $facts = array_map(static fn (Span $place): array => array_values(array_filter($all, static fn (Fact $fact): bool => $place->touches($fact->start, $fact->end))), $places);
        $values = array_map(static fn (array $here): string => json_encode(array_map(static fn (Fact $fact): array => [$fact->kind, $fact->value, $fact->unit], $here), JSON_THROW_ON_ERROR), $facts);
        if (count(array_unique($values)) > 1) {
            return Problem::Unsure; // "5,000 riyals, or 5,000 dollars", and only "5,000" was copied
        }
        $days = array_map(static fn (Span $place): array => DayOnPage::in($text, $place->from, $place->to, $lang, $callDay, $near), $places);
        $own = $places[0]->text();

        return [
            'ref' => $ref, 'side' => $line['side'], 'quote' => $own, 'lang' => $lang, 'line' => $text,
            'around' => array_map(static fn (Span $place): string => Said::around($text, $place->from, $place->to), $places),
            'sentence' => array_map(static fn (Span $place): string => Said::around($text, $place->from, $place->to, sentence: true), $places),
            'days' => in_array([], $days, true) ? [] : array_values(array_unique(array_merge(...$days))),
            'red' => $line['red'] ?? false, 'answer' => KeyFacts::answer($own, $lang), 'counts' => $counts,
            'behind' => mb_substr($text, $places[0]->sentence()->from, null, 'UTF-8'), 'accepted' => false, 'facts' => $facts[0],
        ];
    }

    /**
     * @param  Value  $value
     * @param  non-empty-list<Quoted>  $said
     * @param  list<Fact>  $facts
     * @param  Call  $call
     * @return list<Problem>
     */
    private static function ofValue(array $value, array $said, array $facts, array $call): array
    {
        $out = [];
        if (isset($value['money'], $value['unit'])) {
            $hits = array_filter($facts, static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true) && self::isMoney($fact, $value['money'], $value['unit']));
            if ($hits === []) {
                $out[] = in_array([$value['money'], $value['unit']], $call['private'] ?? [], true) ? Problem::Private : Problem::NoNumber;
            } elseif (PageMoney::places($value['unit']) === 3 && array_any($hits, static fn (Fact $fact): bool => $fact->also !== []) || (PageMoney::places($value['unit']) === 3 && array_any($said, self::isThousandOrPart(...)))) {
                $out[] = Problem::TwoReadings; // 12.500 dinar
            }
        }
        if (isset($value['percent']) && ! array_any($facts, static fn (Fact $fact): bool => $fact->kind === 'percent' && $fact->value == $value['percent'])
            && ($value['percent'] !== 50 || ! array_any($said, static fn (array $one): bool => Said::has('half', $one['quote'], $one['lang'])))) {
            // "Make it fifty": that it is a part of the price stood in the line before.
            $out[] = array_any($said[0]['facts'], static fn (Fact $fact): bool => $fact->kind === 'number' && $fact->value == $value['percent']) ? Problem::TwoReadings : Problem::NoNumber;
        }
        if (isset($value['time']) && ! array_any($facts, static fn (Fact $fact): bool => self::isTime($fact, $value['time']))) {
            $out[] = Problem::NoNumber;
        }
        if (isset($value['date'])) {
            $days = array_values(array_unique(array_merge(...array_column($said, 'days'))));
            if (! in_array($value['date'], $days, true)) {
                $out[] = Problem::OtherDay;
            } elseif (count($said[0]['days']) > 1 || array_any($said, static fn (array $one, int $n): bool => ($one['days'] !== [] && ! in_array($value['date'], $one['days'], true)) || ($n > 0 && array_diff(PossibleDays::named($one['line'], $one['lang'], $call['day']), [$value['date']]) !== []))) {
                $out[] = Problem::TwoDays; // "Yes, Thursday" says no other day, and "okay, Thursday or Friday" does
            }
        }

        return $out;
    }

    /**
     * @param  list<Fact>  $facts  of the quotes
     * @param  non-empty-list<Quoted>  $itself  the quotes that are no yes
     * @param  Value  $value
     * @return list<Problem>
     */
    private static function ofWords(string $text, string $lang, array $facts, array $itself, array $value): array
    {
        $out = [];
        $here = KeyFacts::read($text, $lang);
        $new = static fn (array $kinds): array => array_filter($here, static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && ! array_any($facts, static fn (Fact $other): bool => KeyFacts::same($fact, $other)));
        foreach ($new(self::NUMBERS) as $fact) {
            $how = self::saidOtherwise($fact, $facts, $itself);
            $out[] = $how ?? Problem::NoNumber;
        }
        if (self::countsAnew($text, $lang, $here, $facts, $itself) || self::countsHalf($here, $itself, $value)) {
            $out[] = Problem::Fits;
        }
        if ($new(self::DAYS) !== []) {
            $out[] = Problem::NoDay;
        }
        if (PageWords::forbidden($text) !== []) {
            $out[] = Problem::Forbidden;
        }
        // A written line never answers anybody: "do not park here" is no "no" to something.
        foreach ([['around', self::isNot(...), Said::isNot(...), Problem::LostNot, Problem::NewNot], ['sentence', Said::isIf(...), Said::isIf(...), Problem::LostIf, Problem::NewIf]] as [$part, $says, $isWritten, $lost, $new]) {
            $places = array_map(static fn (array $one): array => array_unique(array_map(static fn (string $around): bool => $says($around, $one['lang']), $one[$part])), $itself);
            $isSaid = array_any($places, static fn (array $one): bool => in_array(true, $one, true));
            if ($isSaid !== $isWritten($text, $lang)) {
                $out[] = $isSaid ? $lost : $new;
            } elseif (array_any($places, static fn (array $one): bool => count($one) > 1)) {
                $out[] = $lost; // said with it and without it in one line
            }
        }

        return $out;
    }

    /** Whether a word can say two of something by its ending alone. */
    private static function isPair(string $word, string $lang): bool
    {
        return $lang === 'ar' && preg_match(self::PAIR, $word) === 1;
    }

    /**
     * Whether the words count something that nobody surely counted. "One" is a number like "1", also where the reader passes over it
     * because it is an ordinary word too, and so is an Arabic pair, "صورتين", when that very word is not in the call. And the "8" of "8
     * photos" can be the hour of "at 8". No rule knows whether it is right, so the owner is asked.
     *
     * @param  list<Fact>  $here  of the words
     * @param  list<Fact>  $facts  of the quotes
     * @param  non-empty-list<Quoted>  $itself
     */
    private static function countsAnew(string $text, string $lang, array $here, array $facts, array $itself): bool
    {
        $canBeAnHour = static fn (Fact $fact): bool => in_array('time', [$fact->kind, ...array_column($fact->also, 0)], true);
        $isHour = static fn (Fact $fact): bool => $fact->kind === 'number' && ! $canBeAnHour($fact) && ($same = array_filter($facts, static fn (Fact $said): bool => KeyFacts::same($fact, $said))) !== [] && array_all($same, $canBeAnHour);
        $said = array_merge(...array_map(static fn (array $one): array => array_column(Text::tokens($one['quote'], $one['lang']), 'word'), $itself));
        $isPair = static fn (Token $token): bool => self::isPair($token->word, $lang) && ! in_array($token->word, $said, true);

        return array_any($here, $isHour) || array_any(Text::tokens($text, $lang), static fn (Token $token): bool => ! array_any($here, static fn (Fact $fact): bool => $token->start >= $fact->start && $token->end <= $fact->end)
            && (isset(Book::for($lang)->words->value[$token->word]) || $isPair($token)));
    }

    /**
     * Whether the words say one number of the quote and not the other: of "from 8 to 10" the 10 alone counts nothing, and "8 photos" is
     * only half of "8 photos and 3 films".
     *
     * @param  list<Fact>  $here  of the words
     * @param  non-empty-list<Quoted>  $itself
     * @param  Value  $value  an amount without its money is no number that is missing
     */
    private static function countsHalf(array $here, array $itself, array $value): bool
    {
        $said = array_filter(array_merge(...array_column($itself, 'facts')), static fn (Fact $fact): bool => $fact->kind === 'number' && ! (isset($value['money'], $value['unit']) && self::isMoney($fact, $value['money'], $value['unit'])));
        $isThere = static fn (Fact $fact): bool => array_any($here, static fn (Fact $one): bool => $one->kind === 'number' && KeyFacts::same($one, $fact));

        return array_any($said, $isThere) && ! array_all($said, $isThere);
    }

    /**
     * A number of the line that our reader did not find as such in the quote. Beside "from ten to one" stands "from 10 to 1", but beside
     * "at 8 pm" could stand "8 photos". Beside "one room" stands "1 room", but beside "in one folder" could stand "1 photo". No rule
     * knows which, so it is a question. So is an hour or "a month" of which only the bare number or nothing was read: somebody may
     * have made ten in the evening out of ten. Everything else nobody said (null).
     *
     * @param  list<Fact>  $facts  of the quotes
     * @param  non-empty-list<Quoted>  $itself
     */
    private static function saidOtherwise(Fact $fact, array $facts, array $itself): ?Problem
    {
        $is = is_int($fact->value) || is_float($fact->value) ? $fact->value : null;
        if ($fact->kind === 'duration') {
            return $is == 1 && $fact->soft ? Problem::Fits : null; // "8 a month", "in the month"
        }
        if ($is === null || $fact->unit !== null && $fact->kind !== 'time') {
            return null;
        }
        $hour = $fact->kind === 'time' && $is % 60 === 0 ? intdiv((int) $is, 60) : null;
        $isHour = static fn (int|float $value, int $minutes): bool => $value == intdiv($minutes, 60) % 12 || ($value == 12 && $minutes % 720 === 0);
        if ($fact->kind === 'number') {
            if (array_any($facts, static fn (Fact $said): bool => $said->kind === 'time' && is_int($said->value) && $said->value % 60 === 0 && $isHour($is, $said->value))) {
                return Problem::Fits;
            }

            // A bare number word that the reader passes over, because it is an ordinary word too.
            return self::hasNumberWord($is, $itself) ? Problem::Fits : null;
        }
        if ($hour === null) {
            return null;
        }
        $isSaid = array_any($facts, static fn (Fact $said): bool => $said->kind === 'number' && is_int($said->value) && $isHour($said->value, (int) $is));

        return $isSaid || self::hasNumberWord($hour % 12 === 0 ? 12 : $hour % 12, $itself) ? Problem::Fits : null;
    }

    /**
     * Whether a word of the quotes is this number when it stands alone.
     *
     * @param  non-empty-list<Quoted>  $itself
     */
    private static function hasNumberWord(int|float $value, array $itself): bool
    {
        return array_any($itself, static fn (array $one): bool => array_any(Text::tokens($one['quote'], $one['lang']), static fn (Token $token): bool => (Book::for($one['lang'])->words->value[$token->word] ?? null) == $value));
    }

    /**
     * "Ten thousand now, and the rest not before it stands": the "not" is none of the ten thousand. It says something more, and the
     * owner is asked what goes with it.
     *
     * @param  Quoted  $one
     * @param  list<Value>  $values  the amount of the line, or those to choose from
     */
    private static function isNotElsewhere(array $one, array $values): bool
    {
        $at = array_filter($one['facts'], static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true) && array_any($values, static fn (array $value): bool => isset($value['money'], $value['unit']) && self::isMoney($fact, $value['money'], $value['unit'])));

        return $at !== [] && count($one['around']) === 1 && ! array_any($at, static fn (Fact $fact): bool => self::isNot(Said::around($one['line'], $fact->start, $fact->end), $one['lang']));
    }

    /**
     * "The printer is 1,200. Sorry, not 1,200, I was wrong": whoever named the price takes it back, in the same line or later.
     *
     * @param  Quoted  $one  what says it
     * @param  list<Fact>  $hits  the price in it, or the part
     * @param  Closure(Fact): bool  $isIt  whether a number is that one
     * @param  array<string, array{side: string|null, lang: string, text: string, red?: bool}>  $lines
     */
    private static function isTakenBack(array $one, array $hits, Closure $isIt, array $lines): bool
    {
        $at = array_search($one['ref'], array_map(strval(...), array_keys($lines)), true);
        foreach ($hits === [] || $at === false ? [] : array_slice($lines, $at, null, true) as $ref => $line) {
            if ($line['side'] !== $one['side']) {
                continue;
            }
            $isOwn = (string) $ref === $one['ref'];
            $text = $isOwn ? $one['line'] : Said::squeezed($line['text']);
            $here = new Line(ref: '', text: $text, language: $isOwn ? $one['lang'] : Said::language($line['text'], $line['lang']));
            $facts = KeyFacts::read($text, $here->lang());
            foreach ($facts as $fact) {
                if ((! $isOwn || $fact->start >= $hits[0]->start) && $isIt($fact)
                    && (array_any($facts, static fn (Fact $not): bool => self::takesAway($not, $fact, $text, $here->lang())) || Change::isGone($here, $fact))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The "not" that takes this number away stands right beside it: "not 1,200" and مو 1200, but 1200 نہیں behind it in Urdu, where
     * بغیر 340 is "340 without that". A comma between them ends it: "I do not agree, 1,000".
     */
    private static function takesAway(Fact $not, Fact $number, string $text, string $lang): bool
    {
        [$from, $to] = str_starts_with($lang, 'ur') ? [$number->end, $not->start] : [$not->end, $number->start];

        return $not->kind === 'not' && $to >= $from && trim(mb_substr($text, $from, $to - $from, 'UTF-8')) === '';
    }

    /**
     * The words turn something round. The "not" of "not 1,200 but 1,000" only takes the old price away, and "I do not agree" in
     * front of "1,000 riyals" only answers: they say nothing about the thing.
     */
    private static function isNot(string $text, string $lang): bool
    {
        $answers = array_filter(Sentences::parts($text), static fn (array $part): bool => KeyFacts::answer(mb_substr($text, $part[0], $part[1] - $part[0], 'UTF-8'), $lang) === 'no');
        $line = new Line(ref: '', text: $text, language: $lang);
        $facts = KeyFacts::read($text, $lang);
        $old = array_filter($facts, static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true) && Change::isGone($line, $fact));

        // What only answers has something behind it; "that is not in it" alone says it.
        $length = mb_strlen(rtrim($text, ' .!۔'), 'UTF-8');
        $isOnlyAnswer = static fn (Fact $fact): bool => array_any($answers, static fn (array $part): bool => $fact->start >= $part[0] && $fact->end <= $part[1] && $part[1] < $length);

        return array_any($facts, static fn (Fact $fact): bool => Said::turns($fact, $text) && ! $isOnlyAnswer($fact) && ! array_any($old, static fn (Fact $number): bool => self::takesAway($fact, $number, $text, $lang)));
    }

    /**
     * Whether one side stands behind the point: it said it, it says the same value again, or it says a clear yes. "Yes, but only
     * if …" is neither, also when only its "yes" was copied; the whole line is asked. Where the gate of the reading found a yes to
     * exactly this, a "no" to something else in front of it is none: "No sugar for me. Nine hundred, yes, agreed."
     *
     * @param  Quoted  $one
     * @param  Value  $value
     */
    private static function says(array $one, array $value, bool $isFirst): bool
    {
        if (! self::isOpen($one, $isFirst)) {
            return false;
        }

        return ($one['answer'] === 'yes' && $one['counts']) || match (true) {
            isset($value['money'], $value['unit']) => array_any($one['facts'], static fn (Fact $fact): bool => ($fact->kind === 'amount' || ($isFirst && $fact->kind === 'number')) && self::isMoney($fact, $value['money'], $value['unit'])),
            isset($value['date']) => $isFirst || in_array($value['date'], $one['days'], true),
            default => $isFirst,
        };
    }

    /**
     * Whether nothing in the line takes back what the quote says.
     *
     * @param  Quoted  $one
     */
    private static function isOpen(array $one, bool $isFirst = false): bool
    {
        return ! in_array(KeyFacts::answer($one['accepted'] ? $one['behind'] : $one['line'], $one['lang']), $isFirst ? ['not yet'] : ['no', 'not yet'], true);
    }

    public static function isMoney(Fact $fact, int $coins, string $unit): bool
    {
        $is = is_int($fact->value) || is_float($fact->value) ? round($fact->value * 10 ** PageMoney::places($unit)) : null;

        return $is !== null && $is === (float) $coins && ($fact->unit === null || $fact->unit === $unit || Lists::all()->sameMoney($fact->unit, $unit));
    }

    private static function isTime(Fact $fact, string $time): bool
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $time));
        $is = $hour * 60 + $minute;

        return in_array($fact->kind, ['time', 'number'], true) && array_any([[$fact->kind, $fact->value], ...$fact->also], static fn (array $one): bool => $one[0] === 'time' && is_numeric($one[1]) && ((int) $one[1] === $is || (int) $one[1] % 720 === $is % 720));
    }

    /**
     * "12.500": twelve and a half, or twelve thousand five hundred.
     *
     * @param  Quoted  $one
     */
    private static function isThousandOrPart(array $one): bool
    {
        return preg_match('/(?<![\d.,])\p{Nd}{1,3}[.٫]\p{Nd}{3}(?!\p{Nd})/u', $one['quote']) === 1;
    }
}
