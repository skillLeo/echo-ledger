<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\Cell;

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

it('leaves a claim alone whose line is not there', function () {
    $claim = new Claim('L9', '750', 'price');

    expect(Cell::withHead($claim, null))->toBe($claim);
});
