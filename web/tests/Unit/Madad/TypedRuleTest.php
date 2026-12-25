<?php

declare(strict_types=1);

use App\Services\Madad\Rules;
use Tests\TestCase;

uses(TestCase::class);

/*
| What code reads in a rule a person typed (App\Services\Madad\Rules::read), in English, Arabic, Urdu and Roman Urdu. The
| number is the shared reader's; here it is about the rule: which limit, which money, and when to ask instead of guess.
*/

/** The value as `kind value unit /per`, short enough for one line. */
function typedValue(?array $value): ?string
{
    return $value === null ? null : $value['kind'].' '.$value['value'].(isset($value['unit']) ? ' '.$value['unit'] : '').(isset($value['per']) ? ' /'.$value['per'] : '');
}

it('reads the op, the kind and the number of a typed rule', function (string $text, ?string $op, ?string $kind, ?string $value) {
    $read = Rules::read($text, money: Rules::money(['SAR']));

    expect([$read['op'], $read['kind'], typedValue($read['value']), $read['problem']])->toBe([$op, $kind, $value, null]);
})->with([
    ['Not below 4,500 SAR', 'at_least', 'price', 'amount 4500 SAR'],
    ['Never less than four thousand five hundred riyals for the website', 'at_least', 'price', 'amount 4500 SAR'],
    ["Don't go below 4500 SAR", 'at_least', 'price', 'amount 4500 SAR'],
    ['No less than 4500 dirham', 'at_least', 'price', 'amount 4500 dirham'],
    ['$4.5k minimum', 'at_least', 'price', 'amount 4500 USD'],
    ['At least two weeks for the delivery', 'at_least', null, 'duration 2 week'],
    ['At least 4,500 SAR per month', 'at_least', 'price', 'amount 4500 SAR /month'],
    ['Not below 4,500 riyals (four thousand five hundred riyals)', 'at_least', 'price', 'amount 4500 SAR'],
    ['At most 10% discount', 'at_most', null, 'percent 10'],
    ['Max 3 revisions', 'at_most', null, 'number 3'],
    ['Not more than 30 min', 'at_most', null, 'duration 30 minute'],
    ['Never more than two rounds', 'at_most', null, 'number 2'],
    ['ما أنزل عن ٤٥٠٠ ريال', 'at_least', 'price', 'amount 4500 SAR'],
    ['لا أقل من أربعة آلاف وخمسمية ريال', 'at_least', 'price', 'amount 4500 SAR'],
    ['مو أقل من ٥٠٠ درهم', 'at_least', 'price', 'amount 500 dirham'],
    ['خمسة آلاف على الأقل', 'at_least', null, 'number 5000'],
    ['خصم عشرة بالمية كحد أقصى', 'at_most', null, 'percent 10'],
    ['لا أكثر من ٣ تعديلات', 'at_most', null, 'number 3'],
    ['مو أكثر من أسبوعين', 'at_most', null, 'duration 2 week'],
    ['4500 ریال سے کم نہیں', 'at_least', 'price', 'amount 4500 SAR'],
    ['ساڑھے چار ہزار سے کم کبھی نہیں', 'at_least', null, 'number 4500'],
    ['ڈھائی لاکھ روپے کم از کم', 'at_least', 'price', 'amount 250000 rupee'],
    ['10 فیصد سے زیادہ رعایت نہیں', 'at_most', null, 'percent 10'],
    ['زیادہ سے زیادہ 3 تبدیلیاں', 'at_most', null, 'number 3'],
    ['kam se kam 4500 riyal', 'at_least', 'price', 'amount 4500 SAR'],
    ['1 lakh se kam nahi', 'at_least', null, 'number 100000'],
    ['dhai lakh rupay kam az kam', 'at_least', 'price', 'amount 250000 rupee'],
    ['50 hazar rupay se zyada nahi', 'at_most', 'price', 'amount 50000 rupee'],
    // "Never" needs no number, and keeps a day it names.
    ['No work before the first payment', 'never', null, null],
    ['Never in instalments', 'never', null, null],
    ['لا دفعات', 'never', null, null],
    ['ما نشتغل يوم الجمعة', 'never', 'date', 'weekday friday'],
    ['قسطوں میں نہیں', 'never', null, null],
    ['جمعہ کو کام نہیں', 'never', 'date', 'weekday friday'],
    ['jumay ko kaam nahi', 'never', 'date', 'weekday friday'],
    ['advance ke baghair kaam nahi', 'never', null, null],
]);

it('leaves the op to the person when the words do not say it for sure', function (string $text) {
    $read = Rules::read($text);

    expect($read['op'])->toBeNull()->and($read['problem'])->toBeNull();
})->with(['4,500 SAR', '50% before the work starts', 'More than 5,000 SAR', 'Not before 5 January 2027', 'Never 100% upfront', 'No work over the weekend',
    'At least 10% and not more than 20%', 'Meeting 30 min', 'Between 4,500 and 5,000 SAR', 'hello', 'لا ينزل السعر عن ٤٥٠٠ ريال', 'ہفتے میں دو بار سے زیادہ نہیں']);

it('asks for one clear number instead of guessing', function (string $text, string $problem) {
    foreach (['at_least', 'at_most'] as $op) {
        $read = Rules::read($text, $op, 'price', money: Rules::money(['SAR']));
        expect([$read['problem'], $read['value']])->toBe([$problem, null]);
    }
    // The same words are fine for "never", and nothing unclear is kept with them.
    expect(Rules::read($text, 'never', 'price')['problem'])->toBeNull()->and(Rules::read($text, 'never', 'price')['value'])->toBeNull();
})->with([
    'no number' => ['Not too cheap', 'rule_needs_number'],
    'only the money' => ['SAR', 'rule_needs_number'],
    'only the money, Arabic' => ['بالريال', 'rule_needs_number'],
    'no number, Arabic' => ['لا دفعات', 'rule_needs_number'],
    'no number, Urdu' => ['قسطوں میں نہیں', 'rule_needs_number'],
    'no number, Roman Urdu' => ['zyada discount nahi', 'rule_needs_number'],
    'two numbers' => ['Not below 4,500 or 5,000 SAR', 'rule_one_number'],
    'a range' => ['Between 4,500 and 5,000 SAR', 'rule_one_number'],
    'a short range' => ['4-5k SAR', 'rule_one_number'],
    'a range, Arabic' => ['من ٤ إلى ٥ آلاف ريال', 'rule_one_number'],
    'a range, Urdu' => ['4000 سے 5000 ریال', 'rule_one_number'],
    'a price and its tax' => ['4,500 SAR plus 15% VAT', 'rule_one_number'],
    'a part and the whole' => ['2,000 SAR of 5,000 SAR', 'rule_one_number'],
    'a number and a date' => ['4,500 SAR before 5 January 2027', 'rule_one_number'],
    'two readings' => ['Not below 4.500 SAR', 'rule_one_number'],
    'a price or a time' => ['nine fifty', 'rule_one_number'],
]);

it('takes a bare number of a price in the file\'s money, and asks when that is not one', function () {
    $read = fn (array $units, string $kind = 'price'): array => Rules::read('Not below 4500', null, $kind, 'en', Rules::money($units));

    expect(typedValue($read(['SAR'])['value']))->toBe('amount 4500 SAR')
        ->and(typedValue($read(['SAR', 'riyal'])['value']))->toBe('amount 4500 SAR')
        ->and($read([])['problem'])->toBe('rule_needs_money')
        ->and($read(['SAR', 'USD'])['problem'])->toBe('rule_needs_money')
        // Pages are no money.
        ->and(typedValue($read([], 'quantity')['value']))->toBe('number 4500')
        ->and($read(['SAR'], 'quantity')['value'])->not->toHaveKey('unit');
});

it('keeps "riyals" as typed when more than one country could be meant, and says so', function () {
    $read = fn (array $units, string $text = 'Not below 4,500 riyals'): array => Rules::read($text, money: Rules::money($units));

    expect([typedValue($read([])['value']), $read([])['which_money']])->toBe(['amount 4500 riyal', true])
        ->and([typedValue($read(['QAR'])['value']), $read(['QAR'])['which_money']])->toBe(['amount 4500 QAR', false])
        ->and([typedValue($read(['QAR', 'SAR'])['value']), $read(['QAR', 'SAR'])['which_money']])->toBe(['amount 4500 riyal', true])
        // The code says it, whatever else the file holds; "dirham" is one country's in our table.
        ->and([typedValue($read(['QAR'], 'Not below 4,500 SAR')['value']), $read(['QAR'], 'Not below 4,500 SAR')['which_money']])->toBe(['amount 4500 SAR', false])
        ->and($read([], 'Not below 500 dirham')['which_money'])->toBeFalse();
});

it('believes what the person picked over what the words say', function () {
    expect(Rules::read('Not below 4,500 SAR', 'at_most', 'payment'))->toMatchArray(['op' => 'at_most', 'kind' => 'payment', 'problem' => null]);
});
