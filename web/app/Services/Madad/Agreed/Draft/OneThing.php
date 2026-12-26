<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * A sentence that says one single thing: "Yes, I will send it on Thursday". Only of such a sentence code can tell who does it and
 * whether its day is still to come. "I pay, and you send it" says two things, and which of them the day belongs to is a question.
 *
 * In doubt it is not one: that costs the owner a tap, and the other way round a page would hold a wrong name or a wrong day.
 */
final class OneThing
{
    private const B = '(?<!\p{L})';

    private const E = '(?!\p{L})';

    /** Small words that begin a second thing. There are few of them in each language, and no new ones. */
    private const JOINS = 'and|or|but|so|because|cause|that|which|who|whose|when|where|whenever|if|while|then|until|till|unless|since|once|whether|as|than|though|although|before|after|plus|not|never'
        .'|[أاإ]ن(?:ك|كم|ج|ه|ها|هم|نا|ي|كن)?|اللي|الذي|التي|إذا|اذا|لو|لما|عشان|علشان|لأن|لان|لأنك|حتى|بس|لكن|أو|او|ثم|بعدين|بعد|قبل|ما|لا|مو'
        .'|اور|کہ|تو|پھر|مگر|لیکن|جب|اگر|یا|کیونکہ|تاکہ|جو|جس|نہیں|نہ|aur|phir|magar|lekin|jab|agar|ya|kyunke|kyunki|taake|jo|jis|nahi|nahin';

    private const FILLER = ['filler', 'yes_strong', 'yes_weak', 'thanks', 'friends', 'god_willing'];

    /** A yes has no more words than this. */
    private const YES = 2;

    /** Beside a day these say nothing: "On Thursday, I will send it". */
    private const EMPTY = '/^(?:'.Text::SPACE.'|on|the|at|by|in|يوم|في|کو|تک|ko|tak|[.!?؟۔،,])*$/ui';

    /** @return string|null the part that says it, with its days, amounts and numbers taken out; null: it says more, or nothing */
    public static function in(string $sentence, string $lang): ?string
    {
        $plain = str_replace('’', "'", self::withoutFacts($sentence, $lang));
        $parts = [];
        foreach (Sentences::parts($sentence) as [$from, $to]) {
            $said = mb_substr($sentence, $from, $to - $from, 'UTF-8');
            $part = mb_substr($plain, $from, $to - $from, 'UTF-8');
            // "Agreed" and "that's fine" are a yes and no more; "okay, you write it" is a second thing.
            $isYes = KeyFacts::answer($said, $lang) === 'yes' && count(Text::tokens($said, $lang)) <= self::YES;
            if (preg_match(self::EMPTY, $part) !== 1 && ! $isYes && ! Nearby::isOnly(self::FILLER, $said, $lang)) {
                $parts[] = $part;
            }
        }
        if (count($parts) !== 1) {
            return null;
        }
        // "So I will send it": the first word joins it to the sentence before.
        $part = preg_replace('/^'.Text::SPACE.'*(?:so|then|and|but|well|تو|پھر|اور|phir|aur)'.self::E.'/ui', ' ', $parts[0]) ?? $parts[0];

        return self::hasMore($part, $lang) ? null : $part;
    }

    private static function hasMore(string $part, string $lang): bool
    {
        $count = static fn (string $what): int => (int) preg_match_all('/'.self::B.'(?:'.$what.')'.self::E.'/ui', $part);
        $does = implode('|', array_map(preg_quote(...), DraftWords::list('i_do', 'en')));
        // "The design" and "your new order" are things. "Your office sends" is a second verb.
        $verbs = preg_match_all('/(?<!\p{L})(?:(?:the|a|an|this|that|your|our|my|his|her|their|new|first|last|final|one|right|exact)'.Text::SPACE.'+)*(?:'.$does.')(?:s|es)?(?!\p{L})/ui', $part, $found) === false ? [] : $found[0];
        $own = array_filter($verbs, static fn (string $verb): bool => preg_match('/'.Text::SPACE.'/u', $verb) !== 1);

        return $count(self::JOINS) > 0
            || $count("will|shall|can|could|would|should|must|going to|\p{L}+'ll|راح|رح|سوف|گا|گی|گے|ہوں|hoon|hun") + (int) preg_match_all('/\p{L}n?g[aei]'.self::E.'/ui', self::latinUrdu($part)) > 1
            || $count('I|we|he|she|they') > 1 || count($own) > 1
            || $count('\p{L}{3,}ed') > 0 // "we painted it"
            || ($lang === 'ar' && $count('و\p{L}{2,}|ف?[تي]\p{L}{3,}') > 0); // وترسل, and ترسل is "you send" or "she sends"
    }

    /** "dunga", "bhejenge": only the words that end like that. */
    private static function latinUrdu(string $part): string
    {
        return implode(' ', preg_match_all('/'.self::B.'\p{L}*(?:[uo]n|en|e)g[aei]'.self::E.'/ui', $part, $found) === false ? [] : $found[0]);
    }

    private static function withoutFacts(string $text, string $lang): string
    {
        foreach (array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => ! in_array($fact->kind, ['not', 'yes', 'no'], true)) as $fact) {
            $text = mb_substr($text, 0, $fact->start, 'UTF-8').str_repeat(' ', $fact->end - $fact->start).mb_substr($text, $fact->end, null, 'UTF-8');
        }

        return $text;
    }
}
