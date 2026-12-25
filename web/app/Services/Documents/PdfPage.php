<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Services\Madad\KeyFacts\Text;

/** One page of a PDF as PageText read it. */
final class PdfPage
{
    /** The page's words were read. */
    public const GOOD = 'good';

    /** The model looked and found no words. */
    public const EMPTY = 'empty';

    /** Nobody could read it. */
    public const BROKEN = 'broken';

    /** Read by code: the words stand in the file. */
    public const CODE = 'code';

    /** Read by the model, from the page: every number is checked against the ones code found. */
    public const MODEL = 'model';

    /**
     * @param  int  $number  1-based
     * @param  string|null  $by  who read it, null for nobody
     * @param  list<int|float|string>  $numbers  the numbers the other reader found, as values (a code, or one longer
     *                                           than 15 digits, as its digits): pdftotext, without the hidden ones; after compared() the model
     * @param  bool  $compared  whether that is another reader than the text's
     * @param  list<string>  $hidden  pieces of text in the file that nobody can see on the page
     * @param  bool  $lookedForHidden  false when there was no time or no way to look at every piece
     */
    public function __construct(
        public readonly int $number,
        public readonly string $text,
        public readonly ?string $by,
        public readonly string $state,
        public readonly array $numbers = [],
        public readonly bool $compared = false,
        public readonly array $hidden = [],
        public readonly bool $lookedForHidden = false,
    ) {}

    /**
     * This page (read by code) with what the model wrote down from its picture: the text stays, its numbers are now
     * checked against the ones the model saw. Needed before a number of a file that somebody else made becomes a fact.
     */
    public function compared(string $seen): self
    {
        return $this->by !== self::CODE ? $this
            : new self($this->number, $this->text, $this->by, $this->state, PageText::numbers($seen), true, $this->hidden, $this->lookedForHidden);
    }

    /**
     * Whether a number stands on the page for two readers: in the page's text, and as often among the numbers the other
     * one found. Else a fact with this number is for the person to check, never taken in silence.
     */
    public function confirms(int|float|string $value): bool
    {
        if (! $this->compared) {
            return false;
        }
        $key = Text::key(is_string($value) && ctype_digit($value) ? PageText::value($value) : $value);
        $written = self::count(PageText::numbers($this->text))[$key] ?? 0;

        return $written > 0 && $written <= (self::count($this->numbers)[$key] ?? 0);
    }

    /**
     * The numbers the two readers don't agree on: only (or more often) in the page's text, and only (or more often) among
     * the other one's.
     *
     * @return array{text: list<int|float|string>, other: list<int|float|string>}
     */
    public function differences(): array
    {
        $text = PageText::numbers($this->text);

        return ['text' => self::without($text, $this->numbers), 'other' => self::without($this->numbers, $text)];
    }

    /** Whether a quotation from this page holds, or is part of, a piece nobody can see on it. */
    public function hides(string $quote): bool
    {
        $quote = self::tight($quote);
        foreach ($this->hidden as $piece) {
            $piece = self::tight($piece);
            if ($quote !== '' && $piece !== '' && (str_contains($quote, $piece) || str_contains($piece, $quote))) {
                return true;
            }
        }

        return false;
    }

    /**
     * [$from] without the numbers of [$others], each taken away once.
     *
     * @param  list<int|float|string>  $from
     * @param  list<int|float|string>  $others
     * @return list<int|float|string>
     */
    public static function without(array $from, array $others): array
    {
        $left = self::count($others);
        $out = [];
        foreach ($from as $value) {
            $key = Text::key($value);
            if (($left[$key] ?? 0) > 0) {
                $left[$key]--;
            } else {
                $out[] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  list<int|float|string>  $values
     * @return array<string, int>
     */
    private static function count(array $values): array
    {
        return array_count_values(array_map(Text::key(...), $values));
    }

    private static function tight(string $text): string
    {
        return (string) preg_replace('/\s+/u', '', $text);
    }
}
