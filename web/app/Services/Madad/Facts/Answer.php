<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * What one line answers to an offer. There are two kinds of yes. A strong one closes a deal by itself ("agreed", "منظور ہے"):
 * behind it people already talk about the next thing. A weak one ("okay", "تمام") is said all day long to show that one
 * listens, so alone it counts only when its sentence holds nothing that we do not know. Whoever says the value again with it
 * has told what it is for, and then it is as good as a strong one.
 */
final class Answer
{
    /** Nobody says more often in a row that they look: "One moment. Let me check. Yes." */
    private const LOOKS = 3;

    /** Words that take a yes back, or keep it open. */
    private const SPOILS = ['rejected', 'condition', 'hesitates', 'take_back', 'but', 'maybe', 'change', 'limit_in_clause'];

    /** Those that do it in front of the yes too: "inshallah, okay", "let me see, okay". "But" in front of it does not. */
    private const SPOILS_BEFORE = ['rejected', 'condition', 'hesitates', 'maybe'];

    /** Words that may stand around a yes without changing it. */
    private const SMALL = ['filler', 'with_yes', 'yes_strong', 'yes_weak'];

    private const DAYS = ['day', 'date', 'weekday'];

    /** The whole of it, without its day. */
    private const PAYS_IT = '/^(?:(?:and )?(?:i|we)(?:\'ll|’ll| will)? (?:pay|transfer|send)(?: it| you| the money)*(?: on)?|و?[أن](?:دفع|حول)(?:ها|ه)?(?: لك| لكم)?|(?:میں |ہم )?(?:دے|بھیج|ادا کر) (?:دوں گا|دوں گی|دیں گے|دیتا ہوں|دیتی ہوں|دیتے ہیں)|(?:main |hum )?(?:de|bhej|ada kar) (?:doon ga|doon gi|dunga|dungi|denge|deta hoon|deti hoon|dete hain))$/ui';

    /** What a yes can say again. */
    private const VALUES = ['amount', 'number', 'percent', 'duration', 'time', 'day', 'date', 'weekday'];

    /** A higher number is no day of a month. */
    private const LAST_DAY = 31;

    /** A question with one of these is about the deal: "okay, with tax?". */
    private const ASKS_ABOUT_IT = ['tax', 'fee', 'included', 'not_included', 'tags', 'yes_strong', 'yes_weak'];

    /** @var list<array{0: int, 1: int}>|null */
    private ?array $sentences = null;

    /** @param  array{0: int, 1: int}|null  $quote  where the yes stands that was pointed at; null: anywhere */
    public function __construct(public readonly string $text, public readonly string $lang, public readonly Offer $offer, private readonly ?array $quote = null) {}

    /** It says the value again, or a word of the thing where there is none, in the sentence of the yes or right beside it. */
    public function isNamed(): bool
    {
        return array_any($this->places(), fn (array $yes): bool => $this->isNamedAt($yes[0], $yes[1]));
    }

    /**
     * "Done, ninety" is for the ninety riyals and says nothing about "and I carry it up myself": each yes says another value that the side
     * of the offer named, or another word of the line of the offer, and none of this one.
     *
     * @param  list<Line>  $said  what that side said until the yes, the line of the offer first
     */
    public function isForAnother(array $said): bool
    {
        $isNamed = array_any($this->places(), fn (array $yes): bool => $this->isNamedAt($yes[0], $yes[1], isByThings: $this->offer->value?->fact === null));
        $places = $isNamed ? [] : $this->places();

        return $places !== [] && array_all($places, function (array $yes) use ($said): bool {
            [$from, $to] = Sentences::around($this->text, $yes[0], $yes[1], clauses: false);
            // "Okay then, and the licence too, ninety": an "and" goes on to one more thing.
            $and = array_find(Sentences::parts($this->text), fn (array $part): bool => $part[0] >= $yes[1] && $part[1] <= $to && Words::startsWithAnd($this->cut($part[0], $part[1]), $this->lang));
            $own = $this->cut($from, $and[0] ?? $to);
            if (Words::has('too', $own, $this->lang) || Words::places($this->offer->topicWords, $own, $this->lang) !== []) {
                return false;
            }
            $touched = $this->offer->touched($own, $this->lang);
            if (array_any($touched, fn (array $span): bool => $this->isThing($from + $span[0], $from + $span[1]))) {
                return false;
            }
            $quote = $this->offer->quote;
            $isOutside = static fn (Line $line, int $start, int $end): bool => $line->ref !== $quote->line->ref || ! $quote->touches($start, $end);
            $values = array_filter($this->offer->read($own, $this->lang)->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::VALUES, true));
            if (array_any($values, static fn (Fact $value): bool => array_any($said, static fn (Line $line): bool => array_any($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::VALUES, true) && $isOutside($line, $fact->start, $fact->end) && KeyFacts::same($fact, $value))))) {
                return true;
            }
            if ($touched !== []) {
                return false;
            }
            $lang = $quote->line->lang();
            $isIn = fn (array $tokens, string $word): bool => array_any($tokens, fn (Token $token): bool => Words::isAlike($token->word, $word, $this->lang));
            $words = array_filter(Offer::names($own, $this->lang), static fn (Token $token): bool => $from + $token->end <= $yes[0] || $from + $token->start >= $yes[1]);
            $there = Offer::names($quote->line->text, $lang);
            $outside = array_filter($there, static fn (Token $token): bool => $isOutside($quote->line, $token->start, $token->end));
            $inside = array_filter($there, static fn (Token $token): bool => ! $isOutside($quote->line, $token->start, $token->end));

            return array_any($words, static fn (Token $word): bool => $isIn($outside, $word->word)) && ! array_any($words, static fn (Token $word): bool => $isIn($inside, $word->word));
        });
    }

    /** It closes a deal by itself. */
    public function isStrong(): bool
    {
        return array_any($this->places(), static fn (array $yes): bool => $yes[2]);
    }

    /** It closes the deal by itself, or it says what it is for. */
    public function isFirm(): bool
    {
        return $this->isStrong() || $this->isNamed();
    }

    /** How far the same line goes on to something else behind the yes. */
    public function turn(): int
    {
        $sentences = array_map(fn (array $yes): array => Sentences::around($this->text, $yes[0], $yes[1], clauses: false), $this->places());
        $behind = max([0, ...array_column($sentences, 1)]);
        // "Fine, cheque or online?": how it is paid is the next thing.
        $asksHow = array_any($this->places(), fn (array $yes, int $n): bool => $this->asksHow(new Span(new Line(ref: '', text: $this->text, language: $this->lang), $yes[1], max($yes[1], $sentences[$n][1]))));

        return max([$asksHow ? 1 : 0, ...array_map(fn (string $sentence): int => AfterYes::turn($sentence, $this->lang, $this->offer), $this->sentencesOf($this->cut($behind, null)))]);
    }

    /**
     * It says yes to this value and takes nothing of it back.
     *
     * @param  string  $rest  what the same person says in the same breath, in the next lines
     */
    public function isClearYes(string $rest, bool $mustBeStrong): bool
    {
        return array_any($this->places(), fn (array $yes): bool => ($yes[2] || ! $mustBeStrong) && $this->holds($yes[0], $yes[1], $yes[2], $rest));
    }

    private function holds(int $from, int $to, bool $isStrong, string $rest): bool
    {
        [$start, $end] = Sentences::around($this->text, $from, $to, clauses: false);
        $later = trim($this->cut($end, null).' '.$rest);
        $isNamed = $this->isNamedAt($from, $to);
        $isAmongOthers = ! $isNamed && $this->isAmongOthers($from, $to, $isStrong);
        [$start, $end] = $isAmongOthers ? Sentences::around($this->text, $from, $to, clauses: true) : [$start, $end];
        $own = $this->cut($start, $end);
        $isFirm = $isStrong || $isNamed;
        // "Let me check. Yes." to a price can still be about the checking.
        $before = $isNamed || ! $this->offer->isMoney() ? $this->withoutLooks($this->cut(0, $start)) : $this->cut(0, $start);
        $scope = match (true) {
            $isNamed => $this->withValue($from, $to),
            $isStrong => $own,
            default => trim($before.$this->cut($start, null)." {$rest}"),
        };
        $line = new Line(ref: '', text: $isFirm ? $own : $scope, language: $this->lang);
        $yes = $isNamed ? $this->cut(...Sentences::around($this->text, $from, $to, clauses: true)) : $scope;
        // "Not on a Friday." – "Sure, not Friday.": who says the "not" again agrees to it.
        $isSaidAgain = $isNamed && Nearby::nots($this->offer->quote) !== [];
        if (Nearby::free('never_yes', $line) !== [] || (! $isSaidAgain && in_array(KeyFacts::answer($yes, $this->lang), ['no', 'not yet'], true)) || Answers::isDenied($scope, $this->lang, $this->offer, $isNamed)) {
            return false;
        }
        if ($this->isAsked($start, $end, $to, $isNamed, $isFirm) || $this->isTakenBack($later, $isFirm || ! $this->offer->isMoney())
            || Answers::isSpoiled($this->cut($to, $end), $this->lang, $this->offer, self::SPOILS, $isFirm) || Answers::isSpoiled($this->cut($start, $from), $this->lang, $this->offer, self::SPOILS_BEFORE, $isFirm)) {
            return false;
        }
        if ($this->offer->kind === 'price' && $this->isOnlyAPart($this->cut($to, $end))) {
            return false;
        }
        // "I can pay seven thousand. Agreed.": the yes is for their own price then.
        if ($isNamed ? AfterYes::isCalledOff($before, $this->lang, $this->offer) : (Answers::isSpoiled($before, $this->lang, $this->offer, self::SPOILS_BEFORE) || Answers::isDenied($before, $this->lang, $this->offer))) {
            return false;
        }
        // "Yes, five thousand, you told me, and I told you no": a polite yes that says the price again needs, as a bare "okay"
        // does, that all the rest goes with it. "Okay, five thousand, we start tomorrow" does.
        if ($isNamed) {
            return $isStrong || ! $this->offer->isMoney() || ($this->isKnown($this->withoutNext($start, $end, $to), 'thanks', 'then_next', 'calls', 'days') && $this->isKnownLater($later));
        }

        if ($isAmongOthers) {
            return true;
        }
        // "Okay thank you" says goodbye. Behind a strong yes, and in a sentence of its own, thanks change nothing.
        if ($isStrong) {
            return ($this->isKnown($this->cut($start, $from), 'thanks') && $this->isWhole($to) && ! $this->isForOther($to, $end));
        }
        // Nobody hides behind a polite "okay" when it is about a day or a condition: there it is enough that it comes first.
        // "Yes, hosting too" asks for more than was offered.
        if (! $this->offer->isMoney() && $this->offer->value?->kind !== 'scope' && Text::tokens($before.$this->cut($start, $from), $this->lang) === []) {
            return $this->isWhole($to);
        }

        return $this->isKnown($own) && $this->isKnownLater($later);
    }

    /**
     * The sentence of the yes without what goes on from it: "three lakh. Fine, do you take a cheque or a transfer?" leaves nothing open,
     * and "half, yes okay, that will be some forty thousand" only counts what the half comes to.
     */
    private function withoutNext(int $start, int $end, int $yesEnd): string
    {
        $line = $this->offer->read($this->text, $this->lang);
        $isShare = $this->offer->value?->kind === 'percent';
        $isOrdered = false;
        $kept = array_filter(Sentences::parts($this->text), function (array $part) use ($start, $end, $yesEnd, $line, $isShare, &$isOrdered): bool {
            $text = $this->cut($part[0], $part[1]);
            if ($part[0] < $start || $part[1] > $end) {
                return false;
            }
            if ($part[0] < $yesEnd) {
                return true;
            }
            // "Five hundred, okay, take it away, I don't want to see it": who has it done has agreed, and talks on.
            if ($isOrdered && ! Words::has('pay_words', $text, $this->lang) && ! Words::has('pays', $text, $this->lang)) {
                return false;
            }
            // "Fifty percent, okay, the rest on delivery", "ninety, okay, I'll transfer it tomorrow".
            if (($this->offer->kind === 'payment' && Words::startsWith('the_rest', (string) preg_replace('/^\s*و(?=ال|باقي)/u', '', $text), $this->lang)) || $this->paysIt($part[0], $part[1])) {
                return false;
            }
            if (Answers::ordersIt($text, $this->lang, $this->offer)) {
                $isOrdered = true;

                return false;
            }
            $holds = array_any($line->facts(), static fn (Fact $fact): bool => $fact->start >= $part[0] && $fact->end <= $part[1] && in_array($fact->kind, ['amount', 'number', 'percent', 'not'], true));

            return ! ($this->asksHow(new Span($line, $part[0], $part[1])) && ! $holds) && ! ($isShare && $holds && Words::has('comes_to', $text, $this->lang));
        });

        return implode(' . ', array_map(fn (array $part): string => $this->cut($part[0], $part[1]), $kept));
    }

    /** "I'll pay it tomorrow", «أحولها اليوم», «کل دے دوں گا»: the whole part says that they pay, and at most on which day. */
    private function paysIt(int $from, int $to): bool
    {
        $text = $this->cut($from, $to);
        foreach (array_reverse($this->offer->read($text, $this->lang)->facts()) as $fact) {
            if (! in_array($fact->kind, self::DAYS, true)) {
                return false;
            }
            $text = mb_substr($text, 0, $fact->start, 'UTF-8').' '.mb_substr($text, $fact->end, null, 'UTF-8');
        }

        return preg_match(self::PAYS_IT, trim((string) preg_replace('/\s+/u', ' ', $text))) === 1;
    }

    /** "Do you take a cheque or a transfer?", "when do we sign?" */
    private function asksHow(Span $part): bool
    {
        $isAsked = preg_match('/[?؟]\s*$/u', $part->text()) === 1 || preg_match('/^\s*[?؟]/u', $this->cut($part->to, null)) === 1;

        return $isAsked && Answers::asksHow($part->text(), $this->lang);
    }

    /** "Okay then, do the sofa too": it says what it is for by its name, and nothing else. */
    public function isForTopic(): bool
    {
        return array_any($this->places(), function (array $yes): bool {
            $own = $this->cut(...Sentences::around($this->text, $yes[0], $yes[1], clauses: false));

            return (Words::places($this->offer->topicWords, $own, $this->lang) !== [] && $this->isKnown($own)) || $this->isAmongOthers($yes[0], $yes[1], $yes[2]);
        });
    }

    /**
     * "Okay then, hosting is done, and the setup too, nine thousand": the part with the yes names its thing, and an "and" goes on
     * to the next one. A sum that could be another price for this thing says no such thing.
     */
    private function isAmongOthers(int $from, int $to, bool $isStrong): bool
    {
        // "الاستضافة تم": said of a thing, "done" is as good as "agreed".
        if (! $isStrong && ! Words::has('is_done', $this->cut($from, $to), $this->lang)) {
            return false;
        }
        [$start, $end] = Sentences::around($this->text, $from, $to, clauses: true);
        $rest = $this->cut($end, Sentences::around($this->text, $from, $to, clauses: false)[1]);
        $part = $this->cut($start, $end);
        if (Words::places($this->offer->topicWords, $part, $this->lang) === [] || ! $this->isKnown($part, 'too') || ! Words::startsWithAnd($rest, $this->lang)) {
            return false;
        }
        $line = $this->offer->read($rest, $this->lang);

        return ! array_any($line->facts(), fn (Fact $fact): bool => $this->offer->isNearPrice($fact))
            && ! array_any(self::SPOILS, static fn (string $list): bool => Nearby::free($list, $line) !== []);
    }

    /** "Four thousand, okay, I will pay half": half of it is another price. "Half now, the rest later" only says when it is paid. */
    private function isOnlyAPart(string $behind): bool
    {
        $in = fn (string ...$lists): array => array_merge(...array_map(fn (string $list): array => Words::spans($list, $behind, $this->lang), array_values($lists)));
        $pays = $in('pays', 'pay_words', 'he_pays');

        return $in('fraction', 'halves') !== [] && ! array_any($in('share', 'part'), static fn (array $span): bool => ! Nearby::isInside($span[0], $span[1], $pays));
    }

    /**
     * What is said behind the sentence of the yes takes it back. Behind a firm one only until they go on to something else:
     * "agreed. First the small shop. The big one later".
     */
    private function isTakenBack(string $later, bool $isFirm): bool
    {
        if (! $isFirm) {
            return Answers::isSpoiled($later, $this->lang, $this->offer, self::SPOILS);
        }
        $isOver = false;
        $said = new self($later, $this->lang, $this->offer);
        foreach ($said->sentences() as [$from, $to]) {
            $sentence = $said->cut($from, $to);
            if ($said->isElsewhere($sentence, isAsked: preg_match('/[?؟]\s*$/u', $sentence) === 1)) {
                $isOver = true;

                continue;
            }
            // "Agreed. Cancel it.", "Agreed. I don't want the printer."
            if (AfterYes::isCalledOff($sentence, $this->lang, $this->offer) || (! $isOver && $this->offer->isMoney() && AfterYes::saysNo($sentence, $this->lang, $this->offer)) || (! $isOver && Answers::isSpoiled($sentence, $this->lang, $this->offer, self::SPOILS, isFirm: true))) {
                return true;
            }
            $isOver = $isOver || AfterYes::turn($sentence, $this->lang, $this->offer) > 0;
        }

        return false;
    }

    /**
     * Behind the yes to a day or a condition they turn to the next thing: "okay. What if a glass is broken?", or "but ninety, I have to
     * think about that", which is about the price. Whatever holds a word of the offer is about the offer.
     */
    private function isElsewhere(string $sentence, bool $isAsked): bool
    {
        if ($this->offer->isMoney() || $this->offer->again($sentence, $this->lang) !== [] || $this->offer->touched($sentence, $this->lang) !== [] || Words::has('rejected', $sentence, $this->lang)) {
            return false;
        }
        $line = $this->offer->read($sentence, $this->lang);
        if (Words::startsWith('but', $sentence, $this->lang)) {
            $isPrice = static fn (Fact $fact): bool => $fact->kind === 'amount' || ($fact->kind === 'number' && $fact->value > self::LAST_DAY && ! Offer::isCount($line, $fact->end));

            return ! Words::has('condition', $sentence, $this->lang) && array_any($line->facts(), fn (Fact $fact): bool => $isPrice($fact) && ! $this->offer->isRival($line, $fact));
        }

        // "What if a glass is broken?" is the next thing. "If we do it next month instead?" is this one.
        if (Words::has('condition', $sentence, $this->lang) && ! Words::has('goes_wrong', $sentence, $this->lang)) {
            return false;
        }

        return $isAsked && ! array_any(['but', 'hesitates', 'take_back'], fn (string $list): bool => Words::has($list, $sentence, $this->lang))
            && ! array_any($line->facts(), fn (Fact $fact): bool => $this->offer->isRival($line, $fact));
    }

    /**
     * The parts between commas that hold the yes and the value: in "five hundred, okay, take it away, I don't want to see it"
     * the "not" is for something else.
     */
    private function withValue(int $from, int $to): string
    {
        $places = [[$from, $to]];
        $at = $this->sentenceOf($from);
        foreach ([$at - 1, $at, $at + 1] as $n) {
            foreach ($this->namesIn($n) as $span) {
                $places[] = $span;
            }
        }
        $parts = array_filter(Sentences::parts($this->text), static fn (array $part): bool => array_any($places, static fn (array $span): bool => $span[0] < $part[1] && $span[1] > $part[0]));

        return implode(' . ', array_map(fn (array $part): string => $this->cut($part[0], $part[1]), $parts));
    }

    /**
     * Where a yes stands, the nearest to the words that were pointed at: in them, in their sentence, or in the one before.
     *
     * @return list<array{0: int, 1: int, 2: bool}> in characters, and whether it is a strong one
     */
    private function places(): array
    {
        $strong = Words::spans('yes_strong', $this->text, $this->lang);
        // "If you want the training, it is free." – "We want it.": said to an offer like that, it is a yes.
        $wanted = $this->offer->isWhatTheyWant() ? Words::spans('yes_wanted', $this->text, $this->lang) : [];
        // "Nice" is politeness; "four hundred, nice" takes the price, and "good", said alone, a day, a promise or a wish.
        $isAll = ! $this->offer->isMoney() && $this->offer->value?->kind !== 'scope' && Nearby::isOnly(['yes_named', 'filler', 'with_yes', 'thanks'], $this->text, $this->lang, Answers::names($this->text, $this->lang));
        $weak = [...Answers::yes($this->text, $this->lang), ...$wanted, ...array_filter(Words::spans('yes_named', $this->text, $this->lang), fn (array $span): bool => $isAll || $this->isNamedAt($span[0], $span[1]))];
        $all = [...array_map(static fn (array $span): array => [...$span, true], $strong),
            ...array_map(static fn (array $span): array => [...$span, false], array_filter($weak, static fn (array $span): bool => ! Nearby::isInside($span[0], $span[1], $strong)))];
        if ($this->quote === null) {
            return $all;
        }
        $at = $this->sentenceOf($this->quote[0]);
        $areas = [$this->quote, $this->sentences()[$at] ?? $this->quote, $this->sentences()[$at - 1] ?? $this->quote];
        foreach ($areas as $area) {
            $in = array_values(array_filter($all, static fn (array $yes): bool => $yes[0] < $area[1] && $yes[1] > $area[0]));
            if ($in !== []) {
                return $in;
            }
        }

        return [];
    }

    private function isNamedAt(int $from, int $to, bool $isByThings = false): bool
    {
        $at = $this->sentenceOf($from);
        // The yes itself names nothing, whatever words it holds. "The door is open" behind a yes says nothing about the door.
        $isBeside = static fn (array $span): bool => $span[0] >= $to || $span[1] <= $from;
        for ($last = $at - 1; $last > max(0, $at - 1 - self::LOOKS) && $this->isLook($last); $last--);
        $sentences = $this->offer->value?->fact === null ? [$at, $last] : [$at, $last, $at + 1];

        return array_any($sentences, fn (int $n): bool => array_any($this->namesIn($n), fn (array $span): bool => $isBeside($span) && (! $isByThings || $this->isThing($span[0], $span[1]))));
    }

    /** "I give", "I do" stand in every other line: they say no thing again. The wall does, and "from one to five". */
    private function isThing(int $from, int $to): bool
    {
        $numbers = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $this->offer->read($this->text, $this->lang)->facts());

        return ! Nearby::isInside($from, $to, Words::known($this->text, $this->lang)) || Nearby::isInside($from, $to, $numbers);
    }

    /** The [$n]th sentence only says that they look: "the tenth. Let me check. Yes, that is free." */
    private function isLook(int $n): bool
    {
        [$from, $to] = $this->sentences()[$n] ?? [0, 0];
        $text = $this->cut($from, $to);

        return Words::has('looks', $text, $this->lang) && Text::tokens($this->withoutLooks($text), $this->lang) === [];
    }

    /** What they had to look up is found when the yes comes: "let me check" and "one moment" in front of it say nothing then. */
    private function withoutLooks(string $text): string
    {
        $looks = Words::spans('looks', $text, $this->lang);
        if ($looks === []) {
            return $text;
        }
        $free = [...$looks, ...Words::spans('filler', $text, $this->lang), ...Words::spans('links', $text, $this->lang)];
        $rest = '';
        foreach ((new self($text, $this->lang, $this->offer))->sentences() as [$from, $to]) {
            $sentence = mb_substr($text, $from, $to - $from, 'UTF-8');
            $isLook = array_any($looks, static fn (array $look): bool => $look[0] >= $from && $look[1] <= $to)
                && array_all(Text::tokens($sentence, $this->lang), static fn (Token $token): bool => Nearby::isInside($from + $token->start, $from + $token->end, $free));
            $rest .= $isLook ? '' : $sentence.' ';
        }

        return $rest;
    }

    /**
     * Where the [$n]th sentence says the value again, or a word of the thing when there is no value.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function namesIn(int $n): array
    {
        [$from, $to] = $this->sentences()[$n] ?? [0, 0];
        $text = $this->cut($from, $to);
        $spans = $this->offer->value?->fact === null ? $this->offer->touched($text, $this->lang) : $this->offer->said($text, $this->lang);

        return array_map(static fn (array $span): array => [$from + $span[0], $from + $span[1]], $spans);
    }

    /** @return list<array{0: int, 1: int}> */
    private function sentences(): array
    {
        if ($this->sentences === null) {
            $this->sentences = [];
            for ($at = 0, $length = mb_strlen($this->text, 'UTF-8'); $at < $length; $at = $to + 1) {
                [$from, $to] = Sentences::around($this->text, $at, $at, clauses: false);
                $to = max($to, $at);
                // Three points behind a word are no sentence of their own.
                if (preg_match('/[\p{L}\p{N}]/u', $this->cut($from, $to)) === 1) {
                    $this->sentences[] = [$from, $to];
                }
            }
        }

        return $this->sentences;
    }

    /** @return list<string> */
    private function sentencesOf(string $text): array
    {
        $line = new self($text, $this->lang, $this->offer);

        return array_map(static fn (array $sentence): string => $line->cut($sentence[0], $sentence[1]), $line->sentences());
    }

    private function sentenceOf(int $at): int
    {
        return array_find_key($this->sentences(), static fn (array $sentence): bool => $at >= $sentence[0] && $at < $sentence[1]) ?? 0;
    }

    /**
     * "Yes?", "agreed?", "okay, with tax?"; but "agreed, when do we sign?" and "okay, and what about hosting?" leave nothing
     * open: the question is about the next thing.
     */
    private function isAsked(int $start, int $end, int $yesEnd, bool $isNamed, bool $isFirm): bool
    {
        $line = new Line(ref: '', text: $this->text, language: $this->lang);
        foreach (Sentences::parts($this->text) as [$from, $to]) {
            if ($from < $start || preg_match('/^\s*[?؟]/u', $this->cut($to, null)) !== 1) {
                continue;
            }
            $part = $this->cut($from, $to);
            $holdsYes = $yesEnd > $from && $yesEnd <= $to;
            $seals = array_column(Answers::seals($this->text, $this->lang), 0);
            if (in_array(Nearby::firstWord(new Span($line, $from, $to)), $seals, true)) {
                continue;
            }
            // "Ten weeks, okay. And the fee?": the price is another thing than a day or a condition.
            $isNext = Nearby::stands('asks_next', new Span($line, $from, $to), 'clause')
                || (! $this->offer->isMoney() && $from >= $end && Words::has('fee', $part, $this->lang) && ! Words::has('included', $part, $this->lang) && ! Words::has('not_included', $part, $this->lang));
            $isAboutIt = $this->offer->again($part, $this->lang) !== [] || array_any(self::ASKS_ABOUT_IT, fn (string $list): bool => Words::has($list, $part, $this->lang));
            // Who says the value again may ask for another thing in the same breath. "Agreed, on how much?" is no yes.
            $mayAsk = $isNamed || ($isFirm && $from >= $end) || ! $this->offer->isMoney();
            if ($holdsYes || (! $isNext && ($isAboutIt || ! $mayAsk || $this->isKnown($part, 'asks', 'asks_first')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every word of [$text] is known to belong to a yes: "that works for me", what it is about, whom it is said to; with
     * `days` also when it begins.
     */
    private function isKnown(string $text, string ...$more): bool
    {
        $days = in_array('days', $more, true) ? array_filter((new Line(ref: '', text: $text, language: $this->lang))->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true)) : [];

        $wanted = $this->offer->isWhatTheyWant() ? ['yes_wanted'] : [];

        return Nearby::isOnly([...self::SMALL, ...$wanted, ...array_diff($more, ['days'])], $text, $this->lang, [...Answers::seals($text, $this->lang), ...$this->offer->again($text, $this->lang), ...Answers::names($text, $this->lang),
            ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_values($days)), ...$this->ownWords($text)]);
    }

    /**
     * "Okay, fifty percent in advance": the words of the offer said again add nothing to it.
     *
     * @return list<array{int, int}>
     */
    private function ownWords(string $text): array
    {
        $quote = $this->offer->quote;
        $own = array_map(static fn (Token $token): string => $token->word, Text::tokens($quote->text(), $quote->line->lang()));

        return array_values(array_map(static fn (Token $token): array => [$token->start, $token->end], array_filter(Text::tokens($text, $this->lang), static fn (Token $token): bool => in_array($token->word, $own, true))));
    }

    /**
     * What follows a bare "okay" to a price in the next sentence. No list could name everything that keeps money open ("okay.
     * My brother decides these things"), so there it begins with the next thing or holds only words we know.
     */
    private function isKnownLater(string $text): bool
    {
        $line = new Line(ref: '', text: $text, language: $this->lang);

        return $text === '' || ! $this->offer->isMoney() || Words::startsWith('then_next', $text, $this->lang) || Nearby::startsAt('then_next', $line, Nearby::start($line)) || Answers::startsWithSeal($text, $this->lang) || $this->isKnown($text, 'thanks')
            // "Forty percent, all right. The rest the day it runs.": the yes was for the forty.
            || ($this->offer->kind === 'payment' && Words::startsWith('the_rest', $text, $this->lang));
    }

    /**
     * "Agreed in principle", "منظور ہے پہلے کنٹریکٹ دیکھ لوں": what follows without a pause limits the yes, unless it begins
     * with a word we know or a day ("done, we start tomorrow").
     */
    private function isWhole(int $to): bool
    {
        $line = new Line(ref: '', text: $this->text, language: $this->lang);
        $next = Nearby::wordAfter((new Span($line, $to - 1, $to))->clause(), $to);
        $free = [...$this->offer->again($this->text, $this->lang), ...Answers::seals($this->text, $this->lang), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $line->facts())];
        foreach ([...self::SMALL, 'thanks', 'then_next', 'calls'] as $list) {
            array_push($free, ...Words::spans($list, $this->text, $this->lang));
        }

        return $next === null || Nearby::isInside($next[0], $next[1], $free);
    }

    /**
     * "Agreed that it is a good product", "متفقين إنه منتج حلو": the yes says itself what it is for, and that is not the offer. "Agreed
     * that works for us" is for it, and "متفقين إن شاء الله" says nothing more.
     */
    private function isForOther(int $to, int $end): bool
    {
        $line = new Line(ref: '', text: $this->text, language: $this->lang);
        $next = Nearby::wordAfter(new Span($line, $to, $end), $to);
        $isThat = $next !== null && Nearby::isInside($next[0], $next[1], Words::spans('that_words', $this->text, $this->lang))
            && ! Nearby::isInside($next[0], $next[1], Words::spans('god_willing', $this->text, $this->lang));

        return $isThat && ! $this->isKnown($this->cut($next[0], $end), 'thanks', 'then_next', 'that_words', 'days');
    }

    private function cut(int $from, ?int $to): string
    {
        return mb_substr($this->text, $from, $to === null ? null : max(0, $to - $from), 'UTF-8');
    }
}
