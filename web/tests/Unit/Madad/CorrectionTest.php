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

/*
| Whose promise is it, after our user typed new words for it? The next call gets who promised, the thing and the day, never the new
| words. So only a new day or a new number, alone, leaves it the same promise. "I will get the drawings from the client" would become
| "you promised the drawings". For every sentence nobody is said to have promised: silence is allowed, a wrong "you promised" is not.
| The Arabic and Urdu sentences are not yet checked by native speakers.
*/
it('says nobody when the new words may speak of somebody else, whoever that is', function (string $text) {
    expect(Correction::isOnlyDayOrNumber($text))->toBeFalse();
})->with([
    'The client sends the drawings on 3 January', 'They will send it on 3 January', 'On 3 January Yusuf sends the drawings', 'Yusuf Haddad will send it on 3 January',
    'The client pays after we finish on 3 January', 'The client sends the main drawings on 3 January', 'After we finish, the client pays on 3 January', 'When we finish the client pays on 3 January',
    'No, the client sends them on 3 January', 'Tomorrow the client will send the drawings', 'The drawings will be sent by the client on 3 January', 'The drawings will be sent by them on 3 January',
    "The client's team sends the drawings on 3 January", 'Mr Haddad will send the drawings on 3 January', 'The client promised the drawings for 3 January', 'The client himself sends the drawings on 3 January',
    'Their team sends the drawings on 3 January', 'You send the drawings on 3 January', 'SARA sends the drawings on 3 January', 'The Tile House sends the tiles on 3 January', 'Yusuf and I will send it on 3 January',
    'I think the client sends the drawings on 3 January', 'I was told the client sends the drawings on 3 January',
    'العميل يرسل الرسومات في 3 يناير', 'يوسف يرسل الرسومات في 3 يناير', 'في 3 يناير يرسل العميل الرسومات', 'سيرسل يوسف الرسومات في 3 يناير', 'العميل يدفع بعد ما ننتهي في 3 يناير',
    'العميل سوف يرسل الرسومات في 3 يناير', 'سوف يرسل العميل الرسومات في 3 يناير', 'العميل لن يرسل الرسومات في 3 يناير', 'العميل هو من يرسل الرسومات', 'سيرسل الرسومات في 3 يناير', 'يرسلون الرسومات في 3 يناير',
    'کلائنٹ 3 جنوری کو نقشے بھیجے گا', 'وہ 3 جنوری کو نقشے بھیجیں گے', '3 جنوری کو کلائنٹ نقشے بھیجے گا', 'نقشے کلائنٹ 3 جنوری کو بھیجے گا', '3 جنوری کو نقشے بھیجے گا', 'خالد 3 جنوری کو نقشے بھیجیں گے',
    'کلائنٹ 3 جنوری کو ادائیگی کرے گا جب میں ختم کروں گا', 'میں چاہتا ہوں کہ کلائنٹ نقشے بھیجے گا', 'client 3 January ko drawings bhejega', '3 January ko drawings bhej denge',
    'عليهم إرسال الرسومات في 3 يناير', 'عليك إرسال الرسومات في 3 يناير', 'الرسومات منهم في 3 يناير', 'حيرسل الرسومات في 3 يناير', 'هيبعت الرسومات في 3 يناير', 'ترسل الرسومات في 3 يناير', 'سألنا العميل عن الرسومات', 'سألته عن 3 يناير', 'سنان يرسل الرسومات في 3 يناير',
    'اس کی ٹیم نقشے بھیجے، 3 جنوری', 'unki team drawings bhejti hai 3 January', 'Theyll send the drawings on 3 January', 'Jo sends the drawings on 3 January', 'Li will send the drawings on 3 January', 'Khaled will send the drawings on 3 January',
    'The buyer sends the drawings on 3 January', 'The contractor on 3 January', 'April sends it on 3 January', 'ہم سمجھتے ہیں کلائنٹ نقشے بھیجیں گے', 'میں چاہوں گا کلائنٹ نقشے بھیجے', 'میں نقشے بھیجوں گا جب کلائنٹ ادائیگی کرے گا',
    // "I will" says who, and not that it is the same promise.
    'I will send the drawings on 3 January', "We'll send it on 3 January", 'I’ll send it to the client on 3 January', 'I will send what the client wants on 3 January', 'We are going to send it to Yusuf on 3 January',
    'سأرسل الرسومات للعميل في 3 يناير', 'أنا سأرسل الرسومات في 3 يناير', 'سوف أرسل الرسومات في 3 يناير', 'سوف نرسل الرسومات للعميل في 3 يناير', 'نحن سنرسل الرسومات في 3 يناير',
    'میں 3 جنوری کو نقشے بھیجوں گا', 'میں 3 جنوری کو کلائنٹ کو نقشے بھیجوں گی', 'میں 3 جنوری کو ادائیگی کروں گا',
    'We will be paid by the client on 3 January', 'We will get the drawings from the client on 3 January', 'I will have Khaled send the drawings on 3 January', 'I will be away when the client sends the drawings on 3 January', 'I will refuse to send the drawings on 3 January',
    'سأستلم الرسومات من العميل في 3 يناير', 'سأنتظر حتى يرسل العميل الرسومات في 3 يناير', 'سوف أحمد يرسل الرسومات', 'میں کلائنٹ سے نقشے 3 جنوری کو لوں گا',
    'When the client pays I send the drawings on 3 January', 'We get the drawings on 3 January', 'The drawings will be sent by us on 3 January', 'Our team sends the drawings on 3 January', 'Ill send the drawings on 3 January',
    'سنرسل الرسومات للعميل في 3 يناير', 'نرسل الرسومات في 3 يناير', 'علينا إرسال الرسومات في 3 يناير', 'وہ نقشے میں 3 جنوری کو بھیجوں گا', 'ہم 3 جنوری کو نقشے بھیجیں گے', 'main 3 January ko drawings bhejunga',
    // June (جون) is also how John is written, and there are not two months in one day.
    'جون 3 جنوری', 'June 3 January',
    // میں is "in", and it is "I".
    'میں 3 جنوری کو', '3 جنوری کو میں', 'میں 3 جنوری', 'میں جمعہ کو', 'جنوری میں', 'I on 3 January',
    'I will send it. No, the client will', 'I will not send the drawings', "I'll never send it", 'I will be away, the client will send it', 'I will be away and the client will send it', 'I will send it or the client will', 'I will send it - the client pays',
    'سأكون مسافرا والعميل يرسل الرسومات', 'سوف أكون مسافرا، العميل يرسل', 'میں نقشے نہیں بھیجوں گا', 'میں باہر ہوں گا اور کلائنٹ نقشے بھیجے گا', 'کلائنٹ بھیجے، میں نہیں بھیجوں گا',
    // Only silence: it may well be ours.
    'Send the drawings on 3 January', 'Call the client on 3 January', 'The client gets the drawings on 3 January', 'The main contract on 3 January', 'إرسال الرسومات في 3 يناير', '3 جنوری کو نقشے بھیجنا', '',
]);

it('keeps whose promise it is when only the day or the number is new', function (string $text) {
    expect(Correction::isOnlyDayOrNumber($text))->toBeTrue();
})->with(['3 January', 'June 3', 'Sat 3 Jan', 'بحلول 3 يناير', '3 جون', 'on the 3rd of January 2027', 'Friday', 'next Friday at 5 pm', 'tomorrow', 'by the end of next week', '4,500', '4,500 SAR', '03/01/2027', '3 يناير', 'يوم الأحد', '٣ يناير', 'بعد سنتين', '3 يناير الساعة 5', '3 جنوری', '3 جنوری کو', 'کل', 'اگلے ہفتے', '۳ جنوری تک']);
