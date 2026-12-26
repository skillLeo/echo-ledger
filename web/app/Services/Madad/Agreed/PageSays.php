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
 * What the words of a line say beside its value. Both stand on the page, and only the value goes into the memory, so words
 * that say "4,000 SAR" beside 5,000 are a page to which nobody can say yes.
 *
 * - An amount, a percent and a date stand in the words only when they are the line's own value.
 * - A weekday, a month and an hour must fit the line's day and hour. A line without them may say "Sunday to Thursday, 9 to 5".
 * - "Tomorrow" is another day for everybody who reads it later: never. Urdu کل in front of a price is "in total".
 * - A number alone ("iPhone 15") is fine, but not one that can be read as the price. Beside an amount only units and things in
 *   the plural make a count of it: "4,000 cartons", and not "4000 design".
 * - Beside its value a line holds no "not", no "if" and no "about", whatever they are meant for: "5,000 SAR, no logo" is two
 *   lines. Only a few whole phrases about the VAT may stand right behind it. Every other excuse let a price through that
 *   nobody had agreed to.
 * - "4 AM" is not 16:00.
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

    /** Signs that ask, that say "about" or "not", that make a sum of the value, or that strike it through. */
    private const SIGNS = '/[?؟~≈≃≅±≠<>≤≥×÷✕✖✗✘❌❎🚫⛔👎½⅓⅔¼¾\x{0335}-\x{0338}]|!=|\p{Nd}\p{Z}*\+|\+\p{Z}*$/u';

    /** A number of so many digits that the reader could not read can be a price: "4000/5000 SAR". A smaller one is "A4" or "mp3". */
    private const DIGITS = 3;

    /** "At 16.00" can be the hour, and our reader knows it only for a number. */
    private const HOUR_WITH_A_DOT = '/^\p{Nd}{1,2}[.٫]\p{Nd}{2}$/u';

    /** People type "isn´t" with whatever their keyboard has. */
    private const APOSTROPHES = ['´', '‘', '’', '‛', 'ʼ', 'ʹ', '′', '＇', '`'];

    private const KEPT = 500;

    /** @var array<string, list<Fact>> */
    private static array $read = [];

    /** A coin's name with a slip in it ("4000 riyls") is looked for from this length on: shorter ones are near too many words. */
    private const COIN_LETTERS = 4;

    /** Arabic writes "the", "for" and "and" into the next word, and nobody counts such a word: 4000 للموقع, 4000 لتصميم الموقع. */
    private const ARABIC_THE = '/^[وفبك]?ال|^و?لل/u';

    private const ARABIC_FOR = '/^[لو]\p{L}{3}/u';

    /** @var array<string, array{price: Phrases, no_thing: array<string, true>, thing: array<string, true>, total: array<string, true>, takes_back: Phrases, takes_back_from: list<string>, the_deal: Phrases, the_deal_from: list<string>, without_vat: Phrases, from: array<string, true>, coins: list<string>}> by language */
    private static array $words = [];

    /**
     * Whether the words of a line say another value than it has.
     *
     * @param  array<string, string>  $words  by language
     * @param  Value  $value
     * @param  bool  $isName  what the line is called stays when its value changes: it says no value at all
     */
    public static function another(array $words, array $value, bool $isName = false): bool
    {
        // What is counted again with each new price is never written out in words.
        $own = isset($value['of']) || isset($value['rest_of']) ? array_diff_key($value, ['money' => 0]) : $value;

        return array_any($words, static function (string $text, string $lang) use ($value, $own, $isName): bool {
            $text = str_replace(self::APOSTROPHES, "'", $text);
            $facts = self::facts($text, $lang);
            $isOwn = static fn (Fact $fact): bool => ! $isName && array_any(self::readings($fact), static fn (Fact $one): bool => self::is($one, $own));
            if ($value !== [] && (self::hasUnread($text, $lang, $facts) || self::takesBack($text, $lang, $facts, array_values(array_filter($facts, $isOwn)), isset($value['money']) && ! $isName))) {
                return true;
            }
            $lang = self::writtenIn($text, $lang);

            return array_any($facts, static fn (Fact $fact): bool => ! $isOwn($fact) && ! array_all(self::readings($fact), static fn (Fact $one): bool => match ($one->kind) {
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
        return [$fact, ...array_map(static fn (array $also): Fact => new Fact($also[0], $also[1], $also[0] === 'number' ? $fact->unit : null, $fact->text, start: $fact->start, end: $fact->end), $fact->also)];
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
     * Whether the words take the value back or make it depend on something: "5,000 SAR, not agreed yet", "about 5,000 SAR",
     * 5000 ریال نہیں دوں گا. They are asked when they say the value, a word for a price, or that something is agreed.
     *
     * @param  list<Fact>  $facts
     * @param  list<Fact>  $own  the ones that say the value
     */
    private static function takesBack(string $text, string $lang, array $facts, array $own, bool $isPrice): bool
    {
        if ($own !== [] && preg_match(self::SIGNS, $text) === 1) {
            return true;
        }
        $isAsked = $own !== [] || ($isPrice && self::namesAPrice($text, self::writtenIn($text, $lang)));

        return array_any(self::readAs($text, $lang), static function (string $as) use ($text, $facts, $own, $isAsked): bool {
            $tokens = Text::tokens($text, $as);
            $words = self::words($as);
            $isArabic = $as === 'ar';
            $says = static fn (string $list, int $at): bool => $words[$list]->at($tokens, $at) !== null || ($isArabic && $words[$list]->at($tokens, $at, strip: true) !== null)
                || array_any(self::forms($tokens[$at], $as), static fn (string $form): bool => array_any($words[$list.'_from'], static fn (string $beginning): bool => str_starts_with($form, $beginning)));
            if (! $isAsked && ! array_any(array_keys($tokens), static fn (int $at): bool => $says('the_deal', $at))) {
                return false;
            }
            $may = [...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $own), ...self::withoutVat($tokens, $own, $words['without_vat'])];
            $isFree = static fn (Token|Fact $one): bool => ! array_any($may, static fn (array $span): bool => $one->start >= $span[0] && $one->end <= $span[1]);
            $hasLength = array_any($facts, static fn (Fact $fact): bool => $fact->kind === 'duration'); // "a week from 14 January"
            $isFrom = static fn (int $at): bool => isset($words['from'][$tokens[$at]->word])
                && array_any($own, static fn (Fact $fact): bool => ($hasLength || in_array($fact->kind, ['amount', 'number'], true)) && $fact->start === ($tokens[$at + 1]->start ?? null));

            return array_any($facts, static fn (Fact $fact): bool => $fact->kind === 'not' && $isFree($fact))
                || array_any($tokens, static fn (Token $token, int $at): bool => $isFree($token) && ($says('takes_back', $at) || $isFrom($at)));
        });
    }

    /**
     * Where "no VAT" stands: right behind the value, or anywhere when the words do not say it.
     *
     * @param  list<Token>  $tokens
     * @param  list<Fact>  $own
     * @return list<array{0: int, 1: int}>
     */
    private static function withoutVat(array $tokens, array $own, Phrases $phrases): array
    {
        $found = [];
        foreach ($tokens as $at => $token) {
            $length = $phrases->at($tokens, $at)[1] ?? 0;
            $before = $tokens[$at - 1] ?? null;
            $isBehind = $own === [] || ($before !== null && array_any($own, static fn (Fact $fact): bool => $before->start >= $fact->start && $before->end <= $fact->end));
            // "5,000 SAR no. VAT later" is no phrase.
            if ($length > 0 && $isBehind && array_all(array_slice($tokens, $at + 1, $length - 1), static fn (Token $next): bool => preg_match('/^\p{Zs}*$/u', $next->gap) === 1)) {
                $found[] = [$token->start, $tokens[$at + $length - 1]->end];
            }
        }

        return $found;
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

    /** @param  Value  $value */
    private static function is(Fact $fact, array $value): bool
    {
        $day = isset($value['date']) ? new \DateTimeImmutable((string) $value['date'], new \DateTimeZone('UTC')) : null;

        return match ($fact->kind) {
            'amount', 'number' => isset($value['money'], $value['unit']) && ($fact->unit === null || Lists::all()->sameMoney($fact->unit, (string) $value['unit']))
                && is_numeric($fact->value) && round($fact->value * 10 ** PageMoney::places((string) $value['unit'])) === (float) $value['money'],
            'percent' => is_numeric($fact->value) && (float) $fact->value === (float) ($value['percent'] ?? -1),
            'date' => $day !== null && (string) $fact->value === implode('-', array_slice(explode('-', $day->format('j-n')), 0, substr_count((string) $fact->value, '-') + 1))
                && ($fact->unit === null || (string) $fact->unit === $day->format('Y')),
            'weekday' => $day !== null && (string) $fact->value === strtolower($day->format('l')),
            'month' => $day !== null && (string) $fact->value === $day->format('n'),
            'time' => is_numeric($fact->value) && isset($value['time']) && self::isHour($fact, self::minutes((string) $value['time'])),
            default => false,
        };
    }

    /** "At 4" can be both, "4 AM" and "04:00" are never 16:00. */
    private static function isHour(Fact $fact, int $minutes): bool
    {
        $half = in_array($fact->unit, ['am', 'pm'], true) ? $fact->unit : (preg_match('/(?<!\p{Nd})[0٠۰]\p{Nd}?\p{Z}?[:.٫]/u', $fact->text) === 1 ? 'am' : null);

        return ((int) $fact->value) % 720 === $minutes % 720 && ($half === null || $half === ($minutes < 720 ? 'am' : 'pm'));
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

    /** @return array{price: Phrases, no_thing: array<string, true>, thing: array<string, true>, total: array<string, true>, takes_back: Phrases, takes_back_from: list<string>, the_deal: Phrases, the_deal_from: list<string>, without_vat: Phrases, from: array<string, true>, coins: list<string>} */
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
            $takesBack = [...$of('takes_back'), ...$all(array_intersect_key($meaning['negation'], ['en' => 0, 'ur-Latn' => 0, $lang => 0]))];
            $price = $all(array_intersect_key($units['late_money'], ['price_before' => 0, 'price_behind' => 0]));
            self::$words[$lang] = [
                'price' => $phrases($price),
                'no_thing' => $folded([...$of('no_thing_counted'), ...$all(array_column($units['small_money'], 'words'))]),
                'thing' => $folded($of('thing_counted')),
                'total' => $folded($all($when['kal_total'])),
                'takes_back' => $phrases($whole($takesBack)),
                'takes_back_from' => $beginnings($takesBack),
                'the_deal' => $phrases($whole($of('the_deal'))),
                'the_deal_from' => $beginnings($of('the_deal')),
                'without_vat' => $phrases($of('without_vat')),
                'from' => $folded($of('from')),
                'coins' => array_values(array_filter(array_map(strval(...), array_keys($folded($all($units['currency'])))), static fn (string $coin): bool => ! str_contains($coin, ' ') && mb_strlen($coin) >= self::COIN_LETTERS)),
            ];
        }

        return self::$words[$lang];
    }

    private static function minutes(string $time): int
    {
        [$hours, $minutes] = array_map(intval(...), explode(':', $time));

        return $hours * 60 + $minutes;
    }
}
