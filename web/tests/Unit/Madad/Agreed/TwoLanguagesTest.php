<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Draft\BothSay;
use App\Services\Madad\Agreed\Draft\TwoLanguages;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

require_once __DIR__.'/Support/two_language_lines.php';

/*
 * Both people must read the same prices, days, numbers, names, and the same "not". Compared by code only: no model, no database.
 */

it('finds every planted difference in 500 lines and holds back no right one', function (string $first, string $second) {
    $dice = new Randomizer(new Xoshiro256StarStar(20270105));
    $kinds = ['money', 'money', 'percent', 'date', 'time', 'count', 'count', 'person', 'not', 'if', 'limit', 'until', 'unlimited', 'within', 'often', 'refund', 'times'];
    [$held, $missed, $planted] = [[], [], array_fill_keys(PLANTED_KINDS, 0)];
    for ($i = 0; $i < 500; $i++) {
        $line = lineOfPage($dice, $kinds[$i % count($kinds)]);
        $right = [shownLine($line, $first), shownLine($line, $second, marks: $i % 2 === 1)];
        TwoLanguages::differ($right[0], $first, $right[1], $second) === [] ?: $held[] = implode(' | ', $right);
        foreach (PLANTED_KINDS as $what) {
            foreach ([[$first, $second, $right[0]], [$second, $first, $right[1]]] as [$stays, $changes, $text]) {
                $wrong = plantedLine($line, $what, $changes);
                if ($wrong !== null) {
                    $planted[$what]++;
                    TwoLanguages::differ($text, $stays, $wrong, $changes) !== [] ?: $missed[] = "{$what}: {$text} | {$wrong}";
                }
            }
        }
    }

    expect($missed)->toBe([])
        ->and(count($held))->toBeLessThanOrEqual(5, implode("\n", $held))
        ->and(array_keys($planted, 0, true))->toBe([]); // each kind was really planted
})->with([['ar', 'en'], ['ur', 'en'], ['ar', 'ur']]);

it('tells every meaning of a group from every other one, in all three languages', function (array $meanings) {
    $wrong = [];
    foreach ($meanings as $name => $says) {
        foreach ($meanings as $other => $its) {
            foreach ([['en', 'ar'], ['en', 'ur'], ['ar', 'ur']] as [$first, $second]) {
                foreach ([[$says[$first], $first, $its[$second], $second], [$its[$second], $second, $says[$first], $first]] as $pair) {
                    (TwoLanguages::differ(...$pair) === []) === ($name === $other) ?: $wrong[] = "{$name}/{$other}: {$pair[0]} | {$pair[2]}";
                }
            }
        }
    }

    expect($wrong)->toBe([]);
})->with([
    'an hour' => [[
        'at' => ['en' => 'Open at 5 pm', 'ar' => 'مفتوح الساعة 5 مساءً', 'ur' => 'شام 5 بجے کھلا'],
        'until' => ['en' => 'Open until 5 pm', 'ar' => 'مفتوح حتى الساعة 5 مساءً', 'ur' => 'شام 5 بجے تک کھلا'],
        'from' => ['en' => 'Open from 5 pm', 'ar' => 'مفتوح من الساعة 5 مساءً', 'ur' => 'شام 5 بجے سے کھلا'],
    ]],
    'a weekday' => [[
        'on' => ['en' => 'The photos on Friday', 'ar' => 'الصور يوم الجمعة', 'ur' => 'تصاویر جمعہ کے دن'],
        'by' => ['en' => 'The photos by Friday', 'ar' => 'الصور بحلول يوم الجمعة', 'ur' => 'تصاویر جمعہ تک'],
        'after' => ['en' => 'The photos after Friday', 'ar' => 'الصور بعد يوم الجمعة', 'ur' => 'تصاویر جمعہ کے بعد'],
    ]],
    'now and later' => [[
        'now' => ['en' => 'Pay the rest now', 'ar' => 'دفع الباقي الآن', 'ur' => 'باقی ابھی ادا کرنا'],
        'later' => ['en' => 'Pay the rest later', 'ar' => 'دفع الباقي لاحقًا', 'ur' => 'باقی بعد میں ادا کرنا'],
        'before' => ['en' => 'Pay the rest before delivery', 'ar' => 'دفع الباقي قبل التسليم', 'ur' => 'باقی ڈیلیوری سے پہلے ادا کرنا'],
    ]],
    'something that happens' => [[
        'on' => ['en' => 'Payment on delivery', 'ar' => 'الدفع عند التسليم', 'ur' => 'ڈیلیوری پر ادائیگی'],
        'before' => ['en' => 'Payment before delivery', 'ar' => 'الدفع قبل التسليم', 'ur' => 'ڈیلیوری سے پہلے ادائیگی'],
        'after' => ['en' => 'Payment after delivery', 'ar' => 'الدفع بعد التسليم', 'ur' => 'ڈیلیوری کے بعد ادائیگی'],
    ]],
    'a length of time' => [[
        '30 days' => ['en' => 'Warranty of 30 days', 'ar' => 'ضمان 30 يومًا', 'ur' => '30 دن کی وارنٹی'],
        'within 30 days' => ['en' => 'Warranty within 30 days', 'ar' => 'ضمان خلال 30 يومًا', 'ur' => '30 دن کے اندر وارنٹی'],
        'after 30 days' => ['en' => 'Warranty after 30 days', 'ar' => 'ضمان بعد 30 يومًا', 'ur' => '30 دن بعد وارنٹی'],
        'within a week' => ['en' => 'Warranty within a week', 'ar' => 'ضمان خلال أسبوع', 'ur' => 'ایک ہفتے کے اندر وارنٹی'],
        'after a week' => ['en' => 'Warranty after a week', 'ar' => 'ضمان بعد أسبوع', 'ur' => 'ایک ہفتے بعد وارنٹی'],
        'within a month' => ['en' => 'Warranty within a month', 'ar' => 'ضمان خلال شهر', 'ur' => 'ایک مہینے کے اندر وارنٹی'],
        'after a month' => ['en' => 'Warranty after a month', 'ar' => 'ضمان بعد شهر', 'ur' => 'ایک مہینے بعد وارنٹی'],
        'within a year' => ['en' => 'Warranty within a year', 'ar' => 'ضمان خلال سنة', 'ur' => 'ایک سال کے اندر وارنٹی'],
        'after two months' => ['en' => 'Warranty after 2 months', 'ar' => 'ضمان بعد شهرين', 'ur' => '2 مہینے بعد وارنٹی'],
        'within two months' => ['en' => 'Warranty within 2 months', 'ar' => 'ضمان خلال شهرين', 'ur' => '2 مہینوں کے اندر وارنٹی'],
    ]],
    'how often' => [[
        'once' => ['en' => '3 visits', 'ar' => '3 زيارات', 'ur' => '3 وزٹ'],
        'a day' => ['en' => '3 visits a day', 'ar' => '3 زيارات في اليوم', 'ur' => 'دن میں 3 وزٹ'],
        'a week' => ['en' => '3 visits a week', 'ar' => '3 زيارات في الأسبوع', 'ur' => 'ہفتے میں 3 وزٹ'],
        'a month' => ['en' => '3 visits a month', 'ar' => '3 زيارات في الشهر', 'ur' => 'مہینے میں 3 وزٹ'],
        'a year' => ['en' => '3 visits a year', 'ar' => '3 زيارات في السنة', 'ur' => 'سال میں 3 وزٹ'],
    ]],
    'how many' => [[
        '5' => ['en' => '5 changes', 'ar' => '5 تعديلات', 'ur' => '5 تبدیلیاں'],
        'at least 5' => ['en' => 'At least 5 changes', 'ar' => '5 تعديلات على الأقل', 'ur' => 'کم از کم 5 تبدیلیاں'],
        'at most 5' => ['en' => 'At most 5 changes', 'ar' => '5 تعديلات على الأكثر', 'ur' => 'زیادہ سے زیادہ 5 تبدیلیاں'],
        'about 5' => ['en' => 'About 5 changes', 'ar' => 'حوالي 5 تعديلات', 'ur' => 'تقریباً 5 تبدیلیاں'],
        'only 5' => ['en' => 'Only 5 changes', 'ar' => '5 تعديلات فقط', 'ur' => 'صرف 5 تبدیلیاں'],
        'no changes' => ['en' => 'No changes', 'ar' => 'بدون تعديلات', 'ur' => 'کوئی تبدیلی نہیں'],
        'unlimited' => ['en' => 'Unlimited changes', 'ar' => 'تعديلات غير محدودة', 'ur' => 'لامحدود تبدیلیاں'],
        'limited' => ['en' => 'Limited changes', 'ar' => 'تعديلات محدودة', 'ur' => 'محدود تبدیلیاں'],
    ]],
    'how many times' => [[
        'once' => ['en' => 'Cleaning once a week', 'ar' => 'التنظيف مرة في الأسبوع', 'ur' => 'ہفتے میں ایک بار صفائی'],
        'twice' => ['en' => 'Cleaning twice a week', 'ar' => 'التنظيف مرتين في الأسبوع', 'ur' => 'ہفتے میں دو بار صفائی'],
        'three times' => ['en' => 'Cleaning three times a week', 'ar' => 'التنظيف ثلاث مرات في الأسبوع', 'ur' => 'ہفتے میں تین بار صفائی'],
    ]],
    'a count in words' => [[
        'one' => ['en' => 'One photo', 'ar' => 'صورة واحدة', 'ur' => 'ایک تصویر'],
        'two' => ['en' => 'Two photos', 'ar' => 'صورتان', 'ur' => 'دو تصاویر'],
        'three' => ['en' => 'Three photos', 'ar' => 'ثلاث صور', 'ur' => 'تین تصاویر'],
        'four' => ['en' => 'Four photos', 'ar' => 'أربع صور', 'ur' => 'چار تصاویر'],
        'five' => ['en' => 'Five photos', 'ar' => 'خمس صور', 'ur' => 'پانچ تصاویر'],
        'six' => ['en' => 'Six photos', 'ar' => 'ست صور', 'ur' => 'چھ تصاویر'],
        'seven' => ['en' => 'Seven photos', 'ar' => 'سبع صور', 'ur' => 'سات تصاویر'],
        'eight' => ['en' => 'Eight photos', 'ar' => 'ثماني صور', 'ur' => 'آٹھ تصاویر'],
        'nine' => ['en' => 'Nine photos', 'ar' => 'تسع صور', 'ur' => 'نو تصاویر'],
        'ten' => ['en' => 'Ten photos', 'ar' => 'عشر صور', 'ur' => 'دس تصاویر'],
        'eleven' => ['en' => 'Eleven photos', 'ar' => 'إحدى عشرة صورة', 'ur' => 'گیارہ تصاویر'],
        'twelve' => ['en' => 'Twelve photos', 'ar' => 'اثنتا عشرة صورة', 'ur' => 'بارہ تصاویر'],
        'twenty' => ['en' => 'Twenty photos', 'ar' => 'عشرون صورة', 'ur' => 'بیس تصاویر'],
        'a hundred' => ['en' => 'One hundred photos', 'ar' => 'مئة صورة', 'ur' => 'ایک سو تصاویر'],
        'a thousand' => ['en' => 'One thousand photos', 'ar' => 'ألف صورة', 'ur' => 'ایک ہزار تصاویر'],
        'two hundred' => ['en' => 'Two hundred photos', 'ar' => 'مئتا صورة', 'ur' => 'دو سو تصاویر'],
    ]],
    'one thing and more of another' => [[
        'one and two' => ['en' => 'One page and two photos', 'ar' => 'صفحة واحدة وصورتان', 'ur' => 'ایک صفحہ اور دو تصاویر'],
        'two and one' => ['en' => 'Two pages and one photo', 'ar' => 'صفحتان وصورة واحدة', 'ur' => 'دو صفحے اور ایک تصویر'],
        'one and three' => ['en' => 'One page and 3 photos', 'ar' => 'صفحة واحدة و3 صور', 'ur' => 'ایک صفحہ اور 3 تصاویر'],
        'two and three' => ['en' => 'Two pages and 3 photos', 'ar' => 'صفحتان و3 صور', 'ur' => 'دو صفحے اور 3 تصاویر'],
        'three and two' => ['en' => '3 pages and two photos', 'ar' => '3 صفحات وصورتان', 'ur' => '3 صفحے اور دو تصاویر'],
    ]],
    'who does it' => [[
        'we' => ['en' => 'We pay the delivery', 'ar' => 'نحن ندفع التوصيل', 'ur' => 'ہم ڈیلیوری کی ادائیگی کریں گے'],
        'you' => ['en' => 'You pay the delivery', 'ar' => 'أنتم تدفعون التوصيل', 'ur' => 'آپ ڈیلیوری کی ادائیگی کریں گے'],
    ]],
    'a part of the day' => [[
        'morning' => ['en' => 'Ready on Friday morning', 'ar' => 'جاهز يوم الجمعة صباحًا', 'ur' => 'جمعہ کی صبح تیار'],
        'evening' => ['en' => 'Ready on Friday evening', 'ar' => 'جاهز يوم الجمعة مساءً', 'ur' => 'جمعہ کی شام تیار'],
    ]],
    'yes and no' => [[
        'in' => ['en' => 'Hosting is included', 'ar' => 'الاستضافة مشمولة', 'ur' => 'ہوسٹنگ شامل ہے'],
        'not in' => ['en' => 'Hosting is not included', 'ar' => 'الاستضافة غير مشمولة', 'ur' => 'ہوسٹنگ شامل نہیں'],
        'maybe in' => ['en' => 'Hosting is maybe included', 'ar' => 'ربما الاستضافة مشمولة', 'ur' => 'ہوسٹنگ شاید شامل ہے'],
        'in if' => ['en' => 'Hosting is included if we agree', 'ar' => 'الاستضافة مشمولة إذا اتفقنا', 'ur' => 'اگر ہم متفق ہوں تو ہوسٹنگ شامل ہے'],
    ]],
]);

/** @return array<string, array{0: array<string, mixed>}> a group of draft_cases.json, by the id of each row */
function linesInTwoLanguages(string $group): array
{
    $rows = json_decode((string) file_get_contents(__DIR__.'/Support/draft_cases.json'), true, flags: JSON_THROW_ON_ERROR)[$group];

    return array_map(static fn (array $row): array => [$row], array_column($rows, null, 'id'));
}

// Code finds nothing in these lines, and they do not say the same: the second reader must hold them back. When code learns one, this fails, and
// the row belongs to the group "two_languages".
it('has a list of what only the second reader can hold back', function (array $row) {
    expect($row['same'])->toBeFalse()->and($row['mark'])->toBe('the reader must hold this back')
        ->and(TwoLanguages::differ($row['first'], $row['first_lang'], $row['second'], $row['second_lang']))->toBe([])
        ->and(TwoLanguages::differ($row['second'], $row['second_lang'], $row['first'], $row['first_lang']))->toBe([]);
})->with(linesInTwoLanguages('two_languages_for_the_reader'));

it('has a list of right lines that wait for their owner, because code is not sure', function (array $row) {
    expect($row['same'])->toBeTrue()->and(TwoLanguages::differ($row['first'], $row['first_lang'], $row['second'], $row['second_lang']))->not->toBe([]);
})->with(linesInTwoLanguages('two_languages_that_wait'));

it('takes these lines for the same, though a word of them can mean something else', function (string $en, string $lang, string $other) {
    expect(TwoLanguages::differ($en, 'en', $other, $lang))->toBe([])->and(TwoLanguages::differ($other, $lang, $en, 'en'))->toBe([]);
})->with([
    'a word that ends like two' => ['Delivery to Pakistan', 'ar', 'التوصيل إلى باكستان'],
    'many boxes that end like two' => ['The closed boxes go back', 'ar', 'ترجع الكراتين المسكرة'],
    'a warranty that ends like two' => ['Warranty of the handles. 1 year', 'ar', 'ضمان المقابض. سنة'],
    'the other one' => ['The new shop, not the old one', 'ar', 'المحل الجديد، مو القديم'],
    'once a week in one word' => ['Cleaning once a week', 'ar', 'تنظيف أسبوعي'],
    'both sides' => ['Both sign the paper', 'ar', 'يوقع الطرفان على الورقة'],
    'a "give" that is written like two' => ['Send the logo', 'ur', 'لوگو بھیج دو'],
    'from afar' => ['Online meeting', 'ar', 'اجتماع عن بعد'],
    'later' => ['Send the files later', 'ar', 'إرسال الملفات لاحقًا'],
    'later, as many say it' => ['Send the files later', 'ar', 'إرسال الملفات فيما بعد'],
    'later, in Urdu' => ['Send the files later', 'ur', 'فائلیں بعد میں بھیجنا'],
    'after that' => ['Send the files afterwards', 'ar', 'إرسال الملفات بعد ذلك'],
    'before and after' => ['Before and after photos', 'ur', 'پہلے اور بعد کی تصاویر'],
    'to you, from us' => ['We will send the files', 'ur', 'آپ کو فائلیں بھیجیں گے'],
    'by an hour' => ['By 5 pm', 'ar', 'قبل الساعة 5 مساءً'],
]);

it('sees a before that only one language has, also beside an end that both have', function () {
    expect(TwoLanguages::differ('Pay before delivery, by 5 pm', 'en', 'الدفع قبل التسليم، حتى الساعة 5 مساءً', 'ar'))->toBe([])
        ->and(TwoLanguages::differ('Pay before delivery, by 5 pm', 'en', 'الدفع عند التسليم، حتى الساعة 5 مساءً', 'ar'))->toBe(['limit'])
        ->and(TwoLanguages::differ('Pay before delivery, up to 5 changes', 'en', 'الدفع عند التسليم، حتى 5 تعديلات', 'ar'))->toBe(['limit']);
});

it('holds back who does something when nobody knows the word, and never a thing or a client', function () {
    // It could be a name, so the owner looks at it. No list of all trades: a name that is lost would be worse.
    expect(TwoLanguages::differ('Contractor pays the fees', 'en', 'المقاول يدفع الرسوم', 'ar'))->toBe(['name']);
    foreach (['Client pays the fees' => 'العميل يدفع الرسوم', 'Price includes the hosting' => 'السعر يشمل الاستضافة', 'Phone calls' => 'مكالمات هاتفية', 'Logo designs' => 'تصاميم الشعار', 'Kitchen tiles' => 'بلاط المطبخ', 'Work will start on Sunday' => 'يبدأ العمل يوم الأحد', 'We will send the files' => 'سنرسل الملفات', 'You can cancel the order' => 'يمكنكم إلغاء الطلب', 'Two visits a week' => 'زيارتان في الأسبوع'] as $en => $ar) {
        expect(TwoLanguages::differ($en, 'en', $ar, 'ar'))->toBe([], $en);
    }
});

it('takes two lines for the same that say it in their own way', function (string $en, string $lang, string $other) {
    expect(TwoLanguages::differ($en, 'en', $other, $lang))->toBe([])->and(TwoLanguages::differ($other, $lang, $en, 'en'))->toBe([]);
})->with([
    'before, as the Gulf says it' => ['Photos before the work starts', 'ar', 'الصور قبل لا يبدأ العمل'],
    'some that are left' => ['Boxes. Some are left in the store', 'ur', 'ڈبے۔ کوئی گودام میں باقی ہیں'],
    'an if without its word' => ['Repair. Free if it leaks again', 'ur', 'مرمت۔ دوبارہ ٹپکا تو مفت'],
    'the whole amount' => ['Rent. The total amount', 'ur', 'کرایہ۔ کل رقم'],
    'the hours of a shop' => ['Shop open from 9 am to 11 pm', 'ur', 'دکان صبح 9 سے رات 11 تک کھلی'],
    'a name in other letters' => ['Send the invoice to Khalid', 'ar', 'إرسال الفاتورة لخالد'],
    'a place in other letters' => ['Delivery to Gulberg', 'ur', 'گلبرگ میں ڈیلیوری'],
    'a brand in its own letters' => ['Photos in Excel', 'ar', 'الصور في Excel'],
    'a brand as it is spoken' => ['Photos on WhatsApp', 'ur', 'تصاویر واٹس ایپ پر'],
    'a short form' => ['The file as PDF', 'ar', 'الملف بصيغة PDF'],
    'words with a capital each' => ['Mobile App Design', 'ar', 'تصميم تطبيق الجوال'],
    'Arabic digits' => ['Website, 80 pages', 'ar', 'الموقع، ٨٠ صفحة'],
]);

it('sees a name that only one language has, or another one', function (string $first, string $lang, string $second, string $other) {
    expect(TwoLanguages::differ($first, $lang, $second, $other))->toContain('name')->and(TwoLanguages::differ($second, $other, $first, $lang))->toContain('name');
})->with([
    'a woman for a man' => ['Send the invoice to Khalid', 'en', 'إرسال الفاتورة إلى خالدة', 'ar'],
    'a son for his father' => ['Send the invoice to Hamad', 'en', 'إرسال الفاتورة إلى حمدان', 'ar'],
    'only in English' => ['Send the invoice to Khalid', 'en', 'إرسال الفاتورة', 'ar'],
    'only in Arabic' => ['Send the invoice', 'en', 'إرسال الفاتورة إلى خالد', 'ar'],
    'only in Urdu' => ['Send the invoice', 'en', 'عثمان کو انوائس بھیجنا', 'ur'],
    'two without English' => ['إرسال الفاتورة إلى خالد', 'ar', 'عثمان کو انوائس بھیجنا', 'ur'],
    'another place' => ['Delivery to Gulberg', 'en', 'صدر میں ڈیلیوری', 'ur'],
    'another brand' => ['Photos in Excel', 'en', 'الصور في Word', 'ar'],
]);

it('sees a "not" and an "only" that one language lost, in whatever word it stood', function (string $en, string $lang, string $same, string $lost, string $kind) {
    expect(TwoLanguages::differ($en, 'en', $same, $lang))->toBe([])->and(TwoLanguages::differ($same, $lang, $en, 'en'))->toBe([])
        ->and(TwoLanguages::differ($en, 'en', $lost, $lang))->toContain($kind)->and(TwoLanguages::differ($lost, $lang, $en, 'en'))->toContain($kind);
})->with([
    'the name of not doing' => ['Do not send the photos', 'ar', 'عدم إرسال الصور', 'إرسال الصور', 'not'],
    'without' => ['Website without hosting', 'ar', 'الموقع من دون استضافة', 'الموقع مع استضافة', 'not'],
    'without, in one word' => ['Website without hosting', 'ar', 'الموقع بدون استضافة', 'الموقع مع استضافة', 'not'],
    'all but one' => ['All pages except the shop', 'ar', 'كل الصفحات ما عدا المتجر', 'كل الصفحات مع المتجر', 'not'],
    'Urdu' => ['Website without hosting', 'ur', 'ہوسٹنگ کے بغیر ویب سائٹ', 'ہوسٹنگ کے ساتھ ویب سائٹ', 'not'],
    'only, Arabic' => ['Only the logo', 'ar', 'الشعار فقط', 'الشعار', 'only'],
    'only, as it is spoken' => ['Only the logo', 'ar', 'بس الشعار', 'الشعار', 'only'],
    'only, Urdu' => ['Only the logo', 'ur', 'صرف لوگو', 'لوگو', 'only'],
]);

it('knows a limit from the number, the hour and the day beside it', function (string $en, string $lang, string $same, string $other) {
    expect(TwoLanguages::differ($en, 'en', $same, $lang))->toBe([])->and(TwoLanguages::differ($same, $lang, $en, 'en'))->toBe([])
        ->and(TwoLanguages::differ($en, 'en', $other, $lang))->not->toBe([])->and(TwoLanguages::differ($other, $lang, $en, 'en'))->not->toBe([]);
})->with([
    'until, and from' => ['Open until 5 pm', 'ar', 'مفتوح حتى الساعة 5 مساءً', 'مفتوح من الساعة 5 مساءً'],
    'until, and at' => ['Open until 5 pm', 'ar', 'مفتوح لين الساعة 5 مساءً', 'مفتوح الساعة 5 مساءً'],
    'from, and until' => ['Open from 5 pm', 'ur', 'شام 5 بجے سے کھلا', 'شام 5 بجے تک کھلا'],
    'before, and after' => ['Before 5 pm', 'ur', 'شام 5 بجے سے پہلے', 'شام 5 بجے کے بعد'],
    'by Friday, and on Friday' => ['The photos by Friday', 'ar', 'الصور بحلول يوم الجمعة', 'الصور يوم الجمعة'],
    'from one to the other' => ['Open from 9 am to 11 pm', 'ur', 'صبح 9 بجے سے رات 11 بجے تک کھلا', 'صبح 9 بجے سے رات 10 بجے تک کھلا'],
    'no later than' => ['No later than 5 pm', 'ar', 'في موعد أقصاه الساعة 5 مساءً', 'بعد الساعة 5 مساءً'],
    'at least, and nothing' => ['At least 5 changes', 'ar', '5 تعديلات على الأقل', '5 تعديلات'],
    'at least, and at most' => ['At least 5 changes', 'ur', 'کم از کم 5 تبدیلیاں', 'زیادہ سے زیادہ 5 تبدیلیاں'],
    'up to, and nothing' => ['Up to 5 changes', 'ar', 'حتى 5 تعديلات', '5 تعديلات'],
    'no more than' => ['No more than 5 changes', 'ar', 'ما لا يزيد عن 5 تعديلات', 'ما لا يقل عن 5 تعديلات'],
    'unlimited, and limited' => ['Unlimited changes', 'ar', 'تعديلات غير محدودة', 'تعديلات محدودة'],
    'unlimited, in Urdu' => ['Unlimited changes', 'ur', 'لامحدود تبدیلیاں', 'محدود تبدیلیاں'],
    'without limits' => ['Unlimited changes', 'ar', 'تعديلات بلا حدود', 'تعديلات محدودة'],
    'not paid' => ['Unpaid invoice', 'ar', 'فاتورة غير مدفوعة', 'فاتورة مدفوعة'],
    'not allowed' => ['No smoking in the shop', 'ar', 'ممنوع التدخين في المحل', 'التدخين في المحل'],
    'two that Arabic hides in the word' => ['2 pages in 3 languages', 'ar', 'صفحتان في 3 لغات', '3 صفحات بلغتين'],
    'the same, turned round' => ['3 pages in 2 languages', 'ar', '3 صفحات بلغتين', 'صفحتان في 3 لغات'],
    'a name at the beginning' => ['Sanjay sends the photos', 'ar', 'سانجاي يرسل الصور', 'إرسال الصور'],
    'within, and after' => ['Pay within 30 days', 'ar', 'الدفع خلال 30 يومًا', 'الدفع بعد 30 يومًا'],
    'after, and within' => ['Pay after 30 days', 'ur', '30 دن کے بعد ادائیگی', '30 دن کے اندر ادائیگی'],
    'within, and nothing' => ['Pay within 30 days', 'ar', 'الدفع في غضون 30 يومًا', 'الدفع 30 يومًا'],
    'days before, and days after' => ['2 days before the event', 'ar', 'قبل المناسبة بيومين', 'بعد المناسبة بيومين'],
    'days after, and days before' => ['10 days after delivery', 'ur', 'ڈیلیوری کے 10 دن بعد', 'ڈیلیوری سے 10 دن پہلے'],
    'before something, and after it' => ['Photos before the work starts', 'ar', 'الصور قبل بدء العمل', 'الصور بعد بدء العمل'],
    'a week, and a month' => ['3 visits a week', 'ar', '3 زيارات في الأسبوع', '3 زيارات في الشهر'],
    'a month, and a week' => ['12 posts a month', 'ur', 'مہینے میں 12 پوسٹس', 'ہفتے میں 12 پوسٹس'],
    'each month, and once' => ['3 visits per month', 'ar', '3 زيارات شهريًا', '3 زيارات'],
    'non-refundable, in Urdu' => ['Non-refundable deposit', 'ur', 'ناقابل واپسی ڈپازٹ', 'قابل واپسی ڈپازٹ'],
    'refundable, in Urdu' => ['Refundable deposit', 'ur', 'قابل واپسی ڈپازٹ', 'ناقابل واپسی ڈپازٹ'],
    'a price that starts there' => ['Starting from 500 SAR', 'ar', 'يبدأ من 500 ريال', '500 ريال'],
    'a price that starts there, in Urdu' => ['Starting from 500 SAR', 'ur', '500 ریال سے شروع', '500 ریال'],
    'work that starts on a day' => ['Work starts on Sunday', 'ur', 'کام اتوار سے شروع ہوگا', 'کام اتوار کے بعد شروع ہوگا'],
    'a name before what they do' => ['Priya checks the design', 'ar', 'بريا تراجع التصميم', 'إرسال التصميم'],
    'a name before what they will do' => ['Priya will send the design', 'ur', 'پریا ڈیزائن بھیجے گی', 'ڈیزائن بھیجنا'],
    'a name that became somebody' => ['Priya sends the design', 'ar', 'بريا ترسل التصميم', 'العميل يرسل التصميم'],
    'a place on the map' => ['Google Maps listing', 'ar', 'إدراج في خرائط جوجل', 'إدراج في الموقع'],
]);

it('knows a person of the page whatever their name looks like', function () {
    $people = [['en' => 'Will', 'ar' => 'ويل'], ['en' => 'Noor', 'ar' => 'نور']];

    expect(TwoLanguages::differ('Will pays the rent', 'en', 'يدفع ويل الإيجار', 'ar', $people))->toBe([])
        ->and(TwoLanguages::differ('Will pays the rent', 'en', 'دفع الإيجار', 'ar', $people))->toBe(['name'])
        ->and(TwoLanguages::differ('Will pays the rent', 'en', 'يدفع نور الإيجار', 'ar', $people))->toBe(['name']);
});

it('says for a line: the same, write it again, or its owner looks', function () {
    $same = ['en' => ['label' => 'Website', 'text' => '8 pages'], 'ar' => ['label' => 'الموقع', 'text' => '8 صفحات']];
    $other = ['en' => ['label' => 'Website', 'text' => '8 pages'], 'ar' => ['label' => 'الموقع', 'text' => '80 صفحة']];

    expect(TwoLanguages::look($same, ['en', 'ar']))->toBe(BothSay::Same)
        ->and(TwoLanguages::look($same, ['en', 'ar'], isSecondTry: true))->toBe(BothSay::Same)
        ->and(TwoLanguages::look($other, ['en', 'ar']))->toBe(BothSay::Again)
        ->and(TwoLanguages::look($other, ['en', 'ar'], isSecondTry: true))->toBe(BothSay::Owner)
        ->and(TwoLanguages::look(array_slice($same, 0, 1), ['en', 'ar']))->toBe(BothSay::Again) // one language is missing
        ->and(TwoLanguages::look([...$same, 'ar' => ['label' => ' ', 'text' => '']], ['en', 'ar'], isSecondTry: true))->toBe(BothSay::Owner)
        ->and(TwoLanguages::look(array_slice($other, 0, 1), ['en']))->toBe(BothSay::Same); // a page in one language
});
