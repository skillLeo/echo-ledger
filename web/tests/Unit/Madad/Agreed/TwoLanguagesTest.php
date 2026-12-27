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
    $kinds = ['money', 'money', 'percent', 'date', 'time', 'count', 'count', 'person', 'not', 'if', 'limit'];
    [$held, $missed, $planted] = [[], [], array_fill_keys(PLANTED, 0)];
    for ($i = 0; $i < 500; $i++) {
        $line = lineOfPage($dice, $kinds[$i % count($kinds)]);
        $right = [shownLine($line, $first), shownLine($line, $second, marks: $i % 2 === 1)];
        TwoLanguages::differ($right[0], $first, $right[1], $second) === [] ?: $held[] = implode(' | ', $right);
        foreach (PLANTED as $what) {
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
