<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\KeyFacts\Phrases;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * What the words of a line may say when it has a value: what the value is for, and never the value itself. It stands beside
 * them, and only it goes into the memory. "5,000 SAR" in the words of a line of 5,000 is one step from "5,000 SAR, not agreed
 * yet", and no list knows every word that takes a price back. For the same reason such a line gets no other words later, only
 * another value (Body::withChanges).
 *
 * - An amount and a percent never stand in the words, a day and an hour not when the line has its own. A line without them may
 *   say "Sunday to Thursday, 9 to 5".
 * - "Tomorrow" is another day for everybody who reads it later: never. Urdu کل in front of a price is "in total".
 * - A number alone ("iPhone 15") is fine, but not one that can be read as the price. Beside an amount only units and things in
 *   the plural make a count of it: "4,000 cartons", and not "4000 design".
 * - "The price is not agreed" and "cancelled" beside a value take it back.
 * - In doubt the words are refused: whoever wrote them can write them plainer.
 *
 * The words are read by the same reader as a call (KeyFacts).
 *
 * @phpstan-import-type Value from Body
 */
final class PageSays
{
    /** A smaller number with nothing counted behind it is a part of a name, when it is also far from the amount. */
    private const SMALL = 100;

    /** So many times more or less than the amount of the line, and a number can still be meant as it. */
    private const NEAR = 10;

    /** "1,000 gold business cards": so many words behind a number are looked at. */
    private const WORDS_OF_A_THING = 3;

    /** A number of so many digits that the reader could not read can be a price: "4000/5000 SAR". A smaller one is "A4" or "mp3". */
    private const DIGITS = 3;

    /** "At 16.00" can be the hour, and our reader knows it only for a number. */
    private const HOUR_WITH_A_DOT = '/^\p{Nd}{1,2}[.٫]\p{Nd}{2}$/u';

    private const KEPT = 500;

    /** @var array<string, list<Fact>> */
    private static array $read = [];

    /** A coin's name with a slip in it ("4000 riyls") is looked for from this length on: shorter ones are near too many words. */
    private const COIN_LETTERS = 4;

    /** Arabic writes "the", "for" and "and" into the next word, and nobody counts such a word: 4000 للموقع, 4000 لتصميم الموقع. */
    private const ARABIC_THE = '/^[وفبك]?ال|^و?لل/u';

    private const ARABIC_FOR = '/^[لو]\p{L}{3}/u';

    /** @var array<string, array{price: Phrases, no_thing: array<string, true>, thing: array<string, true>, total: array<string, true>, takes_back: Phrases, takes_back_from: list<string>, the_deal: Phrases, the_deal_from: list<string>, not: Phrases, leaves_out: Phrases, leans: array<string, true>, coins: list<string>}> by language */
    private static array $words = [];

    /**
     * Whether the words of a line say a value beside the one it has, or take it back.
     *
     * @param  array<string, string>  $words  by language
     * @param  Value  $value
     * @param  bool  $isName  a name may hold a word for a price and a "not": "Price without hosting"
     */
    public static function another(array $words, array $value, bool $isName = false): bool
    {
        return array_any($words, static function (string $text, string $lang) use ($value, $isName): bool {
            $facts = self::facts($text, $lang);
            if ($value !== [] && (self::hasUnread($text, $lang, $facts) || self::takesBack($text, $lang, $facts, isset($value['money']) && ! $isName))) {
                return true;
            }
            $lang = self::writtenIn($text, $lang);

            return array_any($facts, static fn (Fact $fact): bool => ! array_all(self::readings($fact), static fn (Fact $one): bool => match ($one->kind) {
                'amount', 'percent', 'date' => false,
                'number' => ! self::canBeMoney($one, $text, $lang, $value) && ! (isset($value['time']) && preg_match(self::HOUR_WITH_A_DOT, $one->text) === 1),
                'code' => ! isset($value['money']) && ! isset($value['time']),
                'weekday', 'month' => ! isset($value['date']),
                'time' => ! isset($value['time']),
                'day' => $one->value === 'kal' && isset(self::words($lang)['total'][self::behind($one, $text, $lang)[0]->word ?? '']),
                default => true,
            }));
        });
    }

    /**
     * What was said, and every other right reading of it: "nine fifty riyals" are 950 and 9.50.
     *
     * @return non-empty-list<Fact>
     */
    private static function readings(Fact $fact): array
    {
        return [$fact, ...array_map(static fn (array $also): Fact => new Fact($also[0], $also[1], start: $fact->start, end: $fact->end), $fact->also)];
    }

    /**
     * Whether a number stands in the words that our reader could not read: "4000/5000 SAR", "1/2 5,000 SAR".
     *
     * @param  list<Fact>  $facts
     */
    private static function hasUnread(string $text, string $lang, array $facts): bool
    {
        $text = preg_replace('~(?<!\p{Nd})24/7(?!\p{Nd})~u', '    ', $text) ?? $text; // support "24/7", by day and by night
        $digits = static fn (Token $token): int => (int) preg_match_all('/\p{Nd}/u', $token->text);

        return array_any(Text::tokens($text, $lang), static fn (Token $token): bool => ($digits($token) >= self::DIGITS || ($digits($token) > 0 && str_contains($token->text, '/')))
            && ! array_any($facts, static fn (Fact $fact): bool => $token->start >= $fact->start && $token->end <= $fact->end));
    }

    /**
     * Whether the words take the value back or make it depend on something: "cancelled", "if the boss says yes", "nobody wants
     * it". Of all the words with a "not" only "no logo" and "without hosting" say what the value is for, and beside a word for a
     * price or for the deal these too are refused: "the price is not agreed", "no price yet".
     *
     * @param  list<Fact>  $facts
     */
    private static function takesBack(string $text, string $lang, array $facts, bool $isPrice): bool
    {
        $isAsked = $isPrice && self::namesAPrice($text, self::writtenIn($text, $lang));

        return array_any(self::readAs($text, $lang), static function (string $as) use ($text, $facts, $isAsked): bool {
            $tokens = Text::tokens($text, $as);
            $words = self::words($as);
            $says = static fn (string $list): bool => array_any($tokens, static fn (Token $token, int $at): bool => $words[$list]->at($tokens, $at) !== null || ($as === 'ar' && $words[$list]->at($tokens, $at, strip: true) !== null)
                || array_any(self::forms($token, $as), static fn (string $form): bool => array_any($words[$list.'_from'], static fn (string $beginning): bool => str_starts_with($form, $beginning))));

            $nots = [...array_filter($facts, static fn (Fact $fact): bool => $fact->kind === 'not'), ...array_filter($tokens, static fn (Token $token, int $at): bool => $words['not']->at($tokens, $at) !== null, ARRAY_FILTER_USE_BOTH)];
            $leftOut = [];
            foreach ($tokens as $at => $token) {
                $last = $at + ($words['leaves_out']->at($tokens, $at)[1] ?? 0) - 1;
                $next = $tokens[$last + 1] ?? null;
                // کے بغیر has its thing in front of it, "without" behind it: "Hosting, no" says no to the hosting.
                if ($last > $at || ($last === $at && $next !== null && trim($next->gap) === '')) {
                    $leftOut[] = [$token->start, $tokens[$last]->end];
                }
            }
            if (array_any($nots, static fn (Fact|Token $not): bool => ! array_any($leftOut, static fn (array $span): bool => $not->start >= $span[0] && $not->end <= $span[1]))) {
                return true;
            }

            return ($isAsked || $says('the_deal')) && ($says('takes_back') || $nots !== []) || isset($words['leans'][end($tokens)->word ?? '']);
        });
    }

    /** @return list<string> the word, and in Arabic also without its "the", "and" and "for" */
    private static function forms(Token $token, string $lang): array
    {
        return [$token->word, ...($lang === 'ar' ? array_column(Text::arabicPrefixes($token->word), 1) : [])];
    }

    /**
     * Whether words that belong to no line, such as the title, say an amount or a percent.
     *
     * @param  array<string, string>  $words
     */
    public static function money(array $words): bool
    {
        return array_any($words, static fn (string $text, string $lang): bool => array_any(self::facts($text, $lang), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'percent'], true)));
    }

    /**
     * Whether somebody can read a number alone as the price: nothing that is counted stands behind it, and it stands beside a
     * word for a price, or on a line with an amount and is no small one. In doubt it can. The same for text, name and note.
     *
     * @param  Value  $value
     */
    private static function canBeMoney(Fact $fact, string $text, string $lang, array $value): bool
    {
        if (! is_numeric($fact->value)) {
            return false;
        }
        $money = isset($value['money'], $value['unit']) ? $value['money'] / 10 ** PageMoney::places((string) $value['unit']) : null;
        if (self::isCounted($fact, $text, $lang, $money !== null)) {
            return false;
        }
        $size = abs($fact->value);

        return self::namesAPrice($text, $lang) || ($money !== null && ($size >= self::SMALL || ($size * self::NEAR >= $money && $size <= $money * self::NEAR)));
    }

    /** Whether a number alone counts something in these words: "in 3 parts", "after 2 visits". In doubt it does. */
    public static function isCount(Fact $fact, string $text, string $lang): bool
    {
        return self::isCounted($fact, $text, self::writtenIn($text, $lang), false);
    }

    /** @return list<Token> the words behind, as far as only spaces and hyphens stand between them */
    private static function behind(Fact $fact, string $text, string $lang): array
    {
        $behind = [];
        foreach (Text::tokens($text, $lang) as $token) {
            if ($token->start >= $fact->end) {
                if (! in_array(trim($token->gap), ['', '-'], true)) {
                    break;
                }
                $behind[] = $token;
            }
        }

        return $behind;
    }

    /**
     * Whether a thing that is counted stands behind a number. Beside an amount it stands directly behind it and is a unit or a
     * plural of the list: "4,000 cartons". Without one an unknown word is a thing too, but not "4000 for" or "4000 riyls".
     */
    private static function isCounted(Fact $fact, string $text, string $lang, bool $isBesideAnAmount): bool
    {
        ['no_thing' => $nothing, 'thing' => $things, 'coins' => $coins] = self::words($lang);
        $behind = array_slice(self::behind($fact, $text, $lang), 0, self::WORDS_OF_A_THING);
        if ($isBesideAnAmount || isset($things[$behind[0]->word ?? ''])) {
            return isset($things[$behind[0]->word ?? '']);
        }
        $isBig = abs((float) $fact->value) >= self::SMALL;
        foreach ($behind as $at => $token) {
            if (preg_match('/^['.Text::LETTER.']{2}/u', $token->word) !== 1 || isset($nothing[$token->word])
                || ($lang === 'ar' && (preg_match(self::ARABIC_THE, $token->text) === 1 || preg_match(self::ARABIC_FOR, $token->text) === 1))) {
                return $at > 0;
            }
            if ($isBig && array_any($coins, static fn (string $coin): bool => Text::oneSlip($coin, $token->word))) {
                return false;
            }
        }

        return $behind !== [];
    }

    private static function namesAPrice(string $text, string $lang): bool
    {
        $words = Text::tokens($text, $lang);
        $price = self::words($lang)['price'];

        return array_any(array_keys($words), static fn (int $at): bool => $price->at($words, $at) !== null || ($lang === 'ar' && $price->at($words, $at, strip: true) !== null));
    }

    /**
     * The words that are written for one language are read in it, and once more as what they look like: somebody types Urdu in
     * Latin letters into the English field.
     *
     * @return list<Fact>
     */
    private static function facts(string $text, string $lang): array
    {
        if (count(self::$read) > self::KEPT) {
            self::$read = [];
        }

        return self::$read[$lang.' '.$text] ??= array_merge(...array_map(static fn (string $as): array => KeyFacts::read($text, $as), self::readAs($text, $lang)));
    }

    /** @return list<string> the languages in which a text is read */
    private static function readAs(string $text, string $lang): array
    {
        return array_values(array_unique([$lang, KeyFacts::guessLang($text)]));
    }

    /**
     * The language whose word lists fit a text. دوں is "I give" in Urdu and لون a colour in Arabic, and folded they are each other's
     * words, so one list is never used for the other language.
     */
    private static function writtenIn(string $text, string $lang): string
    {
        $looks = KeyFacts::guessLang($text);

        return $looks === 'ur' || ($lang === 'en' && $looks === 'ar') ? $looks : $lang;
    }

    /** @return array{price: Phrases, no_thing: array<string, true>, thing: array<string, true>, total: array<string, true>, takes_back: Phrases, takes_back_from: list<string>, the_deal: Phrases, the_deal_from: list<string>, not: Phrases, leaves_out: Phrases, leans: array<string, true>, coins: list<string>} */
    private static function words(string $lang): array
    {
        if (! isset(self::$words[$lang])) {
            $all = static fn (array $lists): array => array_values(array_unique(array_merge(...array_values(array_filter($lists, is_array(...))))));
            $folded = static fn (array $words): array => array_fill_keys(array_map(static fn (string $word): string => Text::fold($word, $lang), $words), true);
            // Words in Latin letters stand in every text; Arabic and Urdu ones only in their own.
            $of = static fn (string $name): array => $all(array_intersect_key(PageWords::table()[$name], ['en' => 0, 'ur-Latn' => 0, $lang => 0]));
            ['units' => $units, 'when' => $when, 'not_in' => $notIn, 'meaning' => $meaning] = Book::data();
            $phrases = static fn (array $words): Phrases => new Phrases(array_combine($words, $words), $lang, $notIn);
            $isBeginning = static fn (string $word): bool => str_ends_with($word, '*');
            $whole = static fn (array $words): array => array_values(array_filter($words, static fn (string $word): bool => ! $isBeginning($word)));
            $beginnings = static fn (array $words): array => array_map(static fn (string $word): string => Text::fold(rtrim($word, '*'), $lang), array_values(array_filter($words, $isBeginning)));
            $price = $all(array_intersect_key($units['late_money'], ['price_before' => 0, 'price_behind' => 0]));
            self::$words[$lang] = [
                'price' => $phrases($price),
                'no_thing' => $folded([...$of('no_thing_counted'), ...$all(array_column($units['small_money'], 'words'))]),
                'thing' => $folded($of('thing_counted')),
                'total' => $folded($all($when['kal_total'])),
                'takes_back' => $phrases($whole($of('takes_back'))),
                'takes_back_from' => $beginnings($of('takes_back')),
                'not' => $phrases($all(array_intersect_key($meaning['negation'], ['en' => 0, 'ur-Latn' => 0, $lang => 0]))),
                'leaves_out' => $phrases($of('leaves_out')),
                'leans' => $folded($of('leans')),
                'the_deal' => $phrases($whole($of('the_deal'))),
                'the_deal_from' => $beginnings($of('the_deal')),
                'coins' => array_values(array_filter(array_map(strval(...), array_keys($folded($all($units['currency'])))), static fn (string $coin): bool => ! str_contains($coin, ' ') && mb_strlen($coin) >= self::COIN_LETTERS)),
            ];
        }

        return self::$words[$lang];
    }
}
