<?php

declare(strict_types=1);

use App\Services\Madad\Shown\PeopleWords;
use App\Services\Madad\Shown\ValueWords;
use Tests\TestCase;

/*
| The words of People & projects on the website: values from the table that the computer and the phone read too, with that
| table's own cases, and the lines of the page, which are the computer's.
*/

uses(TestCase::class);

/** @return array<string, mixed> */
function valueWordsTable(): array
{
    return json_decode((string) file_get_contents(resource_path('madad/words/values.json')), true, flags: JSON_THROW_ON_ERROR);
}

it('has the table of tokens/words, byte for byte', function (): void {
    expect(hash_file('sha256', resource_path('madad/words/values.json')))->toBe(hash_file('sha256', base_path('../tokens/words/values.json')), 'copy tokens/words/values.json to web/resources/madad/words/');
});

it('writes every value of the table as the computer and the phone do', function (string $lang): void {
    $table = valueWordsTable();
    expect(count($table['cases']))->toBeGreaterThan(70);
    foreach ($table['cases'] as $case) {
        expect(ValueWords::text($case['value'], $lang))->toBe($case[$lang], json_encode($case['value'], JSON_THROW_ON_ERROR));
    }
    foreach ($table['empty_cases'] as $value) {
        expect(ValueWords::text($value, $lang))->toBeNull(json_encode($value, JSON_THROW_ON_ERROR));
    }
    foreach ($table['date_cases'] as $case) {
        expect(ValueWords::day($case['date'], $lang))->toBe($case[$lang]);
    }
    foreach ($table['clock_cases'] as $case) {
        expect(ValueWords::time($case['time'], $lang))->toBe($case[$lang]);
    }
    foreach ([...array_map(static fn (string $day): ?string => ValueWords::day($day, $lang), $table['empty_dates']), ...array_map(static fn (string $time): ?string => ValueWords::time($time, $lang), $table['empty_clocks'])] as $nothing) {
        expect($nothing)->toBeNull();
    }
})->with(ValueWords::LANGS);

it('says nothing of a table entry that is no value', function (): void {
    expect(ValueWords::text(['kind' => 'day', 'value' => '$description'], 'en'))->toBeNull()
        ->and(ValueWords::text(['kind' => 'amount', 'value' => NAN, 'unit' => 'SAR'], 'en'))->toBeNull()
        ->and(ValueWords::text(['kind' => 'scope', 'value' => 'cancelled'], 'en'))->toBeNull();
});

it('says what the computer says, in all three languages', function (): void {
    $here = json_decode((string) file_get_contents(resource_path('madad/words/people.json')), true, flags: JSON_THROW_ON_ERROR);
    $call = json_decode((string) file_get_contents(base_path('../tokens/words/call.json')), true, flags: JSON_THROW_ON_ERROR)['words'];
    // The file's own strings, with the letters it writes as \u….
    $computer = (string) preg_replace_callback('/\\\\u([0-9a-f]{4})/i', static fn (array $code): string => mb_chr((int) hexdec($code[1])), (string) file_get_contents(base_path('../desktop/src/v2/people/words.ts')));

    expect($here['needs_native_check'])->toBeTrue()->and(count($here['lines']))->toBeGreaterThan(100);
    foreach ($here['lines'] as $key => $line) {
        expect($line)->toHaveCount(3, $key)->each->not->toBe('');
        if (isset($call[$key])) {
            expect($line)->toBe([$call[$key]['en'], $call[$key]['ar'], $call[$key]['ur']], $key);

            continue;
        }
        $name = preg_match('/^\w+$/', $key) === 1 ? $key : '"'.$key.'"';
        $texts = implode(',\s*', array_map(static fn (string $text): string => '"'.preg_quote($text, '/').'"', $line));
        expect(preg_match('/^\s*'.preg_quote($name, '/').': \[\s*'.$texts.',?\s*\],/mu', $computer))->toBe(1, "{$key} differs from desktop/src/v2/people/words.ts");
    }
    foreach ($here['counts'] as $key => $languages) {
        foreach ($languages as $forms) {
            foreach ($forms as $form => $text) {
                expect(str_contains($computer, "{$form}: \"{$text}\""))->toBeTrue("{$key} {$form} differs from desktop/src/v2/people/words.ts");
            }
        }
    }
});

it('fills a line, counts by the language and keeps a value whole in Arabic and Urdu', function (): void {
    [$en, $ar, $ur] = array_map(PeopleWords::in(...), ValueWords::LANGS);
    expect($en->w('putInFile', ['name' => 'Ahmed']))->toBe('Put in Ahmed’s file')
        ->and($ar->w('putInFile', ['name' => 'Ahmed']))->toBe("ضعها في ملف \u{2068}Ahmed\u{2069}")
        ->and($en->w('knows'))->toBe('What Madad knows')
        ->and([$en->n('calls', 1), $en->n('calls', 1200)])->toBe(['1 call', '1,200 calls'])
        ->and([$ar->n('calls', 0), $ar->n('calls', 1), $ar->n('calls', 2)])->toBe(['لا مكالمات', 'مكالمة واحدة', 'مكالمتان'])
        ->and(array_map(static fn (int $n): string => PeopleWords::form($n, 'ar'), [3, 10, 11, 99, 100, 102, 103, 111]))->toBe(['few', 'few', 'many', 'many', 'other', 'other', 'few', 'many'])
        ->and($ur->dots('A', null, '', 'B'))->toBe("\u{2068}A\u{2069} · \u{2068}B\u{2069}")
        ->and(PeopleWords::in('fr')->lang)->toBe('en');
    expect(fn () => $en->w('putInFile'))->toThrow(InvalidArgumentException::class);
});
