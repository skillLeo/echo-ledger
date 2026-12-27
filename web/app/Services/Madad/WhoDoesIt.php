<?php

declare(strict_types=1);

namespace App\Services\Madad;

/**
 * Who does it, in one short sentence that our user typed for a promise: "The client sends the drawings on 3 January". Only the
 * main part of the sentence counts, and only who does something in it: "Send it to the client" and "Meet Yusuf" name nobody who
 * does it, and in "The client pays after we finish" it is the client. What is not clear says nobody.
 */
final class WhoDoesIt
{
    public const ME = 'me';

    public const THEM = 'them';

    /** What may stand in front: a yes or no, and the day. */
    private const FIRST = '(?:no|yes|ok|okay|actually|sorry|on|by|in|at|until|next|this|today|tomorrow|tonight|week|month|morning|evening'
        .'|(?:mon|tues|wednes|thurs|fri|satur|sun)day|january|february|march|april|may|june|july|august|september|october|november|december'
        .'|لا|نعم|في|يوم|غدا|غداً|اليوم|يناير|فبراير|مارس|أبريل|مايو|يونيو|يوليو|أغسطس|سبتمبر|أكتوبر|نوفمبر|ديسمبر|الأحد|الاثنين|الثلاثاء|الأربعاء|الخميس|الجمعة|السبت'
        .'|نہیں|ہاں|جی|آج|کل|کو|تک|جنوری|فروری|مارچ|اپریل|مئی|جون|جولائی|اگست|ستمبر|اکتوبر|نومبر|دسمبر|پیر|منگل|بدھ|جمعرات|جمعہ|ہفتہ|اتوار|\p{N}+(?:st|nd|rd|th)?)';

    /** They begin a part that only says when, or if. */
    private const WHEN = '(?:as soon as|after|when|once|if|before|until|عندما|لما|إذا|اذا|بعد ما|بعدما|بعد أن|قبل أن|جب|اگر)';

    /** "The client sends", "will send", "to send"; not "the client drawings" and not "client meeting". */
    private const DOES = '(?:\'ll(?!\p{L})|\s+(?:(?:also|now|then|only|always|never)\s+)?(?:(?:will|has|have|is|are|does|do|must|should|can|may|shall|to|and)(?![\p{L}\p{N}])'
        .'|(?!(?:samples|files|documents|papers|plans|designs|invoices|details|contracts|accounts|photos|images|goods|items|notes|numbers|tiles|parts|terms|clients|customers)(?!\p{L}))\p{L}+(?<!ing)(?<!s)s(?![\p{L}\p{N}])))';

    /** @param  list<string>  $names  the people of the other side */
    public static function in(string $text, array $names = []): ?string
    {
        $text = trim((string) preg_replace(['/[’‘]/u', '/\s+/u'], ["'", ' '], mb_strtolower($text)));
        $text = (string) preg_replace('/^(?:'.self::FIRST.'(?![\p{L}\p{N}])[\s,،:.–-]*)+/u', '', $text);
        $called = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), self::called($names)));
        if (preg_match('/^'.self::WHEN.'(?!\p{L})/u', $text) !== 1) {
            return self::doer($text, $called);
        }
        // "After we finish, the client pays": what comes behind the comma. Without one, the last who does something.
        $parts = preg_split('/[,،]\s*|\sتو\s/u', $text, 2) ?: [];
        if (count($parts) === 2) {
            return self::doer($parts[1], $called);
        }
        $last = null;
        foreach (preg_split('/\s(?=\p{L})/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [, $at]) {
            $last = self::english(substr($text, $at), $called) ?? $last;
        }

        return $last;
    }

    private static function doer(string $text, string $called): ?string
    {
        // Urdu says it at the end: a part behind it that only says when is not who does it.
        $text = (preg_split('/\s(?:جب|اگر)\s/u', $text, 2) ?: [$text])[0];

        return self::english($text, $called) ?? self::arabic($text, $called) ?? self::urdu($text, $called);
    }

    private static function english(string $text, string $called): ?string
    {
        $them = '(?:(?:the |our |my )?(?:client|customer|other side)'.($called === '' ? '' : "|{$called}").')';

        return match (true) {
            preg_match("/^(?:i|we)(?:'(?:ll|m|re|ve|d))?(?![\\p{L}\\p{N}'])/u", $text) === 1 => self::ME,
            preg_match("/^(?:they|he|she|you)(?:'(?:ll|re|s|ve|d))?(?![\\p{L}\\p{N}'])/u", $text) === 1,
            preg_match("/^{$them}".self::DOES.'/u', $text) === 1,
            preg_match("/^(?:the|our|all|it|this|that|these|both)\\s.*\\s(?:is|are|be|gets?)\\s\\p{L}+\\sby\\s{$them}(?![\\p{L}\\p{N}'])/u", $text) === 1 => self::THEM,
            default => null,
        };
    }

    private static function arabic(string $text, string $called): ?string
    {
        $them = '(?:العميل|الزبون|الطرف الآخر'.($called === '' ? '' : "|{$called}").')';

        return match (true) {
            // "We will send", never "two years" (سنتين).
            preg_match('/^(?:(?:أنا|انا|نحن|إحنا|احنا)(?!\p{L})|سأ\p{L}{2,}|سن(?!(?:ة|تين|تان|وات|وي\p{L}*)(?!\p{L}))\p{L}{2,}|(?:راح|رح)\s[أان]\p{L}{2,})/u', $text) === 1 => self::ME,
            // Arabic letters only: a name in Latin ones has its own rule.
            preg_match('/^(?:هو|هي|هم|أنت|انت|أنتم|انتم)(?!\p{L})/u', $text) === 1,
            preg_match("/^(?=\\p{Arabic}){$them}\\s(?:س|راح |رح |ب)?[يت]\\p{L}{2,}/u", $text) === 1,
            // "The client sends" with the verb first. "Handing over" (تسليم) is no verb.
            preg_match("/^(?:س|راح |رح |ب)?(?:ي|ت(?!\\p{L}*ي\\p{L}(?!\\p{L})))\\p{L}{2,}\\s{$them}(?!\\p{L})/u", $text) === 1 => self::THEM,
            default => null,
        };
    }

    private static function urdu(string $text, string $called): ?string
    {
        $them = '(?:کلائنٹ|گاہک|وہ|آپ|client|customer|wo|woh|aap'.($called === '' ? '' : "|{$called}").')';

        return match (true) {
            preg_match('/\p{L}وں\s?گ[ایی](?!\p{L})|^ہم\s.*یں\s?گ[ےی](?!\p{L})|(?:oo|u)n\s?g[aie](?!\p{L})|^hum\s.*en\s?g[ei](?!\p{L})/u', $text) === 1 => self::ME,
            preg_match("/^{$them}\\sنے\\s/u", $text) === 1,
            preg_match("/^{$them}\\s(?!(?:کو|کے|سے|کا|کی|پر|ko|ke|se|ka|ki|par)\\s)(?:.*\\s)?(?:\\p{L}*گ[اےی]|\\p{L}+n?g[aei]|g[aei])(?!\\p{L})/u", $text) === 1 => self::THEM,
            default => null,
        };
    }

    /**
     * The whole name and the first one of it. Not "the" of "The Tile House".
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function called(array $names): array
    {
        $called = [];
        foreach ($names as $name) {
            $name = trim((string) preg_replace(['/[’‘]/u', '/\s+/u'], ["'", ' '], mb_strtolower($name)));
            $first = explode(' ', $name)[0];
            array_push($called, $name, ...(mb_strlen($first) > 2 && $first !== 'the' ? [$first] : []));
        }

        return array_values(array_unique(array_filter($called)));
    }
}
