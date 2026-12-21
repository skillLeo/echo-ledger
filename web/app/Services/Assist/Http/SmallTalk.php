<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

/**
 * Small talk in a call (services/assist-relay/src/text.rs `small_talk`, the same lists): a tech check ("Can you hear
 * me?", "Can you see my screen?", in English, Roman Urdu and Urdu) that is answered at once with no model call, or
 * words that need no answer at all ("hello", "one second", "let me share my screen"). Only the whole utterance counts,
 * once greetings and padding are left out: "Can you hear me explain the design?" is a question like any other.
 */
final class SmallTalk
{
    public const HEAR_ME = 'hear_me';

    public const SEE_SCREEN = 'see_screen';

    public const OTHER = 'other';

    /** The model name of the replies to a tech check (no model is asked). */
    public const INSTANT = 'instant';

    private const PADDING = [
        'hello', 'hi', 'hey', 'hii', 'helo', 'ok', 'okay', 'so', 'um', 'umm', 'uh', 'please', 'pls', 'now', 'guys', 'everyone',
        'everybody', 'all', 'sir', 'madam', 'maam', 'ji', 'jee', 'again', 'clearly', 'properly', 'well', 'yes', 'yeah', 'sorry',
        'just', 'quickly', 'actually', 'there', 'right', 'kya', 'kia', 'achha', 'acha', 'haan', 'aap', 'کیا', 'آپ', 'جی',
    ];

    private const HEAR = [
        'can you hear me', 'do you hear me', 'are you able to hear me', 'you can hear me', 'can you hear us', 'am i audible',
        'is my voice clear', 'is my audio clear', 'is my voice audible', 'is my voice coming through', 'is my audio fine',
        'is my audio working', 'is the audio clear', 'can you hear me fine', 'meri awaz aa rahi hai', 'meri awaaz aa rahi hai',
        'meri aawaz aa rahi hai', 'awaz aa rahi hai', 'awaaz aa rahi hai', 'aawaz aa rahi hai', 'mujhe sun sakte hain',
        'mujhe sun rahe hain', 'mujhe sun pa rahe hain', 'میری آواز آ رہی ہے', 'آواز آ رہی ہے', 'مجھے سن سکتے ہیں', 'مجھے سن رہے ہیں',
    ];

    private const SEE = [
        'can you see my screen', 'can you see the screen', 'can see my screen', 'do you see my screen',
        'is my screen visible', 'is the screen visible', 'are you able to see my screen', 'you can see my screen',
        'meri screen nazar aa rahi hai', 'screen nazar aa rahi hai', 'meri screen dikh rahi hai', 'screen dikh rahi hai',
        'میری اسکرین نظر آ رہی ہے', 'اسکرین نظر آ رہی ہے',
    ];

    private const NO_ANSWER = [
        'one second', 'a second', 'one sec', 'a sec', 'a moment', 'one moment', 'give me a second', 'give me a sec',
        'give me a moment', 'give me a minute', 'give me one second', 'give me one moment', 'give me two minutes', 'hold on',
        'hold on a second', 'wait', 'wait a second', 'wait a moment', 'let me share my screen', 'let me share the screen',
        'let me share my screen with you', 'let me share', 'bear with me', 'about that', 'good morning', 'good afternoon',
        'good evening', 'assalam o alaikum', 'assalamualaikum', 'assalam alaikum', 'salam', 'salaam', 'walaikum assalam',
        'wa alaikum assalam', 'ek second', 'ek minute', 'ek sec', 'ek lamha', 'ruko', 'ruken', 'rukiye', 'ایک سیکنڈ', 'ایک منٹ',
        'السلام علیکم', 'وعلیکم السلام',
    ];

    /** @var array{padding: array<string, true>, hear: array<string, true>, see: array<string, true>, none: array<string, true>}|null */
    private static ?array $lists = null;

    /** `hear_me`, `see_screen`, `other` (nothing to answer), or null: not small talk. */
    public static function of(string $text): ?string
    {
        $all = Text::words(Text::normalize($text));
        if ($all === []) {
            return null;
        }
        $lists = self::lists();
        $rest = implode(' ', array_values(array_filter($all, fn (string $w): bool => ! isset($lists['padding'][$w]))));

        return match (true) {
            $rest === '' => self::OTHER,
            isset($lists['hear'][$rest]) => self::HEAR_ME,
            isset($lists['see'][$rest]) => self::SEE_SCREEN,
            isset($lists['none'][$rest]) => self::OTHER,
            default => null,
        };
    }

    /** The reply to a tech check, in the answer language (`english`, `roman_urdu`, `urdu` or `arabic`). */
    public static function reply(string $kind, string $language): string
    {
        $screen = $kind === self::SEE_SCREEN;

        return match ($language) {
            'roman_urdu' => $screen ? 'Ji haan, screen nazar aa rahi hai.' : 'Ji haan, aawaz bilkul saaf aa rahi hai.',
            'urdu', 'ur' => $screen ? 'جی ہاں، اسکرین نظر آ رہی ہے۔' : 'جی ہاں، آواز بالکل صاف آ رہی ہے۔',
            'arabic', 'ar' => $screen ? 'نعم، أرى الشاشة.' : 'نعم، أسمعك بوضوح.',
            default => $screen ? 'Yes, I can see it.' : 'Yes, I can hear you clearly.',
        };
    }

    /** @return array{padding: array<string, true>, hear: array<string, true>, see: array<string, true>, none: array<string, true>} */
    private static function lists(): array
    {
        $phrases = fn (array $list): array => array_fill_keys(array_map(fn (string $p): string => implode(' ', Text::words(Text::normalize($p))), $list), true);

        return self::$lists ??= [
            'padding' => array_fill_keys(array_merge(...array_map(fn (string $w): array => Text::words(Text::normalize($w)), self::PADDING)), true),
            'hear' => $phrases(self::HEAR),
            'see' => $phrases(self::SEE),
            'none' => $phrases(self::NO_ANSWER),
        ];
    }
}
