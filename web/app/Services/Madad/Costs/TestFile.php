<?php

declare(strict_types=1);

namespace App\Services\Madad\Costs;

/**
 * The person's file of a test call in the form of the call pack (docs/MADAD_PACK.md), made as large as it is wanted: the
 * topics of the call first, then copies of them with a number. Only its length matters here.
 */
final readonly class TestFile
{
    /** Topics and tokens. The largest is the largest that a pack may be. */
    public const SIZES = [
        'small' => ['topics' => 5, 'tokens' => 0],
        'normal' => ['topics' => 200, 'tokens' => 20_000],
        'largest' => ['topics' => 200, 'tokens' => PHP_INT_MAX],
    ];

    private const MOST_BYTES = 256 * 1024;

    /**
     * @param  string  $whole  what the sentences to say are made from
     * @param  list<array<string, mixed>>  $topics  what the first look points at: id, kind, names and the value now
     * @param  string  $short  the same as text
     */
    private function __construct(public string $whole, public array $topics, private string $short) {}

    /**
     * @param  list<array<string, mixed>>  $topics
     * @param  callable(string): int  $tokens
     */
    public static function of(array $topics, string $size, callable $tokens): self
    {
        $limit = self::SIZES[$size];
        $from = $topics === [] ? [['id' => 't', 'kind' => 'price', 'names' => ['en' => 'Point']]] : $topics;
        $proof = [['kind' => 'call', 'recording_id' => 'r_1dec', 'start_ms' => 872000, 'end_ms' => 875400, 'said_by' => 'them', 'quote' => 'This is what was said about it.', 'quote_lang' => 'en', 'at' => '2026-12-01T15:12:00+03:00', 'playable' => true]];
        $all = [];
        $bytes = $long = 0;
        // Each round makes the topics it has longer by one proof, when no more topics may come.
        for ($i = 0; $bytes < self::MOST_BYTES && $long < $limit['tokens'] || $i < $limit['topics'] && $limit['tokens'] === 0; $i++) {
            $n = $i % $limit['topics'];
            if ($i < $limit['topics']) {
                $topic = $from[$n % count($from)];
                $copy = intdiv($n, count($from));
                $topic['id'] .= $copy === 0 ? '' : "-{$copy}";
                $topic['names'] = $copy === 0 ? $topic['names'] : array_map(static fn (mixed $name): string => "{$name} {$copy}", $topic['names']);
                $new = [...$topic, 'deal' => $topic['deal'] ?? ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'], 'at' => '2026-12-01T15:12:00+03:00', 'proof' => $proof]];
                $all[$n] = $copy === 0 ? $topic : $new;
                $added = self::json($all[$n]);
            } else {
                $all[$n]['deal'] ??= [];
                $all[$n]['deal']['proof'] = [...$all[$n]['deal']['proof'] ?? [], ...$proof];
                $added = self::json($proof[0]);
            }
            if ($bytes + strlen($added) >= self::MOST_BYTES) {
                $all[$n] = $i < $limit['topics'] ? null : [...$all[$n], 'deal' => [...$all[$n]['deal'], 'proof' => array_slice($all[$n]['deal']['proof'], 0, -1)]];
                break;
            }
            $bytes += strlen($added) + 1;
            $long += $tokens($added);
        }
        $all = array_values(array_filter($all));
        $short = array_map(static fn (array $topic): array => array_filter(['id' => $topic['id'], 'kind' => $topic['kind'], 'names' => $topic['names'],
            'now' => $topic['deal']['value'] ?? $topic['last']['value'] ?? null], static fn (mixed $part): bool => $part !== null), $all);

        return new self(self::json($all), $short, self::json($short));
    }

    /**
     * What the first look gets of the file. [$values] are those said in this call: they belong behind the cache mark, and
     * stand here only to show what it costs when they do not.
     *
     * @param  array<string, mixed>  $values
     */
    public function forTheFirstLook(array $values = []): string
    {
        return $values === [] ? $this->short
            : self::json(array_map(static fn (array $topic): array => isset($values[$topic['id']]) ? [...$topic, 'now' => $values[$topic['id']]] : $topic, $this->topics));
    }

    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
