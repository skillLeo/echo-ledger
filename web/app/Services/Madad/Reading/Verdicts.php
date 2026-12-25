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

    /** @var array{settled: list<string>, together: list<array{0: list<string>, 1: list<string>}>}|null */
    private static ?array $table = null;

    /** One of them stands in [$name], whatever language it is read as and however its letters are drawn. */
    public static function standIn(string $name): bool
    {
        $name = self::plain($name);
        ['settled' => $settled, 'together' => $together] = self::table();

        return self::has($settled, $name)
            || array_any($together, static fn (array $pair): bool => self::has($pair[0], $name) && self::has($pair[1], $name));
    }

    /** @param  list<string>  $phrases */
    private static function has(array $phrases, string $name): bool
    {
        return array_any(self::LANGUAGES, static function (string $lang) use ($phrases, $name): bool {
            $said = self::words($name, $lang);

            return array_any($phrases, static fn (string $phrase): bool => self::holds($said, self::words($phrase, $lang)));
        });
    }

    /**
     * [$phrase] stands in [$said]. Arabic writes "and", "the" and "for" on to a word: "والمتفق" is "متفق".
     *
     * @param  list<string>  $said
     * @param  list<string>  $phrase
     */
    private static function holds(array $said, array $phrase): bool
    {
        for ($from = 0; $from + count($phrase) <= count($said); $from++) {
            if (array_all($phrase, static fn (string $word, int $at): bool => $said[$from + $at] === $word || in_array($word, array_column(Text::arabicPrefixes($said[$from + $at]), 1), true))) {
                return $phrase !== [];
            }
        }

        return false;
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

    /** @return array{settled: list<string>, together: list<array{0: list<string>, 1: list<string>}>} */
    private static function table(): array
    {
        if (self::$table === null) {
            $file = dirname(__DIR__, 4).'/resources/madad/facts/verdicts.json';
            /** @var array{settled: Phrases, together: list<array{one: Phrases, other: Phrases}>}|null $read */
            $read = json_decode((string) file_get_contents($file), true);
            if ($read === null) {
                throw new RuntimeException('The words no name may hold cannot be read.');
            }
            $all = static fn (array $phrases): array => array_merge(...array_values($phrases));
            self::$table = ['settled' => $all($read['settled']), 'together' => array_map(static fn (array $pair): array => [$all($pair['one']), $all($pair['other'])], $read['together'])];
        }

        return self::$table;
    }
}
