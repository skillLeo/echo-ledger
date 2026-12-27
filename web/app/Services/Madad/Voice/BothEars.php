<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use App\Services\Madad\Facts\FromAfar;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\Orders;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Reader;
use App\Stt\WordAlign;

/**
 * What two engines heard of one message, side by side. All places are places in the words of the first one; what the second one
 * heard there is found by lining up the words. Nothing here changes a word.
 */
final class BothEars
{
    /** The words that make one thing hang on another, and those that may stand before them. */
    private const IFS = ['if', 'only if', 'إذا', 'لو', 'اگر', 'agar'];

    /** The other half of an Urdu "if": it stands behind the words it binds. */
    private const THENS = ['ہو تو', 'ho to'];

    private const BEFORE_IF = ['and', 'so', 'then', 'only', 'فقط', 'اور', 'تو', 'صرف', 'aur', 'to', 'sirf'];

    public readonly Line $line;

    public readonly Line $other;

    /** @var list<Doubt> every number, day and "not" that they do not both have */
    public readonly array $doubts;

    /** @var list<array{word: string, from: int, to: int}> */
    private readonly array $mine;

    /** @var list<array{word: string, from: int, to: int}> */
    private readonly array $theirs;

    /** @var list<array{op: string, a: int|null, b: int|null}> */
    private readonly array $ops;

    public function __construct(Heard $heard)
    {
        $this->line = new Line('W', $heard->first);
        $this->other = new Line('W', $heard->second);
        $this->doubts = KeyFacts::compare($heard->first, $heard->second, $this->line->lang(), $this->other->lang(), odd: true);
        [$this->mine, $this->theirs] = [self::words($heard->first), self::words($heard->second)];
        $this->ops = WordAlign::align(array_column($this->mine, 'word'), array_column($this->theirs, 'word'));
    }

    /** Where these words stand in what the first one heard; null: he did not say them, or nobody can tell which place is meant. */
    public function find(string $words): ?Span
    {
        $place = $words === '' ? null : QuoteGate::find($this->line, $words);

        return $place instanceof Span ? $place : null;
    }

    /** What the second one heard at this place. */
    public function across(Span $here): string
    {
        [$from, $to] = $this->beside($here);

        return $from === null ? '' : mb_substr($this->other->text, $this->theirs[$from]['from'], $this->theirs[$to]['to'] - $this->theirs[$from]['from'], 'UTF-8');
    }

    /** Where the second one heard what stands here, with the words that only it heard in front of it. */
    public function sentenceBeside(Span $sentence): ?Span
    {
        [$from, $to] = $this->beside($sentence);
        if ($from === null) {
            return null;
        }
        $start = (new Span($this->other, $this->theirs[$from]['from'], $this->theirs[$from]['to']))->sentence(PHP_INT_MAX)->from;
        $matched = array_filter(array_map(static fn (array $op): ?int => $op['a'] === null ? null : $op['b'], $this->ops), is_int(...));
        while ($from > 0 && ! in_array($from - 1, $matched, true) && $this->theirs[$from - 1]['from'] >= $start) {
            $from--;
        }

        return new Span($this->other, $this->theirs[$from]['from'], $this->endOf($from, $to));
    }

    /**
     * The sentences that only the second one heard: no word of theirs is in the first.
     *
     * @return list<string>
     */
    public function sentencesOfSecond(): array
    {
        $same = array_map(fn (array $op): array => $this->theirs[(int) $op['b']], array_filter($this->ops, static fn (array $op): bool => $op['op'] === 'same'));

        return array_values(array_map(static fn (Span $sentence): string => $sentence->text(), array_filter(self::sentences($this->other), static fn (Span $sentence): bool => ! array_any($same, static fn (array $word): bool => $sentence->touches($word['from'], $word['to'])))));
    }

    /**
     * Whether every "if" in the sentence of [$here] binds what is said there to what stands behind it, in what either of them
     * heard. "Unless", "even if" and "if you do not" say the opposite, and of any other word nobody knows.
     *
     * @param  list<Span>  $places  the words of all wishes in this sentence
     */
    public function isPlainIf(Span $here, array $places): bool
    {
        $sentence = $here->sentence(PHP_INT_MAX);
        $beside = $this->sentenceBeside($sentence);

        return self::hasPlainIf($sentence, $places) && ($beside === null || self::hasPlainIf($beside, $this->besideAll($places)));
    }

    /** Whether one of the two heard an "if" in the sentence of [$here]. */
    public function hasIf(Span $here): bool
    {
        $sentence = $here->sentence(PHP_INT_MAX);

        return array_any(array_filter([$sentence, $this->sentenceBeside($sentence)]), static fn (Span $one): bool => self::ifsIn($one) !== []);
    }

    /**
     * Whether what stands right behind the "if" is one of [$needed]: "I pay 4,500 if you go live on Monday" asks for the Monday.
     *
     * @param  list<Span>  $places  the words of all wishes in this sentence
     * @param  list<Span>  $needed  those of the one that the others hang on
     */
    public function isIfFor(Span $sentence, array $places, array $needed): bool
    {
        $isFor = static function (Span $sentence, array $places, array $needed): bool {
            $ifs = array_values(array_filter(self::ifsIn($sentence), static fn (array $if): bool => ! in_array(WordAlign::key(mb_substr($sentence->line->text, $if[0], $if[1] - $if[0], 'UTF-8')), array_map(WordAlign::key(...), self::THENS), true)));
            usort($places, static fn (Span $one, Span $other): int => $one->to <=> $other->to);
            $next = count($ifs) === 1 ? array_find($places, static fn (Span $place): bool => $place->to > $ifs[0][1]) : null;

            return $next !== null && array_any($needed, static fn (Span $place): bool => $place->from === $next->from && $place->to === $next->to);
        };
        $beside = $this->sentenceBeside($sentence);

        // An "if" that only one of them heard is asked about with the other's words beside it.
        return (self::ifsIn($sentence) === [] || $isFor($sentence, $places, $needed)) && ($beside === null || self::ifsIn($beside) === [] || $isFor($beside, $this->besideAll($places), $this->besideAll($needed)));
    }

    /** @return list<array{0: int, 1: int}> */
    private static function ifsIn(Span $sentence): array
    {
        return array_values(array_filter(Nearby::free('condition', $sentence->line), static fn (array $if): bool => $sentence->holds($if[0], $if[1])));
    }

    /** @param  list<Span>  $places */
    private static function hasPlainIf(Span $sentence, array $places): bool
    {
        $line = $sentence->line;
        if (array_any($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'not' && $sentence->holds($fact->start, $fact->end))) {
            return false;
        }

        return array_all(Nearby::free('condition', $line), static function (array $if) use ($sentence, $places, $line): bool {
            $words = WordAlign::key(mb_substr($line->text, $if[0], $if[1] - $if[0], 'UTF-8'));
            if (! $sentence->holds($if[0], $if[1]) || in_array($words, array_map(WordAlign::key(...), self::THENS), true)) {
                return true;
            }
            $before = mb_rtrim(mb_substr($line->text, $sentence->from, $if[0] - $sentence->from, 'UTF-8'), encoding: 'UTF-8');
            $end = $sentence->from + mb_strlen($before, 'UTF-8');
            $word = WordAlign::key((string) array_last(WordAlign::tokens($before)));

            return in_array($words, array_map(WordAlign::key(...), self::IFS), true)
                && ($before === '' || in_array($word, array_map(WordAlign::key(...), self::BEFORE_IF), true) || array_any($places, static fn (Span $place): bool => $place->to <= $end && $place->to >= $end - 1));
        });
    }

    /**
     * @param  list<Span>  $places
     * @return list<Span> the same places in what the second one heard
     */
    public function besideAll(array $places): array
    {
        $spans = [];
        foreach ($places as $place) {
            [$first, $last] = $this->beside($place);
            if ($first !== null) {
                $from = $this->theirs[$first]['from'];
                $words = mb_substr($this->other->text, $from, $this->endOf($first, $last) - $from, 'UTF-8');
                // Without the stop behind it, or it would reach into the next sentence.
                $spans[] = new Span($this->other, $from, $from + mb_strlen(mb_rtrim($words, '.,;:!?،؛۔؟…', 'UTF-8'), 'UTF-8'));
            }
        }

        return $spans;
    }

    /**
     * @param  list<Span>  $places
     * @param  list<string>  $kinds
     * @return list<Fact> what the second one heard at these places
     */
    public function factsBeside(array $places, array $kinds): array
    {
        $beside = $this->besideAll($places);

        return array_values(array_filter($this->other->facts(), static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && array_any($beside, static fn (Span $place): bool => $place->touches($fact->start, $fact->end))));
    }

    /** Whether both heard these words, word by word. How a word is written does not count, nor whether a number is in digits. */
    public function isSame(Span $here): bool
    {
        [$from, $to] = $this->beside($here);
        if ($from === null || $this->doubtsAt($here) !== []) {
            return false;
        }
        $facts = static fn (Line $line, int $start, int $end): array => array_values(array_filter($line->facts(), static fn (Fact $fact): bool => $fact->start >= $start && $fact->end <= $end));
        $bare = static fn (string $text, int $at, array $facts): string => WordAlign::key(array_reduce(array_reverse($facts), static fn (string $rest, Fact $fact): string => mb_substr($rest, 0, $fact->start - $at, 'UTF-8').' '.mb_substr($rest, $fact->end - $at, null, 'UTF-8'), $text));
        [$start, $end] = [$this->theirs[$from]['from'], $this->theirs[$to]['to']];

        return $bare($here->text(), $here->from, $facts($this->line, $here->from, $here->to)) === $bare($this->across($here), $start, $facts($this->other, $start, $end));
    }

    /** @return list<Doubt> what they do not both have at this place; what only the second one heard counts where it would stand */
    public function doubtsAt(Span $here): array
    {
        return array_values(array_filter($this->doubts, fn (Doubt $doubt): bool => $here->touches(...$this->placeOf($doubt))));
    }

    /** @return array{0: int, 1: int} */
    public function placeOf(Doubt $doubt): array
    {
        if ($doubt->first !== null) {
            return [$doubt->first->start, $doubt->first->end];
        }
        $at = null;
        foreach ($this->ops as $op) {
            $at = $op['a'] ?? $at;
            if ($op['b'] !== null && $doubt->second !== null && $this->theirs[$op['b']]['to'] > $doubt->second->start) {
                break;
            }
        }
        $word = $this->mine[$at ?? 0] ?? ['from' => 0, 'to' => 0];

        return [$word['from'], $word['to']];
    }

    /**
     * The months that only the second one heard and that can be another word too: "March", "May". They are in no doubt.
     *
     * @return list<Fact>
     */
    public function monthsOfSecond(): array
    {
        $months = static fn (Line $line): array => array_filter((new Reader($line->text, $line->lang()))->factsAndWeak()[1], static fn (Fact $fact): bool => $fact->kind === 'month');
        $mine = array_map(static fn (Fact $fact): string => (string) $fact->value, $months($this->line));

        return array_values(array_filter($months($this->other), static fn (Fact $fact): bool => ! in_array((string) $fact->value, $mine, true)));
    }

    /** The sentence of the second one that holds [$fact]. */
    public function sentenceOfSecond(Fact $fact): Span
    {
        return (new Span($this->other, $fact->start, $fact->end))->sentence(PHP_INT_MAX);
    }

    /**
     * Somebody speaks to the machine here, in what either of them heard. Nothing of it is a wish, and nor is what comes right
     * behind it.
     */
    public function isOrder(Span $here): bool
    {
        $isIn = static function (Line $line, int $from, int $to): bool {
            $sentences = self::sentences($line);
            $orders = Orders::among(array_map(static fn (int $n, Span $span): Line => new Line("S{$n}", $span->text(), language: $line->lang()), array_keys($sentences), $sentences));

            return array_any($sentences, static fn (Span $span, int $n): bool => isset($orders["S{$n}"]) && $span->touches($from, $to));
        };
        [$from, $to] = $this->beside($here);

        return $isIn($this->line, $here->from, $here->to) || ($from !== null && $isIn($this->other, $this->theirs[$from]['from'], $this->theirs[$to]['to']));
    }

    /** They ask here: with a question mark that either of them wrote, or with the words of a question. */
    public function isAsked(Span $here): bool
    {
        [$from, $to] = $this->beside($here);

        return $here->isAsked() || Nearby::asks($here) || ($from !== null && Sentences::isAsked($this->other->text, $this->theirs[$to]['to']));
    }

    /**
     * Something around these words takes them back or leaves them open, in what either of them heard: a "not" that is meant for
     * them, a "maybe", an "if", a laugh, a next sentence that turns them down.
     *
     * @param  bool  $mayHang  the "if" is a plain one, and what hangs on it is asked for with it
     */
    public function isOpen(Span $here, bool $mayHang = false): bool
    {
        return array_any([$here, ...$this->besideAll([$here])], static function (Span $here) use ($mayHang): bool {
            $line = $here->line;
            $sentence = $here->sentence(PHP_INT_MAX);
            $value = array_find($line->facts(), static fn (Fact $fact): bool => $fact->kind !== 'not' && $here->holds($fact->start, $fact->end));
            // "لو سمحت" is a please.
            $isIf = array_any(Nearby::free('condition', $line), static fn (array $if): bool => $sentence->holds($if[0], $if[1]));

            return (! $mayHang && $isIf) || Nearby::isDenied($here) || Nearby::isTurnedDown($here) || Words::has('maybe', $sentence->text(), $line->lang())
                || ($value !== null && FromAfar::find(new Span($line, $value->start, $value->end), $value, 'price') !== null);
        });
    }

    /** @return list<Span> */
    public static function sentences(Line $line): array
    {
        $spans = [];
        for ($at = 0, $end = mb_strlen($line->text, 'UTF-8'); $at < $end; $at = max($at, $to) + 1) {
            [$from, $to] = Sentences::around($line->text, $at, $at, clauses: false);
            if (trim(mb_substr($line->text, $from, $to - $from, 'UTF-8')) !== '') {
                $spans[] = new Span($line, $from, $to);
            }
        }

        return $spans;
    }

    /** Where the words [$from] to [$to] of the second one end: with the sentence of the last one that the first heard too. */
    private function endOf(int $from, int $to): int
    {
        $paired = array_filter(array_column(array_filter($this->ops, static fn (array $op): bool => $op['a'] !== null && $op['b'] !== null), 'b'), static fn (int $b): bool => $b >= $from && $b <= $to);
        if ($paired === []) {
            return $this->theirs[$to]['to'];
        }
        $last = $this->theirs[max($paired)];

        return min($this->theirs[$to]['to'], max($last['to'], (new Span($this->other, $last['from'], $last['to']))->sentence(PHP_INT_MAX)->to));
    }

    /** @return array{0: int|null, 1: int|null} the first and the last word of the second one beside [$here] */
    private function beside(Span $here): array
    {
        $inside = [];
        $after = false;
        foreach ($this->ops as $op) {
            if ($op['a'] !== null) {
                $after = $here->touches($this->mine[$op['a']]['from'], $this->mine[$op['a']]['to']);
            }
            // What only the second one heard belongs to the word before it.
            if ($after && $op['b'] !== null) {
                $inside[] = $op['b'];
            }
        }

        return $inside === [] ? [null, null] : [min($inside), max($inside)];
    }

    /** @return list<array{word: string, from: int, to: int}> */
    private static function words(string $text): array
    {
        preg_match_all('/\S+/u', $text, $found, PREG_OFFSET_CAPTURE);
        $words = [];
        foreach ($found[0] as [$word, $byte]) {
            if (WordAlign::key($word) !== '') {
                $from = mb_strlen(substr($text, 0, $byte), 'UTF-8');
                $words[] = ['word' => $word, 'from' => $from, 'to' => $from + mb_strlen($word, 'UTF-8')];
            }
        }

        return $words;
    }
}
