<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

/**
 * Prepared answers in HTTP mode (contract 1.9.0-t, pack 2.1): which of Me's prepared questions the other side asked, as
 * the relay decides it (services/assist-relay/src/text.rs `prepared_score`, `best_prepared`), and the filler words
 * practice feedback counts (`filler_count`). The shared vectors (services/assist-relay/eval/prep/match.json) hold both
 * to the same matches.
 */
final class Prepared
{
    /** Words a question's meaning doesn't rest on (the relay's MATCH_STOP). */
    private const STOP = [
        'the', 'a', 'an', 'and', 'or', 'for', 'of', 'to', 'in', 'on', 'at', 'by', 'with', 'from', 'about', 'as', 'is',
        'are', 'was', 'were', 'be', 'been', 'am', 'do', 'does', 'did', 'have', 'has', 'had', 'can', 'could', 'would',
        'will', 'should', 'shall', 'may', 'might', 'what', "what's", 'whats', 'when', 'where', 'which', 'who', 'whom',
        'why', 'how', 'that', 'this', 'these', 'those', 'there', 'their', 'they', 'it', 'its', 'you', 'your', 'yours',
        'me', 'my', 'i', 'we', 'us', 'our', 'so', 'okay', 'ok', 'um', 'uh', 'well', 'please', 'tell', 'share',
        'describe', 'explain', 'give', 'some', 'any', 'much', 'many', 'more', 'most', 'very', 'really', 'just', 'like',
        'kind', 'sort', 'bit', 'little', 'one', 'also', 'now', 'then', 'here', 'kya', 'kia', 'hai', 'hain', 'tha', 'thi',
        'ki', 'ka', 'ke', 'ko', 'aur', 'mein', 'main', 'se', 'aap', 'ap', 'apna', 'apni', 'apne', 'yeh', 'ye', 'woh',
        'wo', 'bhi', 'to', 'toh', 'na', 'ji', 'zara', 'batao', 'bataen', 'bataiye', 'bataein', 'batayen', 'batain', 'kitna',
        'kitni', 'kitne', 'chahiye', 'chahie', 'before', 'ever', 'yet', 'too', 'still', 'کیا', 'ہے', 'ہیں', 'تھا',
        'کی', 'کا', 'کے', 'کو', 'اور', 'میں', 'سے', 'آپ', 'اپنا', 'اپنی', 'اپنے', 'یہ', 'وہ', 'بھی', 'تو', 'بتائیں', 'ذرا',
    ];

    /** Ways of asking the same thing, two words or more each (the relay's PHRASINGS). */
    private const PHRASINGS = [
        '~intro' => ['about yourself', 'introduce yourself', 'walk me through your background', 'your background',
            'apne baare mein', 'apna taaruf', 'apna introduction', 'اپنے بارے میں', 'اپنا تعارف'],
        '~strength' => ['your strengths', 'your strength', 'strong points', 'good at'],
        '~weakness' => ['your weaknesses', 'your weakness', 'weak points', 'areas to improve', 'area of improvement'],
        '~why' => ['why this role', 'why do you want', 'why are you interested', 'interested in this', 'why should we hire',
            'why us', 'why this company', 'why join'],
        '~salary' => ['expected salary', 'salary expectation', 'salary expectations', 'salary do you expect', 'how much do you expect',
            'pay expectation', 'tankhwah kitni', 'kitni tankhwah', 'salary kitni', 'kitni salary', 'تنخواہ کتنی', 'کتنی تنخواہ'],
        '~notice' => ['notice period', 'when can you join', 'when can you start', 'start date', 'joining date', 'kab join'],
        '~status' => ['the status of', 'status of', 'what is left', "what's left", 'whats left', 'where are we', 'how is it going',
            'kahan tak', 'کہاں تک'],
        '~ask' => ['any questions', 'questions for us', 'anything to ask', 'anything you want to ask'],
        '~time' => ['tell me about a time', 'a time when', 'difficult situation'],
        '~used' => ['have you used', 'have you worked with', 'worked with', 'experience with', 'experience in', 'familiar with'],
        '~leave' => ['why are you leaving', 'why leave', 'why did you leave', 'leaving your', 'job change', 'naukri kyun'],
    ];

    /** Words that say something is wrong (the relay's PROBLEM_WORDS and PROBLEM_PHRASES). */
    private const PROBLEM_WORDS = [
        'fail', 'fails', 'failing', 'failed', 'failure', 'error', 'errors', 'bug', 'bugs', 'broken', 'break', 'breaks', 'crash',
        'crashed', 'crashing', 'issue', 'issues', 'problem', 'problems', 'down', 'wrong', 'stuck', 'masla', 'masle', 'masail',
        'kharab', 'مسئلہ', 'مسائل', 'خراب',
    ];

    private const PROBLEM_PHRASES = ['not working', "doesn't work", 'does not work', "isn't working", 'nahi chal', 'nahin chal', 'kaam nahi', 'نہیں چل'];

    /** Filler words and phrases in an answer (the relay's filler_count). */
    private const FILLER_WORDS = ['um', 'umm', 'uh', 'uhh', 'er', 'erm', 'ah', 'hmm', 'basically', 'actually', 'literally', 'matlab', 'yaani', 'yani', 'مطلب', 'یعنی'];

    private const FILLER_PHRASES = ['you know', 'i mean', 'kind of', 'sort of', 'like i said'];

    /** Of what Them asked, the share a prepared question must cover. */
    private const MIN_COVERAGE = 0.75;

    /** @var array<string, array<string, true>> */
    private static array $sets = [];

    /** @var array<string, list<list<string>>>|null */
    private static ?array $phrasings = null;

    /**
     * How well what Them asked matches a prepared question, from 0 to 1 (Dice over the terms), or 0 when the asked
     * question has too little to go on, is not three quarters covered, or names a problem the prepared one doesn't.
     */
    public static function score(string $asked, string $prepared): float
    {
        $a = self::terms($asked);
        $b = self::terms($prepared);
        $tagged = array_filter(array_keys($a), fn (string $t): bool => str_starts_with($t, '~')) !== [];
        if ($a === [] || $b === [] || (count($a) < 2 && ! $tagged)) {
            return 0.0;
        }
        if (array_diff_key(self::problems($asked), self::problems($prepared)) !== []) {
            return 0.0;
        }
        $shared = count(array_intersect_key($a, $b));
        if ($shared < self::MIN_COVERAGE * count($a)) {
            return 0.0;
        }

        return 2.0 * $shared / (count($a) + count($b));
    }

    /**
     * The prepared question that [$asked] matches best, with its score, at [$minScore] or more; the earlier one on a tie.
     *
     * @param  list<string>  $prepared
     * @return array{0: int, 1: float}|null
     */
    public static function best(string $asked, array $prepared, ?float $minScore = null): ?array
    {
        $minScore ??= (float) config('assist.prepared.match_score', 0.6);
        $best = null;
        foreach ($prepared as $index => $question) {
            $score = self::score($asked, $question);
            if ($score >= $minScore && ($best === null || $score > $best[1])) {
                $best = [$index, $score];
            }
        }

        return $best;
    }

    /** The filler words and phrases in [$text]. */
    public static function fillers(string $text): int
    {
        $words = Text::words(Text::normalize($text));
        $single = count(array_filter($words, fn (string $w): bool => isset(self::set('fillers', self::FILLER_WORDS)[$w])));
        $phrases = 0;
        foreach (self::FILLER_PHRASES as $phrase) {
            $sequence = Text::words(Text::normalize($phrase));
            for ($i = 0; $i + count($sequence) <= count($words); $i++) {
                if (array_slice($words, $i, count($sequence)) === $sequence) {
                    $phrases++;
                }
            }
        }

        return $single + $phrases;
    }

    /** @return array<string, true> the question's terms: words less the stop words, stemmed, and its phrasing tags */
    private static function terms(string $text): array
    {
        $words = Text::words(Text::normalize($text));
        $stop = self::set('stop', self::STOP);
        $terms = [];
        foreach ($words as $word) {
            if (! isset($stop[$word]) && mb_strlen($word) > 1) {
                $terms[self::stem($word)] = true;
            }
        }
        foreach (self::phrasings() as $tag => $phrases) {
            $used = array_values(array_filter($phrases, fn (array $phrase): bool => self::contains($words, $phrase)));
            if ($used !== []) {
                $terms[$tag] = true;
                foreach (array_merge(...$used) as $word) {
                    unset($terms[self::stem($word)]);
                }
            }
        }

        return $terms;
    }

    /** @return array<string, true> */
    private static function problems(string $text): array
    {
        $words = Text::words(Text::normalize($text));
        $problems = self::set('problems', self::PROBLEM_WORDS);
        $found = [];
        foreach ($words as $word) {
            if (isset($problems[$word])) {
                $found[self::stem($word)] = true;
            }
        }
        foreach (self::PROBLEM_PHRASES as $phrase) {
            $sequence = Text::words(Text::normalize($phrase));
            if (self::contains($words, $sequence)) {
                $found[implode(' ', $sequence)] = true;
            }
        }

        return $found;
    }

    /** A plural, a past or an -ing form folded to its stem (ASCII words only, as the relay). */
    private static function stem(string $word): string
    {
        $chars = mb_strlen($word);
        foreach (['ing', 'ed', 'es', 's'] as $suffix) {
            if ($chars > strlen($suffix) + 3 && mb_check_encoding($word, 'ASCII') && str_ends_with($word, $suffix)) {
                return substr($word, 0, -strlen($suffix));
            }
        }

        return $word;
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $sequence
     */
    private static function contains(array $words, array $sequence): bool
    {
        $n = count($sequence);
        for ($i = 0; $n > 0 && $i + $n <= count($words); $i++) {
            if (array_slice($words, $i, $n) === $sequence) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, list<list<string>>> */
    private static function phrasings(): array
    {
        return self::$phrasings ??= array_map(fn (array $phrases): array => array_map(fn (string $p): array => Text::words(Text::normalize($p)), $phrases), self::PHRASINGS);
    }

    /**
     * Entries normalised and split into words, as the relay's `set()`.
     *
     * @param  list<string>  $entries
     * @return array<string, true>
     */
    private static function set(string $name, array $entries): array
    {
        if (! isset(self::$sets[$name])) {
            $set = [];
            foreach ($entries as $entry) {
                foreach (explode(' ', Text::normalize($entry)) as $word) {
                    $set[$word] = true;
                }
            }
            self::$sets[$name] = $set;
        }

        return self::$sets[$name];
    }
}
