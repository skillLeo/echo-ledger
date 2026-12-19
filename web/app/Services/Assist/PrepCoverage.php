<?php

declare(strict_types=1);

namespace App\Services\Assist;

/**
 * "From your prep: 6 of 10 questions came up" (V23-30): which of the prepared questions the other side asked in the
 * call. A prepared question came up when the card showed its answer (a `prepared` suggestion, the relay's own match),
 * or when a question asked in the call shares most of its meaning words with it: of the asked question's words, three
 * quarters are in the prepared one, and the Dice score of the two is at least 0.6 (the relay's prepared-answer rule,
 * without its phrasings; a question of one meaning word matches only the same word alone).
 */
final class PrepCoverage
{
    private const STOP = [
        'the', 'a', 'an', 'and', 'or', 'for', 'of', 'to', 'in', 'on', 'at', 'by', 'with', 'from', 'about', 'as', 'is',
        'are', 'was', 'were', 'be', 'been', 'am', 'do', 'does', 'did', 'have', 'has', 'had', 'can', 'could', 'would',
        'will', 'should', 'may', 'might', 'what', "what's", 'whats', 'when', 'where', 'which', 'who', 'why', 'how',
        'that', 'this', 'these', 'those', 'there', 'their', 'they', 'it', 'its', 'you', 'your', 'me', 'my', 'i', 'we',
        'us', 'our', 'so', 'okay', 'ok', 'um', 'uh', 'well', 'please', 'tell', 'some', 'any', 'much', 'many', 'more',
        'very', 'really', 'just', 'like', 'also', 'now', 'then', 'here', 'kya', 'hai', 'hain', 'ki', 'ka', 'ke', 'ko',
        'aur', 'mein', 'se', 'aap', 'yeh', 'woh', 'bhi', 'کیا', 'ہے', 'ہیں', 'کی', 'کا', 'کے', 'کو', 'اور', 'میں', 'سے', 'آپ',
    ];

    private const MIN_COVERAGE = 0.75;

    private const MIN_SCORE = 0.6;

    /**
     * @param  list<mixed>  $prepared  the prep's questions as stored (each `q`, `answer`; anything else is passed over)
     * @param  list<string>  $asked  the questions asked in the call
     * @param  list<string>  $shown  the answers the card showed as prepared ones
     * @return array{came_up: int, total: int, questions: list<string>}|null null when the prep has no questions
     */
    public static function of(array $prepared, array $asked, array $shown): ?array
    {
        $questions = array_values(array_filter($prepared, fn (mixed $q): bool => is_array($q) && is_string($q['q'] ?? null) && trim($q['q']) !== ''));
        if ($questions === []) {
            return null;
        }
        $shownAnswers = array_flip(array_map(fn (string $s): string => self::plain($s), $shown));
        $came = [];
        foreach ($questions as $question) {
            $answer = is_string($question['answer'] ?? null) ? self::plain($question['answer']) : '';
            $hit = ($answer !== '' && isset($shownAnswers[$answer]))
                || array_filter($asked, fn (string $a): bool => self::score($a, (string) $question['q']) >= self::MIN_SCORE) !== [];
            if ($hit) {
                $came[] = trim((string) $question['q']);
            }
        }

        return ['came_up' => count($came), 'total' => count($questions), 'questions' => $came];
    }

    /** How well [$asked] matches [$prepared], 0 to 1. */
    public static function score(string $asked, string $prepared): float
    {
        $a = self::terms($asked);
        $b = self::terms($prepared);
        if ($a === [] || $b === []) {
            return 0.0;
        }
        // One meaning word ("Tell me about yourself") is too little to go on, unless it is the whole prepared question.
        if (count($a) < 2) {
            return $a === $b ? 1.0 : 0.0;
        }
        $shared = count(array_intersect_key($a, $b));
        if ($shared < self::MIN_COVERAGE * count($a)) {
            return 0.0;
        }

        return 2.0 * $shared / (count($a) + count($b));
    }

    /** @return array<string, true> */
    private static function terms(string $text): array
    {
        static $stop = null;
        $stop ??= array_flip(self::STOP);
        $terms = [];
        foreach (preg_split('/[^\p{L}\p{M}\p{N}\']+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = trim($word, "'");
            if (mb_strlen($word) > 1 && ! isset($stop[$word])) {
                $terms[self::stem($word)] = true;
            }
        }

        return $terms;
    }

    /** A plural, a past or an -ing form folded to its stem (ASCII words only). */
    private static function stem(string $word): string
    {
        foreach (['ing', 'ed', 'es', 's'] as $suffix) {
            if (strlen($word) > strlen($suffix) + 3 && mb_check_encoding($word, 'ASCII') && str_ends_with($word, $suffix)) {
                return substr($word, 0, -strlen($suffix));
            }
        }

        return $word;
    }

    /** An answer as the card shows it and as the prep holds it, compared without marks and spacing. */
    private static function plain(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', str_replace(['**', '__'], '', $text))));
    }
}
