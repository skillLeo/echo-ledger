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
    'Fee and "in"' => ['Fee Brown', 'ar', 'Photos in the shop', 'الصور في المتجر'],
    'Adam and "not"' => ['Adam Stone', 'ar', 'Do not send the photos', 'عدم إرسال الصور'],
    'Leo and "for"' => ['Leo Stone', 'ur', 'Photos for the shop', 'دکان کے لیے تصاویر'],
    'Kay and "of"' => ['Kay Brown', 'ur', 'Photos for the shop', 'دکان کے لیے تصاویر'],
    'Key and "of"' => ['Key Brown', 'ur', 'Photos of the shop', 'دکان کی تصاویر'],
    'Ko and "to"' => ['Ko Tanaka', 'ur', 'Send the photos to the shop', 'تصاویر دکان کو بھیجنا'],
    'Main and "in"' => ['Main Khan', 'ur', 'Photos in the shop', 'دکان میں تصاویر'],
    'Zoe and "from"' => ['Zoe Brown', 'ur', 'Photos from the shop', 'دکان سے تصاویر'],
    'Huda and "this"' => ['Huda Nasser', 'ar', 'Send them to this shop', 'إرسالها إلى هذا المتجر'],
    'Kay and "of" behind the owner' => ['Kay Brown', 'ur', 'Photos for Omar', 'عمر کے لیے تصاویر'],
    'Main and "I"' => ['Main Khan', 'ur', 'I sent the photos', 'میں نے تصاویر بھیجیں'],
    'Ali in Arabic letters and "on"' => ['علي', 'ar', 'Photos on the website', 'الصور على الموقع'],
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
    'the shop for Ali in Arabic letters' => ['علي', 'ar', 'Send them to Ali', 'ضعها على المتجر'],
    'behind the shop for Khalaf in Arabic letters' => ['خلف', 'ar', 'Send them to Khalaf', 'ضعها خلف المتجر'],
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
    'Ali in Arabic letters' => ['علي', 'ar', 'Send them to Ali', 'إرسالها إلى علي'],
    'Ali in Arabic letters, in Urdu' => ['علي', 'ur', 'Send the photos to Ali', 'علی کو تصاویر بھیجنا'],
    'Khalaf in Arabic letters' => ['خلف', 'ar', 'Send the photos with Khalaf', 'إرسال الصور مع خلف'],
    'Noor in Arabic letters' => ['نور', 'ar', 'Send them to Noor', 'إرسالها إلى نور'],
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
    'Don or "without", which could also be a lost "not"' => ['Don Miller', 'ar', 'Send the photos to Don', 'إرسال الصور إلى دون'],
    'Elena or "to us"' => ['Elena Miller', 'ar', 'Send us the photos', 'إرسال الصور إلينا'],
    'Elena who pays' => ['Elena Miller', 'ar', 'The shop pays 500 dirhams', 'إلينا تدفع 500 درهم'],
    'Elena behind "from"' => ['Elena Miller', 'ar', 'Photos from the shop', 'الصور من إلينا'],
    'Elena behind her photos' => ['Elena Miller', 'ar', 'Photos of the shop', 'صور إلينا'],
    'Ana who pays' => ['Ana Miller', 'ar', 'Payment of 500 dirhams', 'أنا تدفع 500 درهم'],
    'Ana behind "from"' => ['Ana Miller', 'ar', 'Photos from the shop', 'الصور من أنا'],
    'Kay who pays' => ['Kay Brown', 'ur', 'Payment of 500 dirhams', 'کے 500 درہم دے گی'],
    'Kim or "lower"' => ['Kim Miller', 'ur', 'Kim lowers the price', 'قیمت کم کی جائے گی'],
    'Khalaf or "behind"' => ['Khalaf Nasser', 'ar', 'Send them to Khalaf', 'إرسالها إلى خلف المتجر'],
    'Huma or "both"' => ['Huma Nasser', 'ar', 'Send it to Huma', 'إرسالها لهما'],
    'Lee or "who"' => ['Lee Brown', 'ar', 'Send it to Lee', 'إرسالها للي يدفع'],
    'Bella or "without"' => ['Bella Stone', 'ar', 'Website without hosting', 'الموقع بلا استضافة'],
    'Fay or "in", which is how she is written in the Gulf' => ['Fay Nasser', 'ar', 'The shop sends the photos', 'ترسل في الصور'],
    'photos of Lama, or "when"' => ['Lama Nasser', 'ar', 'Photos of the shop', 'صور لما'],
    'Lama behind "from"' => ['Lama Nasser', 'ar', 'Photos from the shop', 'الصور من لما'],
    'Lama who sends' => ['Lama Nasser', 'ar', 'The shop sends the photos', 'ترسل لما الصور'],
    'Bill behind "from"' => ['Bill Stone', 'ar', 'Photos from the shop', 'الصور من بل'],
    'Kay in Arabic' => ['Kay Brown', 'ar', 'Photos from the shop', 'الصور من كي'],
    'Kia or "what"' => ['Kia Brown', 'ur', 'The shop sends the photos', 'کیا تصاویر بھیجے گی'],
    'Ko who sends' => ['Ko Tanaka', 'ur', 'The shop sends the photos', 'کو تصاویر بھیجے گا'],
    'Lola or "if not"' => ['Lola Stone', 'ar', 'Photos of the shop', 'صور لولا'],
    'Joe or "that was"' => ['Joe Brown', 'ur', 'Payment that Joe made', 'ادائیگی جو کی گئی'],
    'Mary or "made by me"' => ['Mary Khan', 'ur', 'Payment made by Mary', 'میری کی ہوئی ادائیگی'],
    'a small word in front of a verb that nobody thought of' => ['Duran Khan', 'ur', 'The shop sends the photos', 'دوران تصاویر بھیجے گا'],
    'Don or "below"' => ['Don Miller', 'ar', 'Send it to Don', 'إرسالها إلى دون المتجر'],
    'Hannah or "here"' => ['Hannah Miller', 'ar', 'Send them to the shop', 'إرسالها إلى هنا'],
    'a small word where only a name can stand' => ['Bill Stone', 'ar', 'Send them to the shop', 'إرسالها إلى بل'],
    'the same in Urdu' => ['Ray Stone', 'ur', 'Send the photos to the shop', 'رہے کو تصاویر بھیجنا'],
    'a small word beside the rest of the whole name' => ['Adam Miller', 'ar', 'Photos of the shop', 'صور عدم ميلر'],
    'Lee or "for me"' => ['Lee Brown', 'ar', 'Send the photos', 'إرسال الصور لي'],
]);

it('finds a person whose name is written like a small word, and sees when only one language has them', function (string $person, string $lang, string $en, string $named, string $nobody) {
    expect(namesTheSame($en, $lang, $named, $person))->toBeTrue()
        ->and(namesTheSame($en, $lang, $nobody, $person))->toBeFalse()
        ->and(namesTheSame('Send the photos to the shop', $lang, $named, $person))->toBeFalse();
})->with([
    'Mary, "my"' => ['Mary Khan', 'ur', 'Send the photos to Mary', 'میری کو تصاویر بھیجنا', 'دکان کو تصاویر بھیجنا'],
    'all of Lama' => ['Lama Nasser', 'ar', 'Photos of Lama Nasser', 'صور لما ناصر', 'صور المتجر'],
    'all of Mary' => ['Mary Khan', 'ur', 'Photos of Mary Khan', 'میری خان کی تصاویر', 'دکان کی تصاویر'],
    'Kim, "less"' => ['Kim Miller', 'ur', 'Send the photos to Kim', 'کم کو تصاویر بھیجنا', 'دکان کو تصاویر بھیجنا'],
    'all of Kim' => ['Kim Miller', 'ur', 'Photos of Kim Miller', 'کم ملر کی تصاویر', 'دکان کی تصاویر'],
    'Leah, "taken"' => ['Leah Miller', 'ur', 'Send the photos to Leah', 'لیا کو تصاویر بھیجنا', 'دکان کو تصاویر بھیجنا'],
    'Dia, "given"' => ['Dia Miller', 'ur', 'Send the photos to Dia', 'دیا کو تصاویر بھیجنا', 'دکان کو تصاویر بھیجنا'],
    'Elena, "to us"' => ['Elena Miller', 'ar', 'Send the photos to Elena', 'إرسال الصور إلى إلينا', 'إرسال الصور إلى المتجر'],
    'all of Elena' => ['Elena Miller', 'ar', 'Send the photos to Elena Miller', 'إرسال الصور إلى إلينا ميلر', 'إرسال الصور إلى المتجر'],
    'Alina, with another first letter than "to us"' => ['Alina Miller', 'ar', 'Send the photos to Alina', 'إرسال الصور إلى ألينا', 'إرسال الصور إلينا'],
    'Ana, "I"' => ['Ana Miller', 'ar', 'Send the photos to Ana', 'إرسال الصور إلى أنا', 'إرسال الصور إلى المتجر'],
    'Hannah, "here"' => ['Hannah Miller', 'ar', 'Send the photos with Hannah', 'إرسال الصور مع هنا', 'إرسال الصور مع المتجر'],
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
