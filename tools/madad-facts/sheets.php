<?php

declare(strict_types=1);

/*
| How the sheets of tools/madad-facts are handed to the product's own code: the classes of a web folder, and the lines of a call or a paper.
*/

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;

/** The classes of this web folder, also when the vendor folder is another one's. */
function useWeb(string $autoload, string $web): void
{
    require $autoload;
    spl_autoload_register(static function (string $class) use ($web): void {
        $file = $web.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        str_starts_with($class, 'App\\') && is_file($file) && require $file;
    }, prepend: true);
    (new Illuminate\Foundation\Application($web))->useStoragePath(sys_get_temp_dir());
}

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
