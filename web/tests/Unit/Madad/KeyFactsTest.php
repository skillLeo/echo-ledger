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
    expect(sharedValue(array_map(fn (Fact $f): array => $f->row(), KeyFacts::read($row['text'], $row['lang']))))->toBe(sharedValue($row['facts']));
})->with(sharedRows('read'));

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
    expect($sections('key_facts'))->toBe(['read', 'compare', 'alike', 'answer', 'which_day', 'wrong_script', 'ordinary'])
        ->and($sections('note_cases'))->toBe(['cases'])->and($sections('translation_cases'))->toBe(['cases']);
    foreach (['key_facts', 'note_cases', 'translation_cases'] as $table) {
        foreach (array_diff($sections($table), ['ordinary']) as $section) {
            $ids = array_column(Book::table($table)[$section], 'id');
            expect(array_unique($ids))->toHaveCount(count(Book::table($table)[$section]), "{$table}: {$section}");
        }
    }
    // What happens during a call is not PHP's: names, their hints for an engine, the pause at the end of a line, listening again,
    // caption lines.
    $other = ['caption_lines', 'hint_terms', 'listen_again', 'names', 'number_words', 'settle'];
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

it('calls both numbers odd when hundreds stand behind a thousand and no word says that they are two', function (string $text, string $lang, array $odd) {
    expect(array_map(fn (Fact $f): bool => $f->odd, KeyFacts::read($text, $lang)))->toBe($odd);
})->with([
    ['The price is 4000 and 5 hundred riyals', 'en', [true, true]],
    ['The price is 4 thousand riyals. And 5 hundred', 'en', [true, true]],
    ['4000 riyals and 5 hundred covers everything', 'en', [true, true]],
    ['السعر 4000 و5 مئة ريال', 'ar', [true, true]],
    ['قیمت 4 ہزار روپے اور 5 سو ہے', 'ur', [true, true]],
    ['qeemat 4 hazar aur 5 sau rupay hai', 'ur-Latn', [true, true]],
    ['It is between four thousand and five hundred riyals and about six thousand', 'en', [true, true, false]],
    ['It is between four thousand five hundred and six thousand riyals', 'en', [true, true]],
    ['It is between four thousand five hundred and six thousand five hundred riyals', 'en', [true, true]],
    ['السعر بين أربعة آلاف وخمسمية وستة آلاف وخمسمية ريال', 'ar', [true, true]],
    ['The rent is 4 thousand monthly and 5 hundred riyals', 'en', [true, false, true]],
    ['The rent is four thousand monthly five hundred and six thousand riyals', 'en', [true, false, true]],
    ['It is between SAR 4000 in May and 5 hundred and six thousand', 'en', [true, false, true]],
    ['الإيجار أربعة آلاف شهريا وخمسمية وستة آلاف ريال', 'ar', [true, false, true]],
    ['کرایہ چار ہزار ماہانہ پانچ سو اور چھ ہزار روپے ہے', 'ur', [true, false, true]],
    ['kiraya char hazar mahana paanch sau aur chay hazar rupay hai', 'ur-Latn', [true, false, true]],
    ['کرایہ 4000 ماہانہ اور 5 سو روپے ہے', 'ur', [true, false, true]],
    ['The price is SAR 4000 and 5 hundred riyals', 'en', [true, true]],
    ['It is $4000 and 5 hundred dollars', 'en', [true, true]],
    ['خمسة آلاف ريال وخمسمية ريال توصيل', 'ar', [true, true]],
    ['We pay 4000 riyals and 5 hundred dirhams', 'en', [false, false]],
    ['The rent is 4000 riyals or 500 riyals', 'en', [false, false]],
    ['What is the price of 12 thousand and 5 hundred bricks', 'en', [true, true]],
    ['یہ سودا چار ہزار اور پانچ سو روپے ہمارے درمیان طے ہوا', 'ur', [false]],
    ['The price is four thousand and five hundred riyals', 'en', [false]],
    ['The rent is 4,000 and 500 is the deposit', 'en', [false, false]],
    ['It is between 4 thousand and 5 hundred riyals', 'en', [false, false]],
    ['We pay 4000 riyals and 5 hundred dirhams', 'en', [false, false]],
    ['We pay 4000 riyals and 5 hundred chairs', 'en', [false, false]],
    ['السعر بين 4000 ريال و5 مئة', 'ar', [false, false]],
    ['We have 5,000 workers and two hundred fifty thousand riyals', 'en', [false, false]],
    ['From 4000 to two hundred fifty thousand riyals', 'en', [false, false]],
    ['From 4000 to two hundred and fifty thousand riyals', 'en', [false, false]],
    ['It is 4000 or two hundred fifty thousand riyals', 'en', [false, false]],
    ['It is between 4000 and two hundred fifty thousand riyals', 'en', [false, false]],
    ['It is between 4000 and two hundred and fifty thousand riyals', 'en', [true, true]],
    ['من 4000 إلى مئتين وخمسين ألف ريال', 'ar', [false, false]],
    ['السعر 4000 أو مئتين وخمسين ألف ريال', 'ar', [false, false]],
    ['السعر بين 4000 ومئتين وخمسين ألف ريال', 'ar', [true, true]],
    ['4000 سے دو سو پچاس ہزار روپے تک', 'ur', [false, false]],
    ['قیمت 4000 یا دو سو پچاس ہزار روپے ہے', 'ur', [false, false]],
    ['قیمت 4000 اور دو سو پچاس ہزار روپے کے درمیان ہے', 'ur', [false, false]],
    ['qeemat 4000 se do sau pachas hazar rupay tak hai', 'ur-Latn', [false, false]],
    ['qeemat 4000 ya do sau pachas hazar rupay hai', 'ur-Latn', [false, false]],
]);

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
