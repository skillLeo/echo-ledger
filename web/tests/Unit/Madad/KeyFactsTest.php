<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\SoundAlike;
use App\Services\Madad\KeyFacts\Text;

/*
 * The key facts reader after the call passes the shared table key_facts.json, the same cases as the reader of the relay
 * and the desktop. The table is the truth: a new mistake becomes a new row first.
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
    $facts = KeyFacts::read($row['text'], $row['lang']);
    expect(sharedValue(array_map(fn (Fact $f): array => $f->row(), $facts)))->toBe(sharedValue($row['facts']));
    // What is never clear for two ears is never sure after the call.
    if (isset($row['never_clear'])) {
        expect(array_map(fn (Fact $f): bool => $f->odd || $f->late, $facts))->toBe($row['never_clear']);
    }
})->with(sharedRows('read'));

it('doubts a year that only one of two ears has, and not in a translation or a deal', function (string $lang, string $year, string $none) {
    $doubts = static fn (string $first, string $second, bool $odd): array => array_map(static fn (Doubt $d): array => [$d->kind, $d->first?->unit, $d->second?->unit], KeyFacts::compare($first, $second, $lang, odd: $odd));

    expect($doubts($year, $none, true))->toBe([['date', '2026', null]])
        ->and($doubts($none, $year, true))->toBe([['date', null, '2026']])
        ->and($doubts($year, $none, false))->toBe([])
        ->and($doubts($year, $year, true))->toBe([])
        ->and($doubts($none, $none, true))->toBe([]);
})->with([
    ['en', 'We finish on 21 August 2026 for good', 'We finish on 21 August for good'],
    ['ar', 'ننتهي يوم 21 أغسطس سنة 2026 من العمل', 'ننتهي يوم 21 أغسطس من العمل'],
    ['ur', 'کام 21 اگست سن 2026 کو ختم ہے', 'کام 21 اگست کو ختم ہے'],
]);

it('compares every pair of the shared table', function (array $row) {
    $doubts = KeyFacts::compare($row['first'], $row['second'], $row['lang'], $row['second_lang'] ?? null);
    expect(sharedValue(array_map(fn (Doubt $d): array => [$d->kind, $d->first?->value, $d->second?->value], $doubts)))->toBe(sharedValue($row['doubts']));
})->with(sharedRows('compare'));

it('knows which readings sound alike as the shared table does, whichever comes first', function (array $row) {
    [$first, $second] = [KeyFacts::read($row['first'], $row['lang'])[0], KeyFacts::read($row['second'], $row['lang'])[0]];
    expect(SoundAlike::are($first, $second, $row['lang']))->toBe($row['alike'])
        ->and(SoundAlike::are($second, $first, $row['lang']))->toBe($row['alike']);
})->with(sharedRows('alike'));

it('has an answer for every two numbers, the same one the other way round', function (string $lang) {
    $numbers = [...range(0, 130), 150, 590, 950, 1050, 1090, 5090, 9050, 50_050, 90_090, 1.5, 2.5, 50.5, 90.5, 100_000, 150_000, 250_000, 5_000_000, 9_000_000, -50, -90];
    $wrong = [];
    foreach ($numbers as $x) {
        foreach ($numbers as $y) {
            [$one, $two] = [new Fact('number', $x), new Fact('number', $y)];
            if (SoundAlike::are($one, $two, $lang) !== SoundAlike::are($two, $one, $lang)) {
                $wrong[] = "{$x} and {$y}";
            }
        }
    }
    expect($wrong)->toBe([]);
})->with(['en', 'ar', 'ur', 'ur-Latn', 'fr']);

it('reads nothing into everyday words that sound a little like a number', function () {
    $wrong = [];
    $lines = 0;
    foreach (Book::table('key_facts')['ordinary']['rows'] as $row) {
        foreach ($row['frames'] as $frame) {
            foreach ($row['words'] as $word) {
                $text = str_replace('{}', $word, $frame['text']);
                $lines++;
                if (sharedValue(array_map(fn (Fact $f): array => $f->row(), KeyFacts::read($text, $row['lang']))) !== sharedValue($frame['facts'])) {
                    $wrong[] = $text;
                }
            }
        }
    }
    expect($wrong)->toBe([])->and($lines)->toBeGreaterThan(250);
});

it('is never sure of a price a day before a day of the month, nor of the ten in the one and twenty', function () {
    ['days' => $days, 'day_frames' => $dayFrames, 'ones' => $ones, 'tens' => $tens, 'units' => $units, 'one_frames' => $frames, 'alone' => $alone, 'pairs' => $pairs] = Book::table('key_facts')['only_a_mark'];
    $lines = $wrong = [];
    foreach ($days as [$said, , $own]) {
        foreach ($dayFrames as $frame) {
            $lines[str_replace('{}', $said, $frame['text'])] = $own === null ? $frame['sure'] : (str_starts_with($frame['text'], 'في') ? [$own, ...$frame['sure']] : [...$frame['sure'], $own]);
        }
    }
    foreach ([[$ones, $units], [$alone['ones'], $alone['units']]] as [$first, $behind]) {
        foreach ($first as $one) {
            foreach ($tens as $ten) {
                foreach ($behind as $unit) {
                    foreach ($frames as $frame) {
                        $lines[str_replace('{}', trim("{$one} {$ten} {$unit}"), $frame['text'])] = $frame['sure'];
                    }
                }
            }
        }
    }
    foreach ($lines as $text => $sure) {
        $got = array_values(array_map(fn (Fact $f): array => $f->row(), array_filter(KeyFacts::read($text, 'ar'), fn (Fact $f): bool => ! $f->odd && ! $f->late)));
        if (sharedValue($got) !== sharedValue($sure)) {
            $wrong[] = $text.' is sure of '.json_encode($got, JSON_UNESCAPED_UNICODE);
        }
    }
    // Two lines that do not say the same, or say it as nobody can be sure of it: a doubt, whichever comes first.
    foreach ([...$pairs, ...array_map(fn (array $pair): array => ['first' => $pair['second'], 'second' => $pair['first']], $pairs)] as $pair) {
        if (KeyFacts::compare($pair['first'], $pair['second'], 'ar', odd: true) === []) {
            $wrong[] = $pair['first'].' beside '.$pair['second'].' is no doubt';
        }
    }
    expect($wrong)->toBe([])->and(count($lines))->toBeGreaterThanOrEqual(4900)
        ->and(array_values(array_unique(array_column($days, 1))))->toEqualCanonicalizing(range(1, 31))->and(count($pairs))->toBeGreaterThanOrEqual(74);
});

it('reads a price on a date, a price a day and a price today, each clear in its own meaning, and asks where it can be two', function () {
    ['rows' => $rows, 'days' => $days, 'frames' => $frames, 'pairs' => $pairs] = Book::table('key_facts')['three_meanings'];
    $facts = fn (string $text, string $lang, bool $asks): array => array_values(array_map(fn (Fact $f): array => $f->row(), array_filter(KeyFacts::read($text, $lang), fn (Fact $f): bool => ($f->odd || $f->late) === $asks)));
    $lines = $wrong = [];
    foreach ($rows as $row) {
        $lines[] = [$row['lang'], $row['text'], $row['clear'], $row['asks']];
    }
    foreach ($frames as $frame) {
        foreach ($days[$frame['lang']] as [$said, $day]) {
            $clear = array_map(fn (array $fact): array => $fact[1] === '{}' ? ['date', (string) $day, null] : $fact, $frame['clear']);
            $lines[] = [$frame['lang'], str_replace('{}', $said, $frame['text']), $clear, []];
        }
    }
    foreach ($lines as [$lang, $text, $clear, $asks]) {
        $got = [$facts($text, $lang, false), $facts($text, $lang, true)];
        if (sharedValue($got) !== sharedValue([$clear, $asks])) {
            $wrong[] = $text.' is '.json_encode($got, JSON_UNESCAPED_UNICODE);
        }
    }
    foreach ($pairs as ['lang' => $lang, 'first' => $first, 'second' => $second]) {
        foreach ([[$first, $second], [$second, $first]] as [$one, $two]) {
            if (KeyFacts::compare($one, $two, $lang, odd: true) === []) {
                $wrong[] = "{$one} beside {$two} is no doubt";
            }
        }
    }
    expect($wrong)->toBe([])->and(count($rows))->toBeGreaterThanOrEqual(120)->and(count($lines))->toBeGreaterThanOrEqual(771)->and(count($pairs))->toBeGreaterThanOrEqual(12);
});

it('says yes, no or not yet as the shared table does', function (array $row) {
    expect(KeyFacts::answer($row['text'], $row['lang']))->toBe($row['answer']);
})->with(sharedRows('answer'));

it('tells which day Urdu "kal" is as the shared table does', function (array $row) {
    expect(KeyFacts::whichDay($row['text'], $row['lang']))->toBe($row['day']);
})->with(sharedRows('which_day'));

it('finds the wrong letters as the shared table does', function (array $row) {
    expect(KeyFacts::wrongScript($row['text'], $row['lang']))->toBe($row['wrong']);
})->with(sharedRows('wrong_script'));

it('runs every row of every shared table, or says why it does not', function () {
    $sections = fn (string $table): array => array_keys(array_filter(Book::table($table), is_array(...)));
    // A new section is read above, or this turns red. Two rows with one id would hide one of them.
    expect($sections('key_facts'))->toBe(['read', 'compare', 'alike', 'answer', 'which_day', 'wrong_script', 'ordinary', 'only_a_mark', 'three_meanings'])
        ->and($sections('note_cases'))->toBe(['cases'])->and($sections('translation_cases'))->toBe(['cases']);
    foreach (['key_facts', 'note_cases', 'translation_cases'] as $table) {
        foreach (array_diff($sections($table), ['ordinary', 'only_a_mark', 'three_meanings']) as $section) {
            $ids = array_column(Book::table($table)[$section], 'id');
            expect(array_unique($ids))->toHaveCount(count(Book::table($table)[$section]), "{$table}: {$section}");
        }
    }
    // What happens during a call is not PHP's: names, their hints for an engine, the pause at the end of a line, listening again,
    // caption lines. The page after a call reads its own two tables (Agreed/SharedPageCasesTest), and every way to say a number
    // is played by NumberFormsTest.
    $other = ['agreed_page', 'caption_lines', 'hint_terms', 'listen_again', 'names', 'number_forms', 'number_words', 'page_words', 'settle', 'short_answers'];
    $tables = array_map(fn (string $path): string => basename($path, '.json'), glob(dirname(__DIR__, 3).'/resources/madad/data/*.json') ?: []);
    expect($tables)->toEqualCanonicalizing([...$other, 'key_facts', 'note_cases', 'translation_cases']);
});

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

it('knows a language by every name the engines give it, and reads one without word lists with the English ones', function () {
    $rows = fn (string $text, string $lang): array => array_map(fn (Fact $f): array => $f->row(), KeyFacts::read($text, $lang));
    foreach (['ar-AE', 'ar_SA', 'ara', 'Arabic'] as $tag) {
        expect($rows('ما نقدر، السعر خمستعش ألف ريال', $tag))->toBe($rows('ما نقدر، السعر خمستعش ألف ريال', 'ar'));
    }
    expect($rows('das lakh nahi', 'ur-Latn-PK'))->toBe([['number', 1000000, null], ['not', 'not', null]])
        ->and($rows('Le prix est 15,000', 'fr-FR'))->toBe([['number', 15000, null]]);
});

it('reads words of every kind, damaged ones too, without breaking', function () {
    foreach (['', ' ', 'ء', '؟', '1/2:3/4', '15.5/2/3', '....5', '-', 'ألف ألف ألف', 'سو سو سو', str_repeat('9', 400), "one\u{0}thousand", 'of of of a a an', '٣٫٥٫٧', 'نو بجے بجے نو'] as $text) {
        foreach (['ar', 'ur', 'ur-Latn', 'en', 'xx', ''] as $lang) {
            expect(KeyFacts::read($text, $lang))->toBeArray()
                ->and(KeyFacts::compare($text, 'nine thousand ألف نو', $lang))->toBeArray()
                ->and(KeyFacts::compare($text, 'nine thousand', $lang, 'ar'))->toBeArray()
                ->and(KeyFacts::answer($text, $lang))->toBeIn([null, 'yes', 'no', 'not yet'])
                ->and(KeyFacts::whichDay($text, $lang))->toBeIn([null, 'yesterday', 'tomorrow']);
        }
    }
});

it('reads Gulf and Urdu numbers and keeps a translation that changes 15,000 to 50,000 apart', function () {
    expect(sharedValue(array_map(fn (Fact $f): array => $f->row(), KeyFacts::read('الميزانية خمستعش ألف ريال', 'ar'))))->toBe(sharedValue([['amount', 15000, 'riyal']]))
        ->and(KeyFacts::compare('قیمت پندرہ ہزار روپے ہے', 'The price is 15,000 rupees', 'ur', 'en'))->toBe([])
        ->and(sharedValue(array_map(fn (Doubt $d): array => [$d->kind, $d->first?->value, $d->second?->value], KeyFacts::compare('قیمت پندرہ ہزار روپے ہے', 'The price is 50,000 rupees', 'ur', 'en'))))
        ->toBe(sharedValue([['amount', 15000, 50000]]));
});

it('calls a number odd that is written as nobody says it, and leaves a range that is meant alone', function () {
    $odd = fn (string $text, string $lang): array => array_map(fn (Fact $f): bool => $f->odd, KeyFacts::read($text, $lang));
    expect($odd('It costs 6-6,000 dollars', 'en'))->toBe([true, true])
        ->and($odd('We need six to three chairs', 'en'))->toBe([true, true])
        ->and($odd('We need three to six chairs', 'en'))->toBe([false, false])
        ->and($odd('It costs from 6 to 6,000 dollars', 'en'))->toBe([false, false])
        ->and($odd('It costs 3hirtwo thousand dollars', 'en'))->toContain(true)
        ->and($odd('It is on the 3rd at 5pm', 'en'))->not->toContain(true)
        ->and($odd('We print 20 500 riyal notes', 'en'))->toBe([true])
        ->and($odd('It costs 15 000 riyals', 'en'))->toBe([false])
        ->and($odd('It costs 1 500 000 riyals', 'en'))->toBe([false])
        ->and($odd('التكلفة واحد ثلاثين ألف ريال', 'ar'))->toContain(true)
        ->and($odd('التكلفة واحد وثلاثين ألف ريال', 'ar'))->toBe([false]);
});

it('gives what both texts have, written as nobody says it, only when asked', function () {
    $line = 'It costs 6-6,000 dollars';
    expect(KeyFacts::compare($line, $line, 'en'))->toBe([])
        ->and(array_column(KeyFacts::compare($line, $line, 'en', odd: true), 'reason'))->toBe(['odd', 'odd'])
        ->and(KeyFacts::compare('It costs 6,000 dollars', 'It costs 6,000 dollars', 'en', odd: true))->toBe([]);
});

it('keeps the hundred that a lone "one" in front of a price may be', function () {
    $fact = KeyFacts::read('This one fifty riyals', 'en')[0];
    expect($fact->value)->toEqual(50)->and($fact->withOne)->toEqual(150);
    $doubts = KeyFacts::compare('This one fifty riyals', 'This fifty riyals', 'en');
    expect($doubts)->toHaveCount(1)->and($doubts[0]->first?->value)->toEqual(150)->and($doubts[0]->first?->text)->toBe('one fifty riyals')
        ->and(KeyFacts::compare('This one fifty riyals', 'This one fifty riyals', 'en'))->toBe([]);
});

it('gives up on a text that no line has, quickly, and trusts none of its numbers', function () {
    $from = microtime(true);
    $again = str_repeat('1 billion, 1 million, 1 thousand, ', 170);
    expect(array_unique(array_column(KeyFacts::compare($again, 'one billion', 'en'), 'reason')))->toBe(['only first'])
        ->and(KeyFacts::translated($again, 'ایک ارب', 'en', 'ur'))->not->toBe([])
        ->and((new Reader($again, 'en'))->line()->isTooLong())->toBeTrue()
        ->and(microtime(true) - $from)->toBeLessThan(20.0);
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

it('never adds the ones in front of the thousands: the 7 of "we pay on 7 and 20 thousand" may be a day', function () {
    $list = Book::table('number_words')['units']['late_money'];

    foreach ([...array_map(static fn (string $word): string => "ندفع {$word}", $list['price_between']), ...$list['price_before'], 'الاجتماع ب', 'التسليم بـ'] as $front) {
        $values = array_map(fn (Fact $f): mixed => $f->value, KeyFacts::read("{$front} 7 و20 ألف درهم مقدم", 'ar'));
        expect(in_array(20000, $values, false))->toBeTrue($front)->and(in_array(27000, $values, false))->toBeFalse($front);
    }
});

it('takes a number that an engine writes for two as said, and a text that says the same as right', function () {
    // "All 6,000" or 6,500: nothing is agreed on it, but its translation is no mistake.
    $fact = KeyFacts::read('سارے 6,000 روپے دے دیے', 'ur')[0];
    expect([$fact->value, $fact->odd, $fact->late])->toBe([6000, false, true])
        ->and(KeyFacts::translated('سارے 6,000 روپے دے دیے', 'He paid all 6,000 rupees', 'ur', 'en', odd: true))->toBe([])
        ->and(KeyFacts::translated('سارے 6,000 روپے دے دیے', 'He paid all 5,000 rupees', 'ur', 'en', odd: true))->toHaveCount(1);
});
