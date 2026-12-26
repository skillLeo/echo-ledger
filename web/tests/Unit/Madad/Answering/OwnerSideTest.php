<?php

declare(strict_types=1);

use App\Services\Madad\Answering\CallWords;
use App\Services\Madad\Answering\OwnRules;

/*
| What only the owner of a page sees beside a change (docs/MADAD_API.md, AG-09): where the call has it, and what their own rules say.
| Invented lines only.
*/

/** @param  list<string|array<string, mixed>>  $lines  one every ten seconds */
function heardCall(array $lines, float $seconds = 3.0): CallWords
{
    $segments = array_map(static fn (int $n, string|array $line): array => ['speaker' => $n % 2 === 0 ? 'Me' : 'Client', 'start_ms' => $n * 10_000, 'end_ms' => $n * 10_000 + 4_000, 'language' => 'en', ...(is_array($line) ? $line : ['text' => $line])], array_keys($lines), $lines);

    return new CallWords($segments, 'en', '2027-01-05', 'SA', $seconds);
}

it('finds a value where it was said last, with its words and its minute', function (array $value, int $line) {
    $lines = ['The website is five thousand riyals', 'Can you do it for 4,500 riyals?', 'No, 5,000 riyals is the price', 'We go live on 18 January', 'You pay 50 percent first', 'We meet at half past four'];
    $place = heardCall($lines)->find($value);
    expect($place)->toMatchArray(['quote' => $lines[$line], 'start_ms' => $line * 10_000, 'sure' => true]);
})->with([
    'the last of two times' => [['money' => 500000, 'unit' => 'SAR'], 2],
    'a price that was only asked for' => [['money' => 450000, 'unit' => 'SAR'], 1],
    'a day' => [['date' => '2027-01-18'], 3],
    'a percent' => [['percent' => 50], 4],
    'a time' => [['time' => '16:30'], 5],
]);

it('finds nothing where nothing was said, and never another currency, day or half of the day', function (array $value) {
    expect(heardCall(['The website is 5,000 dollars', 'We go live on 18 January', 'We meet at 9 AM'])->find($value))->toBeNull();
})->with([
    'riyals are no dollars' => [['money' => 500000, 'unit' => 'SAR']],
    'another price' => [['money' => 450000, 'unit' => 'USD']],
    'another day' => [['date' => '2027-01-19']],
    'evening is not morning' => [['time' => '21:00']],
]);

it('is never sure where the two readings differ, where the hearing was not clear, and for a number without a coin', function (array $line) {
    expect(heardCall([$line])->find(['money' => 500000, 'unit' => 'SAR']))->toMatchArray(['sure' => false]);
})->with([
    'only the second reading has it' => [['text' => 'The website is 9,000 riyals', 'check' => ['text' => 'The website is 5,000 riyals']]],
    'the second reading has another one' => [['text' => 'The website is 5,000 riyals', 'check' => ['text' => 'The website is 9,000 riyals']]],
    'an uncertain line' => [['text' => 'The website is 5,000 riyals', 'uncertain' => true]],
    'pages or money?' => [['text' => 'I need 5,000 of them']],
]);

it('says which part of a value it looked for, because the call may have the percent and another day', function () {
    $call = heardCall(['You pay 50 percent on 12 January']);
    expect($call->find(['percent' => 50, 'date' => '2027-01-05']))->toMatchArray(['part' => 'percent'])->and($call->find(['date' => '2027-01-05']))->toBeNull()
        ->and($call->find(['date' => '2027-01-12']))->toMatchArray(['part' => 'date']);
});

it('looks for the percent first, and for the amount that is counted from it only when nobody said the percent', function () {
    $first = ['percent' => 50, 'money' => 250000, 'unit' => 'SAR', 'date' => '2027-01-05'];
    expect(heardCall(['You pay 50 percent first', 'The logo is 2,500 riyals'])->find($first))->toMatchArray(['part' => 'percent', 'start_ms' => 0])
        ->and(heardCall(['You pay 2,500 riyals first'])->find($first))->toMatchArray(['part' => 'money'])
        ->and(heardCall(['We go live on 5 January'])->find($first))->toBeNull();
});

it('reads each day once, however many changes are looked for in a call full of days', function () {
    $begun = microtime(true);
    $call = heardCall(array_fill(0, 3000, 'We meet on Thursday next week, not on 18 January and not after Eid'), 0.4);
    foreach (range(1, 28) as $day) {
        $call->find(['date' => sprintf('2027-02-%02d', $day)]);
    }
    expect($call->until)->toBeGreaterThan(0)->and(microtime(true) - $begun)->toBeLessThan(2.5);
});

it('takes the price itself before a later number that only looks like it', function () {
    expect(heardCall(['The website is 5,000 riyals', 'We print 5,000 flyers'])->find(['money' => 500000, 'unit' => 'SAR']))->toMatchArray(['start_ms' => 0, 'sure' => true]);
});

it('says how far it looked when the call is too long to wait for', function () {
    $call = heardCall(array_fill(0, 200, 'The website is 5,000 riyals'), 0.0);
    expect($call->until)->toBe(0)->and($call->find(['money' => 500000, 'unit' => 'SAR']))->toBeNull();
    expect(heardCall(['The website is 5,000 riyals'])->until)->toBeNull();
});

function answerRules(string $op = 'at_least', int $value = 4500, array $more = []): OwnRules
{
    return new OwnRules([['id' => 'r', 'kind' => 'price', 'op' => $op, 'text' => 'RULE', 'topic_id' => null, 'value' => ['kind' => 'amount', 'value' => $value, 'unit' => 'SAR'], ...$more]], '2027-01-05', 'SA');
}

it('says when a new price breaks a rule, and when it is exactly the limit', function (string $op, int $new, ?bool $breaks) {
    $says = answerRules($op)->about(['money' => $op === 'at_most' ? 400000 : 500000, 'unit' => 'SAR'], ['money' => $new, 'unit' => 'SAR']);
    expect($says)->toBe($breaks === null ? [] : [['text' => 'RULE', 'breaks' => $breaks]]);
})->with([
    'above the lowest price' => ['at_least', 460000, null], 'the lowest price' => ['at_least', 450000, false], 'one coin below it' => ['at_least', 449999, true],
    'below the highest' => ['at_most', 440000, null], 'the highest' => ['at_most', 450000, false], 'above it' => ['at_most', 450100, true],
]);

it('keeps a rule out of a line that it is not about', function () {
    // 800 for a logo was below 4,500 before, too: the rule is about something else. And riyals say nothing about dollars.
    expect(answerRules()->about(['money' => 80000, 'unit' => 'SAR'], ['money' => 70000, 'unit' => 'SAR']))->toBe([])
        ->and(answerRules()->about(['money' => 500000, 'unit' => 'USD'], ['money' => 100000, 'unit' => 'USD']))->toBe([]);
});

it('finds the number of a private rule in what would leave the account, however it is written', function (string $words, bool $isTold) {
    $body = ['points' => [['id' => 'price', 'value' => ['money' => 500000, 'unit' => 'SAR']]]];
    expect(answerRules()->isToldIn($words, $body))->toBe($isTold);
})->with([
    ['My lowest is 4,500 SAR', true], ['4500', true], ['4 500 is my limit', true], ['4.500,00 SAR', true], ['٤٬٥٠٠ ريال', true], ['four thousand five hundred riyals', true],
    ['4.5k is the least', true], ['أقل سعر أربعة آلاف وخمسمئة ريال', true],
    ['I would like to keep 5,000 SAR', false], ['Let us talk on Monday 18 January', false], ['', false],
]);

it('lets a number go that stands on the page anyway', function () {
    expect(answerRules()->isToldIn('I can do 4,500 SAR', ['points' => [['id' => 'price', 'value' => ['money' => 450000, 'unit' => 'SAR']]]]))->toBeFalse();
});
