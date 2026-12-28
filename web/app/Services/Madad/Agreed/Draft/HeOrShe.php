<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * Whether words speak to a woman or to a man only. A page uses forms that fit both ("إرسال الصور", "تصاویر بھیجنا"); nobody guesses
 * from a name. Only the forms that say it for sure are found: "ترسل" is "you send" to a man and "she sends", so it says nothing.
 */
final class HeOrShe
{
    public const HER = 'her';

    public const HIM = 'him';

    private const EN = ['she' => self::HER, 'her' => self::HER, 'hers' => self::HER, 'herself' => self::HER, 'he' => self::HIM, 'him' => self::HIM, 'his' => self::HIM, 'himself' => self::HIM];

    /** "You send" to a woman: ترسلين, ستدفعين. A noun with the same ends is two of something (تذكرتين), has a ي in it (تصميمين) or fewer letters (تأمين). */
    private const AR_HER = '/^[وف]?س?ت(?!\p{L}*ي\p{L}?ين$|\p{L}*تين$|مارين$)\p{L}{3,5}ين$/u';

    /** With its mark: أنتِ, أنتَ. */
    private const AR = ['أنتِ' => self::HER, 'انتِ' => self::HER, 'إنتِ' => self::HER, 'أنتي' => self::HER, 'انتي' => self::HER, 'أنتَ' => self::HIM, 'انتَ' => self::HIM];

    /** Behind آپ the end of the verb says it. "آپ کے سامنے" is only "in front of you", and "آپ اور ہم" are both. */
    private const UR = '/(?<!\p{L})(?<!اور )آپ(?!\p{L})(?!\s+(?:کا|کے|کی|کو|سے|نے|پر|میں|تک|اور)(?!\p{L}))[^.۔!?؟،,؛;:]*?(?<!\p{L})(?:(گی|سکتی|کرتی|رہی)|(گے|سکتے|کرتے|رہے))(?!\p{L})/u';

    /** @return self::HER|self::HIM|null null: they fit both, or say both */
    public static function in(string $text, string $lang): ?string
    {
        $forms = match ($lang) {
            'en' => array_map(static fn (Token $word): ?string => self::EN[$word->word] ?? null, Text::tokens($text, $lang)),
            'ar' => array_map(static fn (Token $word): ?string => self::AR[$word->text] ?? (preg_match(self::AR_HER, $word->text) === 1 ? self::HER : null), Text::tokens($text, $lang)),
            'ur' => preg_match(self::UR, $text, $found) === 1 ? [$found[1] !== '' ? self::HER : self::HIM] : [],
            default => [],
        };
        $forms = array_values(array_unique(array_filter($forms)));

        return count($forms) === 1 ? $forms[0] : null;
    }

    /** Whether words may speak to somebody: they fit both, or are of the one form that the owner said. */
    public static function fits(string $text, string $lang, ?string $form): bool
    {
        $is = self::in($text, $lang);

        return $is === null || $is === $form;
    }
}
