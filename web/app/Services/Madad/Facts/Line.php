<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use Closure;

/** One line a fact can be quoted from: of a finished transcript, or of a page. Its text is ours, never a model's. */
final class Line
{
    /** Ten minutes of speech without a break. What is longer is no line of a call or a page. */
    private const LONGEST = 8000;

    /** @var list<Fact>|null */
    private ?array $facts = null;

    /** @var list<Fact>|null what the reader found, when more was added to it */
    private ?array $read = null;

    private ?string $lang = null;

    /** @var array<string, mixed> what was found out about this line: a hundred questions ask for the same */
    private array $known = [];

    /** Whether the side of this line is the one that sells; null: nobody can tell. Found out from the whole source (Seller). */
    public ?bool $sells = null;

    /** The other side's line right before this one, in a call: "And the fitting?" – "That's included." */
    public ?self $answers = null;

    /** The person speaks to himself: "he said nine thousand" is how the client's words are told there. */
    public bool $isNote = false;

    /**
     * @param  string  $ref  what the model points with: "L12" in a call, "P2:L14" on a page
     * @param  string|null  $side  me | them; null when it is not known who speaks
     * @param  string|null  $speaker  the transcript's label, never a name
     * @param  int|null  $index  its place among the transcript's lines
     * @param  bool  $clear  false: the engine or the second one was not sure of it, or nobody can see it on the page
     * @param  list<string>  $unsure  single words the engine was not sure of, as they stand in the text
     * @param  bool  $written  from a page: its words can be torn apart and joined letters swapped
     * @param  list<int|float|string>|null  $numbers  a page: the values in this line that a second reader saw too (numbers,
     *                                                days, times); null: there was no second one
     * @param  string|null  $second  a call: what a second engine heard here, when it heard something else
     * @param  list<int|float|string>  $seenOnly  a page: the numbers that only its second reader saw, for a value that waits
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $text,
        public readonly ?string $side = null,
        public readonly ?string $speaker = null,
        public readonly ?string $language = null,
        public readonly ?int $index = null,
        public readonly ?int $page = null,
        public readonly ?int $startMs = null,
        public readonly ?int $endMs = null,
        public readonly bool $clear = true,
        public readonly array $unsure = [],
        public readonly bool $written = false,
        public readonly ?array $numbers = null,
        public readonly ?string $second = null,
        public readonly array $seenOnly = [],
    ) {}

    /**
     * The language its words are read in: what the engine said when it fits the letters, else told from them. Engines mix up
     * languages with the same letters, so the one in which more numbers and days are found counts.
     */
    public function lang(): string
    {
        return $this->lang ??= $this->findLang();
    }

    private function findLang(): string
    {
        $fits = preg_match('/\p{Arabic}/u', $this->text) === 1 ? ['ar', 'ur'] : ['en', 'ur-Latn'];
        $guess = KeyFacts::guessLang($this->text);
        if ($this->language === null || ! in_array($this->language, $fits, true) || $guess === $this->language) {
            return $guess;
        }

        return count($this->found($guess)) > count($this->found($this->language)) ? $guess : $this->language;
    }

    /**
     * What the number reader finds in the whole line, never only in a part of it: "five thousand" of "five thousand
     * five hundred" is another price.
     *
     * @return list<Fact>
     */
    public function facts(): array
    {
        return $this->facts ??= MoreNumbers::apart($this, MoreDays::inOneSentence($this, $this->withWeekdays($this->found($this->lang()))));
    }

    /**
     * What the reader finds in this language, without the shares said in one word: they count for a payment only. In Roman Urdu
     * "saath" is sixty and "with", and in English "teen" is no ten: alone in such a phrase the word is no number, and the line is
     * read without it.
     *
     * @return list<Fact>
     */
    private function found(string $lang): array
    {
        $facts = KeyFacts::read($this->text, $lang);
        $text = $this->text;
        foreach (Words::spans('no_number', $text, $lang) as [$from, $to]) {
            if (array_any($facts, static fn (Fact $fact): bool => $fact->start >= $from && $fact->end <= $to)) {
                $text = mb_substr($text, 0, $from, 'UTF-8').str_repeat(' ', $to - $from).mb_substr($text, $to, null, 'UTF-8');
            }
        }

        $facts = $text === $this->text ? $facts : KeyFacts::read($text, $lang);

        return array_values(array_filter($facts, static fn (Fact $fact): bool => ! MoreNumbers::isShareWord($fact, $lang)));
    }

    /**
     * The same line with more in it than the reader finds.
     *
     * @param  list<Fact>  $facts
     */
    public function with(array $facts): self
    {
        $line = clone $this;
        [$line->read, $line->facts, $line->known] = [$this->read ?? $this->facts(), $facts, []];

        return $line;
    }

    /** Longer than any line can be: nothing is read from it. */
    public function isTooLong(): bool
    {
        return strlen($this->text) > self::LONGEST && mb_strlen($this->text, 'UTF-8') > self::LONGEST;
    }

    /** The line itself; one that nobody understood when it is too long. */
    public function orUnread(): self
    {
        return ! $this->isTooLong() ? $this : new self($this->ref, '', $this->side, $this->speaker, $this->language, $this->index, $this->page, $this->startMs, $this->endMs, clear: false, written: $this->written);
    }

    /** This line to find out what is asked about in it. Which of two readings is right is the question, so it is not unsure for that. */
    public function asAsked(): self
    {
        return $this->second === null ? $this : $this->sure($this->text, $this->second);
    }

    /**
     * This line as one engine alone heard it: the first one, or with [$words] another one. How sure the first one was does not count here:
     * a second one was only asked because it was not, and which of the two is right is for the person to say.
     */
    public function heardAs(?string $words = null): self
    {
        return $this->sure($words ?? $this->text, null);
    }

    private function sure(string $text, ?string $second): self
    {
        $line = new self($this->ref, $text, $this->side, $this->speaker, $this->language, $this->index, $this->page, $this->startMs, $this->endMs, clear: true, written: $this->written, second: $second);
        [$line->sells, $line->answers, $line->isNote] = [$this->sells, $this->answers, $this->isNote];

        return $line;
    }

    /**
     * Found out once for this line: only what hangs on its words and its facts, not on who sells.
     *
     * @template T
     *
     * @param  Closure(): T  $find
     * @return T
     */
    public function once(string $what, Closure $find): mixed
    {
        return array_key_exists($what, $this->known) ? $this->known[$what] : $this->known[$what] = $find();
    }

    /**
     * The words between two places of the line. They are only cut out anew when a place stands in the middle of a word.
     *
     * @return array{0: int, 1: array{0: int, 1: int}|null, 2: array{0: int, 1: int}|null} how many, and where the first and the last one stand
     */
    public function between(int $from, int $to): array
    {
        $tokens = $this->once('tokens', fn (): array => Text::tokens($this->text, $this->lang()));
        $first = self::search($tokens, static fn (Token $token): bool => $token->end > $from);
        $behind = self::search($tokens, static fn (Token $token): bool => $token->start >= $to);
        $isWhole = $behind <= $first || ($tokens[$first]->start >= $from && $tokens[$behind - 1]->end <= $to);
        if (! $isWhole) {
            $tokens = Text::tokens(mb_substr($this->text, $from, max(0, $to - $from), 'UTF-8'), $this->lang());
            $at = static fn (Token $token): array => [$from + $token->start, $from + $token->end];

            return $tokens === [] ? [0, null, null] : [count($tokens), $at($tokens[0]), $at(end($tokens))];
        }
        $at = static fn (Token $token): array => [$token->start, $token->end];

        return $behind <= $first ? [0, null, null] : [$behind - $first, $at($tokens[$first]), $at($tokens[$behind - 1])];
    }

    /**
     * The place of the first one in a list for which it is true; from there on it is true for all.
     *
     * @template T
     *
     * @param  list<T>  $list
     * @param  Closure(T): bool  $is
     */
    public static function search(array $list, Closure $is): int
    {
        [$low, $high] = [0, count($list)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = $is($list[$middle]) ? [$low, $middle] : [$middle + 1, $high];
        }

        return $low;
    }

    /** The reader found it, it was not added. */
    public function isRead(Fact $fact): bool
    {
        return in_array($fact, $this->read ?? $this->facts(), true);
    }

    /**
     * "يوم الاثنين" is Monday and no second of the month, "يوم الأربع" Wednesday: behind "day" a name with "the" on it is one
     * of the week.
     *
     * @param  list<Fact>  $facts
     * @return list<Fact>
     */
    private function withWeekdays(array $facts): array
    {
        $tokens = Text::tokens($this->text, $this->lang());
        $fold = static fn (string $word): string => Text::fold($word);
        $before = array_map($fold, Words::weekdays()['before']);
        $names = array_combine(array_map($fold, array_keys(Words::weekdays()['names'])), Words::weekdays()['names']);
        foreach ($tokens as $n => $token) {
            $day = $names[$token->word] ?? null;
            if ($day === null || ! in_array($tokens[$n - 1]->word ?? '', $before, true)) {
                continue;
            }
            // "يوم ثنين وعشرين" is the 22nd, "يوم ثنين مارس" the second of March: the word is only a part of a longer day.
            if (array_filter($facts, static fn (Fact $fact): bool => $fact->start < $token->end && $fact->end > $token->end) !== []) {
                continue;
            }
            $facts = array_values(array_filter($facts, static fn (Fact $fact): bool => $fact->end <= $token->start || $fact->start >= $token->end));
            $facts[] = new Fact('weekday', $day, null, $token->text, $token->start, $token->end);
        }
        usort($facts, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);

        return $facts;
    }
}
