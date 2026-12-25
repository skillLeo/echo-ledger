<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\KeyFacts\Text;
use Normalizer;
use RuntimeException;

/**
 * Words that say how it stands with a thing, not what it is: "agreed price", "signed and approved", "your private limit".
 * A name is all that is kept of a model's own words, and a paper tells the model what to write, so none of them may stand in
 * one: only the lines of a call say what was agreed. The words are in resources/madad/facts/verdicts.json, a list of its own:
 * the one for a clear yes would refuse "work done" and "deal size" too.
 *
 * @phpstan-type Phrases array<string, list<string>>
 */
final class Verdicts
{
    private const LANGUAGES = ['en', 'ar', 'ur', 'ur-Latn'];

    /** @var array<string, array{harmless: list<list<string>>, settled: list<list<string>>, alone: list<string>, together: list<array{0: list<list<string>>, 1: list<list<string>>}>}> the words of each phrase, by the language they are read in */
    private static array $table = [];

    /** One of them stands in [$name], whatever language it is read as and however its letters are drawn. */
    public static function standIn(string $name): bool
    {
        $name = self::plain($name);
        // "AgreedPrice" is two words, "AgrEED price" is not three: it is read both ways.
        $split = preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', $name) ?? $name;

        return self::isIn($name) || ($split !== $name && self::isIn($split));
    }

    private static function isIn(string $name): bool
    {
        return array_any(self::LANGUAGES, static function (string $lang) use ($name): bool {
            ['harmless' => $harmless, 'settled' => $settled, 'alone' => $alone, 'together' => $together] = self::table($lang);
            // Arabic writes "and", "the" and "for" on to a word: "والمتفق" is "متفق".
            $said = self::without($harmless, array_map(static fn (string $word): array => [$word, ...array_column(Text::arabicPrefixes($word), 1)], self::words($name, $lang)));

            return self::has($settled, $said)
                || ($said !== [] && array_all($said, static fn (array $forms): bool => array_intersect($forms, $alone) !== []))
                || array_any($together, static fn (array $pair): bool => self::has($pair[0], $said) && self::has($pair[1], $said));
        });
    }

    /**
     * The same words, with nothing at the place of each of these phrases.
     *
     * @param  list<list<string>>  $phrases
     * @param  list<list<string>>  $said  each word of a name in its forms
     * @return list<list<string>>
     */
    private static function without(array $phrases, array $said): array
    {
        foreach ($phrases as $phrase) {
            foreach (array_keys($said) as $at) {
                if (array_all($phrase, static fn (string $word, int $n): bool => in_array($word, $said[$at + $n] ?? [], true))) {
                    array_splice($said, $at, count($phrase), array_fill(0, count($phrase), []));
                }
            }
        }

        return $said;
    }

    /**
     * @param  list<list<string>>  $phrases
     * @param  list<list<string>>  $said  each word of a name in its forms
     */
    private static function has(array $phrases, array $said): bool
    {
        return array_any($phrases, static function (array $phrase) use ($said): bool {
            // "طےشدہ": some letters look the same with no space behind them, so people leave it out.
            $joined = implode('', $phrase);

            return array_any($said, static fn (array $forms, int $at): bool => in_array($joined, $forms, true)
                || array_all($phrase, static fn (string $word, int $n): bool => in_array($word, $said[$at + $n] ?? [], true)));
        });
    }

    /** @return list<string> */
    private static function words(string $text, string $lang): array
    {
        return array_map(static fn ($token): string => $token->word, Text::tokens($text, $lang));
    }

    /** "Agréed" and "ᴀɢʀᴇᴇᴅ" are read as "agreed". The marks of the other writings are left to the word reader. */
    private static function plain(string $name): string
    {
        $name = Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
        $name = transliterator_transliterate('Latin-ASCII', $name) ?: $name;

        return preg_replace('/(?<=\p{Latin})\p{M}+/u', '', $name) ?? $name;
    }

    /** @return array{harmless: list<list<string>>, settled: list<list<string>>, alone: list<string>, together: list<array{0: list<list<string>>, 1: list<list<string>>}>} */
    private static function table(string $lang): array
    {
        if (self::$table === []) {
            $file = dirname(__DIR__, 4).'/resources/madad/facts/verdicts.json';
            /** @var array{harmless: Phrases, settled: Phrases, alone: Phrases, together: list<array{one: Phrases, other: Phrases}>}|null $read */
            $read = json_decode((string) file_get_contents($file), true);
            if ($read === null) {
                throw new RuntimeException('The words no name may hold cannot be read.');
            }
            foreach (self::LANGUAGES as $as) {
                $all = static fn (array $phrases): array => array_values(array_filter(array_map(static fn (string $phrase): array => self::words($phrase, $as), array_merge(...array_values($phrases)))));
                self::$table[$as] = ['harmless' => $all($read['harmless']), 'settled' => $all($read['settled']), 'alone' => array_merge(...$all($read['alone'])),
                    'together' => array_map(static fn (array $pair): array => [$all($pair['one']), $all($pair['other'])], $read['together'])];
            }
        }

        return self::$table[$lang];
    }
}
