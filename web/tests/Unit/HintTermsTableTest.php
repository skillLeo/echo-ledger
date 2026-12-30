<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Stt\KeytermPolicy;

/*
 * Number words, days, months and prices in the word hints ("Budget five thousand", "خمستعش ألف", "Monday", "half price",
 * "شباط"), against the shared table resources/madad/data/hint_terms.json. The relay's guard reads the same file
 * (services/madad-engines, tests/hint_terms.rs). All terms are invented.
 */

/** @return array<string, mixed> */
function hintTable(string $name): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2)."/resources/madad/data/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Every word that never goes to an engine: the lists that `hint_words` names, and the words that stand there.
 *
 * @return list<string>
 */
function wordsThatNeverGo(): array
{
    $table = hintTable('number_words');
    $book = $table['hint_words'];
    $words = [];
    $collect = function (array $list) use (&$collect, &$words): void {
        foreach (array_diff_key($list, ['about' => 0]) as $name => $value) {
            if (is_string($value)) {
                $words[] = $value;
            } elseif (is_numeric($value) || (array_is_list($value) && array_filter($value, is_int(...)) !== [])) {
                $words[] = (string) $name; // {"ten": 10} and {"noon": ["pm", 720]}: here the name is the word.
            } else {
                $collect($value);
            }
        }
    };
    $collect($book['words']);
    foreach ($book['lists'] as $path) {
        $collect(array_reduce(explode('.', $path), fn (array $list, string $name): array => $list[$name], $table));
    }
    foreach (['ar', 'ur', 'ur-Latn', 'en'] as $lang) {
        $collect(array_map(fn (string $name): array => $table['numbers'][$lang][$name], $book['numbers'][$lang]));
    }

    return array_values(array_unique($words));
}

it('sends of every term what the shared table says', function () {
    $wrong = [];
    foreach (hintTable('hint_terms')['rows'] as $row) {
        $sent = KeytermPolicy::forEngines([$row['term']]);
        if ($sent !== ($row['send'] === null ? [] : [$row['send']])) {
            $wrong[] = "{$row['lang']}: '{$row['term']}' went as '".implode("', '", $sent)."', not '{$row['send']}'";
        }
    }

    expect($wrong)->toBe([]);
});

it('takes a list of numbers from every language that has it', function (string $lang) {
    ['numbers' => $numbers, 'hint_words' => $book] = hintTable('number_words');
    $names = array_unique(array_merge(...array_values($book['numbers'])));

    expect($book['numbers'][$lang])->toEqualCanonicalizing(array_values(array_intersect($names, array_keys($numbers[$lang]))));
})->with(['ar', 'ur', 'ur-Latn', 'en']);

it('has at least 30 terms for each language, and no term twice', function () {
    $rows = collect(hintTable('hint_terms')['rows']);

    expect($rows->countBy('lang')->all())->toHaveKeys(['en', 'ar', 'ur', 'ur-Latn'])->each->toBeGreaterThanOrEqual(30)
        ->and($rows->pluck('term')->duplicates()->all())->toBe([]);
});

it('takes a small number word, a month and a weekday out of a name too, though it is no number', function (string $name, array $sent) {
    expect(KeytermPolicy::forEngines([$name]))->toBe($sent)->and(KeytermPolicy::carriesNumber($name))->toBeFalse();
})->with([
    ['Khalid Three', ['Khalid']], ['May', []], ['May Khan', ['Khan']], ['One', []], ['ثلاثاء', []], ['سبعة', []], ['مطعم سبعة', ['مطعم']],
    ['واحد', []], ['Wahid', ['Wahid']], ['Saat', []], ['Hotel Saat', ['Hotel']], ['سات', []],
]);

it('sends no word of the list, neither alone nor beside a name', function () {
    $words = wordsThatNeverGo();
    $wrong = [];
    foreach ($words as $word) {
        $sent = KeytermPolicy::forEngines([$word, "Falcon {$word}"]);
        // Of "the noon prayer" the reader of numbers takes "noon" first; what stays is no time.
        if (array_values(array_filter(preg_replace('/ ?(the )?prayers?$/', '', $sent))) !== ['Falcon']) {
            $wrong[] = "'{$word}' went as '".implode("', '", $sent)."'";
        }
    }

    expect(count($words))->toBeGreaterThan(2500)->and($wrong)->toBe([]);
});

it('sends no country of a price, though it goes alone', function () {
    $countries = array_diff((new ReflectionClassConstant(KeytermPolicy::class, 'WHOSE'))->getValue(), ['and', 'or']);
    $wrong = [];
    foreach ($countries as $country) {
        $prices = ["{$country} riyals", "5,000 {$country} riyals", "five thousand {$country} riyals", "ريال {$country}", "خمسة آلاف ريال {$country}"];
        if (KeytermPolicy::forEngines($prices) !== [] || KeytermPolicy::forEngines([$country]) !== [$country]) {
            $wrong[] = $country;
        }
    }

    expect(count($countries))->toBeGreaterThan(30)->and($wrong)->toBe([]);
});

it('counts a number in words as a number', function (string $term) {
    expect(KeytermPolicy::carriesNumber($term))->toBeTrue();
})->with(['Budget five thousand', 'five thousand', 'خمستعش', 'بجٹ پانچ ہزار', 'paanch hazaar', 'half past three', 'two weeks', 'أسبوعين', "پانچ\u{200C}ہزار"]);

it('still stores a number in words as it was written', function () {
    expect(KeytermPolicy::sanitize(['Budget five thousand', 'پانچ ہزار']))->toBe(['Budget five thousand', 'پانچ ہزار']);
});

it('sends two hints that become the same only once', function () {
    expect(KeytermPolicy::forEngines(['Budget five thousand', 'budget', 'Budget 4,000']))->toBe(['Budget']);
});

it('leaves no price, share, number, time, date, day or month of any sentence the reader is tested with', function () {
    $lookAlikes = array_merge(...array_values(array_diff_key(hintTable('number_words')['other_words'], ['about' => 0])));
    $left = $notTheSame = [];
    $sentences = 0;
    foreach (hintTable('key_facts')['read'] as $row) {
        $sentences++;
        foreach (KeytermPolicy::forEngines([$row['text']]) as $sent) {
            if (KeytermPolicy::forEngines([$sent]) !== [$sent]) { // some terms pass here twice
                $notTheSame[] = $sent;
            }
            foreach (['ar', 'ur', 'ur-Latn', 'en'] as $lang) {
                // A "not" and "a piece" are neither of them, and منڈی is the market, though read as Arabic it is Monday.
                $found = array_filter(KeyFacts::read($sent, $lang), fn (Fact $f): bool => $f->kind !== 'not' && $f->value !== 'piece' && ! in_array($f->text, $lookAlikes, true));
                foreach ($found as $fact) {
                    $left[] = "{$lang}: {$fact->kind} in '{$sent}'";
                }
            }
        }
    }

    expect($sentences)->toBeGreaterThan(300)->and($left)->toBe([])->and($notTheSame)->toBe([]);
});

it('looks at 300 names in a moment', function () {
    $names = array_map(fn (int $i): string => ['Falcon Tower ', 'برج الصقر ', 'نور ٹریڈرز '][$i % 3].chr(65 + $i % 26).chr(65 + intdiv($i, 26)), range(0, 299));
    $numbers = ['Budget five thousand', 'خمسة آلاف', 'بجٹ پانچ ہزار', 'paanch hazaar', 'Discount twenty percent', 'ثلاثة ونص', 'ڈیڑھ لاکھ', 'teen baje', 'half past three', 'أسبوعين'];
    KeytermPolicy::forEngines([...$names, ...$numbers]); // the tables are read once
    $fastest = function (array $terms): float {
        $times = [];
        foreach (range(1, 5) as $ignored) {
            $start = hrtime(true);
            KeytermPolicy::forEngines($terms);
            $times[] = (hrtime(true) - $start) / 1e6;
        }

        return min($times);
    };

    // Milliseconds. A wide limit for a busy machine; the measured times are a fifth of it.
    expect($fastest($names))->toBeLessThan(50.0)->and($fastest([...array_slice($names, 10), ...$numbers]))->toBeLessThan(200.0);
});
