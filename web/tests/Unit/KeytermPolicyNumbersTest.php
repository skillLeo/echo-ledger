<?php

declare(strict_types=1);

use App\Enums\CompletionMode;
use App\Stt\Data\ProviderCapabilities;
use App\Stt\KeytermPolicy;

/*
 * A word hint pulls the engine toward hearing exactly that word, so a number among the hints could decide which price,
 * share or date was "heard". No hint with a word that is a number, in any script, goes to an engine; a name with a digit
 * inside still does. All numbers are invented.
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

it('leaves out a hint in which a word is a number', function (string $term, int $zero) {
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
    'a name and a number' => ['Tower 12'],
    'an Urdu word and a number' => ['فلیٹ 12'],
    'a word and a number joined by a sign' => ['Price:5000'],
    'a number and a word joined by a sign' => ['5000/month'],
    'a number in brackets' => ['Phase (2)'],
])->with('digit scripts');

it('keeps a name with a digit inside', function (string $term, int $zero) {
    $name = hintDigits($term, $zero);

    expect(KeytermPolicy::forEngines([$name]))->toBe([$name]);
})->with([
    '10Pearls' => ['10Pearls'],
    'i2c Inc' => ['i2c Inc'],
    'Zong 4G' => ['Zong 4G'],
    'a 5G router' => ['5G Router'],
    'B2B' => ['B2B'],
    'O2' => ['O2'],
    'a model' => ['Model X200'],
    'a hyphen and a digit' => ['F-16'],
    'an Urdu name' => ['کےٹو2بیس'],
])->with('digit scripts');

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
    // Number words wait for the shared number reader, so they are still sent.
    'a number in words' => ['five thousand'],
]);

it('leaves the same hints out of what a provider gets, before its limits are counted', function () {
    $caps = new ProviderCapabilities(CompletionMode::AsyncWebhook, 'cloud', true, false, [], 2, 50, 6, 2, 50);
    $terms = ['SAR 4,000', '10Pearls', '۱۵٪', 'Farah Khan'];

    expect(KeytermPolicy::forProvider($terms, $caps, true))->toBe(['10Pearls', 'Farah Khan'])
        ->and(KeytermPolicy::forProvider($terms, $caps, false))->toBe(['10Pearls', 'Farah Khan']);
});

it('still stores every word people wrote', function () {
    $terms = ['10Pearls', 'Tower 12', 'SAR 4,000', 'Farah Khan'];

    expect(KeytermPolicy::sanitize($terms))->toBe($terms);
});
