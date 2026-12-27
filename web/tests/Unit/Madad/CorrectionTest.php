<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Services\Madad\Correction;
use Illuminate\Support\Carbon;

/*
| What a person types under "Fix" (docs/MADAD_API.md, MM-04a), read as strictly as a call: one clear value of the same
| kind, or what to type instead.
*/

/** @param  array<string, mixed>|null  $old */
function correctionOf(string $text, string $kind, ?array $old, string $said = '2026-12-25 10:00:00', string $zone = 'Asia/Riyadh'): mixed
{
    try {
        return Correction::read($text, ['kind' => $kind, 'value' => $old, 'happened_at' => Carbon::parse($said, 'UTC')], $zone)['value'];
    } catch (ApiError $e) {
        return $e->apiCode();
    }
}

const CORRECTED_PRICE = ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'];

it('reads a price, in the money of the one it corrects unless another is named', function (string $text, mixed $value) {
    expect(correctionOf($text, 'price', CORRECTED_PRICE))->toEqual($value);
})->with([
    ['4,500', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR']],
    ['45', ['kind' => 'amount', 'value' => 45, 'unit' => 'SAR']],
    ['٤٥٠٠', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR']],
    ['4,500 riyals', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR']],
    ['four thousand five hundred', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR']],
    ['ساڑھے چار ہزار', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR']],
    ['4,500 USD', ['kind' => 'amount', 'value' => 4500, 'unit' => 'USD']],
    ['4,500 SAR plus VAT', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR', 'tax' => 'plus']],
    ['4,500 or 5,000', 'fix_needs_value'],
    ['about 4,500', 'fix_needs_value'],
    ['a little less', 'fix_needs_value'],
]);

it('keeps how often it is paid and its tax, unless the person typed their own', function (string $text, array $value) {
    $monthly = CORRECTED_PRICE + ['per' => 'month', 'tax' => 'plus'];

    expect(correctionOf($text, 'price', $monthly))->toEqual($value + ['kind' => 'amount'] + $monthly);
})->with([
    ['4,500', ['value' => 4500]],
    ['4,500 SAR', ['value' => 4500]],
    ['4,500 riyals', ['value' => 4500]],
    ['4,500 USD', ['value' => 4500, 'unit' => 'USD']],
    ['4,500 SAR a year', ['value' => 4500, 'per' => 'year']],
    ['4,500 SAR including VAT', ['value' => 4500, 'tax' => 'included']],
]);

it('takes no share for a price, and for a payment a share or an amount', function () {
    expect(correctionOf('10%', 'price', CORRECTED_PRICE))->toBe('fix_needs_value')
        ->and(correctionOf('10%', 'payment', CORRECTED_PRICE + ['per' => 'month', 'tax' => 'plus']))->toEqual(['kind' => 'percent', 'value' => 10])
        ->and(correctionOf('2,500 SAR', 'payment', ['kind' => 'percent', 'value' => 50]))->toEqual(['kind' => 'amount', 'value' => 2500, 'unit' => 'SAR']);
});

it('says what to type about what is included', function () {
    expect(correctionOf('included', 'scope', ['kind' => 'scope', 'value' => 'own_price']))->toEqual(['kind' => 'scope', 'value' => 'included'])
        ->and(correctionOf('not included', 'scope', ['kind' => 'scope', 'value' => 'included']))->toEqual(['kind' => 'scope', 'value' => 'not_included'])
        ->and(correctionOf('maybe', 'scope', ['kind' => 'scope', 'value' => 'included']))->toBe('fix_needs_included');
});

it('counts a day from the person\'s own day of the call', function (string $zone, string $year) {
    // 25 December, 03:30 in UTC: in New York it is still the evening of the 24th.
    expect(correctionOf('24 December', 'date', ['kind' => 'date', 'value' => '26-12', 'unit' => '2026'], '2026-12-25 03:30:00', $zone))
        ->toEqual(['kind' => 'date', 'value' => '24-12', 'unit' => $year]);
})->with([['America/New_York', '2026'], ['Asia/Riyadh', '2027']]);

it('compares a weekday with the person\'s own day of the call', function () {
    // The evening of Thursday 24 December in New York; in UTC it is the 25th already.
    $typed = fn (string $zone): mixed => correctionOf('Thursday 24 December', 'date', ['kind' => 'date', 'value' => '26-12', 'unit' => '2026'], '2026-12-25 03:30:00', $zone);

    expect($typed('America/New_York'))->toMatchArray(['kind' => 'date', 'value' => '24-12', 'unit' => '2026'])
        ->and($typed('Asia/Riyadh'))->toBe('fix_needs_day');
});

it('reads a share as a share', function () {
    expect(correctionOf('40', 'payment', ['kind' => 'percent', 'value' => 50]))->toEqual(['kind' => 'percent', 'value' => 40])
        ->and(correctionOf('40%', 'payment', ['kind' => 'percent', 'value' => 50]))->toEqual(['kind' => 'percent', 'value' => 40]);
});

it('gives a day its year, and a promise the date it is late after', function (string $text, string $kind, array $old, mixed $value) {
    expect(correctionOf($text, $kind, $old))->toEqual($value);
})->with([
    'the next one with that name' => ['15 January', 'date', ['kind' => 'date', 'value' => '14-1', 'unit' => '2027'], ['kind' => 'date', 'value' => '15-1', 'unit' => '2027']],
    'a promise' => ['28 December', 'promise', ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-27'], ['kind' => 'date', 'value' => '28-12', 'unit' => '2026', 'due' => '2026-12-28']],
    'a day that nobody can tell' => ['next week', 'promise', ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-27'], 'fix_needs_day'],
    'a leap day in the next year that has one' => ['29 February', 'date', ['kind' => 'date', 'value' => '14-1', 'unit' => '2027'], ['kind' => 'date', 'value' => '29-2', 'unit' => '2028']],
]);

it('takes a day for a promise that had none, and else its new words', function () {
    expect(correctionOf('27 December', 'promise', null))->toEqual(['kind' => 'date', 'value' => '27-12', 'unit' => '2026', 'due' => '2026-12-27'])
        ->and(correctionOf('next week', 'promise', null))->toBeNull();
});

it('takes the words as they are where there never was a value', function () {
    expect(correctionOf('London', 'place', null))->toBeNull()
        ->and(Correction::read('لندن', ['kind' => 'place', 'value' => null, 'happened_at' => null], 'Asia/Riyadh')['language'])->toBe('ar');
});

it('knows when the words that are typed for a promise name somebody else than the one it is from', function (string $text, bool $mine, bool $theirs) {
    expect(Correction::saysAnother($text, 'me', ['Yusuf Haddad', 'يوسف']))->toBe($mine)
        ->and(Correction::saysAnother($text, 'them', ['Yusuf Haddad', 'يوسف']))->toBe($theirs)
        ->and(Correction::saysAnother($text, null))->toBeFalse();
})->with([
    // [typed, not my promise any more, not theirs any more]
    ['3 January', false, false],
    ['Send the drawings on 3 January', false, false],
    ['The client sends the drawings on 3 January', true, false],
    ['They will send it on 3 January', true, false],
    ['On 3 January Yusuf sends the drawings', true, false],
    ['I will send the drawings on 3 January', false, true],
    ["We'll send it on 3 January", false, true],
    ['I will send it to the client on 3 January', false, true],
    ['Send it to the client on 3 January', false, false],
    ['Send it on 3 January, when they have paid', false, false],
    ['Send it to Yusuf on 3 January', false, false],
    ['العميل يرسل الرسومات في 3 يناير', true, false],
    ['يوسف يرسل الرسومات في 3 يناير', true, false],
    ['سأرسل الرسومات في 3 يناير', false, true],
    ['إرسال الرسومات إلى العميل في 3 يناير', false, false],
    ['کلائنٹ 3 جنوری کو نقشے بھیجے گا', true, false],
    ['وہ 3 جنوری کو نقشے بھیجیں گے', true, false],
    ['میں 3 جنوری کو نقشے بھیجوں گا', false, true],
    ['ہم 3 جنوری کو نقشے بھیجیں گے', false, true],
    ['3 جنوری میں کلائنٹ کو نقشے بھیجنا', false, false],
    // Somebody who is only called, met or sent something does not do it.
    ['Call the client on 3 January', false, false],
    ['Send the client the drawings on 3 January', false, false],
    ['Meet Yusuf on 3 January', false, false],
    ['Client meeting on 3 January', false, false],
    ['The client drawings on 3 January', false, false],
    ["The client's drawings on 3 January", false, false],
    ['The main contract on 3 January', false, false],
    ['Main contract on 3 January', false, false],
    ['بعد سنتين', false, false],
    ['سنتين من الآن', false, false],
    ['3 يناير الساعة 5', false, false],
    ['تسليم العميل الرسومات في 3 يناير', false, false],
    ['الاتصال بالعميل في 3 يناير', false, false],
    ['کلائنٹ کو 3 جنوری کو نقشے بھیجنے ہیں', false, false],
    ['کلائنٹ میٹنگ 3 جنوری', false, false],
    // Who does it is in the main part of the sentence, whoever else is in it.
    ['The client pays after we finish on 3 January', true, false],
    ['The client sends the main drawings on 3 January', true, false],
    ['After we finish, the client pays on 3 January', true, false],
    ['When we finish the client pays on 3 January', true, false],
    ['When the client pays I send the drawings on 3 January', false, true],
    ['When the client pays, send the drawings on 3 January', false, false],
    ['No, the client sends them on 3 January', true, false],
    ['Tomorrow the client will send the drawings', true, false],
    ['The drawings will be sent by the client on 3 January', true, false],
    ['Yusuf Haddad will send it on 3 January', true, false],
    ['I will send what the client wants on 3 January', false, true],
    ['في 3 يناير يرسل العميل الرسومات', true, false],
    ['سيرسل يوسف الرسومات في 3 يناير', true, false],
    ['سنرسل الرسومات للعميل في 3 يناير', false, true],
    ['العميل يدفع بعد ما ننتهي في 3 يناير', true, false],
    ['3 جنوری کو کلائنٹ نقشے بھیجے گا', true, false],
    ['کلائنٹ 3 جنوری کو ادائیگی کرے گا جب میں ختم کروں گا', true, false],
    ['وہ نقشے میں 3 جنوری کو بھیجوں گا', false, true],
    ['client 3 January ko drawings bhejega', true, false],
    ['main 3 January ko drawings bhejunga', false, true],
]);

it('takes no word of a name for the person: "the" in "Sara the plumber", or a name that is a verb too', function (string $text, bool $isAnother) {
    expect(Correction::saysAnother($text, 'me', ['Sara the plumber', 'The Tile House', 'Mark Stone', 'Bill']))->toBe($isAnother);
})->with([
    ['Send the drawings on 3 January', false],
    ['The drawings on 3 January', false],
    ['Mark the drawings as final on 3 January', false],
    ['Bill the client on 3 January', false],
    ['Sara sends the drawings on 3 January', true],
    ['The Tile House sends the tiles on 3 January', true],
    ['Mark will send the drawings on 3 January', true],
]);
