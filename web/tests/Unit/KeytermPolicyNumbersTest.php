<?php

declare(strict_types=1);

use App\Enums\CompletionMode;
use App\Stt\Data\ProviderCapabilities;
use App\Stt\KeytermPolicy;

/*
 * A word hint pulls the engine toward hearing exactly that word, so a number among the hints could decide which price,
 * share or date was "heard". No digit of any script, percent sign or currency sign goes to an engine: the word that has
 * one is taken out, and the rest goes when there is a name in it. All numbers are invented.
 */

/** $latin written with Arabic-Indic digits (٠-٩), or with the Extended ones Urdu and Persian use (۰-۹). */
function hintDigits(string $latin, int $zero): string
{
    return (string) preg_replace_callback('/[0-9]/', fn (array $m): string => mb_chr($zero + (int) $m[0]), $latin);
}

dataset('digit scripts', [
    'Latin digits' => [0x30],
    'Arabic-Indic digits' => [0x0660],
    'Extended Arabic-Indic digits' => [0x06F0],
]);

it('sends nothing of a hint that is only a number', function (string $term, int $zero) {
    expect(KeytermPolicy::forEngines(['Farah Khan', hintDigits($term, $zero)]))->toBe(['Farah Khan']);
})->with([
    'a number' => ['5000'],
    'thousands' => ['4,000'],
    'thousands with the Arabic sign' => ['4٬000'],
    'a decimal' => ['4.75'],
    'a percent' => ['15%'],
    'a percent with the Arabic sign' => ['15٪'],
    'a date' => ['4/1/2027'],
    'a date with hyphens' => ['2027-01-04'],
    'a date with its month' => ['15-Jan-2027'],
    'a time' => ['10:30'],
    'a time glued to am' => ['10am'],
    'a time with dots' => ['10 a.m.'],
    'a phone number' => ['+971500000000'],
    'a phone number in groups' => ['+971 50 000 0000'],
    'a currency code before' => ['AED5000'],
    'a currency code after' => ['5000AED'],
    'a currency code apart' => ['SAR 4,000'],
    'a currency with a dot' => ['Rs.5000'],
    'a currency sign' => ['$5000'],
    'dirham in Arabic' => ['5000درهم'],
    'dirham in Arabic, apart' => ['5000 درهم'],
    'riyal in Arabic' => ['5000ريال'],
    'riyal in Urdu' => ['5000ریال'],
    'rupees in Urdu' => ['5000روپے'],
    'rupees in Urdu, apart' => ['5000 روپے'],
    'the short dirham' => ['د.إ5000'],
    'a size' => ['5k'],
    'a size and a currency' => ['AED5m'],
    'a size in words' => ['3bn'],
    'a size in Urdu' => ['5ہزار'],
    'a size in Arabic' => ['5آلاف'],
    'a unit' => ['50kg'],
    'an ordinal' => ['3rd'],
    'an ordinal in Urdu' => ['5واں'],
    'a word and a year' => ['Q3 2027'],
    'a number and a unit joined by a sign' => ['5000/month'],
    'a percent glued to a word' => ['VAT15%'],
    'a word glued to a percent' => ['15%off'],
    'a percent glued to an Arabic word' => ['خصم15٪'],
    'a percent glued to an Urdu word' => ['رعایت15٪'],
    'a percent in letters' => ['15percent'],
    'a percent in letters, apart' => ['15 pct'],
    'a percent in Urdu letters' => ['15فیصد'],
    'a percent in Arabic letters' => ['15 بالمئة'],
    'a currency sign with its country' => ['A$500'],
    'a currency sign glued to a word' => ['Fee$500'],
    'a currency sign apart' => ['€ 500'],
    'the Arabic "the"' => ['ال5000'],
    'the Arabic "the" and a currency' => ['ال5000 درهم'],
    'the Arabic "with the"' => ['بال5000'],
    'the Arabic "for the"' => ['لل5000'],
    'a day with the Arabic "the"' => ['يوم الـ15'],
    'months' => ['6months'],
    'years, apart' => ['5 years'],
    'months in Urdu' => ['3ماہ'],
    'months in Arabic' => ['3أشهر'],
    'years in Arabic, apart' => ['5 سنوات'],
    'a date in Urdu' => ['15 تاریخ'],
    'the Egyptian pound' => ['EGP50'],
    'the Swiss franc' => ['CHF5000'],
    'fils' => ['5000fils'],
    'dirham in Arabic with its ending' => ['5000درهما'],
    'a quarter' => ['Q3'],
    'a money year' => ['FY2027'],
    'a year and its quarter' => ['2027Q1'],
    'twice' => ['2x'],
    'an ordinal glued to its month' => ['15thJan'],
    'a million' => ['5 million'],
    'a number word beside digits' => ['5 ہزار'],
    'an account number' => ['AE070331234567890123456'],
    'an order number' => ['Order2041'],
    'a name whose one word has a digit' => ['10Pearls'],
    'a short name with a digit' => ['G42'],
    'one letter and a number' => ['F-16'],
    'an Urdu name with a digit' => ['کےٹو2بیس'],
])->with('digit scripts');

it('sends the name without the number beside it', function (string $term, string $name, int $zero) {
    expect(KeytermPolicy::forEngines([hintDigits($term, $zero)]))->toBe([$name]);
})->with([
    'a contact with a phone number' => ['Omar 0500000000', 'Omar'],
    'a second contact' => ['Bilal Office 2', 'Bilal Office'],
    'a number in brackets' => ['Khalid (2)', 'Khalid'],
    'a place' => ['Studio 54', 'Studio'],
    'a channel' => ['Channel 4', 'Channel'],
    'a tower' => ['Tower 12', 'Tower'],
    'an Urdu word' => ['فلیٹ 12', 'فلیٹ'],
    'an Arabic word' => ['مبلغ ال5000', 'مبلغ'],
    'a network' => ['Zong 4G', 'Zong'],
    'a product' => ['5G Router', 'Router'],
    'a car' => ['BMW 3 Series', 'BMW Series'],
    'a company' => ['21st Century Fox', 'Century Fox'],
    'a gym' => ['24/7 Fitness', 'Fitness'],
    'an invoice' => ['INV-2041', 'INV'],
    'a colon' => ['Price:5000', 'Price'],
    'a number inside a hyphened name' => ['Al-Noor-5 Trading', 'Al-Noor Trading'],
    'the signs of the name stay' => ['Khan & Sons 5', 'Khan & Sons'],
])->with('digit scripts');

it('lets no digit out, whatever its script or form', function (string $term) {
    foreach (KeytermPolicy::forEngines([$term, "Omar {$term}", "{$term} Omar", "Omar-{$term}"]) as $sent) {
        expect($sent)->toBe('Omar');
    }
})->with([
    'Hindi' => ['५०००'], 'Bengali' => ['৫০০০'], 'Thai' => ['๕๐๐๐'], 'full width' => ['５０００'], 'a half' => ['½'], 'squared' => ['m²'],
    'a Roman number as one sign' => ['Ⅷ'], 'in a circle' => ['①'], 'a hidden joiner inside' => ["50\u{200C}00"], 'a hidden space inside' => ["50\u{200B}00"],
    'a thin space inside' => ["5\u{202F}000"], 'the per mille sign beside digits' => ['5‰'], 'a full width percent' => ['％'],
]);

it('sends two hints that become the same only once', function () {
    expect(KeytermPolicy::forEngines(['Tower 12', 'tower', 'Tower 5', 'Tower B']))->toBe(['Tower', 'Tower B']);
});

it('keeps names and terms written with letters, in every script', function (string $term) {
    expect(KeytermPolicy::forEngines([$term]))->toBe([$term]);
})->with([
    'English' => ['Farah Khan'],
    'Urdu' => ['فرح خان'],
    'Arabic' => ['شركة النور'],
    'a hyphen' => ['Al-Noor Trading'],
    'an apostrophe' => ["O'Brien"],
    'a dot and an ampersand' => ['Khan & Sons Ltd.'],
    'a slash' => ['AC/DC'],
    'a currency code without an amount' => ['SAR'],
    'a currency word without an amount' => ['درهم'],
    'a month that is a name' => ['May'],
    'a number word that is a name' => ['One'],
    'a language' => ['C++'],
    // Number words without digits are not taken out yet.
    'a number in words' => ['five thousand'],
]);

it('leaves the same hints out of what a provider gets, before its limits are counted', function () {
    $caps = new ProviderCapabilities(CompletionMode::AsyncWebhook, 'cloud', true, false, [], 2, 50, 6, 2, 50);
    $terms = ['SAR 4,000', 'Tower 12', '۱۵٪', 'Tower 5', 'Farah Khan'];

    expect(KeytermPolicy::forProvider($terms, $caps, true))->toBe(['Tower', 'Farah Khan'])
        ->and(KeytermPolicy::forProvider($terms, $caps, false))->toBe(['Tower', 'Farah Khan']);
});

it('still stores every word people wrote', function () {
    $terms = ['10Pearls', 'Tower 12', 'SAR 4,000', 'Farah Khan'];

    expect(KeytermPolicy::sanitize($terms))->toBe($terms);
});
