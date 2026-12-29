<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\KeyFacts\KeyFacts;

require_once __DIR__.'/Support/gate_world.php';

/*
| A fact of a call is saved only as far as two engines heard it. The second engine is asked about a line that the first one was not
| sure of, and what it heard stands beside the line when it is something else. A day, a month, an hour, a promise or a condition that
| only one of the two heard is not kept as known: the line stays in the transcript with both readings.
*/

/**
 * @param  string|null  $second  what the second engine heard; null: the same, or nobody asked it
 * @param  list<string>  $names  what the source calls the thing or the person
 */
function heardTwice(string $lang, string $line, ?string $second, string $kind, array $names = [], ?string $quote = null): string
{
    $said = $second === null ? "them: {$line}" : ["them: {$line}", 'second' => $second];

    return gateOutcome(Gates::run('call', Lines::ofCall(gateSegments([$said], $lang)), [new Claim('L1', $quote ?? $line, $kind, 'offered', topic: 'T1', topicWords: $names)]));
}

it('keeps nothing that only one engine heard', function (string $lang, string $kind, string $line, string $second) {
    expect(heardTwice($lang, $line, null, $kind))->toStartWith('offered')
        ->and(heardTwice($lang, $line, $second, $kind))->toBe('unclear');
})->with([
    'en: the month' => ['en', 'date', 'Delivery is on 21 August.', 'Delivery is on the 21st.'],
    'ar: the month' => ['ar', 'date', 'التسليم يوم 21 أغسطس.', 'التسليم يوم 21.'],
    'ur: the month' => ['ur', 'date', 'ڈیلیوری 21 اگست کو ہے۔', 'ڈیلیوری 21 تاریخ کو ہے۔'],
    'en: the month, heard only by the second one' => ['en', 'date', 'Delivery is on the 21st.', 'Delivery is on 21 August.'],
    'ar: the month, heard only by the second one' => ['ar', 'date', 'التسليم يوم 21.', 'التسليم يوم 21 أغسطس.'],
    'ur: the month, heard only by the second one' => ['ur', 'date', 'ڈیلیوری 21 تاریخ کو ہے۔', 'ڈیلیوری 21 اگست کو ہے۔'],
    'en: another month' => ['en', 'date', 'Delivery is on 21 August.', 'Delivery is on 21 October.'],
    'en: the hour of a day' => ['en', 'date', 'Delivery is on 21 August at 3 pm.', 'Delivery is on 21 August at 5 pm.'],
    'ar: the hour of a day' => ['ar', 'date', 'التسليم يوم 21 أغسطس الساعة 3 العصر.', 'التسليم يوم 21 أغسطس الساعة 5 العصر.'],
    'ur: the hour of a day' => ['ur', 'date', 'ڈیلیوری 21 اگست کو شام 5 بجے ہے۔', 'ڈیلیوری 21 اگست کو شام 7 بجے ہے۔'],
    'en: the day of a promise' => ['en', 'promise', 'We will deliver it by 21 August.', 'We will deliver it by 25 August.'],
    'ar: the day of a promise' => ['ar', 'promise', 'نسلمك الموقع يوم 21 أغسطس.', 'نسلمك الموقع يوم 25 أغسطس.'],
    'ur: the day of a promise' => ['ur', 'promise', 'ہم 21 اگست تک بھیج دیں گے۔', 'ہم 25 اگست تک بھیج دیں گے۔'],
    'en: the month of a promise' => ['en', 'promise', 'We will deliver it by 21 August.', 'We will deliver it by the 21st.'],
    'ar: the month of a promise' => ['ar', 'promise', 'نسلمك الموقع يوم 21 أغسطس.', 'نسلمك الموقع يوم 21.'],
    'ur: the month of a promise' => ['ur', 'promise', 'ہم 21 اگست تک بھیج دیں گے۔', 'ہم 21 تاریخ تک بھیج دیں گے۔'],
    'en: a promise with a day that the second one did not hear' => ['en', 'promise', 'We will deliver it on Sunday.', 'We will deliver it on some day.'],
    'en: a promise that was none' => ['en', 'promise', 'We will deliver it on Sunday.', 'We will not deliver it on Sunday.'],
    'ar: a promise that was none' => ['ar', 'promise', 'بنسلمك الموقع يوم الأحد.', 'ما بنسلمك الموقع يوم الأحد.'],
    'ur: a promise that was none' => ['ur', 'promise', 'ہم اتوار کو بھیج دیں گے۔', 'ہم اتوار کو نہیں بھیجیں گے۔'],
    'en: the sum of a condition' => ['en', 'condition', 'If you pay 5,000 riyals first, we start.', 'If you pay 9,000 riyals first, we start.'],
    'ar: the sum of a condition' => ['ar', 'condition', 'إذا دفعت 5000 ريال نبدأ.', 'إذا دفعت 9000 ريال نبدأ.'],
    'ur: the sum of a condition' => ['ur', 'condition', 'اگر آپ 5000 ریال دیں تو ہم شروع کریں گے۔', 'اگر آپ 9000 ریال دیں تو ہم شروع کریں گے۔'],
    'en: the day of a condition' => ['en', 'condition', 'If you sign by 21 August, we start.', 'If you sign by the 21st, we start.'],
    'ar: the day of a condition' => ['ar', 'condition', 'إذا وقعت قبل 21 أغسطس نبدأ.', 'إذا وقعت قبل 25 أغسطس نبدأ.'],
    'ur: the day of a condition' => ['ur', 'condition', 'اگر آپ 21 اگست تک دستخط کریں تو ہم شروع کریں گے۔', 'اگر آپ 25 اگست تک دستخط کریں تو ہم شروع کریں گے۔'],
    'en: a price that is one for each month' => ['en', 'price', 'The hosting is 300 riyals a month.', 'The hosting is 300 riyals.'],
    'ar: a price that is one for each month' => ['ar', 'price', 'الاستضافة 300 ريال بالشهر.', 'الاستضافة 300 ريال.'],
    'ur: a price that is one for each month' => ['ur', 'price', 'ہوسٹنگ 300 ریال ماہانہ ہے۔', 'ہوسٹنگ 300 ریال ہے۔'],
    'en: a price that is none' => ['en', 'price', 'We can do it for 5,000 riyals.', "We can't do it for 5,000 riyals."],
    'ar: a price that is none' => ['ar', 'price', 'نقدر نسويه بـ 5000 ريال.', 'ما نقدر نسويه بـ 5000 ريال.'],
    'ur: a price that is none' => ['ur', 'price', 'ہم 5000 ریال میں کر سکتے ہیں۔', 'ہم 5000 ریال میں نہیں کر سکتے۔'],
    'en: a condition that only the second one heard a sum in' => ['en', 'condition', 'If you pay first, we start.', 'If you pay 9,000 riyals first, we start.'],
]);

it('keeps a person and a place as the first engine heard them', function (string $lang, string $kind, array $names, string $line, string $second) {
    // An engine writes a right name in another way so often that a doubt for each of them would hide the real ones.
    expect(heardTwice($lang, $line, null, $kind, $names))->toBe('offered words')
        ->and(heardTwice($lang, $line, $second, $kind, $names))->toBe('offered words');
})->with([
    'en: a person' => ['en', 'person', ['my brother', 'Khalid'], 'My brother Khalid decides.', 'My brother Khaled decides.'],
    'ar: a person' => ['ar', 'person', ['أخوي', 'خالد'], 'أخوي خالد يقرر.', 'أخوي وليد يقرر.'],
    'ur: a person' => ['ur', 'person', ['بھائی', 'خالد'], 'میرا بھائی خالد فیصلہ کرے گا۔', 'میرا بھائی ولید فیصلہ کرے گا۔'],
    'en: a place' => ['en', 'place', ['Jeddah'], 'The shop is in Jeddah.', 'The shop is in Jidda.'],
    'ar: a place' => ['ar', 'place', ['جدة'], 'المحل في جدة.', 'المحل في الجبيل.'],
    'ur: a place' => ['ur', 'place', ['جدہ'], 'دکان جدہ میں ہے۔', 'دکان جبیل میں ہے۔'],
    'en: a person, and another day in the sentence' => ['en', 'person', ['Khalid'], 'Khalid decides it on 21 August.', 'Khalid decides it on 25 August.'],
    'en: a place, and another number in the sentence' => ['en', 'place', ['Jeddah'], 'The 5 shops are in Jeddah.', 'The 9 shops are in Jeddah.'],
]);

it('asks the second engine at the place of the fact, not anywhere in the line', function (string $lang, string $kind, string $line, string $second, string $quote) {
    expect(heardTwice($lang, $line, null, $kind, quote: $quote))->toStartWith('offered')
        ->and(heardTwice($lang, $line, $second, $kind, quote: $quote))->toBe('unclear');
})->with([
    'en: the same price for another thing' => ['en', 'price', 'The website is 50,000 riyals and the app is 50,000 riyals.', 'The website is 15,000 riyals and the app is 50,000 riyals.', 'The website is 50,000 riyals'],
    'ar: the same price for another thing' => ['ar', 'price', 'الموقع بـ 50000 ريال والتطبيق بـ 50000 ريال.', 'الموقع بـ 15000 ريال والتطبيق بـ 50000 ريال.', 'الموقع بـ 50000 ريال'],
    'ur: the same price for another thing' => ['ur', 'price', 'ویب سائٹ 50000 ریال کی ہے اور ایپ 50000 ریال کی ہے۔', 'ویب سائٹ 15000 ریال کی ہے اور ایپ 50000 ریال کی ہے۔', 'ویب سائٹ 50000 ریال کی ہے'],
    'en: two prices that change places' => ['en', 'price', 'The website is 5,000 riyals and the app is 3,000 riyals.', 'The website is 3,000 riyals and the app is 5,000 riyals.', 'The website is 5,000 riyals'],
    'ar: two prices that change places' => ['ar', 'price', 'الموقع بـ 5000 ريال والتطبيق بـ 3000 ريال.', 'الموقع بـ 3000 ريال والتطبيق بـ 5000 ريال.', 'الموقع بـ 5000 ريال'],
    'ur: two prices that change places' => ['ur', 'price', 'ویب سائٹ 5000 ریال کی ہے اور ایپ 3000 ریال کی ہے۔', 'ویب سائٹ 3000 ریال کی ہے اور ایپ 5000 ریال کی ہے۔', 'ویب سائٹ 5000 ریال کی ہے'],
    'en: a second price' => ['en', 'price', 'The website is 5,000 riyals.', 'The website is 5,000 or 6,000 riyals.', 'The website is 5,000 riyals'],
    'en: a range' => ['en', 'price', 'The website is 5,000 riyals.', 'The website is 5,000 to 6,000 riyals.', 'The website is 5,000 riyals'],
    'en: the same day for another thing' => ['en', 'date', 'Design is ready on 21 August and delivery is on 21 August.', 'Design is ready on 25 August and delivery is on 21 August.', 'Design is ready on 21 August'],
    'en: the month of the other one' => ['en', 'date', 'Delivery is on 21 August, and the meeting is on 21 August.', 'Delivery is on the 21st, and the meeting is on 21 August.', 'Delivery is on 21 August'],
    'ar: the month of the other one' => ['ar', 'date', 'التسليم يوم 21 أغسطس، والاجتماع يوم 21 أغسطس.', 'التسليم يوم 21، والاجتماع يوم 21 أغسطس.', 'التسليم يوم 21 أغسطس'],
    'ur: the month of the other one' => ['ur', 'date', 'ڈیلیوری 21 اگست کو ہے، اور میٹنگ 21 اگست کو ہے۔', 'ڈیلیوری 21 تاریخ کو ہے، اور میٹنگ 21 اگست کو ہے۔', 'ڈیلیوری 21 اگست کو ہے'],
    'en: the month of the other one, both have one' => ['en', 'date', 'Delivery is on 21 August, and the meeting is on the 21st.', 'Delivery is on the 21st, and the meeting is on 21 August.', 'Delivery is on 21 August'],
    'en: a second day' => ['en', 'date', 'Delivery is on 21 August.', 'Delivery is on 21 August or 25 August.', 'Delivery is on 21 August'],
    'en: the hour of the other one' => ['en', 'date', 'Delivery is on 21 August at 3 pm and the meeting is at 5 pm.', 'Delivery is on 21 August at 5 pm and the meeting is at 3 pm.', 'Delivery is on 21 August at 3 pm'],
    'en: the number of the other one' => ['en', 'quantity', 'We need 50 photos and 50 videos.', 'We need 15 photos and 50 videos.', 'We need 50 photos'],
    'en: the month of the other one, in a promise' => ['en', 'promise', 'We will deliver it by 21 August. The meeting is on 21 August.', 'We will deliver it by the 21st. The meeting is on 21 August.', 'We will deliver it by 21 August'],
]);

it('holds every equal value of a longer quote against the second engine', function (string $lang, string $kind, string $line, string $second, string $same) {
    foreach ([[], ['app', 'التطبيق', 'ایپ']] as $names) {
        expect(heardTwice($lang, $line, null, $kind, $names))->toStartWith('offered')
            ->and(heardTwice($lang, $line, $second, $kind, $names))->toBe('unclear')
            ->and(heardTwice($lang, $line, $same, $kind, $names))->toBe(heardTwice($lang, $line, null, $kind, $names));
    }
})->with([
    'en: the sum of the second thing' => ['en', 'price', 'The website is 50,000 riyals and the app is 50,000 riyals.', 'The website is 50,000 riyals and the app is 15,000 riyals.', 'Website 50,000 riyals and app 50,000 riyals.'],
    'ar: the sum of the second thing' => ['ar', 'price', 'الموقع بـ 50000 ريال والتطبيق بـ 50000 ريال.', 'الموقع بـ 50000 ريال والتطبيق بـ 15000 ريال.', 'موقع 50000 ريال وتطبيق 50000 ريال.'],
    'ur: the sum of the second thing' => ['ur', 'price', 'ویب سائٹ 50000 ریال کی ہے اور ایپ 50000 ریال کی ہے۔', 'ویب سائٹ 50000 ریال کی ہے اور ایپ 15000 ریال کی ہے۔', 'ویب سائٹ 50000 ریال اور ایپ 50000 ریال۔'],
    'en: the second day' => ['en', 'date', 'Design is ready on 21 August and the app is ready on 21 August.', 'Design is ready on 21 August and the app is ready on 25 August.', 'Design ready on August 21 and app ready on August 21.'],
]);

it('lines up no days of a text that is too long to compare', function () {
    [$first, $second] = [trim(str_repeat('on 21 August, ', 600)), trim(str_repeat('on the 21st, ', 600))];

    // Every fact of it is a doubt already, each one once.
    expect(count(KeyFacts::notHeardTwice($first, $second, 'en')))->toBe(600)
        ->and(KeyFacts::notHeardTwice($first, $second, 'en') == KeyFacts::compare($first, $second, 'en'))->toBeTrue()
        ->and(count(KeyFacts::notHeardTwice('on 21 August', $second, 'en')))->toBe(1)
        ->and(count(KeyFacts::notHeardTwice('on 21 August', 'on the 21st', 'en')))->toBe(1);
});

it('keeps what both engines heard, however they wrote the rest', function (string $lang, string $kind, string $line, string $second, string $expected, array $names = [], ?string $quote = null) {
    expect(heardTwice($lang, $line, $second, $kind, $names, $quote))->toBe($expected);
})->with([
    'en: a month' => ['en', 'date', 'Delivery is on 21 August.', 'The delivery is on August 21st.', 'offered date 21-8'],
    'ar: a month' => ['ar', 'date', 'التسليم يوم 21 أغسطس.', 'تسليم يوم واحد وعشرين أغسطس.', 'offered date 21-8'],
    'ur: a month' => ['ur', 'date', 'ڈیلیوری 21 اگست کو ہے۔', 'ڈلیوری اکیس اگست کو ہے۔', 'offered date 21-8'],
    'en: a day without its month' => ['en', 'date', 'Delivery is on the 21st.', 'The delivery is on the 21st.', 'offered date 21'],
    'en: the hour of a day' => ['en', 'date', 'Delivery is on 21 August at 3 pm.', 'The delivery is on 21 August at three pm.', 'offered date 21-8'],
    'en: a promise' => ['en', 'promise', 'We will deliver it by 21 August.', 'We will delivery it by August 21.', 'offered date 21-8'],
    'ar: a promise' => ['ar', 'promise', 'نسلمك الموقع يوم 21 أغسطس.', 'بنسلمك موقع يوم 21 أغسطس.', 'offered date 21-8'],
    'ur: a promise' => ['ur', 'promise', 'ہم 21 اگست تک بھیج دیں گے۔', 'ہم اکیس اگست تک بھیج دیں گے۔', 'offered date 21-8'],
    'en: a condition' => ['en', 'condition', 'If you pay 5,000 riyals first, we start.', 'If you paid five thousand riyals first we start.', 'offered words'],
    'ar: a condition' => ['ar', 'condition', 'إذا دفعت 5000 ريال نبدأ.', 'اذا تدفع خمسة آلاف ريال نبدأ.', 'offered words'],
    'ur: a condition' => ['ur', 'condition', 'اگر آپ 5000 ریال دیں تو ہم شروع کریں گے۔', 'اگر آپ پانچ ہزار ریال دیں تو ہم شروع کرینگے۔', 'offered words'],
    'en: a person' => ['en', 'person', 'My brother Khalid decides.', 'My brother Khalid is deciding.', 'offered words', ['Khalid']],
    'en: a price, and another number in the sentence' => ['en', 'price', 'The website is 5,000 riyals and the app is 3,000 riyals.', 'The website is 5,000 riyals and the app is 2,000 riyals.', 'offered amount 5000 riyal', [], '5,000 riyals'],
    'en: the second of two prices, the first is another one there' => ['en', 'price', 'The website is 5,000 riyals and the app is 3,000 riyals.', 'The website is 9,000 riyals and the app is 3,000 riyals.', 'offered amount 3000 riyal', [], 'the app is 3,000 riyals'],
    'en: a day said again without its month, by both' => ['en', 'date', 'Delivery is on 21 August, yes, on the 21st.', 'The delivery is on 21 August, yes, on the 21st.', 'offered date 21-8', [], 'Delivery is on 21 August'],
    'en: a promise, and another number in another sentence' => ['en', 'promise', 'We will deliver it by 21 August. The app is 3,000 riyals.', 'We will deliver it by 21 August. The app is 2,000 riyals.', 'offered date 21-8', [], 'We will deliver it by 21 August.'],
]);
