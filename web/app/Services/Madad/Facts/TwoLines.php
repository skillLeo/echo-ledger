<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * An engine begins a new line where a person breathes: "The delivery is not" – "free, sorry", "everything but the" – "delivery is free",
 * "ڈلیوری مفت" – "تو نہیں ہے". What the same speaker says right before some words and right behind them can turn what they say, in
 * another line or in another sentence of the same one.
 */
final class TwoLines
{
    /** What stands beside a "not" without saying anything of its own. */
    private const SMALL = ['links', 'filler', 'is_words', 'behind', 'with_yes', 'take_back', 'for_the_moment', 'though'];

    /** What may stand between a "not" and the thing it is for: "not, well, the delivery". */
    private const BESIDE = ['links', 'filler', 'is_words', 'before_thing', 'with_yes', 'though'];

    /** What leaves a thing out, besides a "not". */
    private const LEAVES = ['un_words', 'un_sure', 'except', 'leaves_out'];

    /** More words beside a thing say more than that it is left out. */
    private const LONGEST = 12;

    /** So few words behind a "not" are a verb that still waits for its thing: "we don't offer", "ما نقدر نعطيك". */
    private const VERB_ONLY = 2;

    /**
     * The next words are nothing but a "not": "نہیں ہے", "it is not", "تھوڑی ہے" ("it is hardly").
     *
     * @param  list<string>  $again  lists whose words only say again what the "not" is for: "sorry, not free"
     */
    public static function isRest(Line $next, array $again = []): bool
    {
        [$lang, $end] = [$next->lang(), mb_strlen($next->text, 'UTF-8')];
        // "You don't pay for it" says again that it is free.
        if (Nearby::words($next, 0, $end) > self::LONGEST || Words::has('pays', $next->text, $lang)) {
            return false;
        }
        $ends = [...self::nots($next, 0, $end), ...Words::spans('un_behind', $next->text, $lang)];
        // "میں نہیں ہے": "it is not in", in the price.
        $in = $lang === 'ur' ? Words::places(['میں', 'mein'], $next->text, $lang) : [];

        return $ends !== [] && Nearby::isOnly([...self::SMALL, ...$again], $next->text, $lang, [...$ends, ...$in]);
    }

    /**
     * Where a line leaves the topic out: "Everything is free. Not the delivery.", "The delivery, no. The rest is free", "سب مفت ہے۔ مگر
     * ڈلیوری نہیں". "No delivery fee" is about the fee. Found out once: a line can name the topic hundreds of times.
     *
     * @param  list<string>  $topicWords
     * @return list<array{from: int, to: int, isAfterOnly: bool, isInSentence: bool}> isAfterOnly: only behind the words it is said of, as
     *                                                                                in "free, but the delivery"; isInSentence: only in the same sentence
     */
    public static function leftOut(Line $line, array $topicWords): array
    {
        return $line->once('left out '.json_encode($topicWords, JSON_THROW_ON_ERROR), static function () use ($line, $topicWords): array {
            $named = Thing::places($topicWords, $line);
            $lang = $line->lang();
            $spans = static fn (string $list): array => Words::spans($list, $line->text, $lang);
            $but = $named === [] ? [] : $spans('but');
            $marks = $named === [] ? [] : [...self::nots($line, 0, mb_strlen($line->text, 'UTF-8')), ...array_merge(...array_map($spans, self::LEAVES))];

            return $marks === [] && $but === [] ? [] : [...self::alone($line, $named, $marks, $but), ...self::beside($line, $named, $but)];
        });
    }

    /**
     * Parts that say nothing else: "not the delivery", "the tax, though, is not".
     *
     * @param  list<array{0: int, 1: int}>  $named
     * @param  list<array{0: int, 1: int}>  $marks
     * @param  list<array{0: int, 1: int}>  $but
     * @return list<array{from: int, to: int, isAfterOnly: bool, isInSentence: bool}>
     */
    private static function alone(Line $line, array $named, array $marks, array $but): array
    {
        // "You don't pay for the delivery" leaves nothing out.
        $pays = Words::spans('pays', $line->text, $line->lang());
        $found = [];
        $begins = null;
        foreach (Sentences::parts($line->text) as [$from, $to]) {
            $isIn = static fn (array $place): bool => $place[0] >= $from && $place[1] <= $to;
            [$names, $nots, $buts] = array_map(static fn (array $places): array => array_values(array_filter($places, $isIn)), [$named, $marks, $but]);
            $places = array_map(static fn (array $place): array => [$place[0] - $from, $place[1] - $from], [...$names, ...$nots, ...$buts]);
            if (Nearby::words($line, $from, $to) > self::LONGEST || array_any($pays, $isIn) || ! Nearby::isOnly(self::BESIDE, mb_substr($line->text, $from, $to - $from, 'UTF-8'), $line->lang(), $places)) {
                $begins = null;

                continue;
            }
            // In "no, the delivery, it is free" the "no" is an answer: it counts beside the name or behind it.
            $begins = $names === [] ? $begins : $from;
            if ($begins !== null && ($nots !== [] || ($names !== [] && $buts !== []))) {
                $found[] = ['from' => $begins, 'to' => $to, 'isAfterOnly' => $nots === [], 'isInSentence' => false];
            }
        }

        return $found;
    }

    /**
     * Right beside the name, and more is said there: "not the delivery and not the tax", "without the tax everything is free".
     *
     * @param  list<array{0: int, 1: int}>  $named
     * @param  list<array{0: int, 1: int}>  $but
     * @return list<array{from: int, to: int, isAfterOnly: bool, isInSentence: bool}>
     */
    private static function beside(Line $line, array $named, array $but): array
    {
        $lang = $line->lang();
        $isUrdu = in_array($lang, ['ur', 'ur-Latn'], true);
        [$fees, $unsure, $without] = array_map(static fn (string $list): array => Words::spans($list, $line->text, $lang), ['fee', 'un_sure', 'leaves_out']);
        $isBetween = static fn (int $from, int $to): bool => $from <= $to && Nearby::words($line, $from, $to) <= 3 && Nearby::isOnly(['before_thing'], mb_substr($line->text, $from, $to - $from, 'UTF-8'), $lang);
        $found = [];
        foreach ($named as [$from, $to]) {
            $part = (new Span($line, $from, $to))->clause();
            $after = Nearby::wordAfter($part, $to);
            $nots = Nearby::nots($part);
            $isOfFee = $after !== null && Nearby::isInside($after[0], $after[1], $fees);
            $isInFront = static fn (array $one): bool => $isBetween($one[1], $from);
            $isLeft = (! $isOfFee && array_any([...$nots, ...$unsure, ...($isUrdu ? [] : $without)], $isInFront))
                || array_any($nots, static fn (array $not): bool => $isBetween($to, $not[0]) && Nearby::wordAfter($part, $not[1]) === null)
                || ($isUrdu && array_any($without, static fn (array $one): bool => $isBetween($to, $one[0])));
            // A "but" only leaves it out where nothing more is said of it.
            if ($isLeft || ($after === null && array_any($but, $isInFront))) {
                $found[] = ['from' => $from, 'to' => $to, 'isAfterOnly' => ! $isLeft, 'isInSentence' => true];
            }
        }

        return $found;
    }

    /** The line breaks off in the middle: "I don't think the", "The delivery is". */
    public static function isOpen(Line $line): bool
    {
        [$text, $lang] = [rtrim($line->text), $line->lang()];
        $end = mb_strlen($text, 'UTF-8');

        return preg_match('/\p{Po}$/u', $text) !== 1
            && array_any(['before_thing', 'goes_on', 'is_words'], static fn (string $list): bool => array_any(Words::spans($list, $text, $lang), static fn (array $one): bool => $one[1] === $end));
    }

    /** The line ends as a sentence does. */
    public static function isEnded(Line $line): bool
    {
        return preg_match('/[.!?؟۔]["”»)]*\s*$/u', $line->text) === 1;
    }

    /**
     * "We don't offer" – "free delivery", "I don't believe" – "the delivery is free", «ما في» – «توصيل مجاني»: what stands before ends with a sentence
     * that has a "not" and says nothing itself of what is free. Such a "not" can be for the gift, and nobody can tell. It is not where it has done
     * its work: "no" and "it is not" are answers, Urdu ends its sentence with it ("warranty nahi hai"), and behind a full stop a longer sentence
     * is over.
     */
    public static function isLeftHanging(Line $before, Span $quote): bool
    {
        $lang = $before->lang();
        $end = mb_strlen(preg_replace('/[\s.!?؟۔…"”»)]+$/u', '', $before->text) ?? '', 'UTF-8');
        if ($end === 0) {
            return false;
        }
        $last = (new Span($before, $end - 1, $end))->sentence(PHP_INT_MAX);
        $polite = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $before->text, $lang), ['thanks', 'trusts', 'friends']));
        $isOnlyNo = static fn (Span $part): bool => Nearby::isOnly(['filler', 'with_yes', 'thanks'], $part->text(), $lang, Answers::no($part->text(), $lang));
        $isOnlyAnswer = $isOnlyNo($last);
        // "No, twelve nine": the "no" is an answer. "We hardly ever do", «مستحيل نعطيك» say no, "it is almost done" does not.
        $isNot = static fn (array $not): bool => $last->holds(...$not) && ! Nearby::isInside($not[0], $not[1], $polite) && ($isOnlyAnswer || ! $isOnlyNo((new Span($before, ...$not))->clause()));
        $hardly = Words::has('is_words', $last->text(), $lang) || preg_match('/\p{L}[\'’](?:s|re|m)(?!\p{L})/u', $last->text()) === 1 ? [] : Words::spans('un_sure', $before->text, $lang);
        $nots = array_values(array_filter([...self::nots($before, $last->from, $last->to), ...$hardly], $isNot));
        $isUrdu = in_array($lang, ['ur', 'ur-Latn'], true);
        // "We don't do", "we don't include" still wait for their thing; "they are not included", "the fitting is not free" are whole.
        $isSomebody = Words::has('persons', $last->text(), $lang);
        $isWaiting = static fn (): bool => $isSomebody && ! GiftBack::isClear($last) && array_any(ScopeGate::denied($before), static fn (array $one): bool => $last->holds($one[0], $one[1]) && $one[1] >= $end);
        if ($nots === [] || (ScopeGate::sayings($last) !== [] && ! $isWaiting())) {
            return false;
        }
        $isPart = self::isOnlyPart($quote);
        // "No." – "The delivery is free."; but "no" – "free delivery" can be one.
        if ($isOnlyAnswer) {
            return $isUrdu ? $isSomebody : $isPart && ! self::isEnded($before);
        }
        if ($isPart) {
            return true;
        }
        $from = max(array_column($nots, 1));
        $behind = mb_substr($before->text, $from, $last->to - $from, 'UTF-8');
        // "Price kam nahi hogi", "price kam nahi", "it is not", "we don't"; but "ye sach nahi", "there is no".
        $isAtEnd = $from >= $end;
        $isDone = match (true) {
            $isUrdu && $isAtEnd => ! Words::has('this_one', (new Span($before, $from - 1, $from))->clause()->text(), $lang),
            $isUrdu => Nearby::isOnly(['is_words', 'links', 'closes'], $behind, $lang),
            default => $isAtEnd && ! array_any($nots, static fn (array $not): bool => $not[1] === $from && mb_strtolower(mb_substr($before->text, $not[0], $not[1] - $not[0], 'UTF-8'), 'UTF-8') === 'no'),
        };
        if ($isDone && ! array_any(['maybe', 'hesitates'], static fn (string $list): bool => Words::has($list, $last->text(), $lang))) {
            return false;
        }

        return ! self::isEnded($before) || Nearby::words($before, $from, $last->to) <= self::VERB_ONLY;
    }

    /** "Free delivery", «توصيل مجاني»: the gift has no "is" and nobody who gives it, so it can be the end of another sentence. */
    private static function isOnlyPart(Span $quote): bool
    {
        [$sentence, $lang] = [$quote->sentence(PHP_INT_MAX), $quote->line->lang()];
        $text = $sentence->text();
        if ($lang === 'ar') {
            return Nearby::words($quote->line, $sentence->from, $sentence->to) <= 3
                && ! array_any(Text::tokens($text, $lang), static fn (Token $token): bool => PlainWords::hasArticle($token->word));
        }

        return preg_match('/\p{L}[\'’](?:s|re|ll)(?!\p{L})/u', $text) !== 1
            && ! array_any(['is_words', 'persons', 'closes', 'will_words'], static fn (string $list): bool => Words::has($list, $text, $lang));
    }

    /**
     * The line before breaks off behind a "not" or an "other than", and read as one the two no longer say it. "No" – "the delivery is free"
     * is an answer, and Urdu ends a sentence with its "not".
     *
     * @param  list<string>  $topicWords
     */
    public static function isBegunOtherwise(Line $before, Span $quote, array $topicWords): bool
    {
        [$lang, $parts] = [$before->lang(), Sentences::parts($before->text)];
        $last = end($parts);
        if ($last === false) {
            return false;
        }
        [$from, $to] = $last;
        $part = mb_substr($before->text, $from, $to - $from, 'UTF-8');
        // "No no." – "the delivery is free".
        if (Nearby::isOnly(['filler', 'with_yes', 'thanks'], $part, $lang, Answers::no($part, $lang))) {
            return false;
        }
        $isIn = static fn (array $one): bool => $one[0] >= $from && $one[1] <= $to;
        $behind = static fn (array $one): string => mb_substr($before->text, $one[1], max(0, $to - $one[1]), 'UTF-8');
        $isLast = static fn (array $one): bool => $isIn($one) && Nearby::isOnly(['links', 'filler', 'before_thing'], $behind($one), $lang);
        $others = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $before->text, $lang), self::LEAVES));
        $nots = self::nots($before, $from, $to);
        $not = array_find($nots, static fn (array $one): bool => $isLast($one) && ! UnWords::isUrdu($before, $one));
        // "I don't think the" – "delivery is free", "ما أقول" – "التوصيل مجاني". The "is" of "it is not" ends a sentence.
        $isOne = array_any($others, $isLast) || (self::isOpen($before) && ! Words::has('is_words', self::lastWord($before), $lang) && array_any([...$nots, ...$others], $isIn));
        if (! $isOne && ($not === null || (trim($behind($not)) === '' && UnWords::isAnswer($not, new Span($before, $from, $to))))) {
            return false;
        }
        // "It is not" – "the delivery is free" stay two sentences, "not the" – "delivery is free" are one.
        $isOne = $isOne || $lang === 'ar' || trim($behind($not)) !== '';
        $front = $part.($isOne ? ' ' : '. ');
        $line = $quote->line;
        $both = new Line(ref: '', text: $front.$line->text, side: $line->side, speaker: $line->speaker, language: $line->language);
        [$both->sells, $both->answers] = [$line->sells, $before->answers];
        $at = mb_strlen($front, 'UTF-8');
        $said = ScopeGate::find(new Span($both, $quote->from + $at, $quote->to + $at), $topicWords, answered: true);

        return ! $said instanceof Value || $said->value !== 'included';
    }

    private static function lastWord(Line $line): string
    {
        $word = Nearby::wordBefore(new Span($line, 0, mb_strlen($line->text, 'UTF-8')), mb_strlen($line->text, 'UTF-8'));

        return $word === null ? '' : mb_substr($line->text, $word[0], $word[1] - $word[0], 'UTF-8');
    }

    /** @return list<array{0: int, 1: int}> */
    private static function nots(Line $line, int $from, int $to): array
    {
        $nots = [];
        foreach (Sentences::parts($line->text) as [$start, $end]) {
            if ($start < $to && $end > $from) {
                array_push($nots, ...Nearby::nots(new Span($line, $start, $end)));
            }
        }

        return $nots;
    }
}
