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

/**
 * What is wrong in one bullet about these lines, which are the whole call or its first lines.
 *
 * @param  list<string>  $lines
 * @param  list<string>  $names
 * @param  list<string>  $others  the other lines of the call
 * @return list<array{kind: string, shown: string, heard: string|null}>
 */
function noteDoubts(string $bullet, array $lines, ?string $call = 'en', string $notes = 'en', array $names = [], array $others = []): array
{
    return (new NoteCheck([...$lines, ...$others], $call, $notes, $names))->doubts($bullet, array_keys($lines));
}

it('marks exactly what nobody said in the shared note cases', function (array $case) {
    expect(noteDoubts($case['bullet'], $case['lines'], $case['call'], $case['notes'], $case['names'] ?? [], $case['others'] ?? []))->toBe($case['check'])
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
    expect(noteDoubts('Price: 15,000', ['قیمت پندرہ ہزار روپے ہے'], null))->toBe([])
        ->and(noteDoubts('Price: 15,000', ['السعر خمستعش ألف ريال'], null))->toBe([])
        ->and(noteDoubts('Price: 15,000', ['The price is fifteen thousand'], null))->toBe([])
        ->and(noteDoubts('Price: 1 lakh', ['qeemat das lakh hai'], null))->toBe([['kind' => 'number', 'shown' => '1 lakh', 'heard' => 'das lakh']]);
});

it('does not check a call in a language the number words do not know', function () {
    expect(noteDoubts('Budget: 15,000 euros', ['Le budget est de quinze mille euros'], 'fr'))->toBe([]);
});

it('takes a phone number for right only when every digit was said, however it is grouped', function () {
    $line = ['My number is 0300 5550101'];
    expect(noteDoubts('Call back on 0300-555-0101', $line, 'en'))->toBe([])
        ->and(noteDoubts('Call back on 0300-555-0110', $line, 'en'))->not->toBe([])
        ->and(noteDoubts('Call back on 0300 5550101', ['zero three zero zero five five five zero one zero one'], 'en'))->toBe([]);
});

it('does not take a number in the name of a speaker or the project for one that was said', function () {
    expect(noteDoubts('Speaker 2 wants the Kiln 54 logo', ['I want the logo'], 'en', 'en', ['Speaker 2', 'Kiln 54']))->toBe([])
        ->and(noteDoubts('Speaker 2 wants 54 logos', ['I want the logo'], 'en', 'en', ['Speaker 2', 'Kiln 54']))->toBe([['kind' => 'number', 'shown' => '54', 'heard' => null]]);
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
        ->and((new NoteCheck(['السعر ألفين ريال', 'pay $20, or do it in rupees', 'ادفع دولارين', 'nothing here'], null))->currencies())->toEqualCanonicalizing(['riyal', 'USD', 'rupee', 'dollar']);
});

it('takes a plain number under 100 from any line of the call, but no price, percent, date or time', function () {
    $marked = fn (string $bullet, string $elsewhere): bool => noteDoubts($bullet, ['Right, please push it tonight'], others: [$elsewhere]) !== [];

    expect($marked('Push version 4.3 tonight', 'I fixed it in four point three'))->toBeFalse()
        ->and($marked('Push version 4.5 tonight', 'I fixed it in four point three'))->toBeTrue()
        ->and($marked('Push all 7 pages tonight', 'There are seven pages'))->toBeFalse()
        ->and($marked('Push 120 pages tonight', 'There are a hundred and twenty pages'))->toBeTrue()
        ->and($marked('Push it for 50 dollars', 'It is fifty dollars'))->toBeTrue()
        ->and($marked('Push it, 30% is paid', 'I paid thirty percent'))->toBeTrue()
        ->and($marked('Push it by 5 March', 'By the fifth of March, please'))->toBeTrue()
        ->and($marked('Push it at 9:30', 'Not before nine thirty am'))->toBeTrue()
        // An hour said somewhere is no count of pages.
        ->and($marked('Push 3 pages tonight', 'We met at 3 pm'))->toBeTrue();
});

it('takes a day for the same day when only one of the two is written as a number', function () {
    expect(noteDoubts('Delivery: 28 January proposed, 20 asked', ['Twenty eighth of January', 'Can we make it the twentieth?']))->toBe([])
        ->and(noteDoubts('Delivery: 28 January proposed, 21 asked', ['Twenty eighth of January', 'Can we make it the twentieth?']))->toHaveCount(1)
        ->and(noteDoubts('The last date is the 10th', ['آخری تاریخ 10 ہوتی ہے'], 'ur'))->toBe([])
        ->and(noteDoubts('Training for 20 people', ['The training is on 20 January']))->toHaveCount(1);
});

it('reads all the lines and the whole text of an item, also what the notes cut away', function () {
    $lines = [...array_fill(0, 11, 'We talked about the pages'), 'It is fifteen thousand'];
    $item = fn (string $text): array => ['numbers' => [['text' => $text, 'lines' => range(0, 11), 'verify' => false]]];
    $long = str_pad('The price was discussed at length', 297, ' and again').' 15,000';

    expect(cleanedNotes($lines, $item('Price: 15,000'))['numbers'][0])->verify->toBeFalse()->lines->toHaveCount(10)
        ->and(cleanedNotes($lines, $item($long))['numbers'][0])->verify->toBeFalse()->text->toEndWith(' 15');
});

it('keeps the notes when the check itself breaks, marks every bullet with a number, and logs no word of them', function () {
    Log::shouldReceive('warning')->times(5)->with('The numbers of a call note were not checked', ['error' => TypeError::class]);
    $texts = ['Price: 15,000', 'Der Preis: ٣ Seiten', 'Half: ½ now', 'Send the draft', 'Ask Sara'];
    $items = array_map(fn (string $text, int $i): array => ['text' => $text, 'lines' => [0], 'verify' => $i === 4], $texts, array_keys($texts));
    // A name that is no text: whatever breaks, the notes are paid for, and what was not checked does not look right.
    $notes = ClientWorkspace::cleanNotes(['numbers' => $items], [['text' => 'It is fifty thousand', 'start_ms' => 0]], 'en', 'en', [[]]); // @phpstan-ignore argument.type

    expect(array_column($notes['numbers'], 'verify', 'text'))->toBe(array_combine($texts, [true, true, true, false, true]))
        ->and($notes['numbers'][0])->toBe(['text' => 'Price: 15,000', 'verify' => true, 'lines' => [0], 'at_ms' => 0]);
});

it('does not take a number of the bullet for the project when the project is called by a number', function (string $project, string $bullet, string $line) {
    expect(noteDoubts($bullet, [$line], names: [$project]))->toHaveCount(1)
        ->and(noteDoubts($bullet, [$bullet], names: [$project]))->toBe([]);
})->with([
    ['15', 'Pay 15 percent', 'Thirty percent, please'],
    ['50,000', 'Budget: 50,000', 'It is fifteen thousand'],
    ['7 Days', 'Delivery in 7 days', 'In ten days'],
]);

it('marks a number of the notes that the call has only as nobody says it', function () {
    $doubts = fn (string $line, string $bullet): array => (new NoteCheck([$line], 'en'))->doubts($bullet, [0]);
    expect($doubts('It costs 6-6,000 dollars', 'The price is 6,000 dollars'))->toHaveCount(1)
        ->and($doubts('It costs 6-6,000 dollars', 'The price is 6-6,000 dollars'))->not->toBe([])
        ->and($doubts('It costs 6-6,000 dollars, so 6,000 dollars', 'The price is 6,000 dollars'))->toBe([])
        ->and($doubts('It costs 5,000 to 6,000 dollars', 'The price is 5,000 to 6,000 dollars'))->toBe([])
        ->and($doubts('It costs 56,00 dirhams', 'The price is 56 dirhams'))->toHaveCount(1)
        ->and($doubts('It costs 5,600 dirhams', 'The price is 5,600 dirhams'))->toBe([]);
});

it('reads a half of the payment as 50% in the notes and in the call', function () {
    $doubts = fn (string $line, string $bullet): array => (new NoteCheck([$line], 'en'))->doubts($bullet, [0]);
    expect($doubts('40% upfront', 'Half upfront'))->toBe([['kind' => 'percent', 'shown' => 'Half', 'heard' => '40%']])
        ->and($doubts('Half upfront', '50% upfront'))->toBe([])
        ->and($doubts('Half upfront and half on delivery', '40% upfront'))->toBe([['kind' => 'percent', 'shown' => '40%', 'heard' => null]]);
});

it('takes "reels" behind a big number for the riyals they are, and films for films', function () {
    $doubts = fn (string $line, string $bullet): array => (new NoteCheck([$line], 'en'))->doubts($bullet, [0]);
    expect($doubts('It costs 32,000 reels', 'The price is 32,000 riyals'))->toBe([])
        ->and($doubts('It costs 32,000 for 30 reels', 'The price is 32,000 riyals'))->toHaveCount(1);
});
