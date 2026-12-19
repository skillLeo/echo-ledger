<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Services\Assist\Http\Prepared;

/**
 * "From your prep: 6 of 10 questions came up" (V23-30): which of the prepared questions the other side asked in the
 * call. A prepared question came up when the card showed its answer (a `prepared` suggestion, the relay's own match),
 * or when a question asked in the call matches it best by the relay's prepared-answer rule (Prepared::best, held to
 * the relay by services/assist-relay/eval/prep/match.json).
 */
final class PrepCoverage
{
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
        $texts = array_map(fn (array $q): string => (string) $q['q'], $questions);
        $came = [];
        foreach ($asked as $question) {
            $best = Prepared::best($question, $texts);
            if ($best !== null) {
                $came[$best[0]] = true;
            }
        }
        $shownAnswers = array_flip(array_map(fn (string $s): string => self::plain($s), $shown));
        foreach ($questions as $i => $question) {
            $answer = is_string($question['answer'] ?? null) ? self::plain($question['answer']) : '';
            if ($answer !== '' && isset($shownAnswers[$answer])) {
                $came[$i] = true;
            }
        }
        ksort($came);

        return ['came_up' => count($came), 'total' => count($questions), 'questions' => array_map(fn (int $i): string => trim($texts[$i]), array_keys($came))];
    }

    /** An answer as the card shows it and as the prep holds it, compared without marks and spacing. */
    private static function plain(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', str_replace(['**', '__'], '', $text))));
    }
}
