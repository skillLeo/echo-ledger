<?php

declare(strict_types=1);

/*
| The gates alone, without a model: the answers written by hand are claimed as facts, the traps too. It prints JSON for gates.mjs.
|   php gates.php <vendor/autoload.php> <web folder with the gates> <answers folder>
*/

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use Illuminate\Support\Carbon;

[, $autoload, $web, $folder] = $argv + [1 => '', 2 => '', 3 => ''];
is_file($autoload) && is_dir("{$web}/app/Services/Madad/Facts") && is_dir($folder) || exit("gates.php <vendor/autoload.php> <web folder with the gates> <answers folder>\n");
require $autoload;
// The gates of this folder, also when the vendor folder is another one's.
spl_autoload_register(static function (string $class) use ($web): void {
    $file = $web.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
    str_starts_with($class, 'App\\') && is_file($file) && require $file;
}, prepend: true);
(new Illuminate\Foundation\Application($web))->useStoragePath(sys_get_temp_dir());

/** @return list<Line> as the product hands them to the gates */
function linesOf(array $source): array
{
    if ($source['source'] !== 'document') {
        $isOne = $source['recording'] === 'one_channel';
        $me = $isOne ? $source['speaker_me'] : 'Me';
        $other = $isOne ? ($me === 'Speaker A' ? 'Speaker B' : 'Speaker A') : 'Client';

        return Lines::ofCall(array_map(static fn (array $line): array => [...$line, 'start_ms' => $line['at_ms'], 'speaker' => $line['who'] === 'me' ? $me : $other,
            'language' => explode('-', $source['language'])[0], 'words' => []], $source['lines']), $isOne ? $me : null);
    }
    $seen = [];
    foreach ($source['lines'] as $line) {
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', strtr($line['text'], array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9))), $found);
        $seen[$line['page']] = [...$seen[$line['page']] ?? [], ...array_map(static fn (string $number): float => (float) str_replace(',', '', $number), $found[0])];
    }

    if ($source['recording'] === 'table') {
        return cellsOf($source, $seen[1]);
    }

    // The second reader of a page saw the same numbers.
    return array_map(static fn (array $line): Line => new Line(ref: 'L'.$line['n'], text: $line['text'], side: $line['who'] === 'me' ? 'me' : 'them', language: $source['language'],
        page: $line['page'], written: true, numbers: $seen[$line['page']]), $source['lines']);
}

/**
 * A table as the product hands it over: a line for each cell, with the head of its column and the first cell of its row in front.
 *
 * @param  list<float>  $numbers
 * @return list<Line>
 */
function cellsOf(array $source, array $numbers): array
{
    $rows = array_map(static fn (array $line): array => array_map('trim', explode('|', $line['text'])), $source['lines']);
    $lines = [];
    foreach (array_slice($rows, 1, null, true) as $at => $cells) {
        foreach ($cells as $column => $cell) {
            $with = $column === 0 ? '' : "{$rows[0][0]}: {$cells[0]} | ";
            $cell === '' || $lines[] = new Line(ref: $source['sheet'].'!'.chr(65 + $column).($at + 1), text: "{$with}{$rows[0][$column]}: {$cell}", side: $source['lines'][$at]['who'], language: $source['language'],
                page: 1, written: true, numbers: $numbers);
        }
    }

    return $lines;
}

/** A cell is quoted with the head of its column: "Price, SAR: 45". */
function quoteOf(array $source, array $one): string
{
    return isset($one['cell']) ? trim(explode('|', $source['lines'][0]['text'])[ord(explode('!', $one['cell'])[1]) - 65]).': '.$one['quote'] : $one['quote'];
}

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
