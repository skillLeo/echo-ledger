<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Change;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Fact;

/*
| What a line says itself about a price (Facts\Change). The things and prices are invented; V is the price of something else than the
| printer, and every sentence is tried behind every word that takes something back or makes a better offer.
*/

const CHANGE_PRINTER = [
    'en' => ['The printer is 1,200 riyals.', '340 riyals'], 'ar' => ['سعر الطابعة 1200 ريال.', '340 ريال'],
    'ur' => ['پرنٹر 1200 ریال کا ہے۔', '340 ریال'], 'ur-Latn' => ['printer 1200 riyal ka hai.', '340 riyal'],
];

const CHANGE_NAMES = ['Printer', 'الطابعة', 'پرنٹر'];

const CHANGE_CUES = ['en' => ['Sorry, ', 'No, ', 'No no, ', 'Actually ', 'Actually, ', 'I mean ', 'Wait, ', 'But for you ', 'I can do ', 'We can do ', 'Let\'s say ', 'Okay, make it ', 'Oops, ', 'Sorry. ', 'Now it is ', '', 'But '],
    'ar' => ['آسف، ', 'لا، ', 'قصدي ', 'بس لك ', 'عشانك ', 'خليها ', 'أخليها ', 'لا لا، ', 'لحظة، ', 'آسف. ', 'بل ', ''],
    'ur' => ['سوری، ', 'نہیں، ', 'معاف کیجیے، ', 'مطلب ', 'لیکن آپ کے لیے ', 'چلیں ', 'ایک منٹ، ', 'اب ', 'سوری۔ ', ''],
    'ur-Latn' => ['sorry, ', 'nahi, ', 'maaf kijiye ', 'matlab ', 'lekin aap ke liye ', 'chalein ', 'ab ', 'ruko, ', '']];

const CHANGE_OTHERS = ['en' => ['a table for the printer is V', 'the table for the printer is V', 'V for a table for the printer', 'V for the cable', 'the cable is V', 'the invoice for the printer is V', 'the tax for the printer is V', 'that for the printer is V', 'that one for the printer is V', 'this is V for the printer', 'the other printer is V', 'another printer is V', 'a used printer is V', 'the small printer is V', 'the printer paper is V', 'the printer\'s cable is V', 'the first payment for the printer is V', 'two printers are V', 'V for one of the printer parts', 'V for that', 'V for the first one', 'the second printer is V', 'V per page for the printer', 'V to repair the printer', 'V for the printer upfront', 'V now for the printer and the rest later', 'he said V for the printer', 'V off for the printer', 'the discount for the printer is V', 'delivery of the printer is V', 'V for you for the table', 'the ink is V', 'V more for the printer', 'V less for the printer', 'V a month for the printer cable', 'V for the printer to my brother', 'for my dad the printer is V', 'the printer and the table are V', 'the printer with the table is V', 'V in Riyadh for the printer', 'V for the old printer', 'V for the printer of the shop', 'V for it with the table', 'V the table', 'V, the table, for the printer', 'last year the printer was V', 'the printer was V', 'the printer costs V in China', 'the printer deposit is V', 'the deposit is V', 'my printer cable is V', 'the printer bill is V', 'V for the money of the printer', 'the printer needs V of paper', 'the printer stand V'],
    'ar' => ['طاولة الطابعة V', 'الكيبل للطابعة V', 'V للكيبل', 'هذي للطابعة V', 'V لهذي', 'ضريبة الطابعة V', 'فاتورة الطابعة V', 'حبر الطابعة V', 'الطابعة الثانية V', 'الطابعة القديمة V', 'طابعة ثانية V', 'توصيل الطابعة V', 'الدفعة الأولى للطابعة V', 'V مقدم للطابعة', 'قال V للطابعة', 'خصم الطابعة V', 'V زيادة للطابعة', 'حق الطاولة V', 'V حق الكيبل', 'الطابعة والطاولة V', 'الطابعة مع الطاولة V', 'V لأبوي', 'غرفة الطابعة V', 'دورة على الطابعة V', 'صفحة للطابعة V', 'تصليح الطابعة V', 'الطابعة كانت V', 'كيبلها V', 'هذا كيبل الطابعة V', 'V للطابعة الثانية', 'ورق V', 'الورق V', 'الطاولة V', 'واحدة ثانية V', 'رسوم الطابعة V', 'حساب الطابعة V', 'أجرة الطابعة V', 'مصاريف الطابعة V'],
    'ur' => ['پرنٹر کی کیبل V کی ہے', 'کیبل پرنٹر کے لیے V کی ہے', 'یہ پرنٹر کے لیے V', 'وہ پرنٹر کے لیے V کا ہے', 'اس کے لیے V', 'V اس کے لیے', 'دوسرا پرنٹر V کا ہے', 'پرانا پرنٹر V کا ہے', 'پرنٹر کا ٹیکس V ہے', 'پرنٹر کا بل V ہے', 'پرنٹر کی ڈیلیوری V ہے', 'کیبل V کی ہے', 'V کیبل کے', 'پرنٹر کی پہلی قسط V ہے', 'پرنٹر کی مرمت V', 'پرنٹر اور میز V', 'پرنٹر کے ساتھ میز V', 'احمد پرنٹر کے لیے V مانگ رہا ہے', 'پرنٹر پر V کی چھوٹ', 'پرنٹر V کا تھا', 'ایک صفحہ V', 'پرنٹر کا کاغذ V', 'میز V', 'پرنٹر کی فیس V', 'پرنٹر کا خرچہ V', 'ابو کے لیے پرنٹر V', 'میرے بھائی کے لیے V', 'پرنٹر کا ڈبہ V', 'دو پرنٹر V', 'پرنٹر والا کور V', 'والی میز V'],
    'ur-Latn' => ['printer ki cable V ki hai', 'cable printer ke liye V ki hai', 'ye printer ke liye V', 'wo printer ke liye V', 'is ke liye V', 'doosra printer V ka hai', 'purana printer V ka hai', 'printer ka tax V hai', 'printer ka bill V hai', 'printer ki delivery V hai', 'cable V ki hai', 'V cable ke', 'printer ki pehli qist V', 'printer ki marammat V', 'printer aur mez V', 'printer ke saath mez V', 'Ahmed printer ke liye V maang raha hai', 'Ahmed printer V ka deta hai', 'printer pe V ki chhoot', 'printer V ka tha', 'ek page V', 'printer ka kaghaz V', 'mez V', 'printer ki fee V', 'printer ka kharcha V', 'abu ke liye printer V', 'mere bhai ke liye V', 'do printer V', 'printer wala cover V', 'wali mez V', 'printer ka paisa V']];

/** @return list<int|float|string>|null the price that the second line names as gone */
function changeOf(string $language, string $first, string $second, int $value): ?array
{
    $lines = [new Line(ref: 'L1', text: $first, side: 'me', language: $language), new Line(ref: 'L2', text: $second, side: 'me', language: $language)];
    $new = array_find($lines[1]->facts(), fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true) && $fact->value == $value);

    return $new === null ? null : Change::of($lines, 1, $new, CHANGE_NAMES);
}

it('never takes the price of something else for a change of this one, whatever the line begins with', function (string $language) {
    [$first, $price] = CHANGE_PRINTER[$language];
    $wrong = [];
    foreach (CHANGE_OTHERS[$language] as $other) {
        foreach (CHANGE_CUES[$language] as $cue) {
            $line = $cue.str_replace('V', $price, $other).'.';
            changeOf($language, $first, $line, 340) === null ?: $wrong[] = $line;
        }
        // And of two prices in one call no such sentence stands before the one that names the printer and nothing else.
        Change::isPlain(str_replace('V', $price, $other).'.', $language, CHANGE_NAMES, 340) ? $wrong[] = "plain: {$other}" : null;
    }

    expect($wrong)->toBe([])->and(Change::isPlain($first, $language, CHANGE_NAMES, 1200))->toBeTrue();
})->with(array_keys(CHANGE_OTHERS));

it('changes a price only when the line names the old one', function (string $language, string $line, ?array $of) {
    expect(changeOf($language, CHANGE_PRINTER[$language][0], $line, 1000))->toBe($of);
})->with([
    'not the old one but this one' => ['en', 'Not 1,200 but 1,000 riyals.', [1200]],
    'this one instead of the old one' => ['en', 'The printer is 1,000 riyals instead of 1,200.', [1200]],
    'the old one in words' => ['en', 'Sorry, not twelve hundred, 1,000 riyals.', [1200]],
    'another old one behind the name' => ['en', 'The printer is not 1,300 but 1,000 riyals.', [1300]],
    'another old one, and no name' => ['en', 'Not 1,300 but 1,000 riyals.', null],
    'only the thing is named' => ['en', 'Sorry, the printer is 1,000 riyals.', null],
    'nothing is named' => ['en', 'Sorry, 1,000 riyals.', null],
    'instead, and nobody says of what' => ['en', 'I can do 1,000 riyals instead.', null],
    'a question' => ['en', 'Can you do 1,000 riyals instead of 1,200?', null],
    'no word at all' => ['en', 'The printer is 1,000 riyals.', null],
    'another thing' => ['en', 'The table for the printer is 1,000 riyals, not 1,200.', null],
    'something that is pointed at' => ['en', 'This one is not 1,200 but 1,000 riyals.', null],
    'another thing was named before it' => ['en', 'The table is nice. Not 1,200 but 1,000 riyals.', null],
    'Arabic, not the old one' => ['ar', 'الطابعة مو 1200، 1000 ريال.', [1200]],
    'Arabic, instead of the old one' => ['ar', '1000 ريال بدل 1200.', [1200]],
    'Arabic, only sorry' => ['ar', 'آسف، الطابعة 1000 ريال.', null],
    'Arabic, for the printer' => ['ar', 'للطابعة 1000 ريال بدل 1200.', null],
    'Urdu, not the old one' => ['ur', 'پرنٹر 1200 نہیں، 1000 ریال کا ہے۔', [1200]],
    'Urdu, only no' => ['ur', 'نہیں، پرنٹر 1000 ریال کا ہے۔', null],
    'Urdu in Latin letters, not the old one' => ['ur-Latn', 'printer 1200 nahi, 1000 riyal ka hai.', [1200]],
    'Urdu in Latin letters, only sorry' => ['ur-Latn', 'sorry, 1000 riyal.', null],
]);

it('takes a line without a name for the price before it only when nothing else was talked about', function (array $between, ?array $of) {
    $lines = array_map(fn (string $said, int $n): Line => new Line(ref: "L{$n}", text: ltrim($said, '>'), side: str_starts_with($said, '>') ? 'them' : 'me', language: 'en'),
        $all = ['The printer is 1,200 riyals.', ...$between, 'Sorry, not 1,200 but 1,000 riyals.'], array_keys($all));

    expect(Change::of($lines, count($lines) - 1, array_find(end($lines)->facts(), fn (Fact $fact): bool => $fact->kind === 'amount'), CHANGE_NAMES))->toBe($of);
})->with([
    'right behind it' => [[], [1200]],
    'a yes' => [['>Good.', 'Thank you.'], [1200]],
    'they ask about this price' => [['>1,200 a month?'], [1200]],
    'they ask for a lower one' => [['>Is that the last price?'], [1200]],
    'they ask about another thing' => [['>And the table?'], null],
    'another thing was named' => [['>Good.', 'We have a nice table too.'], null],
    'another price was said' => [['>The table was 340 riyals.'], null],
    'too long ago' => [['>Good.', 'Yes.', '>Good.', 'Yes.'], null],
]);

it('knows which other number of a line only makes a question, and which "no" turns the first one down', function (string $language, string $text, ?int $second, bool $isBeside) {
    $line = new Line(ref: 'L1', text: $text, side: 'me', language: $language);
    $first = array_find($line->facts(), fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true));

    expect(Change::second(new Span($line, $first->start, $first->end), CHANGE_NAMES)?->value)->toEqual($second)->and(Change::isBeside($line, $first))->toBe($isBeside)
        ->and(Change::isGone($line, $first))->toBeFalse();
})->with([
    'the same thing' => ['en', 'The printer is 1,200 riyals, sorry, the printer is 1,000 riyals.', 1000, true],
    'nothing named' => ['en', 'The printer is 1,200 riyals, no, 1,000 riyals.', 1000, true],
    'nothing at all between them' => ['en', 'The printer is 1,200 riyals, it is 1,000 riyals.', 1000, true],
    'a better offer' => ['en', 'The printer is 1,200 riyals okay for you I make it 1,000 riyals.', 1000, true],
    // Whose price that is, is asked of the words around it (Reading\Claims).
    'another thing behind a sorry' => ['en', 'The printer is 1,200 riyals, sorry, the cable for the printer is 340 riyals.', 340, true],
    'another thing' => ['en', 'The printer is 1,200 riyals and the cable is 340 riyals.', null, true],
    'something that is pointed at' => ['en', 'The printer is 1,200 riyals, that one is 340 riyals.', null, true],
    'no other number' => ['en', 'The printer is 1,200 riyals, sorry.', null, false],
    'turned down first' => ['en', 'The printer is 1,200 riyals, no, that is too much, I pay 900 riyals.', 900, false],
    'Arabic' => ['ar', 'الطابعة 1200 ريال، آسف، 1000 ريال.', 1000, true],
    'Urdu' => ['ur', 'پرنٹر 1200 ریال کا ہے، نہیں، 1000 ریال۔', 1000, true],
    'Urdu, another thing' => ['ur', 'پرنٹر 1200 ریال کا ہے، سیاہی 340 ریال کی ہے۔', null, true],
]);

it('sees that a line names a price as gone, whatever else it says', function (string $language, string $text, bool $isGone) {
    $line = new Line(ref: 'L1', text: $text, side: 'them', language: $language);
    $price = (new Line(ref: 'L0', text: CHANGE_PRINTER[$language][0], side: 'me', language: $language))->facts()[0];

    expect(Change::isGone($line, $price))->toBe($isGone);
})->with([
    ['en', 'Not 1,200 but 1,000 riyals.', true], ['en', '1,000 riyals instead of 1,200.', true], ['en', 'No, 1,000 riyals.', false], ['en', 'Sorry, the ink is 340 riyals.', false], ['en', 'Not 900 but 340 riyals.', false],
    ['ar', 'مو 1200، 1000 ريال.', true], ['ar', 'لا، 1000 ريال.', false], ['ur', '1200 نہیں، 1000 ریال۔', true], ['ur', 'نہیں، 1000 ریال۔', false], ['ur-Latn', '1200 ki bajaye 1000 riyal.', true], ['ur-Latn', 'nahi, 1000 riyal.', false],
]);

it('finds the price among the numbers of the words that were claimed', function () {
    $line = new Line(ref: 'L1', text: '200 flyers for 1,000 riyals, scratch that, 1,200 riyals with folding.', side: 'me', language: 'en');

    expect(Change::second(new Span($line, 0, 27), ['flyers'])?->value)->toEqual(1200);
});

it('sees that a line names its own first price as gone further on', function (string $text, bool $isGone) {
    $line = new Line(ref: 'L1', text: $text, side: 'me', language: 'en');

    expect(Change::isGoneLater($line, $line->facts()[0], CHANGE_NAMES))->toBe($isGone);
})->with([
    ['The printer is 1,200 riyals. Sorry, not 1,200 but 1,000 riyals.', true], ['The printer is 1,200 riyals, no, 1,000 riyals instead of 1,200.', true],
    ['The printer is 1,200 riyals. Sorry, 1,000 riyals.', false], ['The printer is 1,200 riyals. The table is not 1,200 but 340 riyals.', false],
    ['The printer is 1,200 riyals. That one is not 1,200 but 340 riyals.', false], ['The printer is 1,200 riyals. Without the printer not 1,200 but 340 riyals.', false],
]);
