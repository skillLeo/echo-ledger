<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\Cell;
use Illuminate\Support\Carbon;

/*
| A number in a cell is looked at together with the head of its column. All prices are invented.
*/

it('gives a number the head of its own cell', function (string $row, string $quote, string $expected, string $kind = 'price') {
    expect(Cell::withHead(new Claim('L2', $quote, $kind, topic: 'care', topicWords: ['care']), new Line(ref: 'L2', text: $row, written: true)))
        ->toEqual(new Claim('L2', $expected, $kind, topic: 'care', topicWords: ['care']));
})->with([
    'its currency' => ['Item: Care | Price SAR: 750', '750', 'Price SAR: 750'],
    'with what stands before it in the cell' => ['Item: Care | Price: from 750 SAR a month', '750 SAR', 'Price: from 750 SAR'],
    'a year in brackets' => ['Item: Care | Price (2026): 700 | Price (2027): 750', '750', 'Price (2027): 750'],
    'a day' => ['Item: Care | Delivery: 15/01/2027', '15/01/2027', 'Delivery: 15/01/2027', 'date'],
    'the other script' => ['البند: الرخام | السعر (ر.س): 750', '750', 'السعر (ر.س): 750'],
    'not a piece of a longer number' => ['Item: Care | Price: 1,750 | Discount: 750', '750', 'Discount: 750'],
    'one that has it already' => ['Item: Care | Price SAR: 750', 'Price SAR: 750', 'Price SAR: 750'],
    'two cells that say the same' => ['Item: Care | Unit price: 750 | Total: 750', '750', '750'],
    'a cell without a head' => ['Care | 750', '750', '750'],
    'a head with a number' => ['Item: Care | Price for 3: 750', '750', '750'],
    'no table' => ['The price: 750 riyals', '750', '750'],
    'over two cells' => ['Item: Care | Price: 750', 'Care | Price: 750', 'Care | Price: 750'],
    'a kind without a value' => ['Item: Care | Payment: before we start', 'before we start', 'before we start', 'condition'],
    'words that are not there' => ['Item: Care | Price: 750', '850', '850'],
    'nothing' => ['Item: Care | Price: 750', '', ''],
]);

it('keeps a share of a price as a rule of the deal, with its row', function (string $text, string $quote, string $kind, string $expected) {
    $line = new Line(ref: 'L2', text: $text, written: true);
    $claim = Cell::asRule(new Claim('L2', $quote, 'price', 'offered', topic: 'rush'), $line);
    expect([$claim->kind, $claim->quote, $claim->topic, $claim->status])->toBe([$kind, $expected, 'rush', 'offered']);

    // A rule passes with its words and without a number of its own that somebody could take for the price.
    $passed = Gates::run('document', [$line], [$claim], Carbon::parse('2026-12-01'));
    expect(array_map(static fn (Found $found): array => [$found->kind, $found->value], $kind === 'condition' ? $passed->facts : []))->toBe($kind === 'condition' ? [['condition', null]] : []);
})->with([
    'a surcharge in a table' => ['Work: Rush job | Price: 30 percent more', '30 percent more', 'condition', 'Work: Rush job | Price: 30 percent more'],
    'in a sentence' => ['Weekend work: 25% surcharge', '25% surcharge', 'condition', '25% surcharge'],
    'Arabic' => ['العمل المستعجل بزيادة 30% على السعر', 'بزيادة 30% على السعر', 'condition', 'بزيادة 30% على السعر'],
    'Urdu' => ['کام: جلدی کا کام | نیا ریٹ: 30 فیصد زیادہ', '30 فیصد زیادہ', 'condition', 'کام: جلدی کا کام | نیا ریٹ: 30 فیصد زیادہ'],
    'a price with its share' => ['Rush job: 500 SAR, 30% more', '500 SAR, 30% more', 'price', '500 SAR, 30% more'],
    'a price' => ['Work: Door | Price: 500', '500', 'price', '500'],
    'words that do not stand there' => ['Work: Rush job | Price: 30 percent more', '80 percent more', 'price', '80 percent more'],
]);

it('keeps the afternoon of an hour on a paper', function (string $text, string $quote, int $value, array $words) {
    $line = new Line(ref: 'L2', text: $text, written: true, numbers: array_column((new Line(ref: 'L2', text: $text, written: true))->facts(), 'value'));
    $claim = Cell::withHead(new Claim('L2', $quote, 'date', 'offered', topic: 't', topicWords: $words), $line);
    $passed = Gates::run('document', [$line], [$claim], Carbon::parse('2026-12-01'));

    expect($passed->facts[0]->value?->toArray())->toMatchArray(['kind' => 'time', 'value' => $value, 'unit' => 'pm']);
})->with([
    'a table' => ['Work: Delivery | Time: 13:30', '13:30', 90, ['Delivery']],
    'the evening' => ['The team comes at 19:00', '19:00', 420, ['team']],
    'with a point' => ['Delivery at 13.30', '13.30', 90, ['Delivery']],
    'Urdu' => ['کام: پینٹ | تاریخ: 15 جنوری 2027 | وقت: 19:00', '19:00', 420, ['پینٹ']],
]);

it('leaves a claim alone whose line is not there', function () {
    $claim = new Claim('L9', '750', 'price');

    expect(Cell::withHead($claim, null))->toBe($claim);
});
