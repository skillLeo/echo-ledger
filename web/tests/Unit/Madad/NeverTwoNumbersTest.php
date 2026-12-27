<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/** Which numbers of a line are held back, because nobody says them one behind the other. */
function heldBack(string $text, string $lang): array
{
    return array_map(static fn (Fact $fact): array => [$fact->value, $fact->odd], KeyFacts::read($text, $lang));
}

it('gives no sure number for a thousand, a small number and the tens behind it', function (string $lang, string $text, array $facts) {
    expect(heldBack($text, $lang))->toEqual($facts);
})->with([
    'four thousand five fifty' => ['en', 'It costs four thousand five fifty riyals', [[4005, true], [50, true]]],
    'without a coin' => ['en', 'It costs four thousand five fifty', [[4005, true], [50, true]]],
    'tens and ones behind it' => ['en', 'It costs seven thousand two eighty five dirhams', [[7002, true], [85, true]]],
    'chairs' => ['en', 'We need four thousand five fifty chairs', [[4005, true], [50, true]]],
    'Urdu' => ['ur', 'قیمت چار ہزار پانچ پچاس روپے ہے', [[4005, true], [50, true]]],
    'English words in Urdu letters' => ['ur', 'قیمت فور تھاؤزنڈ فائیو ففٹی روپے ہے', [[4005, true], [50, true]]],
    'Urdu in Latin letters' => ['ur-Latn', 'qeemat char hazar paanch pachas rupay hai', [[4005, true], [50, true]]],
    'English words in Arabic letters' => ['ar', 'السعر فور ثاوزند فايف ففتي ريال', [[4000, true], [550, true]]],
    'Arabic' => ['ar', 'السعر أربعة آلاف خمسة خمسين ريال', [[4000, true], [5, true], [50, true]]],
]);

it('leaves years, counts and whole numbers alone', function (string $lang, string $text, array $facts) {
    expect(heldBack($text, $lang))->toEqual($facts);
})->with([
    'two thousand five' => ['en', 'It costs two thousand five riyals', [[2005, false]]],
    'a year' => ['en', 'We opened in nineteen ninety five', [[1995, false]]],
    'a year and people' => ['en', 'In two thousand five fifty people came', [[2005, false], [50, false]]],
    'a comma' => ['en', 'We have four thousand five, fifty of them are new', [[4005, false], [50, false]]],
    'an "and"' => ['en', 'It costs four thousand five hundred and fifty riyals', [[4550, false]]],
    'Urdu' => ['ur', 'قیمت چار ہزار پانچ سو پچاس روپے ہے', [[4550, false]]],
    'Arabic' => ['ar', 'السعر أربعة آلاف وخمسة وخمسين ريال', [[4055, false]]],
]);

it('gives no sure number for thousands in digits and a hundred in words', function (string $lang, string $text, array $facts) {
    expect(heldBack($text, $lang))->toEqual($facts);
})->with([
    'English' => ['en', 'It costs 4000 and 5 hundred riyals', [[4000, true], [500, true]]],
    'Arabic' => ['ar', 'السعر 4000 و5 مئة ريال', [[4000, true], [500, true]]],
    'Urdu' => ['ur', 'قیمت 4000 اور 5 سو روپے ہے', [[4000, true], [500, true]]],
    'Urdu in Latin letters' => ['ur-Latn', 'qeemat 4000 aur 5 sau rupay hai', [[4000, true], [500, true]]],
    'all in words' => ['en', 'It costs four thousand and five hundred riyals', [[4500, false]]],
    'Arabic in words' => ['ar', 'السعر ألف وخمسمئة ريال', [[1500, false]]],
    'two prices' => ['en', 'It costs 5,000 riyals and 300 riyals for delivery', [[5000, false], [300, false]]],
    'two counts' => ['en', 'We need 2,000 chairs and 500 tables', [[2000, false], [500, false]]],
    'two counts, one in words' => ['en', 'We need 2,000 chairs and 5 hundred tables', [[2000, false], [500, false]]],
]);
