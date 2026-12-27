<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * Both people must read the same prices, days, numbers and names, and the same "not", "if" and "maybe". Compared by code from the
 * words themselves; no model is asked. In doubt they are not the same: then the line is written again, or its owner looks.
 */
final class TwoLanguages
{
    /** Signs that turn the letters behind them round: 50 for the eye is 05 for the program. No keyboard writes them. */
    private const TURNS = '/[\x{202a}-\x{202e}]/u';

    /** "Before" in the Gulf: قبل لا يبدأ, قبل ما يبدأ. Neither says "not". */
    private const BEFORE = '/(?<!\p{L})(قبل)\s+(?:لا|ما)(?!\p{L})/u';

    /** "صبح 9 سے رات 11 تک" are hours, also without the word for it. */
    private const HOUR = '/(?<!\p{L})(صبح|دوپہر|شام|رات)\s+(\p{Nd}{1,2})(?=\s+(?:سے|تک)(?!\p{L})|\s*$)/u';

    /** Behind these the Urdu تو only leans on the word: "یہ تو مفت ہے", "ہماری طرف سے تو". Behind a verb it is an "if": "دوبارہ ٹپکا تو". */
    private const NO_VERB = ['میں', 'سے', 'کے', 'کی', 'کا', 'کو', 'نے', 'تک', 'بھی', 'ہی', 'والی', 'والے', 'والا', 'ہم', 'آپ', 'ابھی', 'ہمارا', 'ہماری', 'ہمارے', 'میرا', 'میری', 'میرے', 'اپنا', 'اپنی', 'اپنے', 'یہی', 'وہی', 'یوں', 'ویسے', 'کافی', 'باقی', 'پہلے'];

    /** The last letters of an Urdu verb in front of تو: ہوا, ہوئی, آئے, کریں, ہو. */
    private const VERB_ENDS = '/(?:[اےںو]|[یئ]ی|ی)$/u';

    private const KEPT = 2000;

    /** @var array<string, list<string>> */
    private static array $known = [];

    /**
     * @param  list<array<string, string>>  $people  the names of the people of the page, each by language
     * @return list<string> what is different; empty: nothing
     */
    public static function differ(string $first, string $firstLang, string $second, string $secondLang, array $people = []): array
    {
        $key = json_encode([$first, $firstLang, $second, $secondLang, $people], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (! isset(self::$known[$key])) {
            self::$known = count(self::$known) < self::KEPT ? self::$known : [];
            self::$known[$key] = self::compared($first, $firstLang, $second, $secondLang, $people);
        }

        return self::$known[$key];
    }

    /**
     * What becomes of a line.
     *
     * @param  array<string, array{label?: string, text?: string}>  $words  by language
     * @param  non-empty-list<string>  $languages  of the page
     * @param  list<array<string, string>>  $people
     */
    public static function look(array $words, array $languages, bool $isSecondTry = false, array $people = []): BothSay
    {
        $says = array_map(static fn (string $language): string => self::line($words[$language] ?? []), $languages);
        $isSame = ! in_array('', $says, true) && (count($says) < 2 || self::differ($says[0], $languages[0], $says[1], $languages[1], $people) === []);

        return match (true) {
            $isSame => BothSay::Same,
            $isSecondTry => BothSay::Owner,
            default => BothSay::Again,
        };
    }

    /** @param  array{label?: string, text?: string}  $words */
    public static function line(array $words): string
    {
        return implode('. ', array_filter([Said::squeezed($words['label'] ?? ''), Said::squeezed($words['text'] ?? '')], static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param  list<array<string, string>>  $people
     * @return list<string>
     */
    private static function compared(string $first, string $firstLang, string $second, string $secondLang, array $people): array
    {
        if (preg_match(self::TURNS, $first.$second) === 1) {
            return ['signs'];
        }
        [$first, $second] = [self::plain($first), self::plain($second)];
        $different = [];
        foreach (KeyFacts::compare($first, $second, $firstLang, $secondLang) as $doubt) {
            // The last word of یہ قیمت میں شامل نہیں is an answer for the reader, so the "not" is looked for below.
            if ($doubt->kind !== 'not' && ! self::isNoDay($doubt, $first, $firstLang, $second, $secondLang)) {
                $different[] = $doubt->kind;
            }
        }
        [$halves, $others] = [self::halves($first, $firstLang), self::halves($second, $secondLang)];
        if (array_any($halves, static fn (array $of, int $hour): bool => isset($others[$hour]) && $others[$hour] !== $of && ! in_array('', [...$of, ...$others[$hour]], true))) {
            $different[] = 'time';
        }
        if (self::nots($first, $firstLang) !== self::nots($second, $secondLang)) {
            $different[] = 'not';
        }
        foreach (['if' => self::isIf(...), 'maybe' => Said::isMaybe(...), 'about' => self::isAbout(...)] as $word => $says) {
            if ($says($first, $firstLang) !== $says($second, $secondLang)) {
                $different[] = $word;
            }
        }
        if (NamesInBoth::differ($first, $firstLang, $second, $secondLang, $people)) {
            $different[] = 'name';
        }

        return array_values(array_unique($different));
    }

    private static function plain(string $text): string
    {
        return (string) preg_replace([self::BEFORE, self::HOUR], ['$1', '$1 $2 بجے'], $text);
    }

    /**
     * The half of the day of each hour that says it, by the hour. The reader takes 4 and 16 for one hour, as people talk; but
     * "04:00" on a page is the night, and "16:00" is not.
     *
     * @return array<int, list<string>> am, pm or nothing, when the words leave it open
     */
    private static function halves(string $text, string $lang): array
    {
        $halves = [];
        foreach (KeyFacts::read($text, $lang) as $fact) {
            if ($fact->kind === 'time' && is_int($fact->value)) {
                $isClock = preg_match('/^\p{Nd}{2}[:٫.]\p{Nd}{2}$/u', $fact->text) === 1;
                $halves[$fact->value % 720][] = $fact->unit ?? ($isClock ? ($fact->value >= 720 ? 'pm' : 'am') : '');
            }
        }

        return array_map(static function (array $of): array {
            sort($of);

            return $of;
        }, $halves);
    }

    /** How often a text turns something round. "No logo and no hosting" that became "no logo, and hosting" lost one of two. */
    private static function nots(string $text, string $lang): int
    {
        return count(array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => Said::turns($fact, $text)));
    }

    private static function isIf(string $text, string $lang): bool
    {
        if ($lang !== 'ur' || Said::isIf($text, $lang)) {
            return Said::isIf($text, $lang);
        }
        $words = Text::tokens($text, $lang);
        $noVerb = array_map(static fn (string $word): string => Text::fold($word, 'ur'), self::NO_VERB);

        return array_any($words, static fn (Token $word, int $at): bool => $at > 0 && $word->text === 'تو' && trim($word->gap) === ''
            && ! in_array($words[$at - 1]->word, $noVerb, true) && preg_match(self::VERB_ENDS, $words[$at - 1]->text) === 1);
    }

    /** "Some 20 people" and "کوئی 20 لوگ" say about; "some are left" and "کوئی خرچ نہیں" do not. */
    private static function isAbout(string $text, string $lang): bool
    {
        $words = Text::tokens($text, $lang);

        return array_any(Words::spans('roughly', $text, $lang), static function (array $span) use ($words): bool {
            $said = array_find($words, static fn (Token $word): bool => $word->start === $span[0]);
            if ($said === null || $said->end !== $span[1] || ! in_array(mb_strtolower($said->text), ['some', 'کوئی', 'koi'], true)) {
                return true;
            }
            $next = array_find($words, static fn (Token $word): bool => $word->start >= $span[1]);

            return $next !== null && Text::startsWithDigit($next->word);
        });
    }

    /** اليوم is "today" and "the day", کل is "tomorrow" and "the whole": beside the word for a day, or for a sum, neither names one. */
    private static function isNoDay(Doubt $doubt, string $first, string $firstLang, string $second, string $secondLang): bool
    {
        if ($doubt->kind !== 'day' || ($doubt->first !== null && $doubt->second !== null)) {
            return false;
        }
        [$fact, $text, $lang, $other, $otherLang] = $doubt->first !== null ? [$doubt->first, $first, $firstLang, $second, $secondLang] : [$doubt->second, $second, $secondLang, $first, $firstLang];
        $words = Text::tokens($text, $lang);
        if ($lang === 'ur') {
            $next = array_find($words, static fn (Token $word): bool => $word->start >= $fact->end);
            $sums = array_merge(...array_values(array_filter(Book::data()['when']['kal_total'], is_array(...))));

            return $next !== null && trim($next->text) !== '' && preg_match('/^کل$/u', $fact->text) === 1 && in_array($next->word, array_map(static fn (string $sum): string => Text::fold($sum, 'ur'), $sums), true);
        }

        return $lang === 'ar' && preg_match('/^[وبل]?اليوم$/u', $fact->text) === 1 && array_any(Text::tokens($other, $otherLang), static fn (Token $word): bool => in_array($word->text, ['day', 'Day', 'دن'], true));
    }
}
