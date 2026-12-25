<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/** One line a fact can be quoted from: of a finished transcript, or of a page. Its text is ours, never a model's. */
final class Line
{
    /** @var list<Fact>|null */
    private ?array $facts = null;

    /** @var list<Fact>|null what the reader found, when more was added to it */
    private ?array $read = null;

    private ?string $lang = null;

    /** Whether the side of this line is the one that sells; null: nobody can tell. Found out from the whole source (Seller). */
    public ?bool $sells = null;

    /** The other side's line right before this one, in a call: "And the fitting?" – "That's included." */
    public ?self $answers = null;

    /**
     * @param  string  $ref  what the model points with: "L12" in a call, "P2:L14" on a page
     * @param  string|null  $side  me | them; null when it is not known who speaks
     * @param  string|null  $speaker  the transcript's label, never a name
     * @param  int|null  $index  its place among the transcript's lines
     * @param  bool  $clear  false: the engine or the second one was not sure of it, or nobody can see it on the page
     * @param  list<string>  $unsure  single words the engine was not sure of, as they stand in the text
     * @param  bool  $written  from a page: its words can be torn apart and joined letters swapped
     * @param  list<int|float>|null  $numbers  a page: the numbers a second reader saw on it; null: there was no second one
     * @param  string|null  $second  a call: what a second engine heard here, when it heard something else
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

        return count(KeyFacts::read($this->text, $guess)) > count(KeyFacts::read($this->text, $this->language)) ? $guess : $this->language;
    }

    /**
     * What the number reader finds in the whole line, never only in a part of it: "five thousand" of "five thousand
     * five hundred" is another price. In Roman Urdu "saath" is sixty and "with": in "ke saath" it is no number.
     *
     * @return list<Fact>
     */
    public function facts(): array
    {
        return $this->facts ??= array_values(array_filter(
            MoreNumbers::apart($this, MoreDays::ofMonths($this, $this->withWeekdays(KeyFacts::read($this->text, $this->lang())))),
            fn (Fact $fact): bool => ! $fact->maybe || ! Nearby::isInside($fact->start, $fact->end, Words::spans('describes', $this->text, $this->lang())),
        ));
    }

    /**
     * The same line with more in it than the reader finds.
     *
     * @param  list<Fact>  $facts
     */
    public function with(array $facts): self
    {
        $line = clone $this;
        [$line->read, $line->facts] = [$this->read ?? $this->facts(), $facts];

        return $line;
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
