<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/** The words of an answer: where a yes stands, what seals a deal, and what takes a yes back. */
final class Answers
{
    /** So many small words may stand between "send" and "the contract". */
    private const BETWEEN = 3;

    /** "Cut it down please" has so many words at the most. */
    private const ORDER = 5;

    private const TEXTS_KEPT = 500;

    /** @var array<string, list<array{0: string, 1: int, 2: int}>> the answers of the shared book in the last texts, and where they stand */
    private static array $answers = [];

    /**
     * Where a yes stands: the shared answer book and our own lists. "No problem" and "ما في مشكلة" are one, whatever
     * words they hold.
     *
     * @return list<array{0: int, 1: int}> in characters
     */
    public static function yes(string $text, string $lang): array
    {
        return [...Words::spans('yes_strong', $text, $lang), ...Words::spans('yes_weak', $text, $lang), ...self::inBook('yes', $text, $lang)];
    }

    /**
     * What somebody says who has agreed: "when do we start?", or that the papers are to be sent: "invoice بھیج دیں", "ابعتلي
     * العقد", "please prepare the agreement". The two words may stand a little apart, in the order of any language.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function seals(string $text, string $lang): array
    {
        $spans = Words::spans('seals', $text, $lang);
        $sends = Words::spans('sends', $text, $lang);
        $line = new Line(ref: '', text: $text, language: $lang);
        foreach ($sends === [] ? [] : Words::spans('papers', $text, $lang) as [$from, $to]) {
            $part = (new Span($line, $from, $to))->clause();
            foreach ($sends as [$start, $end]) {
                $between = $start >= $to ? [$to, $start] : [$end, $from];
                if ($part->holds($start, $end) && Nearby::words($line, ...$between) <= self::BETWEEN && Nearby::isOnly(['links', 'filler', 'with_yes', 'before_thing', 'in_front'], mb_substr($text, $between[0], $between[1] - $between[0], 'UTF-8'), $lang)) {
                    $spans[] = [min($from, $start), max($to, $end)];
                }
            }
        }

        return $spans;
    }

    /** "Do you take a cheque or a transfer?", "when do we sign?": the next step of the same deal. */
    public static function asksHow(string $question, string $lang): bool
    {
        return Words::has('pay_ways', $question, $lang) || Words::has('asks_next', $question, $lang);
    }

    /** @return list<array{0: int, 1: int}> */
    public static function no(string $text, string $lang): array
    {
        return self::inBook('no', $text, $lang);
    }

    /** @return list<array{0: int, 1: int}> */
    private static function inBook(string $wanted, string $text, string $lang): array
    {
        $key = "{$lang} {$text}";
        if (! isset(self::$answers[$key])) {
            $tokens = Text::tokens($text, $lang);
            $book = Book::for($lang);
            $answers = [];
            for ($i = 0, $count = count($tokens); $i < $count; $i += $length) {
                [$answer, $length] = $book->at('answer', $tokens, $i) ?? [null, 1];
                if ($answer !== null) {
                    $answers[] = [$answer, $tokens[$i]->start, $tokens[$i + $length - 1]->end];
                }
            }
            self::$answers = count(self::$answers) < self::TEXTS_KEPT ? self::$answers : [];
            self::$answers[$key] = $answers;
        }

        return array_values(array_map(static fn (array $one): array => [$one[1], $one[2]], array_filter(self::$answers[$key], static fn (array $one): bool => $one[0] === $wanted)));
    }

    /** The next thing they say is about the papers or the start. */
    public static function startsWithSeal(string $text, string $lang): bool
    {
        $first = Text::tokens($text, $lang)[0] ?? null;

        return $first !== null && in_array($first->start, array_column(self::seals($text, $lang), 0), true);
    }

    /**
     * They have the offered thing done: "take it away", "do it", or with a word of the offer itself: "we can cut the tree" –
     * "okay, cut it".
     */
    public static function ordersIt(string $text, string $lang, Offer $offer): bool
    {
        if (self::startsWithSeal($text, $lang)) {
            return true;
        }
        $line = new Line(ref: '', text: $text, language: $lang);
        $words = Text::tokens($text, $lang);
        $verb = $words[0]->word ?? '';
        // "Five thousand" is a number and no order, and "خمسة" ends like an "it" only once ة has become ه.
        $isNone = $verb === '' || count($words) > self::ORDER || str_ends_with($words[0]->text, 'ة') || $offer->read($text, $lang)->facts() !== [];
        if ($isNone || Nearby::nots(new Span($line, 0, mb_strlen($text, 'UTF-8'))) !== []) {
            return false;
        }
        $said = array_map(static fn (Token $token): string => $token->word, Offer::names($offer->quote->line->text, $offer->quote->line->lang()));
        if ($lang === 'ar') {
            // "نقصها" – "قصوها": the same verb, once with "we" and once with "you", and an "it" behind it.
            $stem = static fn (string $word, string $with): ?string => preg_match("/^{$with}(\\p{L}{2,}?)(?:و|ي)?(?:ه|ها|هم)$/u", $word, $m) === 1 ? $m[1] : null;
            $order = $stem($verb, '');

            return $order !== null && array_any($said, static fn (string $word): bool => $stem($word, '[نبه]?[نأا]?') === $order || $stem($word, '') === $order);
        }

        return isset($words[1]) && Nearby::isInside($words[1]->start, $words[1]->end, Words::spans('order_tail', $text, $lang)) && in_array($verb, $said, true);
    }

    /**
     * A "not" anywhere in [$text]: "okay, I don't want to cancel it". Only "no problem" and the like hold one and are a yes,
     * and "not included" when just that was offered. Who says the offer again says its own "not" again: "of course not on
     * weekends".
     */
    public static function isDenied(string $text, string $lang, Offer $offer, bool $isNamed = false): bool
    {
        $line = new Line(ref: '', text: $text, language: $lang);
        if ($isNamed && Nearby::nots($offer->quote) !== []) {
            return false;
        }
        // That the spare parts are not included changes nothing about the day or the two payments.
        $isFree = $offer->value?->value === 'not_included' || ! in_array($offer->kind, ['price', 'scope', 'condition', ''], true);
        $free = $isFree ? Words::spans('not_included', $text, $lang) : [];
        $without = self::withouts($text, $lang, $offer);

        return array_any(Sentences::parts($text), static fn (array $part): bool => Nearby::nots(new Span($line, $part[0], $part[1]), $free) !== [] && ! in_array($part, $without, true));
    }

    /**
     * "Nothing goes out without your word" says yes to "I must see it first": the parts of the sentence that hold a "not" and a
     * "without", and a word of the condition or whose word it is.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function withouts(string $text, string $lang, Offer $offer): array
    {
        if ($offer->kind !== 'condition') {
            return [];
        }

        return array_values(array_filter(Sentences::parts($text), static function (array $part) use ($text, $lang, $offer): bool {
            $said = mb_substr($text, $part[0], $part[1] - $part[0], 'UTF-8');

            return Words::has('without', $said, $lang) && ! Words::has('but', $said, $lang) && ($offer->touched($said, $lang) !== [] || Words::has('yours', $said, $lang));
        }));
    }

    /**
     * Something in [$text] takes a yes back or asks for more: a word of these lists, or another value. Behind a firm yes a
     * "no" counts only where a part begins ("the rest that day, instalments no"), and a day or a number only when nothing
     * else is said with it ("the girls work on Friday").
     *
     * @param  list<string>  $lists
     */
    public static function isSpoiled(string $text, string $lang, Offer $offer, array $lists, bool $isFirm = false): bool
    {
        if (trim($text) === '') {
            return false;
        }
        $line = $offer->read($text, $lang);
        $free = array_merge(self::yes($text, $lang), self::seals($text, $lang), ...array_map(static fn (string $list): array => Words::spans($list, $text, $lang), ['then_next', 'with_yes']));
        array_push($free, ...self::withouts($text, $lang, $offer));
        // "I send you the pictures tomorrow." – "Fine. Send them to my brother too."
        if ($offer->kind === 'promise' && Words::has('i_send', $offer->quote->text(), $offer->quote->line->lang())) {
            array_push($free, ...Words::spans('send_me', $text, $lang));
        }
        // "Keep more of the blue ones." – "Okay, more blue.": a word of the offer itself changes nothing, as long as nothing else is named.
        $own = array_map(static fn (Token $token): string => $token->word, Text::tokens($offer->quote->text(), $offer->quote->line->lang()));
        $again = array_map(static fn (Token $token): array => [$token->start, $token->end], array_filter(Text::tokens($text, $lang), static fn (Token $token): bool => in_array($token->word, $own, true)));
        $again = array_all(Offer::names($text, $lang), static fn (Token $token): bool => in_array($token->word, $own, true) || Nearby::isInside($token->start, $token->end, $free)) ? $again : [];
        $starts = $isFirm ? array_map(static fn (array $part): int => Nearby::firstWord(new Span($line, $part[0], $part[1])), Sentences::parts($text)) : [];
        foreach ($lists as $list) {
            if (array_any(Nearby::free($list, $line), static fn (array $span): bool => ! Nearby::isInside($span[0], $span[1], $free) && ! ($list === 'change' && ! $offer->isMoney() && Nearby::isInside($span[0], $span[1], $again)) && (! $isFirm || $list !== 'take_back' || in_array($span[0], $starts, true)))) {
                return true;
            }
        }
        array_push($free, ...$offer->said($text, $lang));
        $rivals = array_filter($line->facts(), static fn (Fact $fact): bool => ! Nearby::isInside($fact->start, $fact->end, $free) && $offer->isRival($line, $fact) && ! $offer->wasSaidWith($line, $fact));
        if ($rivals === [] || ! $isFirm || $offer->isMoney()) {
            return $rivals !== [];
        }
        $known = [...$free, ...$offer->again($text, $lang), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts())];

        return ! self::isJoined($line, $rivals, $offer) && Nearby::isOnly(['filler', 'with_yes', 'links', 'tags', 'asks', 'asks_first', 'but', 'change'], $text, $lang, $known);
    }

    /**
     * "Thursday the 13th and Friday, fine": the other day comes on top of the one that was offered.
     *
     * @param  array<int, Fact>  $rivals
     */
    private static function isJoined(Line $line, array $rivals, Offer $offer): bool
    {
        $said = array_column($offer->said($line->text, $line->lang()), 1);

        return $said !== [] && array_all($rivals, static fn (Fact $fact): bool => array_any($said, static fn (int $end): bool => $fact->start >= $end && Nearby::words($line, $end, $fact->start) <= 1
            && Words::startsWithAnd(mb_substr($line->text, $end, null, 'UTF-8'), $line->lang())));
    }

    /**
     * Who the yes is said to: one word behind "يا" or "mr", or in front of "bhai".
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function names(string $text, string $lang): array
    {
        $line = new Span(new Line(ref: '', text: $text, language: $lang), 0, mb_strlen($text, 'UTF-8'));
        $names = [];
        foreach (Words::spans('calls', $text, $lang) as [$from, $to]) {
            $name = Nearby::wordAfter($line, $to);
            array_push($names, [$from, $to], ...($name === null ? [] : [$name]));
        }
        foreach (Words::spans('called', $text, $lang) as [$from, $to]) {
            $name = Nearby::wordBefore($line, $from);
            array_push($names, [$from, $to], ...($name === null ? [] : [$name]));
        }

        return $names;
    }
}
