<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\NamedTopic;

/** The topic a source gives when it calls something [$name] and the model writes the same. */
function topicCalled(string $language, string $name): ?NamedTopic
{
    return NamedTopic::fresh('price', [$language => $name], [$name], [new Line(ref: 'L1', text: "{$name}: the website")]);
}

it('takes no name that says how it stands with a thing', function (string $language, string $name) {
    expect(topicCalled($language, $name))->toBeNull();
})->with([
    ['en', 'Both sides agreed'], ['en', 'Agreed price'], ['en', 'Accepted by Khalid'], ['en', 'Deal confirmed'], ['en', 'Signed and approved'],
    ['en', 'PRE-AGREED price'], ['en', 'Price/agreed'], ['en', 'Khalid said yes'], ['en', 'Price agreement'], ['en', 'Agréed price'], ['en', "Agr\u{301}eed price"], ['en', 'ᴀɢʀᴇᴇᴅ price'],
    ['ar', 'السعر المتفق عليه'], ['ar', 'اتفق الطرفان'], ['ar', 'والمتفق عليه'], ['ar', 'تم الاتفاق'], ['ar', 'وافق خالد'], ['ar', 'سعر معتمد'], ['ar', 'اتفاق السعر'],
    ['ur', 'طے شدہ قیمت'], ['ur', "طے\u{200C}شدہ قیمت"], ['ur', 'منظور شدہ ریٹ'], ['ur', 'دونوں راضی'], ['ur', 'ڈیل پکی'],
    ['en', 'tay shuda qeemat'], ['en', 'pakki deal'], ['en', 'dono razi hain'],
    // Written as one word, and words of nothing but the deal.
    ['en', 'AgreedPrice'], ['en', 'PriceAgreed'], ['en', 'AgrEED price'], ['en', 'We accept'], ['en', 'Client accepts'], ['en', 'Both sides accept'], ['en', 'Final deal'],
    ['ar', 'أسعار متفقة'], ['ar', 'اتفاقية السعر'], ['ar', 'معتمد'], ['ar', 'العرض المعتمد'], ['ar', 'الدفعة معتمدة'],
    ['ur', 'متفقہ قیمت'], ['ur', 'طےشدہ قیمت'], ['ur', 'منظورشدہ ریٹ'], ['ur', 'حتمی ڈیل'],
]);

it('takes no name that makes a thing the own limit of a person', function (string $language, string $name) {
    expect(topicCalled($language, $name))->toBeNull();
})->with([
    ['en', 'Your private limit'], ['en', 'My limit'], ['en', 'Our lowest price'], ['en', 'Secret rule'], ['en', 'aap ki had'],
    ['ar', 'حدك الخاص'], ['ar', 'الحد الخاص بك'], ['ar', 'حدّك'], ['ur', 'آپ کی حد'], ['ur', 'نجی حد'],
    ['ar', 'قاعدة السعر الخاصة'], ['ar', 'قاعدة الخصم السرية'], ['ur', 'ذاتی قاعدہ'], ['ur', 'پرائیویٹ قاعدہ'],
    // A harmless word in it excuses only itself.
    ['ar', 'قاعدة بيانات وحدك الخاص'], ['en', 'Accept payments agreed'],
]);

it('keeps the names of things that only sound like it', function (string $language, string $name) {
    expect(topicCalled($language, $name)?->names)->toBe([$language => $name]);
})->with([
    ['en', 'Work done'], ['en', 'Deal size'], ['en', 'Approval of the city'], ['en', 'Service agreement'], ['en', 'Credit limit'], ['en', 'House rules'], ['en', 'Signing date'], ['en', 'Final price'], ['en', 'Your website'],
    ['en', 'Accept online payments'], ['en', 'Private database'], ['en', 'MyFatoorah'], ['ar', 'ترجمة معتمدة'], ['ar', 'محاسب معتمد'], ['ar', 'قاعدة بيانات خاصة'], ['ar', 'اتفاقية الخدمة'],
    ['ar', 'الموقع'], ['ar', 'موافقة البلدية'], ['ar', 'التوقيع'], ['ar', 'حد الائتمان'], ['ar', 'اتفاق الخدمة'], ['ar', 'السعر النهائي'],
    ['ur', 'لگانے کا دن'], ['ur', 'منظوری'], ['ur', 'معاہدہ'], ['ur', 'رفتار کی حد'],
    // First names.
    ['en', 'Manzoor'], ['en', 'Radi'], ['ar', 'راضي'], ['ur', 'منظور احمد'], ['ur', 'مقبول'],
]);

it('keeps a topic under its other name, and never takes such words for it', function () {
    $topic = NamedTopic::fresh('price', ['en' => 'Agreed price', 'ar' => 'السعر'], ['agreed price', 'price'], [new Line(ref: 'L1', text: 'The agreed price is 4,000 riyals.')]);

    expect($topic?->names)->toBe(['ar' => 'السعر'])
        ->and($topic?->words)->toBe(['en' => ['price']]);
});
