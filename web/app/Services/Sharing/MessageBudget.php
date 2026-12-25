<?php

declare(strict_types=1);

namespace App\Services\Sharing;

/**
 * How much of its submissions' messages one list carries (docs/API.md "Request messages", since 2.0.0-cn): the
 * console's Submissions and `GET /api/request-submissions`. A stranger writes them, so the size and the time of a list
 * are held to this however long they are. An ordinary message is far below it; one past it comes as its first words,
 * and whole when it is asked for by itself. One budget for each list, spent from the first submission on.
 */
final class MessageBudget
{
    /** The most one message may cost in a list, and all of them together, in bytes. */
    public const EACH = 300_000;

    public const ALL = 1_000_000;

    /** What a tag costs besides its bytes: a page cleans a message again, which takes its time by the tag. */
    private const PER_TAG = 60;

    /** How many characters of a message past the budget a list still carries. */
    public const PREVIEW = 1000;

    private int $left = self::ALL;

    /**
     * Whether a message kept in [$stored] encrypted bytes could still be carried whole. Encrypted text is written in
     * base64 twice, so it takes 16 bytes for each 9 of the message, and some of its own.
     */
    public function mayTake(int $stored): bool
    {
        return intdiv($stored * 9, 16) - 500 <= min(self::EACH, $this->left);
    }

    /** Whether the list carries this message whole; if so, its cost is spent. */
    public function takes(?string $html, ?string $text): bool
    {
        // The bytes as JSON writes them: outside ASCII up to three times those of the text.
        $cost = strlen((string) json_encode([$html, $text], JSON_INVALID_UTF8_SUBSTITUTE)) + self::PER_TAG * substr_count((string) $html, '<');
        if ($cost > min(self::EACH, $this->left)) {
            return false;
        }
        $this->left -= $cost;

        return true;
    }

    /** The first words of a message the list does not carry whole. */
    public static function preview(string $text): string
    {
        return mb_strlen($text) > self::PREVIEW ? rtrim(mb_substr($text, 0, self::PREVIEW)).'…' : $text;
    }
}
