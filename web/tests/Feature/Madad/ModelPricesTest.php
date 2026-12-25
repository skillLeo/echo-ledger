<?php

declare(strict_types=1);

/*
 * Every model that a call may ask (config/madad.php, `asks`) has its price in the relay's own list, relay.toml. The relay asks
 * no model without a price, so one that is missing there would stay silent, and nobody would see why. Where this server's list
 * (config/assist.php) knows the model too, both have the same numbers.
 */

/** @return array<string, array<string, array<string, float>>> model => `price`, `long_context` and `fast`, as relay.toml has them */
function relayPriceList(string $toml): array
{
    $list = [];
    foreach (array_slice(preg_split('/^\[models\."/m', $toml) ?: [], 1) as $part) {
        [$model, $rest] = explode('"]', $part, 2);
        // Up to the next table of any other name.
        $own = preg_split('/^\[/m', $rest)[0] ?? '';
        preg_match_all('/^(price|long_context|fast) = \{ (.+) \}$/m', $own, $rows, PREG_SET_ORDER);
        foreach ($rows as [, $name, $numbers]) {
            preg_match_all('/(\w+) = ([0-9.]+)/', $numbers, $found, PREG_SET_ORDER);
            $list[$model][$name] = array_map(floatval(...), array_column($found, 2, 1));
        }
    }

    return $list;
}

/** @return list<string> every model under `asks`, whatever card it stands under */
function askedModels(): array
{
    $cards = array_filter((array) config('madad'), is_array(...));
    $asks = array_merge(...array_values(array_map(static fn (array $card): array => array_values((array) ($card['asks'] ?? [])), $cards)));

    return array_values(array_unique(array_merge(...array_column($asks, 'models'))));
}

it('has a price in the relay for every model a call may ask, the same as this server\'s', function (): void {
    $relay = relayPriceList((string) file_get_contents(base_path('../services/assist-relay/config/relay.toml')));
    $asked = askedModels();
    expect($asked)->toContain('claude-haiku-5-5')->toContain('claude-sonnet-5-6')->toContain('claude-opus-5-5');

    foreach ($asked as $model) {
        expect(isset($relay[$model]))->toBeTrue("{$model} has a price in relay.toml");
        expect(array_keys($relay[$model]['price'] ?? []))->toEqualCanonicalizing(['input', 'cache_write', 'cache_read', 'output'], "the price of {$model} in relay.toml")
            ->and(min($relay[$model]['price']))->toBeGreaterThan(0, "{$model} costs something in relay.toml");
        $ours = config('assist.models')[$model] ?? null;
        foreach ($ours === null ? [] : ['price', 'long_context', ...array_intersect(['fast'], array_keys($ours))] as $row) {
            // The price of a cache that is kept for an hour stands only in this server's list.
            $here = array_diff_key((array) ($ours[$row] ?? []), ['cache_write_1h' => 0]);
            expect($relay[$model][$row] ?? [])->toEqual(array_map(floatval(...), $here), "{$row} of {$model}: relay.toml and config/assist.php");
        }
    }

    // The relay asks this one in the company's fast way, so it needs that price as well.
    expect(array_keys($relay['claude-opus-5-5']['fast'] ?? []))->toEqualCanonicalizing(['input', 'cache_write', 'cache_read', 'output'])
        ->and(min($relay['claude-opus-5-5']['fast']))->toBeGreaterThan(0);
});
