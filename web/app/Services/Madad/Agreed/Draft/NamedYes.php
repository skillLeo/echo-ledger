<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * Whether the line that the second reader names as somebody's yes can be one. It names a line too easily: a question back, a line before
 * the offer, the words of the same person. So code looks at the line itself. What is only talk of something else no rule can tell from a
 * yes in words that we do not know, so that one is asked about. Pure.
 *
 * It decides nothing but whether the owner is asked. What holds here is still a question, and what does not is in the owner's list.
 */
final class NamedYes
{
    /** A bare "okay" counts for what was said not longer ago than this many lines. */
    private const FAR = 12;

    /**
     * @param  array<string, array{side: string|null, lang: string, text: string}>  $lines  of the call, in their order
     * @param  string  $ref  the line in which it was offered
     * @param  string  $quote  the words that offered it
     * @param  string  $yes  the line that was named
     * @param  bool  $mustSay  only a yes that we know or the same value counts, not that the other one speaks there and does not only ask
     */
    public static function holds(array $lines, string $ref, string $quote, string $yes, bool $mustSay = false): bool
    {
        $far = self::behind($lines, $ref, $yes);
        if ($far === null) {
            return false;
        }
        $text = $lines[$yes]['text'];
        $lang = Said::language($text, $lines[$yes]['lang']);
        // "Okay. And who opens the door?" is a yes with a question behind it.
        $saysYes = static fn (string $part): bool => KeyFacts::answer($part, $lang) === 'yes';
        if ($far <= self::FAR && ($saysYes($text) || array_any(Sentences::parts($text), static fn (array $part): bool => $saysYes(mb_substr($text, $part[0], $part[1] - $part[0]))))) {
            return true;
        }
        $again = KeyFacts::read($text, $lang);
        $offered = array_filter(KeyFacts::read($quote, Said::language($quote, $lines[$ref]['lang'])), static fn (Fact $fact): bool => $fact->kind !== 'not' && $fact->value != 1);
        if (array_any($offered, static fn (Fact $fact): bool => array_any($again, static fn (Fact $other): bool => KeyFacts::same($fact, $other)))) {
            return true;
        }

        $isNoQuestion = static fn (string $sentence): bool => preg_match('/[?؟]\s*$/u', $sentence) !== 1;

        return ! $mustSay && array_any(preg_split('/(?<=[.!?؟۔\n])\s+/u', trim($text)) ?: [], $isNoQuestion);
    }

    /**
     * How many lines behind the offer the other one said it. Null: before it, or it was the same person.
     *
     * @param  array<string, array{side: string|null, lang: string, text: string}>  $lines
     */
    public static function behind(array $lines, string $ref, string $yes): ?int
    {
        $at = array_flip(array_map(strval(...), array_keys($lines)));
        if (! isset($at[$ref], $at[$yes]) || $at[$yes] <= $at[$ref] || $lines[$yes]['side'] === null || $lines[$ref]['side'] === null || $lines[$yes]['side'] === $lines[$ref]['side']) {
            return null;
        }

        return $at[$yes] - $at[$ref];
    }
}
