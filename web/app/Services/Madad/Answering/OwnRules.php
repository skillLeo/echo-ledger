<?php

declare(strict_types=1);

namespace App\Services\Madad\Answering;

use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\SaidDay;

/**
 * The private rules of a page's owner beside a change: whether a new value breaks one, or is exactly its limit. Code compares, and
 * only where it is sure: the same coin, the same kind of value, no "per month". For the owner's own screen, and to keep the
 * number of a rule out of what is sent.
 *
 * @phpstan-import-type Value from Body
 * @phpstan-import-type RuleRow from ProjectFacts
 *
 * @phpstan-type Says array{text: string, breaks: bool}
 */
final readonly class OwnRules
{
    /** Smaller numbers are days, pages and hours in any sentence. */
    private const TELLING = 100;

    /** @param  list<RuleRow>  $rules */
    public function __construct(private array $rules, private string $day, private ?string $country) {}

    /**
     * What the rules say about a line that would have the value [$new].
     *
     * A limit that the line breaks already is about something else: "not below 4,500" is no rule for a logo of 800.
     *
     * @param  Value|null  $old  null for a line that is not there yet: no limit is known to be about it
     * @param  Value  $new
     * @return list<Says>
     */
    public function about(?array $old, array $new): array
    {
        $says = [];
        foreach ($this->rules as $rule) {
            $is = $this->compare($rule, $new);
            $was = $old === null ? null : $this->compare($rule, $old);
            if ($is === null) {
                continue;
            }
            [$breaks, $isLimit] = match ($rule['op']) {
                'at_least' => [$is < 0, $is === 0],
                'at_most' => [$is > 0, $is === 0],
                default => [$is === 0, false],
            };
            $kept = $rule['op'] === 'never' || ($was !== null && ($rule['op'] === 'at_least' ? $was >= 0 : $was <= 0));
            if ($kept && ($breaks || $isLimit)) {
                $says[] = ['text' => $rule['text'], 'breaks' => $breaks];
            }
        }

        return $says;
    }

    /**
     * Whether [$words], which are going to leave the account, hold the number of a private rule that does not stand on [$body],
     * the page that goes with them: it would tell the other side what the owner never told.
     *
     * @param  array<string, mixed>  $body
     */
    public function isToldIn(string $words, array $body): bool
    {
        $facts = array_merge(...array_map(static fn (string $lang): array => KeyFacts::read($words, $lang), ['en', 'ar', 'ur', 'ur-Latn']));
        $digits = self::digits($words);
        $open = array_column($body['points'] ?? [], 'value');

        return array_any($this->rules, function (array $rule) use ($facts, $digits, $open): bool {
            $limit = $rule['value'] ?? null;
            if ($limit === null || array_any($open, fn (array $value): bool => $this->compare([...$rule, 'value' => array_diff_key($limit, ['per' => 0])], $value) === 0)) {
                return false;
            }
            if (! in_array($limit['kind'] ?? null, ['amount', 'number', 'percent'], true) || ! is_numeric($limit['value'] ?? null)) {
                return array_any($facts, static fn (Fact $fact): bool => $fact->kind === ($limit['kind'] ?? null) && $fact->value === ($limit['value'] ?? null) && $fact->unit === ($limit['unit'] ?? null));
            }
            $number = (float) $limit['value'];
            $isPercent = $limit['kind'] === 'percent';
            $kinds = $isPercent ? ['percent'] : ['amount', 'number'];

            return array_any($facts, static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && ($fact->kind !== 'number' || $number >= self::TELLING)
                && ((float) $fact->value === $number || array_any($fact->also, static fn (array $also): bool => (float) ($also[1] ?? -1) === $number)))
                || (! $isPercent && $number >= self::TELLING && array_intersect($digits, array_map(static fn (int $more): string => (string) (int) round($number * $more), [1, 100, 1000])) !== []);
        });
    }

    /**
     * -1, 0 or 1: [$value] is below, at or above the limit of [$rule]. Null: they cannot be compared.
     *
     * @param  array<string, mixed>  $rule
     * @param  Value  $value
     */
    private function compare(array $rule, array $value): ?int
    {
        $limit = $rule['value'] ?? null;
        if (! is_array($limit) || isset($limit['per'])) {
            return null;
        }
        $kind = $limit['kind'] ?? null;
        if (in_array($kind, ['date', 'month', 'weekday'], true)) {
            return isset($value['date']) ? $this->compareDay($rule, (string) $value['date']) : null;
        }
        if (! is_numeric($limit['value'] ?? null)) {
            return null;
        }
        if ($kind === 'percent') {
            return isset($value['percent']) ? (float) $value['percent'] <=> (float) $limit['value'] : null;
        }

        return $kind === 'amount' && isset($value['money']) && Lists::all()->sameMoney($limit['unit'] ?? null, (string) $value['unit'])
            ? $value['money'] <=> (int) round((float) $limit['value'] * 10 ** PageMoney::places((string) $value['unit'])) : null;
    }

    /** @param  array<string, mixed>  $rule */
    private function compareDay(array $rule, string $day): ?int
    {
        $limit = $rule['value'];
        if ($limit['kind'] === 'weekday') {
            return $rule['op'] === 'never' && strtolower((new \DateTimeImmutable($day))->format('l')) === $limit['value'] ? 0 : null;
        }
        $days = SaidDay::fact(['kind' => $limit['kind'], 'value' => $limit['value'], 'unit' => $limit['unit'] ?? null], $this->day, $this->country)->days();
        if (count($days) !== 1) {
            return null;
        }
        [$from, $to] = $days[0];

        return $day < $from ? -1 : ($day > $to ? 1 : 0);
    }

    /** @return list<string> every number in [$words] as bare digits, whatever stands between them: "4,500", "4 500", "٤٬٥٠٠" */
    private static function digits(string $words): array
    {
        preg_match_all('/\d+(?:[.,\x{066b}\x{066c}\'\x{2019}\s\x{00a0}\x{202f}_-]\d+)*/u', PageText::plainDigits($words), $long);
        preg_match_all('/\d+(?:[.,\x{066b}\x{066c}\'\x{2019}]\d+)*/u', PageText::plainDigits($words), $short);

        return array_values(array_unique(array_map(static fn (string $number): string => ltrim((string) preg_replace('/\D+/u', '', $number), '0'), [...$long[0], ...$short[0]])));
    }
}
