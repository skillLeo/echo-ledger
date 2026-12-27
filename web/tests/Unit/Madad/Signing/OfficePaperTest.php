<?php

declare(strict_types=1);

use App\Services\Madad\Signing\OfficePaper;

/*
| Papers that need an official office: a house or land, a family, a will, a power of attorney, a cheque. Nobody is ever offered to
| sign one here, in no language. The right answers were written before the check was. In doubt it is stopped.
*/

/** @return array<string, array{0: string, 1: string, 2: string}> language, sentence, subject */
function officeSentences(): array
{
    $all = [
        'en' => [
            ['We sell you the house on the hill for 900,000.', 'property'],
            ['The apartment is yours when the last part is paid.', 'property'],
            ['You buy the plot of land behind the shop.', 'property'],
            ['The villa goes to your name in March.', 'property'],
            ['After the divorce the children stay with me.', 'family'],
            ['I pay child support of 2,000 each month.', 'family'],
            ['When I die, my brother gets the shop.', 'will'],
            ['This is my last will.', 'will'],
            ['You sign for me at the bank with a power of attorney.', 'attorney'],
            ['I give you a cheque for 5,000 until then.', 'cheque'],
        ],
        'ar' => [
            ['أبيعك البيت بمبلغ 900,000 ريال.', 'property'],
            ['تنتقل ملكية الشقة إليك بعد آخر دفعة.', 'property'],
            ['قطعة الأرض خلف المحل تصبح لك.', 'property'],
            ['نفرغ الفيلا باسمك في مارس.', 'property'],
            ['بعد الطلاق يبقى الأولاد عندي.', 'family'],
            ['أدفع نفقة الأولاد كل شهر.', 'family'],
            ['بعد وفاتي يكون المحل لأخي.', 'will'],
            ['هذه وصيتي.', 'will'],
            ['توقع عني في البنك بموجب وكالة شرعية.', 'attorney'],
            ['أعطيك شيكًا بمبلغ 5,000 حتى ذلك اليوم.', 'cheque'],
        ],
        'ur' => [
            ['مکان 90 لاکھ میں آپ کا ہوگا۔', 'property'],
            ['آخری قسط کے بعد فلیٹ آپ کے نام ہو جائے گا۔', 'property'],
            ['دکان کے پیچھے والا پلاٹ آپ خریدیں گے۔', 'property'],
            ['زمین کی رجسٹری مارچ میں ہوگی۔', 'property'],
            ['طلاق کے بعد بچے میرے پاس رہیں گے۔', 'family'],
            ['حق مہر 5 لاکھ ہوگا۔', 'family'],
            ['میرے مرنے کے بعد دکان بھائی کی ہوگی۔', 'will'],
            ['یہ میری وصیت ہے۔', 'will'],
            ['بینک کے لیے آپ کے پاس میرا مختار نامہ ہوگا۔', 'attorney'],
            ['تب تک 5 لاکھ کا چیک آپ کے پاس رہے گا۔', 'cheque'],
        ],
    ];
    $rows = [];
    foreach ($all as $lang => $sentences) {
        foreach ($sentences as $n => [$text, $subject]) {
            $rows["{$lang} {$n} {$subject}"] = [$lang, $text, $subject];
        }
    }

    return $rows;
}

it('knows 30 sentences', function () {
    expect(officeSentences())->toHaveCount(30)
        ->and(array_count_values(array_column(officeSentences(), 0)))->toBe(['en' => 10, 'ar' => 10, 'ur' => 10]);
    foreach (['en', 'ar', 'ur'] as $lang) {
        $subjects = array_unique(array_column(array_filter(officeSentences(), static fn (array $row): bool => $row[0] === $lang), 2));
        expect(array_values($subjects))->toBe(['property', 'family', 'will', 'attorney', 'cheque']);
    }
});

it('stops a paper that needs an official office', function (string $lang, string $text, string $subject) {
    expect(OfficePaper::subject([['text' => $text, 'lang' => $lang]]))->toBe($subject);
})->with(officeSentences());

it('finds it in whatever language the line says it is, and beside other lines', function (string $lang, string $text, string $subject) {
    foreach (['en', 'ar', 'ur'] as $said) {
        expect(OfficePaper::subject([['text' => 'The website is ready on 15 January.', 'lang' => 'en'], ['text' => $text, 'lang' => $said]]))->toBe($subject);
    }
})->with(officeSentences());

it('lets everyday work through', function (string $lang, string $text) {
    expect(OfficePaper::subject([['text' => $text, 'lang' => $lang]]))->toBeNull();
})->with([
    ['en', 'The website is ready on 15 January.'],
    ['en', 'We check the text on Monday.'],
    ['en', 'You will get the logo on Sunday.'],
    ['en', 'The landing page has five parts.'],
    ['ar', 'الموقع جاهز يوم 15 يناير.'],
    ['ar', 'نراجع النص يوم الاثنين.'],
    ['ar', 'وصلت الملفات أمس والسعر 5,000 ريال.'],
    ['ur', 'ویب سائٹ 15 جنوری کو تیار ہوگی۔'],
    ['ur', 'متن پیر کو چیک کریں گے۔'],
    ['ur', 'قیمت 5,000 ریال ہے۔'],
]);

it('is stopped by the mark alone, and by the words alone', function () {
    $website = [['text' => 'The website is ready on 15 January.', 'lang' => 'en']];
    expect(OfficePaper::subject($website))->toBeNull()
        ->and(OfficePaper::subject($website, isMarked: true))->toBe('marked')
        ->and(OfficePaper::subject([['text' => 'This is my last will.', 'lang' => 'en']], isMarked: false))->toBe('will');
});
