<?php

declare(strict_types=1);

use App\Support\NumberWords;

/*
 * Which corrections may become a rule for every later recording (App\Support\NumberWords): names and spellings, never a
 * number, an amount, a percent, a date or a time, in digits or in English, Arabic or Urdu words.
 */

it('sees that a correction changes a number, a date or a time', function (string $from, string $to) {
    expect(NumberWords::changedBy($from, $to))->toBeTrue();
})->with([
    ['4,000', '5,000'], ['3', '4'], ['چار', 'پانچ'], ['چار ہزار', 'پانچ ہزار'], ['four', 'five'], ['May', 'March'], ['Friday', 'Monday'],
    ['ڈیڑھ', 'ڈھائی'], ['نصف', 'ربع'], ['أربعة', 'خمسة'], ['الأربعاء', 'الخميس'], ['وعشرين', 'وثلاثين'], ['بخمسة', 'بستة'], ['am', 'pm'],
    ['Sat', 'Sun'], ['K', 'M'], ['5pm', '6pm'], ['5pm', '5am'], ['15%', '50%'], ['$', '€'], ['miles', 'km'], ['٤٠٠٠', '٥٠٠٠'], ['four', 'for'],
    ['for', 'four'], ['too', 'two'], ['دو', 'دوں'], ['May', 'Mai'], ['5 kg Acme', '5 g Acme'], ['Room four A', 'Room five A'], ['Q3', 'Q4'],
    ['H2O', 'H20'], ['ek', 'do'], ['do', 'das'], ['پانچواں', 'چھٹا'], ['دسویں', 'بیسویں'], ['first', 'third'], ['tomorrow', 'today'],
    ['بہتر', 'تہتر'], ['3:30', '4:30'], ['twenty five', 'twenty-six'], ['five', ''], ['½', '¼'], ['3.5 Acme', '35 Acme'], ['٥٠٪', '٦٠٪'],
    ['Dec', 'Jan'], ['پیر', 'منگل'], ['4,000 dirham', '4,000 dirhams'], ['monday', 'Monday'], ['1st', '2nd'], ['ہزار', 'لاکھ'], ['آج', 'کل'],
    ['3 a.m.', '3 p.m.'], ['a.m.', 'p.m.'],
]);

it('lets a corrected name or spelling through, also when a number stands in it', function (string $from, string $to) {
    expect(NumberWords::changedBy($from, $to))->toBeFalse();
})->with([
    ['la ravel', 'Laravel'], ['Akmi', 'Acme'], ['invois', 'invoice'], ['view', 'Vue'], ['covid 19', 'COVID-19'], ['10 perls', '10Pearls'],
    ['Miles', 'Myles'], ['US', 'USA'], ['sun', 'son'], ['بہتر', 'بہترین'], ['احمد', 'أحمد'], ['شركه اكمي', 'شركة أكمي'], ['علی خان', 'عالی خان'],
    ['um', ''], ['a', 'b'], ['acme limited', 'Acme Ltd'], ['kubes', 'Kubernetes'], ['try', 'tray'], ['do', 'due'], ['في دبي', 'في دبيّ'],
    ['لندن', 'لندن سٹی'], ['محمد وسیم', 'محمد وسیمہ'], ['فاطمہ', 'فاطمة'], ['李', '王'], ['Jan', 'Yan'], ['ثاني', 'الثاني بنك'], ['بدو', 'بدوي'],
    ['Khalid', 'Khaled'], ['one two three four five six', 'one two three four five six x'], ['-', '—'],
]);

it('knows a bare number, date or time from a name that holds one', function () {
    expect(array_filter(['5,000', '4pm', 'May', 'جمعہ', 'أربعة', 'Q3', 'PO-4471', 'Acme'], NumberWords::only(...)))->toBe(['5,000', '4pm', 'May', 'جمعہ', 'أربعة']);
});
