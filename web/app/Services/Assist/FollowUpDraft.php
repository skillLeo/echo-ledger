<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Models\AssistPrep;

/**
 * The follow-up message after a client or boss call (plan CA-B7, V23-30): a short, plain message from the person to the
 * other side, saying what was shown, what was agreed, the next date and what is needed. The report's model writes it;
 * this keeps only what the call holds: a sentence with a number or a name that is not in the call's words (the
 * transcript, the facts, the summary and the prep's own fields) is left out, and so is a line of the parts. Names
 * include a capitalised first word that is not a usual opener; amounts count in digits or words; a day, a month or a
 * relative date ("tomorrow", "agle hafte") must have been said; the next date's words must all be in the transcript.
 */
final class FollowUpDraft
{
    /** The meeting types that get a follow-up message: a call with a client or with the boss. */
    public const MEETING_TYPES = ['boss', 'existing_client', 'new_client'];

    public const MESSAGE_CHARS = 800;

    public const LINE_CHARS = 200;

    public const LINES = 6;

    /** Whether a session from [$prep] gets a follow-up message: a live call (never Practice) with a client or the boss. */
    public static function wanted(?AssistPrep $prep, bool $practice): bool
    {
        return ! $practice && $prep instanceof AssistPrep && in_array($prep->meeting_type, self::MEETING_TYPES, true);
    }

    /**
     * The model's follow-up as it is kept, or null when nothing grounded is left of its message.
     *
     * @param  string  $source  every word the call holds (the draft may use only these numbers, names and dates)
     * @param  string|null  $transcript  what was said in the call (the next date must be in it), [$source] when null
     * @return array{message: string, shown: list<string>, agreed: list<string>, next_date: string, needed: list<string>}|null
     */
    public static function clean(mixed $data, string $source, ?string $transcript = null): ?array
    {
        $data = is_array($data) ? $data : [];
        $knownWords = mb_strtolower(AssistPrepBuild::normalDigits($source));
        $known = [...AssistPrepBuild::numbersIn($source), ...self::numberWordsIn($knownWords)];
        $grounded = fn (string $text): bool => self::grounded($text, $known, $knownWords);
        $text = fn (mixed $v, int $max): string => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        $lines = fn (mixed $v): array => array_values(array_slice(array_filter(
            array_map(fn (mixed $line): string => $text($line, self::LINE_CHARS), is_array($v) ? $v : []),
            fn (string $line): bool => $line !== '' && $grounded($line),
        ), 0, self::LINES));

        // Line by line (a greeting, the body, the sign-off), each sentence on its own.
        $kept = [];
        foreach (preg_split('/\R/u', $text($data['message'] ?? '', self::MESSAGE_CHARS * 2)) ?: [] as $line) {
            $kept[] = implode(' ', array_filter(self::sentences($line), $grounded));
        }
        $message = trim((string) preg_replace("/\n{3,}/u", "\n\n", implode("\n", $kept)));
        if (! self::hasWords($message)) {
            return null;
        }
        $date = $text($data['next_date'] ?? '', 100);

        return [
            'message' => mb_substr($message, 0, self::MESSAGE_CHARS),
            'shown' => $lines($data['shown'] ?? []),
            'agreed' => $lines($data['agreed'] ?? []),
            'next_date' => $date !== '' && $grounded($date) && self::allSaid($date, $transcript ?? $source) ? $date : '',
            'needed' => $lines($data['needed'] ?? []),
        ];
    }

    /** Words that open a sentence without being a name. */
    private const OPENERS = ['hi', 'hello', 'hey', 'dear', 'thanks', 'thank', 'we', "we're", "we've", "we'll", 'i', "i'm", "i'll", "i've", "i'd",
        'please', 'could', 'can', 'would', 'will', 'let', "let's", 'here', "here's", 'this', 'that', 'the', 'these', 'those', 'it', "it's",
        'as', 'also', 'just', 'so', 'sure', 'great', 'good', 'best', 'regards', 'kind', 'looking', 'happy', 'glad', 'once', 'when', 'if',
        'after', 'before', 'our', 'my', 'you', 'your', 'yes', 'no', 'okay', 'ok', 'all', 'and', 'but', 'then', 'next', 'meanwhile', 'quick',
        'there', 'what', 'everything', 'for', 'from', 'with', 'to', 'on', 'in', 'at', 'by', 'see', 'speak', 'talk', 'hope', 'have', 'feel',
        'cheers', 'warm', 'many', 'shukriya', 'salam', 'assalam', 'assalamualaikum', 'main', 'hum', 'aap', 'ji', 'jee', 'sir', 'madam'];

    /** Days, months and relative dates (English, Roman Urdu and Urdu): each one the draft names must be in the call. */
    private const DATE_WORDS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'january', 'february', 'march',
        'april', 'june', 'july', 'august', 'september', 'october', 'november', 'december', 'tomorrow', 'tonight', 'yesterday', 'weekend',
        'next week', 'next month', 'next year', 'this week', 'end of the month', 'end of month', 'month end', 'end of the week', 'end of week',
        'kal', 'parson', 'parsoon', 'agle hafte', 'agla hafta', 'agle haftay', 'agle mahine', 'agla mahina', 'is hafte', 'mahine ke aakhir',
        'mahine ke akhir', 'کل', 'پرسوں', 'اگلے ہفتے', 'اگلا ہفتہ', 'اگلے مہینے', 'مہینے کے آخر', 'پیر', 'منگل', 'بدھ', 'جمعرات', 'جمعہ', 'اتوار'];

    /** Amounts in words, with their value; a scale word ("thousand", "lakh") must be said as it is. */
    private const NUMBER_WORDS = ['two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
        'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17,
        'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70,
        'eighty' => 80, 'ninety' => 90, 'teen' => 3, 'char' => 4, 'paanch' => 5, 'panch' => 5, 'saat' => 7, 'aath' => 8, 'das' => 10,
        'bees' => 20, 'pachas' => 50, 'pachaas' => 50];

    private const SCALE_WORDS = ['hundred', 'thousand', 'million', 'billion', 'lakh', 'lac', 'crore', 'karor', 'sau', 'hazar', 'hazaar', 'arab',
        'سو', 'ہزار', 'لاکھ', 'کروڑ', 'ارب'];

    /**
     * Whether a sentence holds only what the call said: its numbers (in digits or words), its scale words, its names
     * (a capitalised word inside it, and its first word unless that is a usual opener), and its days, months and
     * relative dates.
     *
     * @param  list<string>  $known  the call's numbers
     */
    private static function grounded(string $text, array $known, string $knownWords): bool
    {
        $lower = mb_strtolower(AssistPrepBuild::normalDigits($text));
        if (array_diff([...AssistPrepBuild::numbersIn($text), ...self::numberWordsIn($lower)], $known) !== []) {
            return false;
        }
        foreach ([...self::SCALE_WORDS, ...self::DATE_WORDS] as $word) {
            if (self::hasWord($lower, $word) && ! self::hasWord($knownWords, $word)) {
                return false;
            }
        }
        // "May" only as a month, next to a day's number.
        if (preg_match('/\b\d{1,2}(?:st|nd|rd|th)?\s+May\b|\bMay\s+\d/u', $text) === 1 && ! self::hasWord($knownWords, 'may')) {
            return false;
        }
        $names = AssistPrepBuild::namesIn($text);
        foreach (self::sentences($text) as $sentence) {
            $first = preg_split('/[^\p{L}\p{M}\p{N}\'’-]+/u', $sentence, -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
            $first = (string) preg_replace('/[\'’]s$/u', '', trim($first, "'’-"));
            if (preg_match('/^\p{Lu}\p{Ll}/u', $first) === 1 && ! in_array(mb_strtolower($first), self::OPENERS, true)) {
                $names[] = $first;
            }
        }

        return array_filter($names, fn (string $name): bool => ! self::hasWord($knownWords, $name)) === [];
    }

    /** @return list<string> the values of the amounts [$lower] writes in words */
    private static function numberWordsIn(string $lower): array
    {
        $found = [];
        foreach (self::NUMBER_WORDS as $word => $value) {
            if (self::hasWord($lower, $word)) {
                $found[] = (string) $value;
            }
        }

        return $found;
    }

    /** Whether every word of [$date] (but "on", "by", "the" and the like) was said in [$transcript]. */
    private static function allSaid(string $date, string $transcript): bool
    {
        $said = mb_strtolower(AssistPrepBuild::normalDigits($transcript));
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower(AssistPrepBuild::normalDigits($date)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_filter($words, fn (string $w): bool => ! in_array($w, ['on', 'by', 'the', 'at', 'of', 'in', 'a', 'an', 'before', 'until', 'ko', 'tak'], true)
            && ! self::hasWord($said, $w)) === [];
    }

    /** @return list<string> */
    private static function sentences(string $text): array
    {
        return preg_split('/(?<=[.!?\x{06D4}\x{061F}])\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** A message is worth keeping when it says something beyond a greeting: at least four words. */
    private static function hasWords(string $message): bool
    {
        return count(preg_split('/[^\p{L}\p{M}\p{N}]+/u', $message, -1, PREG_SPLIT_NO_EMPTY) ?: []) >= 4;
    }

    /** Whether [$haystack] (lower case) holds [$word] as a whole word. */
    private static function hasWord(string $haystack, string $word): bool
    {
        return preg_match('/(?<![\p{L}\p{M}\p{N}])'.preg_quote(mb_strtolower($word), '/').'(?![\p{L}\p{M}\p{N}])/u', $haystack) === 1;
    }
}
