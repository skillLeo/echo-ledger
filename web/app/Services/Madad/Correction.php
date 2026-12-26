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

    /** Words by which the person who types says that they do it themselves. */
    private const MINE = '/(?<![\p{L}\p{N}])(?:(?:i|we)(?:[\'’](?:ll|m|re))?|أنا|انا|نحن|إحنا|احنا|س[أن]\p{L}{2,}|ہم|main|hum)(?![\p{L}\p{N}])|^میں(?!\p{L})|\p{L}وں\s*گ[ای](?!\p{L})/iu';

    /** And by which they say that the other side does. */
    private const THEIRS = ['client', 'customer', 'other side', 'they', 'they\'ll', 'he', 'he\'ll', 'she', 'she\'ll', 'you', 'you\'ll',
        'العميل', 'الزبون', 'الطرف الآخر', 'هو', 'هي', 'هم', 'أنت', 'انت', 'أنتم', 'انتم', 'کلائنٹ', 'گاہک', 'وہ', 'آپ', 'wo', 'woh', 'aap'];

    /** Behind one of these the word is not who does it: "to the client", "when they pay". */
    private const NOT_AFTER = ['to', 'for', 'from', 'with', 'by', 'after', 'when', 'once', 'if', 'before', 'until', 'إلى', 'الى', 'مع', 'من', 'عند', 'عندما', 'لما', 'إذا', 'اذا', 'قبل', 'بعد', 'جب', 'اگر'];

    /** In Urdu it stands behind the word: "کلائنٹ کو". */
    private const NOT_BEFORE = 'کو|کے|سے|کا|کی|پر|ko|ke|se|ka|ki';

    /**
     * Whether what was typed for a promise says that somebody else does it than the one it is from: "The client sends the
     * drawings" in place of our own "I will send the drawings". Then nobody is known to have promised it: the words stand as
     * they were typed, and no page and no call says "you promised" or "they promised".
     *
     * @param  string|null  $by  me or them, whose promise it was
     * @param  list<string>  $names  the people of the other side
     */
    public static function saysAnother(string $text, ?string $by, array $names = []): bool
    {
        $isMine = preg_match(self::MINE, trim($text)) === 1;
        $words = array_merge(...array_map(static fn (string $name): array => [$name, ...array_filter(preg_split('/\s+/u', $name) ?: [], static fn (string $word): bool => mb_strlen($word) > 2)], $names));
        $theirs = implode('|', array_map(static fn (string $word): string => preg_quote($word, '/'), [...self::THEIRS, ...$words]));
        $after = implode('|', array_merge(...array_map(static fn (string $word): array => ["{$word} ", "{$word} the ", "{$word} our "], self::NOT_AFTER)));
        $isTheirs = preg_match("/(?<![\\p{L}\\p{N}])(?<!{$after})(?:{$theirs})(?![\\p{L}\\p{N}])(?!\\s+(?:".self::NOT_BEFORE.')(?!\p{L}))/iu', $text) === 1;

        return ($by === 'me' && $isTheirs && ! $isMine) || ($by === 'them' && $isMine && ! $isTheirs);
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
