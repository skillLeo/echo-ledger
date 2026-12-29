<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use App\Services\Madad\Pack\SameName;
use RuntimeException;

/**
 * Whether two languages of a line name somebody or something else. Whether two names in two alphabets are one says SameName,
 * and in doubt they are not; a small word that only sounds like one is none (SmallWords). In Latin letters a name is told from
 * its capital, in Arabic and Urdu from the list of names (names.json) without those that are ordinary words too: "نور" is light,
 * and "كامل" is full. A person of the page is known whatever their name looks like. What has another name in each language (Egypt, WhatsApp) stands in two_languages.json.
 */
final class NamesInBoth
{
    /** "PDF" and "VAT" are written out in the other language: they count only when it has such a word of its own. */
    private const SHORT = '/^\p{Lu}{2,5}s?$/u';

    /** The capital of these says nothing. */
    private const NO_NAME = ['i', 'ok', 'mr', 'mrs', 'ms', 'dr', 'al', 'el', 'the', 'eng'];

    /** @var array{latin: array<string, true>, arabic: array<string, true>, ordinary: array<string, true>, called: list<array<string, list<string>>>, no_urdu: array<string, true>}|null */
    private static ?array $lists = null;

    /** What only people do, and no word for several things: "Phone calls" and "Logo designs" name nobody. */
    private const DOES = '/^(?:sends|pays|brings|delivers|gives|comes|buys|picks|collects|prepares|writes|installs)$/';

    /** What a thing does too: "Price includes the hosting", "Work will start on Sunday". */
    private const THING_DOES = '/^(?:be|is|was|has|ha[vs]e?|not|start|begin|end|take|include|cover|cost|need|come|go|open|close|work|run|stay|show|arrive|mean|contain|last|finish|remain|depend)s?$/';

    private const TO_SOMETHING = '/^(?:the|an?|his|her|our|your|my|their|its?|them|us|you|me|all|every|\p{Nd}+)$/u';

    /** Words of the grammar itself: "We will send", "Two visits a week". No language has more of them. */
    private const NOBODY = '/^(?:we|you|they|this|that|these|those|there|here|which|what|when|where|how|then|and|or|but|if|not|no|all|both|some|any|every|only|also|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)$/';

    /** Who does it without a name. */
    private const SOMEBODY = ['he', 'she', 'it', 'who', 'client', 'customer', 'buyer', 'seller', 'supplier', 'owner', 'tenant', 'landlord', 'worker', 'driver', 'technician', 'designer', 'developer', 'manager', 'accountant', 'lawyer', 'doctor', 'teacher', 'team', 'company', 'firm', 'shop', 'store', 'office', 'factory', 'bank', 'everybody', 'everyone', 'somebody', 'someone', 'nobody', 'each', 'one', 'brother', 'sister', 'father', 'mother', 'son', 'daughter', 'wife', 'husband', 'friend', 'partner'];

    /** @param  list<array<string, string>>  $people  the names of the people of the page, each by language */
    public static function differ(string $first, string $firstLang, string $second, string $secondLang, array $people = []): bool
    {
        [$first, $second] = [self::withoutValues($first, $firstLang), self::withoutValues($second, $secondLang)];
        foreach ($people as $person) {
            $of = static fn (string $text, string $lang): string => self::without($text, $lang, array_values($person), inAnyLetters: true);
            [$firstLeft, $secondLeft] = [$of($first, $firstLang), $of($second, $secondLang)];
            $isNamed = [$firstLeft !== $first, $secondLeft !== $second];
            // "Lina sends us the photos": who surely stands in both is not looked for in "لنا" as well.
            if ($isNamed[0] !== $isNamed[1] || (! $isNamed[0] && (self::isInDoubt($first, $firstLang, $person) || self::isInDoubt($second, $secondLang, $person)))) {
                return true;
            }
            [$first, $second] = [$firstLeft, $secondLeft];
        }
        foreach (self::lists()['called'] as $names) {
            $of = static fn (string $text, string $lang): string => self::without($text, $lang, array_merge(...array_values($names)));
            [$firstLeft, $secondLeft] = [$of($first, $firstLang), $of($second, $secondLang)];
            if ($firstLeft !== $first && $secondLeft !== $second) {
                [$first, $second] = [$firstLeft, $secondLeft];
            } elseif (self::hasCalled($first, $names['en']) || self::hasCalled($second, $names['en'])) {
                return true;
            }
        }

        return self::isMissing($first, $firstLang, $second, $secondLang) || self::isMissing($second, $secondLang, $first, $firstLang);
    }

    /** "Thursday" and the "US" of "US dollars" have a capital too, and what they say is compared as a value. */
    private static function withoutValues(string $text, string $lang): string
    {
        foreach (array_reverse(KeyFacts::read($text, $lang)) as $fact) {
            if (in_array($fact->kind, ['weekday', 'month', 'date', 'day', 'amount', 'prayer'], true) && $fact->start >= 0) {
                $text = mb_substr($text, 0, $fact->start).'…'.mb_substr($text, $fact->end);
            }
        }

        return $text;
    }

    /** Whether a name of [$text] stands in [$other] in no way of writing it. */
    private static function isMissing(string $text, string $lang, string $other, string $otherLang): bool
    {
        $there = Text::tokens($other, $otherLang);

        return array_any(self::names($text, $lang, $other), static fn (string $name): bool => ! array_any(array_keys($there), static fn (int $at): bool => self::isHere($name, $there, $at, $otherLang) === true));
    }

    /**
     * Whether the word at [$at] is [$name], in any letters and in every way that it can be a name. null: it is, or it is a small word.
     *
     * @param  list<Token>  $words
     */
    private static function isHere(string $name, array $words, int $at, string $lang, bool $asWritten = false, bool $hasRest = false): ?bool
    {
        $word = $words[$at];
        $is = array_map(static function (string $form) use ($name, $words, $at, $lang, $hasRest): ?bool {
            $isSameLetters = self::isLatin($name) === self::isLatin($form);
            $sounds = match (true) {
                $isSameLetters => Text::fold($name) === Text::fold($form),
                self::isLatin($name) => SameName::is($name, $form),
                default => SameName::is($form, $name),
            };

            return $sounds && ! ($isSameLetters && self::isLatin($name)) ? SmallWords::isName($words, $at, $form, $lang, $isSameLetters, $hasRest) : $sounds;
        }, $word->latin || $asWritten ? [$word->text] : self::forms($word));

        return in_array(true, $is, true) ? true : (in_array(null, $is, true) ? null : false);
    }

    /**
     * Whether a name of one or more words begins at [$at], in any letters. null: nobody can tell it from small words.
     *
     * @param  list<string>  $name
     * @param  list<Token>  $words
     */
    private static function isAllHere(array $name, array $words, int $at, string $lang): ?bool
    {
        if ($name === [] || $at + count($name) > count($words)) {
            return false;
        }
        $alone = array_map(static fn (string $one, int $n): ?bool => self::isHere($one, $words, $at + $n, $lang, $n > 0), $name, array_keys($name));
        $sure = count(array_keys($alone, true, true));
        $is = array_map(static fn (string $one, int $n): ?bool => self::isHere($one, $words, $at + $n, $lang, $n > 0, hasRest: $sure > ($alone[$n] === true ? 1 : 0)), $name, array_keys($name));

        return in_array(false, $is, true) ? false : (in_array(null, $is, true) ? null : true);
    }

    /**
     * Whether something stands there that is one of these names or a small word, and nobody can tell which.
     *
     * @param  array<string, string>  $names
     */
    private static function isInDoubt(string $text, string $lang, array $names): bool
    {
        $words = Text::tokens($text, $lang);

        return array_any($names, static fn (string $name): bool => array_any(array_keys($words), static fn (int $at): bool => self::isAllHere(array_column(Text::tokens($name, $lang), 'text'), $words, $at, $lang) === null));
    }

    /** @return list<string> the words that are surely a name */
    private static function names(string $text, string $lang, string $other): array
    {
        $names = [];
        $words = Text::tokens($text, $lang);
        foreach ($words as $at => $word) {
            if (! $word->latin) {
                $form = array_find(self::forms($word), static fn (string $form): bool => isset(self::lists()['arabic'][$form]) && ! ($lang === 'ur' && isset(self::lists()['no_urdu'][$form])));
                $names = $form === null ? $names : [...$names, $form];

                continue;
            }
            $isFirst = $at === 0 || preg_match('/[.!?:;،۔؟؛\n]/u', $word->gap) === 1;
            // "Sanjay sends the photos": who does something is somebody, also at the beginning.
            $isWho = $lang === 'en' && self::isDoing($words, $at + 1) && preg_match('/^\p{Lu}\p{Ll}/u', $word->text) === 1 && ! isset(self::lists()['ordinary'][$word->word]) && ! in_array($word->word, self::SOMEBODY, true) && preg_match(self::NOBODY, mb_strtolower($word->text)) !== 1;
            $isShort = preg_match(self::SHORT, $word->text) === 1;
            $isName = match (true) {
                preg_match('/^\p{L}/u', $word->text) !== 1 || in_array($word->word, self::NO_NAME, true) => false,
                isset(self::lists()['latin'][$word->word]) && preg_match('/^\p{Lu}/u', $word->text) === 1 => true,
                $isWho => true,
                $isShort => $lang !== 'en' || preg_match('/\p{Lu}{2}/u', $other) === 1,
                preg_match('/^\p{Ll}+\p{Lu}|^\p{Lu}\p{Ll}+\p{Lu}/u', $word->text) === 1 => mb_strlen($word->text) > 3, // iPhone, WhatsApp, and not kW
                default => ! $isFirst && preg_match('/^\p{Lu}\p{Ll}/u', $word->text) === 1 && ! isset(self::lists()['ordinary'][$word->word]) && ! self::isHeading($words, $at),
            };
            $names = $isName ? [...$names, $word->text] : $names;
        }

        return $names;
    }

    /**
     * Whether somebody does something there: "sends", "checks the design", "will send". Who it is stands in front, and a word that nobody
     * knows is taken for a name: the other language must have it too, or the owner looks at the line.
     *
     * @param  list<Token>  $words
     */
    private static function isDoing(array $words, int $at): bool
    {
        [$verb, $next] = [$words[$at]->text ?? '', $words[$at + 1]->text ?? ''];
        $isOne = trim($words[$at + 1]->gap ?? '.') === ''; // "Two languages, 80 pages" is no sentence

        return trim($words[$at]->gap ?? '.') === '' && match (true) {
            preg_match(self::DOES, $verb) === 1 => true,
            preg_match('/^(?:will|must|shall|should|can)$/', $verb) === 1 => preg_match('/^\p{Ll}+$/u', $next) === 1 && preg_match(self::THING_DOES, $next) !== 1,
            default => preg_match('/^\p{Ll}+[^s\P{Ll}]s$/u', $verb) === 1 && preg_match(self::THING_DOES, $verb) !== 1 && $isOne && preg_match(self::TO_SOMETHING, $next) === 1,
        };
    }

    /**
     * "Mobile App Design": each word of this part has a capital, so a capital names nobody. "Delivery to Gulberg" has only one more.
     *
     * @param  list<Token>  $words
     */
    private static function isHeading(array $words, int $at): bool
    {
        $isMark = static fn (Token $word): bool => preg_match('/[.!?:;,\n]/u', $word->gap) === 1;
        [$from, $to] = [$at, $at + 1];
        while ($from > 0 && ! $isMark($words[$from])) {
            $from--;
        }
        while ($to < count($words) && ! $isMark($words[$to])) {
            $to++;
        }
        $long = array_filter(array_slice($words, $from, $to - $from), static fn (Token $word): bool => mb_strlen($word->text) > 3);

        return count($long) > 2 && array_all($long, static fn (Token $word): bool => preg_match('/^\p{Lu}/u', $word->text) === 1);
    }

    /** @return list<string> the word as it can be a name: "لخالد" is also "خالد" */
    private static function forms(Token $word): array
    {
        $text = (string) preg_replace('/['.Text::MARKS.']/u', '', $word->text);
        $bare = array_map(static fn (array $form): string => mb_substr($text, mb_strlen($form[0])), Text::arabicPrefixes($text));

        // The mark on "سلمیٰ" says that it ends in an "a".
        return [$word->text, $text, ...array_values(array_filter($bare, static fn (string $form): bool => mb_strlen($form) >= 2))];
    }

    /**
     * Whether one of these names stands there with its capital. Only so: "شام" is Syria and the evening.
     *
     * @param  list<string>  $names
     */
    private static function hasCalled(string $text, array $names): bool
    {
        return preg_match('/(?<!\p{L})(?:'.implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names)).')(?!\p{L})/u', $text) === 1;
    }

    /**
     * The text without a name.
     *
     * @param  list<string>  $names
     * @param  bool  $inAnyLetters  "James" is also "جيمس"
     */
    private static function without(string $text, string $lang, array $names, bool $inAnyLetters = false): string
    {
        $words = Text::tokens($text, $lang);
        foreach ($names as $name) {
            $of = array_column(Text::tokens($name, $lang), 'text');
            $isAsWritten = static fn (Token $word, int $n): bool => array_any($word->latin || $n > 0 ? [$word->text] : self::forms($word), static fn (string $form): bool => Text::fold($form) === Text::fold($of[$n]));
            foreach (array_keys($words) as $at) {
                $here = array_slice($words, $at, count($of));
                $is = $inAnyLetters ? self::isAllHere($of, $words, $at, $lang) === true : $of !== [] && count($here) === count($of) && array_all($here, $isAsWritten);
                if ($is) {
                    $end = end($here)->end;

                    return self::without(mb_substr($text, 0, $here[0]->start).'…'.mb_substr($text, $end), $lang, $names, $inAnyLetters);
                }
            }
        }

        return $text;
    }

    private static function isLatin(string $word): bool
    {
        return preg_match('/\p{Latin}/u', $word) === 1;
    }

    /** @return array{latin: array<string, true>, arabic: array<string, true>, ordinary: array<string, true>, called: list<array<string, list<string>>>, no_urdu: array<string, true>} */
    private static function lists(): array
    {
        if (self::$lists === null) {
            $names = json_decode((string) @file_get_contents(dirname(__DIR__, 5).'/resources/madad/data/names.json'), true);
            $both = json_decode((string) @file_get_contents(dirname(__DIR__, 5).'/resources/madad/words/two_languages.json'), true);
            if (! isset($names['common_names'], $names['urdu_names'], $names['names_and_words'], $names['urdu_words'], $names['rare_words'], $names['never_the_same'], $names['one_name'], $names['ordinary_words'], $both['called'], $both['no_names'], $both['no_names_in_urdu'])) {
                throw new RuntimeException('The names for the page after a call are missing or broken.');
            }
            $spellings = array_merge([], ...array_map(static fn (string $all): array => explode(' ', $all), array_merge($names['one_name'], ...$names['never_the_same'])));
            // Of the spellings only the lists of names count: "قديم" stands there as a name too, and is "old".
            $arabic = array_diff_key(array_flip([...$names['common_names'], ...$names['urdu_names']]), array_flip([...$names['names_and_words'], ...$names['urdu_words'], ...$names['rare_words'], ...$both['no_names']]));
            // A word that code writes in a line is no name, whatever its capital says: "Website Design".
            $own = array_map(static fn (array $one): string => implode(' ', (array) $one['en']), [...$both['things'], ...$both['lines'], ...$both['counted']['lines']]);
            preg_match_all('/\p{L}{3,}/u', mb_strtolower(implode(' ', $own)), $written);
            $ordinary = [...array_flip($names['ordinary_words']), ...array_flip($written[0])];
            $latin = array_diff_key(array_flip(array_map(mb_strtolower(...), array_filter($spellings, self::isLatin(...)))), $ordinary);
            self::$lists = ['latin' => array_fill_keys(array_keys($latin), true), 'arabic' => array_fill_keys(array_keys($arabic), true), 'ordinary' => array_fill_keys(array_keys($ordinary), true), 'called' => $both['called'], 'no_urdu' => array_fill_keys($both['no_names_in_urdu'], true)];
        }

        return self::$lists;
    }
}
