<?php

declare(strict_types=1);

/*
| The gates alone, without a model: the answers written by hand are claimed as facts, the traps too. It prints JSON for gates.mjs.
|   php gates.php <vendor/autoload.php> <web folder with the gates> <answers folder>
*/

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use Illuminate\Support\Carbon;

[, $autoload, $web, $folder] = $argv + [1 => '', 2 => '', 3 => ''];
is_file($autoload) && is_dir("{$web}/app/Services/Madad/Facts") && is_dir($folder) || exit("gates.php <vendor/autoload.php> <web folder with the gates> <answers folder>\n");
require __DIR__.'/sheets.php';
useWeb($autoload, $web);

$claim = static fn (array $source, array $one): Claim => new Claim($one['cell'] ?? 'L'.$one['n'], quoteOf($source, $one), $one['kind'], ($one['status'] ?? 'offered') === 'said' ? 'said' : 'offered', topic: $one['topic'],
    topicWords: $source['topics'][$one['topic']]['names'], yesRef: isset($one['yes']) ? 'L'.$one['yes']['n'] : null, yesQuote: $one['yes']['quote'] ?? null);
$out = [];
foreach (['open', 'locked'] as $part) {
    foreach (glob("{$folder}/{$part}/*.json") ?: [] as $file) {
        $source = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $lines = linesOf($source);
        $on = Carbon::parse($source['start']);
        $run = static function (array $ones) use ($source, $lines, $on, $claim): array {
            $passed = Gates::run($source['source'], $lines, array_map(static fn (array $one): Claim => $claim($source, $one), $ones), $on);
            $places = array_column($source['lines'], null, 'n');

            return ['facts' => array_map(static fn ($fact): array => [...$fact->columns(), 'topic' => $fact->topic,
                'line_ref' => $source['source'] === 'document' ? $places[(int) substr($fact->quote->line->ref, 1)]['ref'] ?? $fact->quote->line->ref : null], $passed->facts), 'dropped' => $passed->dropped];
        };
        $facts = array_values(array_filter($source['facts'], static fn (array $one): bool => ! ($one['optional'] ?? false)));
        $out[$source['id']] = ['together' => $run($facts), 'facts' => array_combine(array_column($facts, 'id'), array_map(static fn (array $one): array => $run([$one]), $facts)),
            'traps' => array_combine(array_column($source['traps'], 'id'), array_map(static fn (array $one): array => $run([$one]), $source['traps']))];
    }
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
