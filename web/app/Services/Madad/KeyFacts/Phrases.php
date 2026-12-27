<?php

namespace App\Services\Madad\KeyFacts;

/** Finds the longest known phrase that starts at a token. */
final class Phrases
{
    /** @var array<string, list<array{0: list<string>, 1: mixed}>> first word => [words, value], longest first */
    private array $byFirst = [];

    /**
     * @param  array<string|int, mixed>  $table  phrase => value
     * @param  array<string, list<int|string>>  $notIn  language => words that are not phrases of it
     */
    public function __construct(array $table, string $lang, array $notIn)
    {
        $other = array_fill_keys(array_map('strval', $notIn[$lang] ?? []), true);
        foreach ($table as $phrase => $value) {
            $phrase = (string) $phrase;
            if (isset($other[$phrase])) {
                continue;
            }
            $key = array_map(static fn (Token $t): string => $t->word, Text::tokens($phrase, $lang));
            if ($key === []) {
                $key = [Text::fold($phrase, $lang)];
            }
            $this->byFirst[$key[0]][] = [$key, $value];
        }
        foreach ($this->byFirst as &$rows) {
            usort($rows, static fn (array $a, array $b): int => count($b[0]) <=> count($a[0]));
        }
    }

    /**
     * The phrase at token [$i]: [value, number of tokens], or null. [$strip]: also after an Arabic prefix.
     *
     * @param  list<Token>  $toks
     * @return array{0: mixed, 1: int}|null
     */
    public function at(array $toks, int $i, bool $strip = false): ?array
    {
        $first = $toks[$i]->word ?? null;
        if ($first === null) {
            return null;
        }
        $forms = [$first];
        if (str_ends_with($first, "'s")) { // tomorrow's meeting
            $forms[] = substr($first, 0, -2);
        }
        if ($strip) {
            foreach (Text::arabicPrefixes($first) as [, $rest]) {
                $forms[] = $rest;
            }
        }
        $left = count($toks) - $i;
        foreach ($forms as $word) {
            foreach ($this->byFirst[$word] ?? [] as [$key, $value]) {
                $n = count($key);
                if ($n > $left) {
                    continue;
                }
                for ($k = 1; $k < $n; $k++) {
                    if ($toks[$i + $k]->word !== $key[$k]) {
                        continue 2;
                    }
                }

                return [$value, $n];
            }
        }

        return null;
    }
}
