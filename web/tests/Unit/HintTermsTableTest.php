<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Stt\KeytermPolicy;

/*
 * Number words in the word hints ("Budget five thousand", "خمستعش ألف", "ڈیڑھ لاکھ", "paanch hazaar"), against the shared
 * table resources/madad/data/hint_terms.json. The relay's guard reads the same file (services/madad-engines,
 * tests/hint_terms.rs). All terms are invented.
 */

/** @return array<string, mixed> */
function hintTable(string $name): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2)."/resources/madad/data/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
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

it('has at least 30 terms for each language, and no term twice', function () {
    $rows = collect(hintTable('hint_terms')['rows']);

    expect($rows->countBy('lang')->all())->toHaveKeys(['en', 'ar', 'ur', 'ur-Latn'])->each->toBeGreaterThanOrEqual(30)
        ->and($rows->pluck('term')->duplicates()->all())->toBe([]);
});

it('keeps a name that is a small number word, a month or a weekday', function (string $name) {
    expect(KeytermPolicy::forEngines([$name]))->toBe([$name])->and(KeytermPolicy::carriesNumber($name))->toBeFalse();
})->with(['Khalid Three', 'May', 'May Khan', 'One', 'ثلاثاء', 'سبعة', 'مطعم سبعة', 'واحد', 'Wahid', 'Saat', 'Hotel Saat', 'سات']);

it('counts a number in words as a number', function (string $term) {
    expect(KeytermPolicy::carriesNumber($term))->toBeTrue();
})->with(['Budget five thousand', 'five thousand', 'خمستعش', 'بجٹ پانچ ہزار', 'paanch hazaar', 'half past three', 'two weeks', 'أسبوعين']);

it('still stores a number in words as it was written', function () {
    expect(KeytermPolicy::sanitize(['Budget five thousand', 'پانچ ہزار']))->toBe(['Budget five thousand', 'پانچ ہزار']);
});

it('sends two hints that become the same only once', function () {
    expect(KeytermPolicy::forEngines(['Budget five thousand', 'budget', 'Budget 4,000']))->toBe(['Budget']);
});

it('leaves no price, share, time, date or number over ten of any sentence the reader is tested with', function () {
    $left = [];
    $sentences = 0;
    foreach (hintTable('key_facts')['read'] as $row) {
        $sentences++;
        foreach (KeytermPolicy::forEngines([$row['text']]) as $sent) {
            foreach (['ar', 'ur', 'ur-Latn', 'en'] as $lang) {
                $found = array_filter(KeyFacts::read($sent, $lang), fn (Fact $f): bool => ! $f->soft && ! ($f->kind === 'number' && $f->value === 'فیصد') // a percent whose number is lost: the word alone, no number in it
                    && (in_array($f->kind, ['amount', 'percent', 'duration', 'time', 'date', 'code'], true) || ($f->kind === 'number' && (! is_numeric($f->value) || $f->value > 10))));
                foreach ($found as $fact) {
                    $left[] = "{$lang}: {$fact->kind} in '{$sent}'";
                }
            }
        }
    }

    expect($sentences)->toBeGreaterThan(300)->and($left)->toBe([]);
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
