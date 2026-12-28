<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Orders;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * What a claim is about: a topic the project has, or a new one. The name of a new one is all that is ever kept of a model's
 * own words, so it can only name a thing: a few words, no number, nothing that tells anybody to do something, and nothing
 * that says how it stands with it ([Verdicts]). The words people use for it are cut out of our own lines.
 */
final readonly class NamedTopic
{
    private const LANGUAGES = ['en' => '\p{Latin}', 'ar' => '\p{Arabic}', 'ur' => '\p{Arabic}'];

    /** The letters of a word for it: people mix the writings. */
    private const LETTERS = '\p{Latin}|\p{Arabic}';

    /** Urdu writes this sign, which nobody sees, between two letters that do not join. It stands nowhere else in a name. */
    private const JOINER = '(?<=\p{Arabic}|\p{M})\x{200C}(?=\p{Arabic})';

    private const MAX_WORDS = 4;

    private const MAX_JOINERS = 3;

    private const MAX_LETTERS = 40;

    /** So many words for it are looked for, and so many kept in each language. */
    private const MAX_ASKED = 12;

    private const MAX_SYNONYMS = 8;

    /**
     * @param  string|null  $id  null: a new one
     * @param  array<string, string>  $names  by language
     * @param  array<string, list<string>>  $words  what people say for it, by language
     * @param  bool  $isWork  it is work on what it is called: the "contract" of a translator is its translation
     */
    private function __construct(public ?string $id, public string $kind, public array $names, public array $words, public bool $isWork = false) {}

    /** @param  array{id: string, kind: string, names: array<string, string>, words: array<string, list<string>>, ...}  $topic */
    public static function known(array $topic): self
    {
        return new self($topic['id'], $topic['kind'], $topic['names'], $topic['words']);
    }

    /**
     * @param  array<array-key, mixed>  $names  by language, as a model wrote them
     * @param  array<array-key, mixed>  $words  what the source calls it, as a model wrote it
     * @param  list<Line>  $lines  the source
     * @return self|null null when no name is left that may be kept, or none of its words stands in the source
     */
    public static function fresh(string $kind, array $names, array $words, array $lines): ?self
    {
        $kept = [];
        foreach (self::LANGUAGES as $language => $script) {
            $name = self::clean($names[$language] ?? null);
            if (self::isName($name, $script)) {
                $kept[$language] = $name;
            }
        }
        $said = self::said(array_values(array_filter([...array_values($kept), ...array_slice($words, 0, self::MAX_ASKED)], is_string(...))), $lines);

        return $kept === [] || $said === [] || ! in_array($kind, Gates::KINDS, true) ? null : new self(null, $kind, $kept, $said);
    }

    public function asWork(): self
    {
        return new self($this->id, $this->kind, $this->names, $this->words, true);
    }

    /** @return list<string> its names and the words for it, in every language */
    public function all(): array
    {
        return array_values(array_unique([...array_values($this->names), ...array_merge(...array_values($this->words))]));
    }

    /**
     * One of [$words] is a name of this topic or a word for it.
     *
     * @param  list<string>  $words
     */
    public function hasAny(array $words): bool
    {
        $fold = static fn (string $word): string => Text::fold(trim($word));

        return array_intersect(array_map($fold, $words), array_map($fold, $this->all())) !== [];
    }

    /** Both have the same name: in English when both have one, because «الموقع» is the website and the place. */
    public function isCalled(self $other): bool
    {
        $both = array_intersect_key($this->names, $other->names);
        $names = isset($both['en']) ? ['en' => $both['en']] : $both;

        return array_filter($names, static fn (string $name, string $language): bool => Text::fold($name) === Text::fold($other->names[$language]), ARRAY_FILTER_USE_BOTH) !== [];
    }

    /**
     * A few words of letters only, no number, nothing that tells anybody to do something and nothing that says a thing is
     * settled, in whatever way the joiners in it are read.
     */
    private static function isName(string $name, string $script): bool
    {
        $readings = self::readings($name);

        return preg_match('/^(?:'.$script.'|\p{M})+(?:(?:[ \'’&\/-]|'.self::JOINER.')(?:'.$script.'|\p{M})+)*$/u', $name) === 1
            && $readings !== [] && preg_match('/'.Orders::UNSEEN.'/u', $readings[0]) !== 1
            && mb_strlen($name, 'UTF-8') <= self::MAX_LETTERS && preg_match_all('/[^\s\/-]+/u', $readings[count($readings) - 1]) <= self::MAX_WORDS
            && array_all($readings, static fn (string $reading): bool => ! Orders::isOne(new Line(ref: '', text: $reading)) && self::hasNoNumber($reading) && ! Verdicts::standIn($reading));
    }

    /**
     * Each joiner can hold one word together or stand between two: all ways to read the name, from none of them between two
     * words to every one of them.
     *
     * @return list<string> none when it has more of them than any name has
     */
    private static function readings(string $name): array
    {
        $parts = preg_split('/'.self::JOINER.'/u', $name) ?: [$name];
        if (count($parts) > self::MAX_JOINERS + 1) {
            return [];
        }
        $readings = [array_shift($parts)];
        foreach ($parts as $part) {
            $readings = [...array_map(static fn (string $reading): string => $reading.$part, $readings), ...array_map(static fn (string $reading): string => $reading.' '.$part, $readings)];
        }

        return $readings;
    }

    /** "The monthly care" has none: how often something comes is a part of its name. */
    private static function hasNoNumber(string $text): bool
    {
        return array_all(KeyFacts::read($text, KeyFacts::guessLang($text)), static fn (Fact $fact): bool => $fact->kind === 'per');
    }

    /**
     * Those of [$words] that stand in the lines, spelled as they are there; without what Arabic writes on to them ("للموقع").
     * A word must be fit for a name, and a line that gives the machine orders gives no words.
     *
     * @param  list<string>  $words
     * @param  list<Line>  $lines
     * @return array<string, list<string>>
     */
    private static function said(array $words, array $lines): array
    {
        $said = [];
        foreach ($words as $word) {
            $word = self::clean($word);
            if (! self::isName($word, self::LETTERS)) {
                continue;
            }
            foreach ($lines as $at => $line) {
                $lang = $line->lang();
                [$from, $to] = Words::places([$word], $line->text, $lang)[0] ?? [0, 0];
                if ($to === 0 || Orders::holds($lines, $at)) {
                    continue;
                }
                $there = mb_substr($line->text, $from, $to - $from, 'UTF-8');
                $said[$lang][Text::fold($word)] ??= mb_strtolower(Text::fold($there) === Text::fold($word) ? $there : $word, 'UTF-8');
                break;
            }
        }

        return array_map(static fn (array $of): array => array_slice(array_values($of), 0, self::MAX_SYNONYMS), $said);
    }

    private static function clean(mixed $name): string
    {
        return is_string($name) ? trim((string) preg_replace('/\s+/u', ' ', $name)) : '';
    }
}
