<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/*
 * The key facts reader after the call (Madad MA-11, Gulf plan GT-02) passes the shared table key_facts.json, the same
 * cases the Python starter and the Rust reader pass. The table is the truth: a new mistake becomes a new row first.
 */

/** A value as the table compares it: 15000 and 15000.0 are the same, "15000" is not. */
function sharedValue(mixed $v): mixed
{
    return is_array($v) ? array_map(sharedValue(...), $v) : (is_int($v) || is_float($v) ? Text::key($v) : $v);
}

/** @return array<string, array{0: array}> the rows of one section, named by their id */
function sharedRows(string $section): array
{
    $rows = [];
    foreach (Book::table('key_facts')[$section] as $row) {
        $rows[$row['id']] = [$row];
    }

    return $rows;
}

it('reads every line of the shared table', function (array $row) {
    expect(sharedValue(array_map(fn (Fact $f): array => $f->row(), KeyFacts::read($row['text'], $row['lang']))))->toBe(sharedValue($row['facts']));
})->with(sharedRows('read'));

it('compares every pair of the shared table', function (array $row) {
    $doubts = KeyFacts::compare($row['first'], $row['second'], $row['lang'], $row['second_lang']);
    expect(sharedValue(array_map(fn (Doubt $d): array => [$d->kind, $d->first?->value, $d->second?->value], $doubts)))->toBe(sharedValue($row['doubts']));
})->with(sharedRows('compare'));

it('says yes, no or not yet as the shared table does', function (array $row) {
    expect(KeyFacts::answer($row['text'], $row['lang']))->toBe($row['answer']);
})->with(sharedRows('answer'));

it('tells which day Urdu "kal" is as the shared table does', function (array $row) {
    expect(KeyFacts::whichDay($row['text'], $row['lang']))->toBe($row['day']);
})->with(sharedRows('which_day'));

it('finds the wrong letters as the shared table does', function (array $row) {
    expect(KeyFacts::wrongScript($row['text'], $row['lang']))->toBe($row['wrong']);
})->with(sharedRows('wrong_script'));

it('knows the exact place of the words, in characters inside and in UTF-16 at the border', function () {
    $text = 'الميزانية خمستعش ألف ريال تقريبا';
    $fact = KeyFacts::read($text, 'ar')[0];
    expect(mb_substr($text, $fact->start, $fact->end - $fact->start))->toBe('خمستعش ألف ريال')
        ->and(KeyFacts::read('so it is SAR 9,000 now', 'en')[0]->text)->toBe('SAR 9,000');

    // An emoji is two UTF-16 units: a price after it moves by one more unit than characters.
    $line = 'ok 👍 the price is SAR 9,000';
    $price = KeyFacts::read($line, 'en')[0];
    expect($price->text)->toBe('SAR 9,000')
        ->and($price->start)->toBe(18)
        ->and(Text::utf16($line, $price->start))->toBe(19)
        ->and(Text::utf16($line, $price->end))->toBe(28);
});

it('reads Gulf and Urdu numbers and keeps a translation that changes 15,000 to 50,000 apart', function () {
    expect(sharedValue(array_map(fn (Fact $f): array => $f->row(), KeyFacts::read('الميزانية خمستعش ألف ريال', 'ar'))))->toBe(sharedValue([['amount', 15000, 'riyal']]))
        ->and(KeyFacts::compare('قیمت پندرہ ہزار روپے ہے', 'The price is 15,000 rupees', 'ur', 'en'))->toBe([])
        ->and(sharedValue(array_map(fn (Doubt $d): array => [$d->kind, $d->first?->value, $d->second?->value], KeyFacts::compare('قیمت پندرہ ہزار روپے ہے', 'The price is 50,000 rupees', 'ur', 'en'))))
        ->toBe(sharedValue([['amount', 15000, 50000]]));
});

it('keeps the web copy of the shared tables byte for byte the same as services/madad-core/data', function () {
    $shared = dirname(__DIR__, 4).'/services/madad-core/data';
    $web = dirname(__DIR__, 3).'/resources/madad/data';
    expect(is_dir($shared))->toBeTrue('services/madad-core/data is the one copy of the shared tables');
    $names = fn (string $dir): array => array_map('basename', glob($dir.'/*.json') ?: []);
    expect($names($web))->toBe($names($shared));
    foreach ($names($shared) as $name) {
        expect(hash_file('sha256', $web.'/'.$name))->toBe(hash_file('sha256', $shared.'/'.$name), "resources/madad/data/{$name} differs: copy it from services/madad-core/data");
    }
});
