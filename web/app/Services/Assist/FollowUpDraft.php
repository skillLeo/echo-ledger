<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Models\AssistPrep;

/**
 * The follow-up message after a client or boss call (plan CA-B7, V23-30): a short, plain message from the person to the
 * other side, saying what was shown, what was agreed, the next date and what is needed. The report's model writes it;
 * this keeps only what the call holds: a sentence with a number or a name that is not in the call's words (the
 * transcript, the facts, the summary and the prep's own fields) is left out, and so is a line of the parts.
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
     * @param  string  $source  every word the call holds (the draft may use only these numbers and names)
     * @return array{message: string, shown: list<string>, agreed: list<string>, next_date: string, needed: list<string>}|null
     */
    public static function clean(mixed $data, string $source): ?array
    {
        $data = is_array($data) ? $data : [];
        $known = AssistPrepBuild::numbersIn($source);
        $knownWords = mb_strtolower(AssistPrepBuild::normalDigits($source));
        $grounded = fn (string $text): bool => array_diff(AssistPrepBuild::numbersIn($text), $known) === []
            && array_filter(AssistPrepBuild::namesIn($text), fn (string $name): bool => ! self::hasWord($knownWords, $name)) === [];
        $text = fn (mixed $v, int $max): string => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        $lines = fn (mixed $v): array => array_values(array_slice(array_filter(
            array_map(fn (mixed $line): string => $text($line, self::LINE_CHARS), is_array($v) ? $v : []),
            fn (string $line): bool => $line !== '' && $grounded($line),
        ), 0, self::LINES));

        // Line by line (a greeting, the body, the sign-off), each sentence on its own.
        $kept = [];
        foreach (preg_split('/\R/u', $text($data['message'] ?? '', self::MESSAGE_CHARS * 2)) ?: [] as $line) {
            $sentences = preg_split('/(?<=[.!?\x{06D4}\x{061F}])\s+/u', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $kept[] = implode(' ', array_filter($sentences, $grounded));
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
            'next_date' => $date !== '' && $grounded($date) ? $date : '',
            'needed' => $lines($data['needed'] ?? []),
        ];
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
