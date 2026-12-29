<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Orders;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\ProjectFacts;

/**
 * One point of the page before a call, in our own words, for the question about its sentences (Sentences): what was agreed
 * last, a promise, an offer. Code writes the line from the kept value. Nothing that was said or written in a source goes
 * along, no topic that is a person, and nothing of the person's own rules: also not that there is one.
 *
 * @phpstan-import-type TopicRow from ProjectFacts
 */
final readonly class SentencePoint
{
    /** The kinds of a value a line can say so that the reader finds the same in it again. */
    private const SAID = ['amount', 'percent', 'number', 'duration', 'date', 'month', 'time'];

    private const MONEY = ['riyal' => 'riyals', 'dirham' => 'dirhams', 'dinar' => 'dinars', 'dollar' => 'dollars', 'rupee' => 'rupees', 'pound' => 'pounds'];

    private const PER = ['hour' => 'an hour', 'day' => 'a day', 'week' => 'a week', 'month' => 'a month', 'year' => 'a year', 'piece' => 'each'];

    private const SCOPE = ['included' => 'it is included in the price', 'not_included' => 'it is not included in the price', 'own_price' => 'it has its own price'];

    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    private const NAME_WORDS = 5;

    private const NAME_LETTERS = 40;

    /**
     * @param  'agreed'|'yes_waits'|'offer'|'promise'  $what
     * @param  string|null  $by  me | them: who said it
     * @param  TopicRow  $topic
     * @param  array<string, string>  $names  those names of the topic that may go out, by language
     */
    public function __construct(public string $what, public ?string $by, public array $topic, public array $names, public string $line, public ?string $tax) {}

    /**
     * The points of the page that a sentence can be about, in its order.
     *
     * @param  array<string, mixed>  $page  BeforeCall::page
     * @return list<self>
     */
    public static function ofPage(Known $known, array $page): array
    {
        $topics = array_column($known->topics, null, 'slug');
        // "Which one is right?": as long as the person was not sure, neither of the two is said to anybody.
        $unsure = $page['which']['topic']['id'] ?? null;
        $words = $known->words();
        // And nobody asks about what is not the last word: something newer waits for the person, or calls it off.
        $isLast = [
            'promise' => static fn (string $id): bool => in_array($id, array_column($known->checkedPromises(), 'id'), true),
            'offer' => static fn (string $id, string $topic): bool => (array_find($words[$topic] ?? [], static fn (array $fact): bool => $fact['kind'] !== 'promise' && ($fact['value'] ?? []) !== [])['id'] ?? null) === $id,
        ];
        // Nobody can tell from what was said whether a gift still holds, and "Right" only says that it was heard right. Only what the person
        // wrote themselves is said to be in the price.
        $typed = array_column(array_filter($known->facts, static fn (array $fact): bool => $fact['source']['type'] === 'user'), 'id');
        $points = [];
        foreach ([...($page['last_agreed'] === null ? [] : [['what' => 'agreed', ...$page['last_agreed']]]), ...$page['open']] as $shown) {
            $topic = $topics[$shown['topic']['id'] ?? ''] ?? null;
            // What nobody has looked at yet is said to nobody.
            if ($topic === null || ($shown['checked'] ?? true) === false || $topic['slug'] === $unsure || $topic['kind'] === 'person' || ($shown['value']['value'] ?? null) === 'cancelled'
                || ! ($isLast[$shown['what']] ?? static fn (): bool => true)($shown['id'], $topic['id'])) {
                continue;
            }
            $names = array_filter(array_intersect_key($topic['names'], ['en' => 0, 'ar' => 0, 'ur' => 0]), self::isName(...));
            if ($names === []) {
                continue;
            }
            $isOnlyHeard = ($shown['value']['kind'] ?? null) === 'scope' && $shown['value']['value'] === 'included' && ! in_array($shown['id'], $typed, true);
            $value = $shown['what'] === 'promise' || $isOnlyHeard ? null : self::value($shown);
            $points[] = new self($shown['what'], $shown['by'] ?? null, $topic, $names, self::line($shown, $value), $value === null ? null : ($shown['tax'] ?? null));
        }

        return $points;
    }

    /** @return array{topic: array<string, string>, fact: string} what goes out */
    public function sent(): array
    {
        return ['topic' => $this->names, 'fact' => $this->line];
    }

    /** @return list<Fact> every number, day and "not" a sentence about it may say */
    public function facts(): array
    {
        return KeyFacts::read($this->line, 'en');
    }

    /** @param  array<string, mixed>  $shown */
    private static function line(array $shown, ?string $value): string
    {
        $who = ['me' => 'We', 'them' => 'The other side'][$shown['by'] ?? ''] ?? 'One side';
        $said = $value ?? 'something about this';

        return match ($shown['what']) {
            'agreed' => 'Both sides agreed on this'.($value === null ? '.' : ": {$value}."),
            'yes_waits' => "{$who} said: {$said}. ".(['me' => 'We', 'them' => 'The other side'][$shown['yes_by'] ?? ''] ?? 'The other one').' seemed to say yes. It still has to be confirmed.',
            'offer' => "{$who} offered: {$said}. An answer is still missing.",
            default => "{$who} promised this".(($due = self::day($shown['due'] ?? null)) === null ? '. The day is still open.' : " by {$due}.".(($shown['late'] ?? false) ? ' That day has passed.' : '')),
        };
    }

    /**
     * The value of a fact in words, or null for one that nobody can say for sure: "about five thousand", "tomorrow", and
     * whatever the reader does not find again in our own words.
     *
     * @param  array<string, mixed>  $shown
     */
    private static function value(array $shown): ?string
    {
        $value = $shown['value'] ?? null;
        if ($value === null || ($shown['soft'] ?? false)) {
            return null;
        }
        if (($value['kind'] ?? null) === 'scope') {
            return self::SCOPE[$value['value'] ?? ''] ?? null;
        }
        $words = in_array($value['kind'] ?? null, self::SAID, true) ? self::words($value) : null;
        $per = $value['per'] ?? null;
        if ($words === null || ($per !== null && ! isset(self::PER[$per]))) {
            return null;
        }
        $words .= $per === null ? '' : ' '.self::PER[$per];
        $found = KeyFacts::read($words, 'en');
        $same = array_filter($found, static fn (Fact $fact): bool => KeyFacts::same($fact, self::fact($value)) && ($fact->unit !== null || ! isset($value['unit'])));
        if (count($same) !== 1 || count($found) !== ($per === null || $per === 'piece' ? 1 : 2)) {
            return null;
        }

        return $words.match ($shown['tax'] ?? null) {
            'plus' => ' plus tax', 'included' => ' including tax', default => ''
        };
    }

    /**
     * The value as the reader keeps one, from how the page shows it (Known::value).
     *
     * @param  array<string, mixed>  $value
     */
    private static function fact(array $value): Fact
    {
        $is = $value['value'];

        return match (true) {
            $value['kind'] === 'date' => new Fact('date', $is['day'].'-'.$is['month'], isset($is['year']) ? (string) $is['year'] : null),
            $value['kind'] === 'time' && is_array($is) => new Fact('time', $is['min'] ?? 0, $is['half'] ?? null),
            default => new Fact($value['kind'], $is, isset($value['unit']) ? (string) $value['unit'] : null),
        };
    }

    /** @param  array<string, mixed>  $value */
    private static function words(array $value): ?string
    {
        $is = $value['value'] ?? null;
        $unit = $value['unit'] ?? null;
        $number = is_int($is) || is_float($is) ? rtrim(rtrim(number_format((float) $is, 2), '0'), '.') : null;

        return match ($value['kind']) {
            'amount' => $number === null || ! is_string($unit) ? null : $number.' '.(self::MONEY[$unit] ?? $unit),
            'percent' => $number === null ? null : $number.'%',
            'number' => $number,
            'duration' => $number === null || ! is_string($unit) ? null : "{$number} {$unit}".($number === '1' ? '' : 's'),
            'date' => ! is_array($is) || ! is_int($is['month'] ?? null) ? null : trim("{$is['day']} ".(self::MONTHS[$is['month'] - 1] ?? '').' '.($is['year'] ?? '')),
            'month' => trim((self::MONTHS[(int) $is - 1] ?? '').' '.($unit ?? '')) ?: null,
            'time' => is_array($is) ? self::clock($is['min'] ?? 0, $is['half'] ?? null) : (is_int($is) ? self::clock($is, null) : null),
            default => null,
        };
    }

    private static function clock(int $minutes, ?string $half): string
    {
        $hour = intdiv($minutes, 60);

        return ($half === null ? $hour : ($hour % 12 ?: 12)).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).($half === null ? '' : " {$half}");
    }

    /** "2026-12-27" as "27 December 2026". Without the weekday: "by Sunday" is another Sunday tomorrow. */
    private static function day(?string $date): ?string
    {
        return $date === null ? null : (int) substr($date, 8, 2).' '.self::MONTHS[(int) substr($date, 5, 2) - 1].' '.substr($date, 0, 4);
    }

    /** A name somebody typed or a model gave: it goes out only when it can do nothing but name a thing. */
    private static function isName(string $name): bool
    {
        return preg_match('/^(?:\p{Latin}|\p{Arabic}|\p{M})+(?:[ \'’&\/\x{200C}-]+(?:\p{Latin}|\p{Arabic}|\p{M})+)*$/u', $name) === 1
            && mb_strlen($name) <= self::NAME_LETTERS && count(preg_split('/[\s\/-]+/u', $name) ?: []) <= self::NAME_WORDS
            && PackNames::isSafe($name) && ! Orders::isOne(new Line(ref: '', text: $name));
    }
}
