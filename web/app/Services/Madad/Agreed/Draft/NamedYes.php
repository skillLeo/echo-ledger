<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * The line that the second reader names as somebody's yes. It names one too easily, so code looks at the line itself. Pure.
 *
 * [canBe] is for a line that our own reading found: all that it decides is whether its owner is asked, or finds it in their list with "no
 * yes was found". Only a line that does nothing but ask back is surely no yes. Talk of something else no rule can tell from a yes in
 * words that we do not know. Nor does it prove anything who said it or where: one can say the offer of the other one again and then yes
 * to it, one can tell what both agreed, and the offer can be said once more behind its yes.
 *
 * [isSaid] is for what only the second reader found. Nobody has looked at that before, so there the yes has to be plain.
 */
final class NamedYes
{
    /** A bare "okay" counts for what was said not longer ago than this many lines. */
    private const FAR = 12;

    public static function canBe(string $text, string $lang): bool
    {
        return self::saysYes($text, $lang) || array_any(preg_split('/(?<=[.!?؟۔\n])\s+/u', trim($text)) ?: [], static fn (string $sentence): bool => preg_match('/[?؟]\s*$/u', $sentence) !== 1);
    }

    /**
     * A yes that we know, or the same value, said by the other one behind the offer; or a yes in the line of the offer itself.
     *
     * @param  array<string, array{side: string|null, lang: string, text: string}>  $lines  of the call, in their order
     * @param  string  $ref  the line in which it was offered
     * @param  string  $quote  the words that offered it
     * @param  string  $yes  the line that was named
     */
    public static function isSaid(array $lines, string $ref, string $quote, string $yes): bool
    {
        [$offer, $is] = [$lines[$ref] ?? null, $lines[$yes] ?? null];
        if ($offer === null || $is === null) {
            return false;
        }
        $at = array_flip(array_map(strval(...), array_keys($lines)));
        $far = $at[$yes] - $at[$ref];
        if ($far < 0 || ($far > 0 && ($offer['side'] === null || $is['side'] === null || $offer['side'] === $is['side']))) {
            return false;
        }
        $lang = Said::language($is['text'], $is['lang']);
        if ($far <= self::FAR && self::saysYes($is['text'], $lang)) {
            return true;
        }
        // The line of the offer holds its own value: that is no yes.
        $offered = $far === 0 ? [] : array_filter(KeyFacts::read($quote, Said::language($quote, $offer['lang'])), static fn (Fact $fact): bool => $fact->kind !== 'not' && $fact->value != 1);
        $again = KeyFacts::read($is['text'], $lang);

        return array_any($offered, static fn (Fact $fact): bool => array_any($again, static fn (Fact $other): bool => KeyFacts::same($fact, $other)));
    }

    /** A yes that we know, also in one part of the line: "Okay, and who opens the door?" is a yes with a question behind it. */
    private static function saysYes(string $text, string $lang): bool
    {
        $isYes = static fn (string $part): bool => KeyFacts::answer($part, $lang) === 'yes';

        return $isYes($text) || array_any(Sentences::parts($text), static fn (array $part): bool => $isYes(mb_substr($text, $part[0], $part[1] - $part[0])));
    }
}
