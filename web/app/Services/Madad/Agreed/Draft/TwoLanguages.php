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

    /**
     * Words that turn round what follows and that the reader does not know as a "not" (عدم إرسال, من دون استضافة, "unlimited", غیر محدود),
     * and a "no" that only makes a limit ("no later than", لا يقل عن): Bounds looks at that one. "دون 5,000" is below it.
     */
    private const NOT = [
        'en' => [
            '/\bno later than\b/ui' => 'by', '/\b(?:no|not) more than\b/ui' => 'at most', '/\b(?:no|not) (?:less|fewer) than\b/ui' => 'at least',
            '/\bun(?!ited\b|loaded\b|packed\b|locked\b|veiled\b|der)(?=\p{L}{2,}(?:ed|able|ible)\b|paid\b|sold\b|known\b|safe\b|clear\b)/ui' => 'not ',
            '/\b(?:forbidden|prohibited)\b/ui' => 'not', '/\bnon-?(?=(?:refundable|returnable|transferable|binding|smoking|working)\b)/ui' => 'not ', '/\bin(?=(?:complete|active|valid|correct)\b)/ui' => 'not ',
        ],
        'ar' => [
            '/(?<!\p{L})(?:ما\s+)?(?:لا|ما)\s+(?:[يت]زيد\s+(?:عن|على)|[يت]تجاوز)(?!\p{L})/u' => 'حتى', '/(?<!\p{L})(?:ما\s+)?(?:لا|ما)\s+[يت]قل\s+عن(?!\p{L})/u' => 'على الأقل',
            '/(?<!\p{L})(?:في\s+)?موعد\s+[أا]قصاه(?!\p{L})/u' => 'حتى', '/(?<!\p{L})(?:بلا|بدون)\s+حدود?(?!\p{L})|(?<!\p{L})لامحدود/u' => 'لا محدود',
            '/(?<!\p{L})([وفبل]?)(?:عدم|ممنوعة?)(?!\p{L})/u' => '$1لا', '/(?<!\p{L})(?:من\s+)?(و?)دون(?!\p{L})(?!\s*\p{Nd})/u' => '$1بدون',
        ],
        'ur' => [
            '/(?<!\p{L})سے\s+زیادہ\s+نہیں(?!\p{L})/u' => 'زیادہ سے زیادہ', '/(?<!\p{L})سے\s+کم\s+نہیں(?!\p{L})/u' => 'کم از کم',
            '/(?<!\p{L})(?:لا(?=محدود)|نا(?=قابل|مکمل|منظور|کافی|درست|جائز|ممکن|موجود)|(?:عدم|ممنوع|منع)(?!\p{L})|غیر(?!\p{L}|\s+ملکی)|ان\s?(?=لی?می?ٹڈ))/u' => 'نہیں ',
        ],
    ];

    /** "Unlimited changes" and "no changes" have one "not" each. As [plain] leaves the words. */
    private const UNLIMITED = '/\b(?:not limited|no limits?|without (?:a )?limits?|limitless)\b|(?<!\p{L})(?:(?:غير|لا|بدون)\s+(?:ال)?محدود|نہیں\s+(?:محدود|لی?می?ٹڈ)|(?:حد|لمٹ) کے بغیر)/ui';

    private const PARTS_OF_DAY = [
        'en' => ['/\bmornings?\b/ui', '/\b(?:evenings?|nights?|tonight)\b/ui'],
        'ar' => ['/(?<!\p{L})[وبف]?(?:ال)?(?:صباح|صبح)(?:ًا|اً|ا)?(?!\p{L})/u', '/(?<!\p{L})[وبف]?(?:ال)?(?:مساء|ليل|ليلة)(?:ً|ًا|اً|ا)?(?!\p{L})/u'],
        'ur' => ['/(?<!\p{L})صبح(?!\p{L})/u', '/(?<!\p{L})(?:شام|رات)(?!\p{L})/u'],
    ];

    private const ONLY = ['en' => '/\b(?:only|solely)\b/i', 'ar' => '/(?<!\p{L})(?:فقط|حصرًا|حصرا)(?!\p{L})/u', 'ur' => '/(?<!\p{L})(?:صرف|فقط|محض)(?!\p{L})/u'];

    /** These can say "only", and "but" or "now" as well. */
    private const PERHAPS_ONLY = '/\bjust\b|(?<!\p{L})بس(?!\p{L})/ui';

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

    /**
     * What is different in a line as a draft keeps it. Words in one language only are read by both people as they are.
     *
     * @param  array<string, string>  $label  by language
     * @param  array<string, string>  $text  by language
     * @param  list<array<string, string>>  $people
     * @return list<string>
     */
    public static function inLine(array $label, array $text, array $people = []): array
    {
        $fields = array_filter(['label' => $label, 'text' => $text], static fn (array $words): bool => count($words) === 2);
        $languages = array_keys(array_merge(...array_values($fields)));
        if (count($languages) !== 2) {
            return $languages === [] ? [] : ['languages'];
        }
        [$first, $second] = array_map(static fn (string $language): string => self::line(array_map(static fn (array $words): string => $words[$language] ?? '', $fields)), $languages);

        return self::differ($first, $languages[0], $second, $languages[1], $people);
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
        [$first, $second] = [self::plain($first, $firstLang), self::plain($second, $secondLang)];
        $different = [];
        [$often, $otherOften] = [HowOften::of($first, $firstLang), HowOften::of($second, $secondLang)];
        foreach (KeyFacts::compare($first, $second, $firstLang, $secondLang) as $doubt) {
            // The last word of یہ قیمت میں شامل نہیں is an answer for the reader, so the "not" is looked for below.
            $isOften = $doubt->kind === 'per' && $often !== [] && $often === $otherOften;
            if ($doubt->kind !== 'not' && ! $isOften && ! self::isNoDay($doubt, $first, $firstLang, $second, $secondLang)) {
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
        if ($often !== $otherOften) {
            $different[] = 'per';
        }
        if (preg_match(self::UNLIMITED, $first) !== preg_match(self::UNLIMITED, $second)) {
            $different[] = 'limit';
        }
        if (OneOrTwo::differ($first, $firstLang, $second, $secondLang)) {
            $different[] = 'number';
        }
        if (WeOrYou::differ($first, $firstLang, $second, $secondLang)) {
            $different[] = 'who';
        }
        [$part, $otherPart] = [self::partOfDay($first, $firstLang), self::partOfDay($second, $secondLang)];
        if ($part !== null && $otherPart !== null && $part !== $otherPart) {
            $different[] = 'time';
        }
        if (HowOften::isOtherLength($first, $firstLang, $second, $secondLang)) {
            $different[] = 'duration';
        }
        if (Bounds::differ($first, $firstLang, $second, $secondLang)) {
            $different[] = 'limit';
        }
        if (self::isTurnedPair($first, $firstLang, $second, $secondLang)) {
            $different[] = 'number';
        }
        if (! in_array(null, $only = [self::isOnly($first, $firstLang), self::isOnly($second, $secondLang)], true) && $only[0] !== $only[1]) {
            $different[] = 'only';
        }
        if (NamesInBoth::differ($first, $firstLang, $second, $secondLang, $people)) {
            $different[] = 'name';
        }

        return array_values(array_unique($different));
    }

    /** The words as the reader of facts knows them. */
    private static function plain(string $text, string $lang): string
    {
        $not = self::NOT[$lang] ?? [];

        return (string) preg_replace([self::BEFORE, self::HOUR, ...array_keys($not)], ['$1', '$1 $2 بجے', ...array_values($not)], $text);
    }

    /** Whether a text says "only"; null: nobody can tell. */
    private static function isOnly(string $text, string $lang): ?bool
    {
        return preg_match(self::ONLY[$lang] ?? self::ONLY['en'], $text) === 1 ? true : (preg_match(self::PERHAPS_ONLY, $text) === 1 ? null : false);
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

    /**
     * "3 pages in 2 languages" is not "صفحتان في 3 لغات". Arabic hides a two in the end of a word, so the reader lets it pass there; but it
     * must stand on the same side of the other number.
     */
    private static function isTurnedPair(string $first, string $firstLang, string $second, string $secondLang): bool
    {
        if ($firstLang !== 'ar' && $secondLang !== 'ar') {
            return false;
        }
        [$arabic, $other, $lang] = $firstLang === 'ar' ? [$first, $second, $secondLang] : [$second, $first, $firstLang];
        $numbers = static fn (string $text, string $lang): array => array_values(array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => $fact->kind === 'number'));
        [$there, $here] = [$numbers($other, $lang), $numbers($arabic, 'ar')];
        $two = array_find_key($there, static fn (Fact $fact): bool => $fact->value === 2);
        if ($two === null || count($there) !== 2 || count($here) !== 1 || $here[0]->value === 2) {
            return false;
        }
        $pairs = array_values(array_filter(Text::tokens($arabic, 'ar'), static fn (Token $word): bool => preg_match('/\p{L}{3}(?:تان|تين)$/u', $word->text) === 1));
        $pairs = $pairs ?: array_values(array_filter(Text::tokens($arabic, 'ar'), static fn (Token $word): bool => preg_match('/\p{L}{3}(?:ان|ين)$/u', $word->text) === 1));

        // Where the two is not found for sure, nobody knows what it counts.
        return count($pairs) !== 1 || ($pairs[0]->start < $here[0]->start) !== ($two === 0);
    }

    /** @return 'morning'|'evening'|null null: it says neither, or both */
    private static function partOfDay(string $text, string $lang): ?string
    {
        $is = array_map(static fn (string $words): bool => preg_match($words, $text) === 1, self::PARTS_OF_DAY[$lang] ?? self::PARTS_OF_DAY['en']);

        return $is[0] === $is[1] ? null : ($is[0] ? 'morning' : 'evening');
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
