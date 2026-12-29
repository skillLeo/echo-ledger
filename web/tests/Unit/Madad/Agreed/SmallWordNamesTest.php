<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Draft\TwoLanguages;

/** @return bool whether both languages name the same people, whichever comes first */
function namesTheSame(string $en, string $lang, string $other, string ...$people): bool
{
    $people = array_map(static fn (string $name): array => ['whole' => $name, 'first' => explode(' ', $name)[0]], $people);
    $there = TwoLanguages::differ($en, 'en', $other, $lang, $people) === [];
    expect(TwoLanguages::differ($other, $lang, $en, 'en', $people) === [])->toBe($there);

    return $there;
}

it('takes no small word for a person of the page who is not in the line', function (string $person, string $lang, string $en, string $other) {
    expect(namesTheSame($en, $lang, $other, $person, 'Omar Aziz'))->toBeTrue();
})->with([
    'Ella and "to"' => ['Ella Miller', 'ar', 'Send them to the shop', 'إرسالها إلى المتجر'],
    'Ella and "and to"' => ['Ella Miller', 'ar', 'Send them to the office and to the shop', 'إرسالها إلى المكتب وإلى المتجر'],
    'Willa and "on"' => ['Willa Stone', 'ar', 'Photos on the website', 'الصور على الموقع'],
    'Ali and "on"' => ['Ali Hassan', 'ar', 'Photos on the website', 'الصور على الموقع'],
    'Ala and "to"' => ['Ala Nasser', 'ar', 'Send them to the shop', 'إرسالها إلى المتجر'],
    'Mina and "from"' => ['Min Lee', 'ar', 'Photos from the shop', 'الصور من المتجر'],
    'Fay and "in"' => ['Fay Brown', 'ar', 'Photos in the shop', 'الصور في المتجر'],
    'Adam and "not"' => ['Adam Stone', 'ar', 'Do not send the photos', 'عدم إرسال الصور'],
    'Bella and "without"' => ['Bella Stone', 'ar', 'Unlimited changes', 'تعديلات بلا حدود'],
    'Kay and "of"' => ['Kay Brown', 'ur', 'Photos for the shop', 'دکان کے لیے تصاویر'],
    'Key and "of"' => ['Key Brown', 'ur', 'Photos of the shop', 'دکان کی تصاویر'],
    'Ko and "to"' => ['Ko Tanaka', 'ur', 'Send the photos to the shop', 'تصاویر دکان کو بھیجنا'],
    'Main and "in"' => ['Main Khan', 'ur', 'Photos in the shop', 'دکان میں تصاویر'],
    'Zoe and "from"' => ['Zoe Brown', 'ur', 'Photos from the shop', 'دکان سے تصاویر'],
    'Taha in Arabic letters and "the"' => ['طه', 'ar', 'Send them to the shop', 'إرسالها إلى المتجر'],
    'Zain in Arabic letters and "then"' => ['زين', 'ar', 'Photos, then the logo', 'الصور ثم الشعار'],
]);

it('sees another person, or nobody, where a small word only looks like the person of the page', function (string $person, string $lang, string $en, string $other) {
    expect(namesTheSame($en, $lang, $other, $person, 'Omar Aziz'))->toBeFalse();
})->with([
    'Noor for Ella' => ['Ella Miller', 'ar', 'Send them to Ella', 'إرسالها إلى نور'],
    'the shop for Ella' => ['Ella Miller', 'ar', 'Send them to Ella', 'إرسالها إلى المتجر'],
    'her family for all of Ella' => ['Ella Miller', 'ar', 'Send them to Ella Miller', 'إرسالها إلى ميلر'],
    'the shop for Willa' => ['Willa Stone', 'ar', 'Photos of Willa', 'الصور على الموقع'],
    'the website for Ali' => ['Ali Hassan', 'ar', 'Photos of Ali', 'الصور على الموقع'],
    'the shop for Fay' => ['Fay Brown', 'ar', 'Photos of Fay', 'الصور في المتجر'],
    'the shop for Kay' => ['Kay Brown', 'ur', 'Send the photos to Kay', 'دکان کے لیے تصاویر بھیجنا'],
    'the shop for Zoe' => ['Zoe Brown', 'ur', 'Photos of Zoe', 'دکان سے تصاویر'],
    'Taha for the shop' => ['طه', 'ar', 'Send them to the shop', 'إرسالها إلى طه'],
]);

it('finds the person who really is in the line, beside the small word', function (string $person, string $lang, string $en, string $other) {
    expect(namesTheSame($en, $lang, $other, $person, 'Omar Aziz'))->toBeTrue();
})->with([
    'Ella' => ['Ella Miller', 'ar', 'Send them to Ella', 'إرسالها إلى إيلا'],
    'all of Ella' => ['Ella Miller', 'ar', 'Send them to Ella Miller', 'إرسالها إلى إيلا ميلر'],
    'Ali' => ['Ali Hassan', 'ar', 'Send them to Ali', 'إرسالها إلى علي'],
    'Ali with a word in front' => ['Ali Hassan', 'ar', 'Send them to Ali', 'إرسالها لعلي'],
    'Ali in Urdu' => ['Ali Hassan', 'ur', 'Send the photos to Ali', 'علی کو تصاویر بھیجنا'],
    'Hassan' => ['Hassan Ali', 'ar', 'Send them to Hassan', 'إرسالها إلى حسن'],
    'Amal' => ['Amal Nasser', 'ar', 'Send them to Amal', 'إرسالها إلى أمل'],
    'Lama' => ['Lama Nasser', 'ar', 'Send them to Lama', 'إرسالها إلى لمى'],
    'Noor' => ['Noor Khan', 'ur', 'Send the photos to Noor', 'نور کو تصاویر بھیجنا'],
    'Joe, whose name is "who" in Urdu' => ['Joe Brown', 'ur', 'Send the photos to Joe', 'جو کو تصاویر بھیجنا'],
    'Lee, whose name is "for me" in Arabic' => ['Lee Brown', 'ar', 'Send them to Lee', 'إرسالها إلى لي'],
    'all of Bruce Lee' => ['Bruce Lee', 'ar', 'Photos of Bruce Lee', 'صور بروس لي'],
    'Taha in Arabic letters' => ['طه', 'ar', 'Send them to Taha', 'إرسالها إلى طه'],
    'in the same letters' => ['إلى', 'ar', 'Send the photos', 'إرسال الصور'],
]);

it('asks our user when nobody can tell the name from the word', function (string $person, string $lang, string $en, string $other) {
    expect(namesTheSame($en, $lang, $other, $person, 'Omar Aziz'))->toBeFalse();
})->with([
    'Hana or "here", not named in English' => ['Hana Nasser', 'ar', 'Send them to the shop', 'إرسالها إلى هنا'],
    'Hana or "here", named in English' => ['Hana Nasser', 'ar', 'Send them to Hana', 'إرسالها إلى هنا'],
    'Joe or "who"' => ['Joe Brown', 'ur', 'Send the photos', 'جو تصاویر بھیجے گا'],
    'Ali or "on", with the letter that stands for both' => ['Ali Hassan', 'ar', 'Photos on the website', 'الصور علی الموقع'],
    'Ali or "on" in Urdu' => ['Ali Hassan', 'ur', 'Payment on account', 'علی الحساب ادائیگی'],
    'Lee or "for me"' => ['Lee Brown', 'ar', 'Send the photos', 'إرسال الصور لي'],
]);

it('takes no small word for the name of somebody who is not on the page either', function (string $lang, string $en, string $other, bool $isSame) {
    expect(namesTheSame($en, $lang, $other))->toBe($isSame);
})->with([
    'another one than Ella' => ['ar', 'Send them to Ella', 'إرسالها إلى نور', false],
    'nobody for Ella' => ['ar', 'Send them to Ella', 'إرسالها إلى المتجر', false],
    'Ella' => ['ar', 'Send them to Ella', 'إرسالها إلى إيلا', true],
    'nobody for Karen' => ['ur', 'Send the photos to Karen', 'تصاویر تیار کریں', false],
    'Karen' => ['ur', 'Send the photos to Karen', 'کیرن کو تصاویر بھیجنا', true],
]);
