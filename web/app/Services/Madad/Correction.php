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

    /** The other side in what our user types: each as a whole word, the last ones also with something joined to them. */
    private const OTHERS = ['they', 'them', 'their', 'theirs', 'he', 'him', 'his', 'she', 'her', 'hers', 'you', 'your', 'yours', 'other side', 'هو', 'هي', 'هم', 'أنت', 'انت', 'أنتم', 'انتم', 'وہ', 'آپ', 'ان', 'انہیں', 'wo', 'woh', 'aap'];

    private const OTHERS_JOINED = ['client', 'customer', 'عميل', 'عملاء', 'زبون', 'زبائن', 'الطرف', 'کلائنٹ', 'گاہک'];

    /** A verb that somebody else does, without a word for who: "سيرسل", "بھیجے گا". Not a month, a day or a number. */
    private const OTHERS_DO = '(?<!\p{L})(?:(?!(?:يوم|يومين|يوما|يناير|يونيو|يوليو|يمين|يسار)(?!\p{L}))[سوفب]{0,2}ي\p{L}{2,}|ست(?!ين(?!\p{L}))\p{L}{2,})(?!\p{L})|(?<!وں)(?<!وں\s)(?<=[\s\p{L}])گ[اےی](?!\p{L})|(?:\p{L}(?:ega|egi|enge)|(?<!un\s)(?<!\p{L})g[aei])(?!\p{L})';

    /** Our user and their side. */
    private const OURS = '(?<![\p{L}\p{N}])(?:i|we|me|us|my|mine|our|ours|أنا|انا|نحن|إحنا|احنا|لنا|منا|قبلنا|ہم|مجھے|ہمیں|میر[اےی]|ہمار[اےی]|hum)(?![\p{L}\p{N}])|(?<!\p{L})(?:سأ|سن(?!(?:ة|تين|تان|وات)(?!\p{L})))\p{L}{2,}|وں\s?گ[ایے](?!\p{L})|(?:oo|u)n\s?g[aei](?!\p{L})';

    /** "I will", at the very beginning: then it is our user's, whoever else is in it. */
    private const I_WILL = '^(?:(?:i|we)(?:\'ll| will| shall| must| can| am going to| are going to|\'m going to|\'re going to)(?!\p{L})|(?:(?:أنا|انا|نحن|إحنا|احنا)\s)?سأ(?!ل(?!\p{L}|\p{L}))\p{L}{2,}|(?:أنا|انا|نحن|إحنا|احنا)\s(?:سن|سوف [أن])\p{L}{2,})';

    /**
     * Whether what was typed for a promise may be done by somebody else than the one it is from: "The client sends the drawings"
     * in place of our own "I will send the drawings". Then nobody is said to have promised it: the words stand as they were typed,
     * and the day stays known. Who does what in a sentence is not read here: a promise of ours keeps its "you promised" only when
     * the words name nobody of the other side, or begin with "I will"; theirs only when the words do not speak of us. Silence is
     * allowed, a wrong "you promised" is not.
     *
     * @param  string|null  $by  me or them, whose promise it was
     * @param  list<string>  $names  the people of the other side, and what our user calls the project
     */
    public static function saysAnother(string $text, ?string $by, array $names = []): bool
    {
        $text = trim((string) preg_replace(['/[’‘]/u', '/\s+/u'], ["'", ' '], mb_strtolower($text)));
        $has = static fn (string $pattern, string $in): bool => preg_match('/'.$pattern.'/u', $in) !== 0;
        if ($by !== 'me') {
            return $by === 'them' && $has(self::OURS, $text);
        }
        if ($has(self::I_WILL, $text) || ($has('^(?:میں|ہم)\s', $text) && ! $has('(?<!\p{L})(?:کہ|تو)(?!\p{L})', $text) && ! $has('(?<!وں|یں)(?<!وں\s|یں\s)گ[اےی](?!\p{L})', $text))) {
            return false;
        }
        // Each word of a name is one: "Mr Haddad" is Yusuf Haddad.
        $words = array_filter(preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower(implode(' ', $names))) ?: [], static fn (string $word): bool => mb_strlen($word) > 2 && ! in_array($word, ['the', 'and', 'for'], true));
        $list = static fn (array $all): string => implode('|', array_map(static fn (string $word): string => preg_quote($word, '/'), $all));

        return $has('(?<![\p{L}\p{N}])(?:'.$list(self::OTHERS).')(?![\p{L}\p{N}])|'.$list(self::OTHERS_JOINED).'|'.self::OTHERS_DO, $text)
            || ($words !== [] && $has('(?<![\p{L}\p{N}])[وفبلك]{0,2}(?:'.$list($words).')(?!\p{L})', $text));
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
