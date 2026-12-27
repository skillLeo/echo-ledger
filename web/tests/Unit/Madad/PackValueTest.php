<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\Pack\Known;

/*
| The reader's values in the shape of the call record (docs/MADAD_CONTRACT.md, 4.3): a card shows them unchanged, and the
| checks of a call compare them with what is said now.
*/

it('gives a value the shape of the call record', function (string $said, array $value) {
    $fact = KeyFacts::read($said)[0];

    expect(Known::value(array_filter(['kind' => $fact->kind, 'value' => $fact->value, 'unit' => $fact->unit], fn (mixed $part): bool => $part !== null)))->toBe($value);
})->with([
    ['five thousand riyals', ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal']],
    ['15 percent', ['kind' => 'percent', 'value' => 15]],
    ['on 14 January 2027', ['kind' => 'date', 'value' => ['day' => 14, 'month' => 1, 'year' => 2027]]],
    ['by 5 January', ['kind' => 'date', 'value' => ['day' => 5, 'month' => 1]]],
    ['on the 14th', ['kind' => 'date', 'value' => ['day' => 14]]],
    ['15 رمضان', ['kind' => 'date', 'value' => ['day' => 15, 'month' => 'ramadan']]],
    ['at 6:30 pm', ['kind' => 'time', 'value' => ['min' => 390, 'half' => 'pm']]],
    ['at half past six', ['kind' => 'time', 'value' => ['min' => 390]]],
    ['at 12:00 pm', ['kind' => 'time', 'value' => ['min' => 0, 'half' => 'pm']]],
]);

it('leaves out what is not part of a value there', function () {
    expect(Known::value(['kind' => 'amount', 'value' => 900, 'unit' => 'SAR', 'per' => 'month', 'soft' => true, 'tax' => 'plus', 'time' => 390, 'due' => '2026-12-13']))
        ->toBe(['kind' => 'amount', 'value' => 900, 'unit' => 'SAR', 'per' => 'month']);
});
