<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * Whether the line that the second reader names as somebody's yes can be one. It names a line too easily: a question back, a line before
 * the offer, a later line of the same person. So code looks at the line itself. "You said 900 riyals. Fine, put it in" is an offer and its
 * yes in one line, and where one person tells it all, or nobody knows who speaks, there is no other side to look for. What is only talk of something else no rule can tell from a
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
        $sides = [$lines[$ref]['side'] ?? null, $lines[$yes]['side'] ?? null];
        if ($far === null || ($mustSay && $far > 0 && (in_array(null, $sides, true) || $sides[0] === $sides[1]))) {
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
        // The line of the offer holds its own value: that is no yes.
        $offered = $far === 0 ? [] : array_filter(KeyFacts::read($quote, Said::language($quote, $lines[$ref]['lang'])), static fn (Fact $fact): bool => $fact->kind !== 'not' && $fact->value != 1);
        if (array_any($offered, static fn (Fact $fact): bool => array_any($again, static fn (Fact $other): bool => KeyFacts::same($fact, $other)))) {
            return true;
        }

        $isNoQuestion = static fn (string $sentence): bool => preg_match('/[?؟]\s*$/u', $sentence) !== 1;

        return ! $mustSay && array_any(preg_split('/(?<=[.!?؟۔\n])\s+/u', trim($text)) ?: [], $isNoQuestion);
    }

    /**
     * How many lines behind the offer it was said, 0 for the same line. Null: before it, or by the same one of two people.
     *
     * @param  array<string, array{side: string|null, lang: string, text: string}>  $lines
     */
    public static function behind(array $lines, string $ref, string $yes): ?int
    {
        $at = array_flip(array_map(strval(...), array_keys($lines)));
        if (! isset($at[$ref], $at[$yes]) || $at[$yes] < $at[$ref]) {
            return null;
        }
        $side = $lines[$ref]['side'];
        $isSame = $yes !== $ref && $side !== null && $lines[$yes]['side'] === $side && array_any($lines, static fn (array $line): bool => $line['side'] !== $side);

        return $isSame ? null : $at[$yes] - $at[$ref];
    }
}
