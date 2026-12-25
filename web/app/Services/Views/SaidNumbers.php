<?php

declare(strict_types=1);

namespace App\Services\Views;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\NoteCheck;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;
use App\Stt\ScriptCheck;
use Illuminate\Support\Facades\Log;
use IntlChar;
use Throwable;

/**
 * The numbers and days of a text a model wrote about a call (an answer of Ask, a summary, an email), against what was said:
 * sentence by sentence, each against the lines it names when it names some. A sentence with a number, amount, percent,
 * date, time, weekday, month, "tomorrow" or code that is not there gets a sign behind it, or is left out where a text leaves
 * the house. There, what cannot be checked is left out too.
 *
 * Two numbers nobody said are no doubt: one that stands in the question, unless the lines named for it say another one,
 * and a sum, a difference or a product of two numbers that stand in the text and were said.
 *
 * In a call whose language the word lists do not know only digits are compared, against all lines.
 */
final class SaidNumbers
{
    /** Behind a sentence somebody has to check. */
    public const VERIFY = '(verify)';

    /** The same in a text in Urdu letters. */
    public const VERIFY_URDU = '(تصدیق کریں)';

    /** Days the word lists have no name for, by the words of every language: each has to stand in a line under one of them. */
    private const SPANS = [
        '/\b(?:weekend)\b|ویک ?اینڈ|نهاية الأسبوع|نهاية الاسبوع|الويكند/iu',
        '/\bend of (?:the |this |next )?week\b|\b(?:is |agle )?haft[ae]y? ke (?:aa?khir|end)\b|ہفتے کے آخر|(?:نهاية|آخر|اخر) (?:هذا )?(?:الأسبوع|الاسبوع)/iu',
        '/\bend of (?:the |this |next )?month\b|\bmonth[- ]end\b|\bmahin[ae]y? ke (?:aa?khir|end)\b|مہینے کے آخر|(?:نهاية|آخر|اخر) (?:هذا )?الشهر/iu',
        '/\bend of (?:the |this |next )?year\b|\byear[- ]end\b|\bsaal ke (?:aa?khir|end)\b|سال کے آخر|(?:نهاية|آخر|اخر) (?:هذه )?السنة|نهاية العام/iu',
        '/\bthis week\b|\bisi? haft[ae]y?\b|اسی? ہفتے|(?:هذا|هال)\s?(?:الأسبوع|الاسبوع|أسبوع|اسبوع)/iu',
        '/\bthis month\b|\bisi? mahin[ae]y?\b|اسی? مہینے|(?:هذا|هال)\s?(?:الشهر|شهر)/iu',
    ];

    /**
     * Shares and gifts in words, for the email: each has to stand in a line, under one of its words or as what follows here.
     * "Two and a half" and "half an hour" are numbers.
     */
    private const SHARES = [
        '/(?<!and a )(?<!and )\b(?:half|halves)\b(?! (?:an? |past|hour|day|year))|\b(?:aadh[aeio]?|adh[ae])\b(?! ghant)|آدھ[اےی](?! گھنٹ)|(?<![\p{L}])(?:ال|بال|لل)?نصف?(?!\p{L})(?! ساعة)/iu' => '/50 ?%|٥٠ ?٪|\b(?:fifty|pachaa?s) (?:percent|per cent|fi ?sad)|پچاس فیصد|خمس(?:ين|ون) (?:بالم|في الم)/iu',
        '/\bthirds?\b|\btihai\b|تہائی|(?<!\p{L})(?:ال)?ثلث/iu' => '/\b33/u',
        '/\bquarters?\b(?! (?:past|to))|\bchauthai\b|چوتھائی|(?<!\p{L})(?:ال)?ربع(?!\p{L})(?! ساعة)/iu' => '/25 ?%|٢٥ ?٪|\bpaao?\b|پاؤ|\btwenty[- ]five percent/iu',
        '/\b(?:double|twice|dugn[aei]|do ?gun[aei]|duguni)\b|دگن[اےی]|ضعف|مضاعف|الدبل/iu' => '/\b2x\b/iu',
        '/\b(?:triple|tri?gun[aei]|teen ?gun[aei])\b|تین گنا|ثلاثة أضعاف/iu' => '/\b3x\b/iu',
        '/\b(?:for free|free of charge|muft|at no (?:extra )?(?:cost|charge))\b|مفت|مجان[اًي]|ببلاش/iu' => '/\bfree\b|\b(?:no|without) (?:extra )?(?:cost|charge)|بلاش|مجان|بدون (?:مقابل|رسوم)|علينا/iu',
    ];

    /** "Thank you for the call today": the day of the call itself, which nobody says in it. */
    private const THANKS = '/\b(?:thank\w*|good to|great to|nice to|pleasure|enjoyed|shukriya)\b|شكر|سعد|شکریہ/iu';

    private readonly NoteCheck $check;

    /** @var array<int, string> the letters and digits of each line in one piece, for what is written with both */
    private array $runs = [];

    /** @var array<string, true>|null the numbers written with digits in the lines and in the question */
    private ?array $digits = null;

    /** @var array{0: string, 1: list<array{int|float, bool}>}|null of the text checked last */
    private ?array $amounts = null;

    /**
     * @param  list<string>  $lines  everything the text may rest on; a line that is not sure is given as ''
     * @param  string|null  $language  of the lines; null: told line by line
     * @param  string  $written  the language of the text: "en", "roman_urdu", "ur" or "ar"
     * @param  list<string>  $names  names that may hold a number of their own ("Speaker 2")
     * @param  string  $asked  the question, if the text answers one
     * @param  bool  $advice  the text tells what could be said: NoteCheck
     * @param  list<string>|null  $days  the lines that prove a day, when they are more than those that prove a number
     */
    public function __construct(private readonly array $lines, private readonly ?string $language, public readonly string $written, array $names = [], private readonly string $asked = '', bool $advice = false, private readonly ?array $days = null)
    {
        $this->check = new NoteCheck($lines, $language, $written, $names, $advice);
    }

    /**
     * For a text whose language nobody noted: told by its letters. A line with a number the engine was not sure of, or
     * with a sign to check of its own, proves nothing.
     *
     * @param  list<string>  $lines
     * @param  string|null  $spoken  the language of the lines; null: told line by line
     * @param  string|null  $latin  the language of a text in Latin letters: "en" or "roman_urdu"; null: told by its words
     * @param  list<string>  $names
     */
    public static function of(array $lines, ?string $spoken, string $text, ?string $latin = null, array $names = [], string $asked = '', bool $advice = false): self
    {
        $written = match (true) {
            ScriptCheck::counts($text)['arabic'] > 0 => $spoken === 'ar' || KeyFacts::guessLang($text) === 'ar' ? 'ar' : 'ur',
            default => $latin ?? (KeyFacts::guessLang($text) === 'ur-Latn' ? 'roman_urdu' : 'en'),
        };

        $words = array_map(static fn (string $line): string => self::isSigned($line) ? '' : SureWords::withoutMarkers($line), $lines);

        // A line with a number the engine was not sure of still says its day.
        return new self(array_map(static fn (string $line, string $said): string => SureWords::isSure($line, $spoken) ? $said : '', $lines, $words), $spoken, $written, $names, $asked, $advice, $words);
    }

    /**
     * [$text] with the sign behind each sentence that has something to check.
     *
     * @param  list<array{start: int, end: int, lines: list<int>}>  $sources  which part of the text (characters) names which lines
     * @param  string|null  $sign  null: the word in the letters of the text
     */
    public function signed(string $text, array $sources = [], ?string $sign = null): string
    {
        $sign ??= $this->written === 'ur' ? self::VERIFY_URDU : self::VERIFY;
        $text = mb_scrub($text);
        $out = $before = '';
        foreach (self::sentences($text) as [$sentence, $start]) {
            [$near, $before] = [$before.$sentence, $sentence];
            if (self::isSigned($sentence) || str_contains($sentence, $sign) || $this->isSaid($sentence, $near, fn (): array => $this->linesOf($text, $sources, $start, $start + mb_strlen($sentence)))) {
                $out .= $sentence;

                continue;
            }
            // In front of what ends the sentence: "It is 50,000 (verify)."
            preg_match('/^(.*?)([.!?؟۔…]*\s*)$/su', $sentence, $m);
            $out .= $m[1].' '.$sign.$m[2];
        }

        return $out;
    }

    /**
     * [$text] without the sentences that have something to check, and those sentences. It goes to somebody else, so what cannot
     * be checked goes out too.
     *
     * @return array{text: string, left_out: list<string>}
     */
    public function without(string $text): array
    {
        $text = mb_scrub($text);
        $kept = $before = '';
        $left = [];
        foreach (self::sentences($text) as [$sentence]) {
            if ($this->isSaid($sentence, $before.$sentence, fn (): array => [], leaves: true)) {
                $kept .= $sentence;
                $before = $sentence;
            } else {
                $before = '';
                $left[] = trim($sentence);
                // The end of its line stays: the next paragraph does not move up.
                $kept .= preg_match('/\R\s*$/u', $sentence, $m) === 1 ? $m[0] : '';
            }
        }

        return ['text' => trim((string) preg_replace(['/[ \t]+(\R|$)/u', "/\n{3,}/u"], ['$1', "\n\n"], $kept)), 'left_out' => $left];
    }

    /**
     * @param  string  $near  the sentence and the one before it: only from there may a sum come
     * @param  callable(): list<int>  $from  the lines the sentence names; none: it is checked against all
     * @param  bool  $leaves  the text goes to somebody else
     */
    private function isSaid(string $sentence, string $near, callable $from, bool $leaves = false): bool
    {
        try {
            if (! $this->hasItsCodes($sentence, $leaves)) {
                return false;
            }
            if (! NoteCheck::knows($this->language)) {
                return $this->hasItsDigits($sentence, $leaves);
            }
            $named = $this->withReplies($from());
            $doubts = $this->check->doubtful($sentence, $named !== [] ? $named : array_keys($this->lines));

            return ! ($named !== [] && $this->check->isAnother($sentence, $named)) && ! array_any($doubts, fn (array $d): bool => ! ($d['heard'] === null && $this->isAsked($d['fact'])) && ! $this->isReckoned($d['fact'], $near))
                && $this->hasItsDays($sentence, $leaves);
        } catch (Throwable $e) {
            // Not checked must not look like right. Only what failed: the message could hold words of the call.
            Log::warning('The numbers of a text were not checked', ['error' => $e::class]);

            return ! $leaves && preg_match('/\p{N}/u', $sentence) === 0;
        }
    }

    /** Whether each weekday, month and "next week" of [$sentence], in the email also each share, stands in a line or in the question. */
    private function hasItsDays(string $sentence, bool $leaves): bool
    {
        $lines = [...$this->days ?? $this->lines, $this->asked];
        // Who reads "today" in our own page knows which day that was.
        $ownDay = ! $leaves || preg_match(self::THANKS, $sentence) === 1;
        foreach ($this->check->daysNobodySaid($sentence, $lines) as $day) {
            if (! $ownDay || ! in_array($day->value, $leaves ? ['today', 'yesterday'] : ['today'], true)) {
                return false;
            }
        }

        $isIn = static fn (string $words, string $or = ''): bool => preg_match($words, $sentence) !== 1 || preg_grep($words, $lines) !== [] || ($or !== '' && preg_grep($or, $lines) !== []);

        return array_all(self::SPANS, static fn (string $span): bool => $isIn($span)) && (! $leaves || array_all(self::SHARES, static fn (string $or, string $share): bool => $isIn($share, $or)));
    }

    /**
     * Whether what [$sentence] writes with letters and digits in one piece (an account, an order, Q3) stands in a line. "5pm"
     * and "20k" are numbers. In our own page a name with one digit in it (B2B, MP3) needs no sign.
     */
    private function hasItsCodes(string $sentence, bool $leaves): bool
    {
        preg_match_all('/(?=\p{L}*\p{N})(?=\p{N}*\p{L})[\p{L}\p{N}]+/u', $sentence, $found);
        // Arabic writes "and" and "in" on to the number: و50 is 50.
        $runs = preg_grep('/^\p{Arabic}{1,3}\p{N}+$/u', $found[0], PREG_GREP_INVERT) ?: [];
        $codes = array_filter($runs, static fn (string $run): bool => $leaves || preg_match('/^Q[1-4]$/i', $run) === 1 || preg_match_all('/\p{N}/u', $run) > 1);
        $numbers = $codes === [] ? [] : array_map(static fn (Fact $f): string => $f->text, $this->check->factsOf($sentence));
        foreach ($codes as $code) {
            if (! array_any($numbers, static fn (string $number): bool => str_contains($number, $code)) && ! array_any([...array_keys($this->lines), -1], fn (int $i): bool => str_contains($this->run($i), self::inOnePiece($code)))) {
                return false;
            }
        }

        return true;
    }

    /** The letters and digits of line [$i]; of the question for -1. */
    private function run(int $i): string
    {
        return $this->runs[$i] ??= self::inOnePiece($i < 0 ? $this->asked : $this->lines[$i]);
    }

    private static function inOnePiece(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(Text::fold($text)));
    }

    /**
     * For a call in a language the word lists do not know: whether the numbers [$sentence] has in digits stand in the lines in
     * digits. A text that leaves the house also has no number in words and no day there, for nobody can say where they are from.
     */
    private function hasItsDigits(string $sentence, bool $leaves): bool
    {
        $this->digits ??= array_fill_keys(array_merge(...array_map(self::digitsOf(...), [...$this->lines, $this->asked])), true);
        if (array_any(self::digitsOf($sentence, true), fn (string $number): bool => ! isset($this->digits[$number]))) {
            return false;
        }

        return ! $leaves || (! array_any($this->check->factsOf($sentence), static fn (Fact $f): bool => ! $f->soft && preg_match('/\p{N}/u', $f->text) === 0) && $this->hasItsDays($sentence, true));
    }

    /**
     * The numbers written with digits: 4.500 is 4500 and, where [$once] is false, also 4.5. Of a date like 05.03.2026 each part.
     *
     * @return list<string>
     */
    private static function digitsOf(string $text, bool $once = false): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/', (string) preg_replace_callback('/\p{Nd}/u', static fn (array $m): string => (string) IntlChar::charDigitValue($m[0]), strtr($text, ['٬' => ',', '٫' => '.'])), $found);
        $out = [];
        foreach ($found[0] as $number) {
            $read = Reader::readDigits($number);
            $values = $read === null ? preg_split('/[.,]/', $number) : [$read[0], ...($once ? [] : array_column($read[1], 1))];
            foreach ($values ?: [] as $value) {
                $out[] = Text::key(Text::tidy($value));
            }
        }

        return $out;
    }

    private static function isSigned(string $text): bool
    {
        return str_contains($text, self::VERIFY) || str_contains($text, self::VERIFY_URDU);
    }

    /**
     * The lines, and behind each question the line that answers it: "Final numbers by when?", "The 4th." So too when the
     * question behind a line only goes on with it: "Three lakh for both." "And the time?" "Three months."
     *
     * @param  list<int>  $from
     * @return list<int>
     */
    private function withReplies(array $from): array
    {
        $out = $from;
        foreach ($from as $i) {
            foreach ([$i => '/[?؟]\s*$/u', $i + 1 => '/^\s*(?:[^\s?؟]+\s+){0,2}[^\s?؟]+\s*[?؟]\s*$/u'] as $at => $question) {
                if (isset($this->lines[$at + 1]) && preg_match($question, $this->lines[$at]) === 1) {
                    $out[] = $at + 1;
                }
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    private function isAsked(Fact $fact): bool
    {
        return $this->asked !== '' && array_any($this->check->factsOf($this->asked), static fn (Fact $f): bool => KeyFacts::same($fact, $f));
    }

    /**
     * "2,850 for the pages and 180 for the setup, 3,030 in all": the reader sees where it comes from. Only from [$near]: in a
     * long text some two of its numbers add up to almost any price. A product needs a count: "9 pages for 500 each".
     */
    private function isReckoned(Fact $fact, string $near): bool
    {
        $total = Text::number($fact->value);
        if ($total === null || ! in_array($fact->kind, ['amount', 'number'], true)) {
            return false;
        }
        $said = $this->saidAmounts($near);
        foreach ($said as $i => [$a, $aCounts]) {
            foreach (array_slice($said, $i + 1) as [$b, $bCounts]) {
                if (Text::same($a + $b, $total) || Text::same(abs($a - $b), $total) || (($aCounts || $bCounts) && Text::same($a * $b, $total))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<array{int|float, bool}> the amounts and plain numbers of [$text] that were said, and whether each is a plain one */
    private function saidAmounts(string $text): array
    {
        if ($this->amounts === null || $this->amounts[0] !== $text) {
            $doubtful = array_map(static fn (array $d): string => (string) Text::str($d['fact']->value), $this->check->doubtful($text, array_keys($this->lines)));
            $said = [];
            foreach ($this->check->factsOf($text) as $f) {
                $value = Text::number($f->value);
                if ($value !== null && $value > 0 && in_array($f->kind, ['amount', 'number'], true) && ! in_array((string) Text::str($f->value), $doubtful, true)) {
                    $said[] = [$value, $f->kind === 'number'];
                }
            }
            $this->amounts = [$text, $said];
        }

        return $this->amounts[1];
    }

    /**
     * The lines named for the characters [$start] to [$end]; none when a part with a number of its own names none.
     *
     * @param  list<array{start: int, end: int, lines: list<int>}>  $sources
     * @return list<int>
     */
    private function linesOf(string $text, array $sources, int $start, int $end): array
    {
        $lines = [];
        foreach ($sources as $s) {
            if ($s['start'] < $end && $s['end'] > $start) {
                [$from, $to] = [max($s['start'], $start), min($s['end'], $end)];
                if ($s['lines'] === [] && $this->check->factsOf(mb_substr($text, $from, $to - $from)) !== []) {
                    return [];
                }
                array_push($lines, ...$s['lines']);
            }
        }
        sort($lines);

        return array_values(array_unique($lines));
    }

    /** @return list<array{0: string, 1: int}> each sentence with the space behind it, and where it starts */
    private static function sentences(string $text): array
    {
        // Not behind "a.m." or "No." nor inside "2.5".
        $parts = preg_split('/(?<=[!?؟۔…])\s+\K|(?<=\.)(?<!\b[ap]\.m\.)(?<!\bNo\.)\s+\K|\R+\K/ui', $text, -1, PREG_SPLIT_NO_EMPTY);
        $parts = $parts === false ? [$text] : $parts; // too much for the pattern: one long sentence, and never an empty text
        $out = [];
        $at = 0;
        foreach ($parts as $part) {
            $out[] = [$part, $at];
            $at += mb_strlen($part);
        }

        return $out;
    }
}
