<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Refusal;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\ValueGate;
use App\Services\Madad\KeyFacts\Book;

/**
 * What the person typed under "Fix", read by the same gate that reads a call: one clear value of the fact's own kind, or
 * an error that says what to type. "4,500" in place of "5,000 SAR a month plus VAT" is in SAR, a month and plus VAT: it is
 * the same price, only another number. Pure: it saves nothing.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 *
 * @phpstan-type Read array{value: array<string, int|float|string|bool>|null, language: string, reader: string}
 */
final class Correction
{
    private const NUMBER = 'Type one clear number, for example 4,500.';

    private const DAY = 'Type the day with its month, for example 27 December.';

    private const INCLUDED = 'Type "included" or "not included".';

    /**
     * @param  FactRow  $fact  the one that is corrected
     * @param  string  $zone  the person's own, in which a call has its day
     * @return Read
     */
    public static function read(string $text, array $fact, string $zone): array
    {
        $line = new Line('typed', $text);
        $read = ['value' => null, 'language' => $line->lang(), 'reader' => 'kf-'.Book::data()['version']];
        $isDay = $fact['kind'] === 'date' || $fact['kind'] === 'promise';
        if ($fact['value'] === null && ! $isDay) {
            return $read; // A name, a place, a condition: the words are all there is.
        }
        $old = $fact['value'] ?? [];
        // The day on the person's own calendar; the gate compares days as UTC has them.
        $day = ($fact['happened_at'] ?? null)?->copy()->setTimezone($zone)->shiftTimezone('UTC');
        // What is typed is about the fact's own topic, so a word like "included" needs no name beside it.
        $value = ValueGate::find(new Span($line, 0, mb_strlen($text, 'UTF-8')), $fact['kind'], [$text], answered: true, on: $day);
        $found = match (true) {
            $value === Refusal::Bare => self::bareNumber($line, $old),
            $value === Refusal::Use && $fact['kind'] === 'payment' => self::bareShare($line),
            $value instanceof Refusal || $value === null || $value->soft => null,
            default => $value->toArray(),
        };
        if ($found !== null && $isDay) {
            $found = self::onItsDay($found, $fact, $old, $zone);
        }
        $found = $found === null ? null : self::inPlaceOf($found, $old, $fact['kind']);
        if ($found === null && $fact['value'] === null) {
            return $read; // "Soon" became "next week": still no day that anybody can count from.
        }
        if ($found === null) {
            throw match (true) {
                $isDay => new ApiError(422, 'fix_needs_day', self::DAY),
                $fact['kind'] === 'scope' => new ApiError(422, 'fix_needs_included', self::INCLUDED),
                default => new ApiError(422, 'fix_needs_value', self::NUMBER),
            };
        }

        return ['value' => $found] + $read;
    }

    /** Words of a day, a time or a number. With one other word it is a sentence, and may speak of anybody. */
    private const DAY_WORDS = 'on|the|of|by|at|in|until|before|after|next|this|end|start|beginning|middle|day|days|week|weeks|month|months|year|years|today|tomorrow|tonight|morning|noon|afternoon|evening|am|pm|st|nd|rd|th'
        .'|(?:mon|tues|wednes|thurs|fri|satur|sun)day|january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sept?|oct|nov|dec|sar|aed|pkr|usd|eur|gbp|riyals?|dirhams?|rupees?|dollars?|percent'
        .'|في|يوم|أيام|بعد|قبل|حتى|الساعة|صباحا|صباحاً|مساء|مساءً|غدا|غداً|اليوم|القادم|القادمة|المقبل|المقبلة|نهاية|بداية|أسبوع|الأسبوع|أسبوعين|شهر|الشهر|شهرين|سنة|السنة|سنتين|ريال|درهم|من'
        .'|يناير|فبراير|مارس|أبريل|ابريل|مايو|يونيو|يوليو|أغسطس|اغسطس|سبتمبر|أكتوبر|اكتوبر|نوفمبر|ديسمبر|الأحد|الاحد|الاثنين|الإثنين|الثلاثاء|الأربعاء|الاربعاء|الخميس|الجمعة|السبت'
        .'|کو|تک|کے|میں|بجے|آج|کل|پرسوں|صبح|شام|دن|ہفتے|ہفتہ|مہینے|مہینہ|سال|اگلے|اگلا|آخر|شروع|بعد|پہلے|روپے|ریال|درہم'
        .'|جنوری|فروری|مارچ|اپریل|مئی|جون|جولائی|اگست|ستمبر|اکتوبر|نومبر|دسمبر|پیر|منگل|بدھ|جمعرات|جمعہ|اتوار';

    /** "I will" or "we will", at the very beginning. "سأل" is "he asked", and Sinan (سنان) is a name. */
    private const I_WILL = '^(?:(?:i|we)(?:\'ll| will| shall| am going to| are going to|\'m going to|\'re going to) \p{L}|سأ(?!ل)\p{L}{2,}|سوف [أن]\p{L}{2,}|(?:أنا|انا|نحن|إحنا|احنا) (?:سأ(?!ل)|سن|سوف [أن])\p{L}{2,})';

    /** A second part of the sentence, where somebody else may come in, or a no: "I will be away, the client will send it". */
    private const MORE = '[,،.;:!?؟۔]\s*\p{L}|\s[–—-]\s|\sو\p{L}|(?<!\p{L})(?:not|never|no|or|and|but|so|while|because|instead|لا|لن|أو|لكن|بل|نہیں|نہ|یا|اور|لیکن|بلکہ|کیونکہ)(?!\p{L})';

    /**
     * Whether a promise is still from the one it was from, after our user typed new words for it. Only when that is sure: the words
     * are a day or a number and nothing else, or, for our own, they are one simple sentence that begins with "I will". Every other sentence may speak of somebody
     * nobody here knows ("The buyer sends the drawings"). Then nobody is said to have promised it: the words stand as they were
     * typed, and the day stays known. Silence is allowed, a wrong "you promised" is not.
     *
     * @param  string|null  $by  me or them, whose promise it was
     */
    public static function keepsWhoPromised(string $text, ?string $by): bool
    {
        $text = trim((string) preg_replace(['/[’‘]/u', '/\s+/u'], ["'", ' '], mb_strtolower($text)));
        if ($by === null || $text === '') {
            return false;
        }
        if (preg_match('/^(?:(?:'.self::DAY_WORDS.')(?!\p{L})|\p{N}|[^\p{L}\p{N}])+$/u', $text) === 1) {
            return true;
        }

        if ($by !== 'me' || preg_match('/'.self::MORE.'/u', $text) !== 0) {
            return false;
        }

        // In Urdu the verb says it, at the end: "میں … بھیجوں گا". A second verb there may be of somebody else.
        return preg_match('/'.self::I_WILL.'/u', $text) === 1
            || preg_match('/^میں (?!.*(?:(?:ے|یں) ?گ[اےی]|کہ|چاہوں|جب|اگر)(?!\p{L})).*\p{L}وں ?گ[ای]$/u', $text) === 1;
    }

    /**
     * "45" in place of "50 SAR", "40" in place of "50%": too little to be sure of in a call, and clear here when nothing
     * else was typed.
     *
     * @param  array<string, mixed>  $old
     * @return array{kind: string, value: int|float}|null
     */
    private static function bareNumber(Line $line, array $old): ?array
    {
        $facts = $line->facts();
        $only = count($facts) === 1 && $facts[0]->kind === 'number' && $facts[0]->also === [] && trim($line->text) === trim($facts[0]->text);

        return in_array($old['kind'] ?? null, ['amount', 'percent'], true) && $only && (is_int($facts[0]->value) || is_float($facts[0]->value)) ? ['kind' => $old['kind'] === 'percent' ? 'percent' : 'number', 'value' => $facts[0]->value] : null;
    }

    /**
     * "40%" for a payment: in a call a share needs a word that says what it is a share of; here the payment itself says it,
     * when nothing else was typed.
     *
     * @return array{kind: string, value: int|float}|null
     */
    private static function bareShare(Line $line): ?array
    {
        $facts = $line->facts();
        $only = count($facts) === 1 && $facts[0]->kind === 'percent' && $facts[0]->also === [] && trim($line->text) === trim($facts[0]->text);

        return $only && (is_int($facts[0]->value) || is_float($facts[0]->value)) ? ['kind' => 'percent', 'value' => $facts[0]->value] : null;
    }

    /**
     * What was typed in the place of the old value. A number without its money is in the money of that value, and "riyals"
     * are the ones it names. How often it is paid and its tax stay as they were unless something else was typed: nobody
     * who types "4,500" for "5,000 a month" means once.
     *
     * @param  array<string, mixed>  $found
     * @param  array<string, mixed>  $old
     * @return array<string, mixed>|null null when a share stands where a price is asked
     */
    private static function inPlaceOf(array $found, array $old, string $kind): ?array
    {
        if (($old['kind'] ?? null) === 'amount' && isset($old['unit'])) {
            if ($found['kind'] === 'number') {
                $found = ['kind' => 'amount', 'unit' => $old['unit']] + $found;
            } elseif ($found['kind'] === 'amount' && in_array([$found['unit'] ?? null, $old['unit']], Book::data()['units']['same_currency'], true)) {
                $found = ['unit' => $old['unit']] + $found;
            }
        }
        $same = $found['kind'] === ($old['kind'] ?? null);
        if (! $same && $kind === 'price' && ($old['kind'] ?? null) === 'amount') {
            return null;
        }

        return $same ? $found + array_intersect_key($old, ['per' => true, 'tax' => true]) : $found;
    }

    /**
     * A day typed without its year is the first one after the moment it was talked about. A promise keeps it as a real date
     * too (`due`), or it would never be late. The day of the talk is the person's own: late in the evening in New York it is
     * the next day already in UTC.
     *
     * @param  array<string, mixed>  $found
     * @param  FactRow  $fact
     * @param  array<string, mixed>  $old
     * @return array<string, mixed>|null null when the words name no such day and one is needed
     */
    private static function onItsDay(array $found, array $fact, array $old, string $zone): ?array
    {
        $isDate = $found['kind'] === 'date' && preg_match('/^(\d{1,2})-(\d{1,2})$/', (string) $found['value'], $part) === 1;
        if (! $isDate) {
            return $fact['kind'] === 'promise' || ($old['kind'] ?? null) === 'date' ? null : $found;
        }
        $from = ($fact['happened_at'] ?? now())->copy()->setTimezone($zone);
        $years = isset($found['unit']) ? [(int) $found['unit']] : range($from->year, $from->year + 4);
        foreach ($years as $year) {
            if (! checkdate((int) $part[2], (int) $part[1], $year)) {
                continue;
            }
            $day = sprintf('%04d-%02d-%02d', $year, $part[2], $part[1]);
            if (isset($found['unit']) || $day >= $from->toDateString()) {
                return ['unit' => (string) $year] + $found + ($fact['kind'] === 'promise' ? ['due' => $day] : []);
            }
        }

        return null;
    }
}
