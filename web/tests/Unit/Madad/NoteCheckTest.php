<?php

declare(strict_types=1);

use App\Models\CallNote;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\NoteCheck;
use Illuminate\Support\Facades\Log;

/*
 * The model writes the notes of a call, code checks the numbers. A bullet that says 50,000 where its line says 15,000 is
 * marked "verify".
 */

/** @return array<string, array{0: array<string, mixed>}> the shared note cases, named by their id */
function noteCases(): array
{
    $rows = [];
    foreach (Book::table('note_cases')['cases'] as $row) {
        $rows[$row['id']] = [$row];
    }

    return $rows;
}

/**
 * The notes of one call, cleaned as after every call.
 *
 * @param  list<string>  $lines
 * @param  array<string, list<array<string, mixed>>>  $sections
 * @return array<string, list<array<string, mixed>>>
 */
function cleanedNotes(array $lines, array $sections, ?string $call = 'en', string $notes = 'en', array $names = []): array
{
    $segments = [];
    foreach ($lines as $i => $text) {
        $segments[] = ['speaker' => 'Client', 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900, 'text' => $text];
    }

    return ClientWorkspace::cleanNotes($sections, $segments, $call, $notes, $names);
}

it('marks exactly what nobody said in the shared note cases', function (array $case) {
    $currencies = NoteCheck::currencies([...$case['lines'], ...$case['others'] ?? []], $case['call']);
    expect(NoteCheck::doubts($case['bullet'], $case['lines'], $case['call'], $case['notes'], $case['names'] ?? [], $currencies))->toBe($case['check'])
        ->and($case['check'] !== [])->toBe($case['verify']);
})->with(noteCases());

it('has at least 40 shared bullets in all four languages, right ones and wrong ones', function () {
    $cases = array_column(noteCases(), 0);
    expect(count($cases))->toBeGreaterThanOrEqual(40)
        ->and(array_values(array_unique(array_column($cases, 'call'))))->toEqualCanonicalizing(['ar', 'ur', 'en'])
        ->and(array_values(array_unique(array_column($cases, 'notes'))))->toEqualCanonicalizing(['en', 'roman_urdu'])
        ->and(count(array_filter($cases, fn (array $c): bool => $c['verify'])))->toBeGreaterThanOrEqual(20)
        ->and(count(array_filter($cases, fn (array $c): bool => ! $c['verify'])))->toBeGreaterThanOrEqual(20);
});

it('marks a wrong number in the notes of a call with the reason, and leaves a right one as it was', function () {
    $lines = ['Hello', 'الميزانية خمستعش ألف ريال'];
    $item = fn (string $text): array => ['decisions' => [['text' => $text, 'lines' => [1], 'verify' => false]]];

    expect(cleanedNotes($lines, $item('Budget is 50,000 riyals'), 'ar')['decisions'])->toBe([[
        'text' => 'Budget is 50,000 riyals', 'verify' => true, 'lines' => [1], 'at_ms' => 1000,
        'check' => [['kind' => 'amount', 'shown' => '50,000 riyals', 'heard' => 'خمستعش ألف ريال']],
    ]])->and(cleanedNotes($lines, $item('Budget is 15,000 riyals'), 'ar')['decisions'])->toBe([[
        'text' => 'Budget is 15,000 riyals', 'verify' => false, 'lines' => [1], 'at_ms' => 1000,
    ]]);
});

it('looks only in the lines the bullet comes from', function () {
    $lines = ['The logo is 500 dollars', 'The website is 900 dollars'];
    $item = ['numbers' => [['text' => 'Website: $500', 'lines' => [1], 'verify' => false]]];
    expect(cleanedNotes($lines, $item)['numbers'][0]['check'])->toBe([['kind' => 'amount', 'shown' => '$500', 'heard' => '900 dollars']]);
});

it('never takes the mark of the model away', function () {
    $item = ['numbers' => [['text' => 'Budget: $15,000', 'lines' => [0], 'verify' => true]]];
    expect(cleanedNotes(['It is fifteen thousand dollars'], $item)['numbers'])->toBe([['text' => 'Budget: $15,000', 'verify' => true, 'lines' => [0], 'at_ms' => 0]]);
});

it('keeps notes without numbers byte for byte as before', function () {
    $sections = [
        'asked_for' => [['text' => ' A login page ', 'lines' => [1, 99], 'verify' => false]],
        'changes' => [['text' => 'Dark mode', 'lines' => [2], 'verify' => true, 'kind' => 'add'], ['text' => 'Colours', 'lines' => [0], 'verify' => false, 'kind' => 'other']],
        'to_confirm' => [['text' => 'Payment method', 'lines' => [99], 'verify' => true]],
        'my_actions' => [['text' => 'Send the contract by Friday', 'lines' => [3], 'verify' => false]],
    ];
    $before = array_fill_keys(array_keys(CallNote::SECTIONS), []);
    $before['asked_for'] = [['text' => 'A login page', 'verify' => false, 'lines' => [1], 'at_ms' => 1000]];
    $before['changes'] = [['text' => 'Dark mode', 'verify' => true, 'lines' => [2], 'at_ms' => 2000, 'kind' => 'add'], ['text' => 'Colours', 'verify' => false, 'lines' => [0], 'at_ms' => 0, 'kind' => 'modify']];
    $before['my_actions'] = [['text' => 'Send the contract by Friday', 'verify' => false, 'lines' => [3], 'at_ms' => 3000]];

    expect(json_encode(cleanedNotes(['Hi', 'I need a login page', 'Also dark mode', 'I will send it next week'], $sections)))->toBe(json_encode($before));
});

it('reads each line of an Auto call in its own language', function () {
    expect(NoteCheck::doubts('Price: 15,000', ['قیمت پندرہ ہزار روپے ہے'], null))->toBe([])
        ->and(NoteCheck::doubts('Price: 15,000', ['السعر خمستعش ألف ريال'], null))->toBe([])
        ->and(NoteCheck::doubts('Price: 15,000', ['The price is fifteen thousand'], null))->toBe([])
        ->and(NoteCheck::doubts('Price: 1 lakh', ['qeemat das lakh hai'], null))->toBe([['kind' => 'number', 'shown' => '1 lakh', 'heard' => 'das lakh']]);
});

it('does not check a call in a language the number words do not know', function () {
    expect(NoteCheck::doubts('Budget: 15,000 euros', ['Le budget est de quinze mille euros'], 'fr'))->toBe([]);
});

it('takes a phone number for right only when every digit was said, however it is grouped', function () {
    $line = ['My number is 0300 5550101'];
    expect(NoteCheck::doubts('Call back on 0300-555-0101', $line, 'en'))->toBe([])
        ->and(NoteCheck::doubts('Call back on 0300-555-0110', $line, 'en'))->not->toBe([])
        ->and(NoteCheck::doubts('Call back on 0300 5550101', ['zero three zero zero five five five zero one zero one'], 'en'))->toBe([]);
});

it('does not take a number in the name of a speaker or the project for one that was said', function () {
    expect(NoteCheck::doubts('Speaker 2 wants the Kiln 54 logo', ['I want the logo'], 'en', 'en', ['Speaker 2', 'Kiln 54']))->toBe([])
        ->and(NoteCheck::doubts('Speaker 2 wants 54 logos', ['I want the logo'], 'en', 'en', ['Speaker 2', 'Kiln 54']))->toBe([['kind' => 'number', 'shown' => '54', 'heard' => null]]);
});

it('reads the word the engine kept of two it was not sure of', function () {
    $item = ['numbers' => [['text' => 'Price: 50,000', 'lines' => [0], 'verify' => false]]];
    expect(cleanedNotes(['It is [?fifteen|fifty] thousand'], $item)['numbers'][0]['check'])->toBe([['kind' => 'number', 'shown' => '50,000', 'heard' => 'fifteen thousand']]);
});

it('marks a currency nobody named anywhere in the call, and only that', function () {
    $item = ['numbers' => [['text' => 'Budget: 5,000 euros', 'lines' => [1], 'verify' => false]]];
    $check = fn (string $elsewhere): array => cleanedNotes([$elsewhere, 'The budget is five thousand'], $item)['numbers'][0]['check'] ?? [];

    expect($check('Shall we start?'))->toBe([['kind' => 'amount', 'shown' => '5,000 euros', 'heard' => 'five thousand']])
        ->and($check('We pay in dollars'))->toBe([['kind' => 'amount', 'shown' => '5,000 euros', 'heard' => 'five thousand']])
        ->and($check('We pay in euros'))->toBe([])
        ->and($check('The first offer was €400'))->toBe([])
        ->and(NoteCheck::currencies(['السعر ألفين ريال', 'pay $20, or do it in rupees', 'ادفع دولارين', 'nothing here'], null))->toEqualCanonicalizing(['riyal', 'USD', 'rupee', 'dollar']);
});

it('reads all the lines and the whole text of an item, also what the notes cut away', function () {
    $lines = [...array_fill(0, 11, 'We talked about the pages'), 'It is fifteen thousand'];
    $item = fn (string $text): array => ['numbers' => [['text' => $text, 'lines' => range(0, 11), 'verify' => false]]];
    $long = str_pad('The price was discussed at length', 297, ' and again').' 15,000';

    expect(cleanedNotes($lines, $item('Price: 15,000'))['numbers'][0])->verify->toBeFalse()->lines->toHaveCount(10)
        ->and(cleanedNotes($lines, $item($long))['numbers'][0])->verify->toBeFalse()->text->toEndWith(' 15');
});

it('keeps the notes when the check itself breaks, and logs no word of them', function () {
    Log::shouldReceive('warning')->once()->with('The numbers of a call note were not checked', ['error' => TypeError::class]);
    $item = ['numbers' => [['text' => 'Price: 15,000', 'lines' => [0], 'verify' => false]]];
    // A name that is no text: whatever breaks, the notes are paid for.
    $notes = ClientWorkspace::cleanNotes($item, [['text' => 'It is fifty thousand', 'start_ms' => 0]], 'en', 'en', [[]]); // @phpstan-ignore argument.type

    expect($notes['numbers'])->toBe([['text' => 'Price: 15,000', 'verify' => false, 'lines' => [0], 'at_ms' => 0]]);
});
