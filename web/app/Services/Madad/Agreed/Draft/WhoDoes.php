<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Text;

/**
 * Whether the speaker of a sentence is the one who does the task in it. Only a sentence that says one single thing, with "I" or "we" right
 * beside a word for doing something, says so: "I will send it", أرسل لك, بھیجوں گا. Everything else is a question to the owner, for a task with the wrong name on it is worse
 * than one tap: "you send it", "send it, please", "the photos come on Thursday", "I hope he sends it".
 */
final class WhoDoes
{
    private const S = Text::SPACE;

    /** The end of a word, and the beginning of one. */
    private const E = '(?!\p{L})';

    private const B = '(?<!\p{L})';

    public static function isSpeaker(string $text, string $lang): bool
    {
        $text = preg_replace(['/'.self::B.'let me'.self::E.'/ui', '/'.self::B.'let you know'.self::E.'/ui'], ['I will', 'write'], $text) ?? $text;
        $one = OneThing::in($text, $lang);

        return $one !== null && self::saysI($one) && ! self::saysOther($one, $lang);
    }

    /**
     * "I", "we" or the verb itself begins it, behind a day at most: in "Khalid says I send it" and أحمد أرسل لك somebody else stands there.
     *
     * @param  string  $text  one thing (OneThing::in)
     */
    public static function saysI(string $text): bool
    {
        $s = self::S;
        $does = implode('|', array_map(preg_quote(...), DraftWords::list('i_do', 'en')));
        $verb = '(?:'.self::arabicVerbs().')\p{L}{0,4}';
        // An Urdu verb ends its sentence; behind it stands a day at most.
        $end = "(?:{$s}|کو|تک|ko|tak|[.!۔])*$";
        $to = "(?:{$s}+\p{L}+){0,8}?{$s}+";

        return array_any([
            "(?:I|we)(?:'ll|'m going to|'re going to|{$s}+(?:will|can|shall|am going to|are going to))?(?:{$s}+(?:then|also|just|still|gladly|definitely|personally))?{$s}+(?:{$does})",
            // أنا أرسل, إحنا نجيب, راح أرسل, نطرش لج, برسلها. أرسل alone is "he sent" and "send it" too.
            "(?:أنا|انا){$s}+(?:(?:راح|رح|سوف){$s}+)?ب?[أا]?{$verb}", "(?:إحنا|احنا|نحن|حنا){$s}+(?:(?:راح|رح|سوف){$s}+)?ب?ن{$verb}", "(?:راح|رح|سوف){$s}+[أان]{$verb}", "(?:بأ|بن|ن|ب){$verb}",
            // میں بھیجوں گا, بھیجتی ہوں, ہم بھیجیں گے. In ہم کو علی بھیجیں گے he does it.
            "(?:میں{$to}|(?:\p{L}+{$s}+)?)(?:\p{L}+وں{$s}*(?:گا|گی)|\p{L}+(?:تا|تی){$s}+ہوں|(?:رہا|رہی){$s}+ہوں){$end}", "ہم(?:{$s}+(?!(?:کو|سے|نے|پر|سب|صاحب)".self::E.")\p{L}+){0,8}?{$s}+\p{L}+(?:یں|ئیں){$s}*گے{$end}",
            "(?:(?:main|mein|mai){$to}|(?:\p{L}+{$s}+)?)(?:\p{L}+(?:u|oo)n{$s}*g[ai]|\p{L}+t[ai]{$s}+(?:hoon|hun)|(?:raha|rahi){$s}+(?:hoon|hun)){$end}", "hum(?:{$s}+(?!(?:ko|se|ne|par|sab|sahab)".self::E.")\p{L}+){0,8}?{$s}+\p{L}+en{$s}*ge{$end}",
        ], static fn (string $i): bool => preg_match("/^(?:{$s}|on|at|by|in|the|morning|evening|يوم|في|کو|تک|ko|tak|[.!?؟۔،,])*".self::B.'(?:'.$i.')'.self::E.'/ui', $text) === 1);
    }

    /** The middle of the Arabic verbs for doing something: رسل in أرسل, نرسل, برسلها. */
    public static function arabicVerbs(): string
    {
        return implode('|', array_map(preg_quote(...), DraftWords::list('i_do', 'ar')));
    }

    private static function saysOther(string $text, string $lang): bool
    {
        $s = self::S;
        // "I send you", "for you": to them. Any other "you" can be who does it.
        $to = implode('|', array_map(preg_quote(...), [...DraftWords::list('i_do', 'en'), 'to', 'for', 'with']));
        $rest = preg_replace('/'.self::B."(?:{$to}){$s}+you(?!{$s}+to".self::E.')'.self::E.'/ui', ' ', $text) ?? $text;
        // ہم بھیجیں گے is no order, and بھیجیں alone is one.
        $orders = preg_replace("/\p{L}+(?:یں|ئیں){$s}*گے".self::E.'/u', ' ', $text) ?? $text;

        return preg_match('/'.self::B.'(?:you|he|she|they)'.self::E.'/ui', $rest) === 1
            || preg_match('/'.self::B.'(?:آپ|aap)'.self::E."(?!{$s}+(?:کو|کے|کا|کی|تک|ko|ke|ka|ki|tak)".self::E.')/ui', $text) === 1
            || DraftWords::has('you_do', $orders, $lang) || Words::has('asks_nicely', $text, $lang);
    }
}
