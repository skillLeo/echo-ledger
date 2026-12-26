<?php

declare(strict_types=1);

use App\Stt\ChannelLanguage;

/*
 * One language per side of a recording on Auto (v1.3): Urdu anywhere makes the side Urdu, English is kept only where
 * it is confidently pure, nothing is ever forced to English.
 */

function heard(?string $language, string $text, float $seconds = 30.0): array
{
    return ['language' => $language, 'text' => $text, 'seconds' => $seconds];
}

it('makes a side Urdu when any chunk is Urdu, however many were heard as English', function () {
    $side = [
        heard('en', 'Okay so the invoice is ready.'),
        heard('ur', 'آپ کل کی meeting کب ہے بتائیں'),
        heard('en', 'Send me the email please.'),
        heard('en', 'Yes, thank you.'),
    ];

    expect(ChannelLanguage::decide($side))->toBe('ur')
        ->and(ChannelLanguage::rerunAs('ur', $side[0]))->toBe('ur')
        ->and(ChannelLanguage::rerunAs('ur', $side[1]))->toBeNull();
});

it('hears Roman Urdu written by Whisper as Urdu, and plain English words as English', function () {
    expect(ChannelLanguage::evidence(heard('en', 'kya kar rahe ho, meeting kab hai?')))->toBe('ur')
        ->and(ChannelLanguage::evidence(heard('en', 'theek hai yaar')))->toBe('ur')
        // One word is not enough, and English words that look like Urdu are not counted.
        ->and(ChannelLanguage::evidence(heard('en', 'Okay, acha.')))->toBeNull()
        ->and(ChannelLanguage::evidence(heard('en', 'Talk to me on the main line, par for the course.')))->toBeNull()
        ->and(ChannelLanguage::decide([heard('en', 'kya kar rahe ho, meeting kab hai?')]))->toBe('ur');
});

it('keeps a pure English side English and never forces English on anything', function () {
    $side = [heard('en', 'The invoice is ready.'), heard('en', 'The payment is due on Friday.')];

    expect(ChannelLanguage::decide($side))->toBe('en')
        ->and(ChannelLanguage::rerunAs('en', $side[0]))->toBeNull()
        ->and(ChannelLanguage::rerunAs(null, $side[0]))->toBeNull();
});

it('keeps a long, pure English stretch English on an Urdu side, but not a short one or a mixed one', function () {
    $long = heard('en', 'We reviewed the whole contract and the payment terms in detail.', 75.0);
    $short = heard('en', 'We reviewed the contract.', 20.0);
    $mixed = heard('en', 'We reviewed the contract, theek hai, kya kehte ho?', 90.0);

    expect(ChannelLanguage::rerunAs('ur', $long))->toBeNull()
        ->and(ChannelLanguage::rerunAs('ur', $short))->toBe('ur')
        ->and(ChannelLanguage::rerunAs('ur', $mixed))->toBe('ur');
});

const PLAIN_URDU = 'جی میں آپ کو کل تک پوری رپورٹ بھیج دوں گا';
const PLAIN_ARABIC = 'سأرسل لك التقرير الكامل غدا إن شاء الله';
const PLAIN_ENGLISH = 'I will send you the whole report tomorrow.';

it('keeps both halves of a side that goes on in another language, also when each piece of it is short', function (array $first, array $then) {
    $side = [...array_fill(0, 5, heard(...$first)), ...array_fill(0, 4, heard(...$then))];
    $main = ChannelLanguage::decide($side);

    expect(ChannelLanguage::reruns($main, $side))->toBe([])->and(ChannelLanguage::reruns(ChannelLanguage::decide(array_reverse($side)), array_reverse($side)))->toBe([]);
})->with([
    'Urdu, then English' => [['ur', PLAIN_URDU, 20.0], ['en', PLAIN_ENGLISH, 15.0]],
    'Arabic, then English' => [['ar', PLAIN_ARABIC, 20.0], ['en', PLAIN_ENGLISH, 15.0]],
    'Arabic, then Urdu' => [['ar', PLAIN_ARABIC, 20.0], ['ur', PLAIN_URDU, 15.0]],
    'Urdu, then Arabic' => [['ur', PLAIN_URDU, 20.0], ['ar', PLAIN_ARABIC, 15.0]],
]);

it('still runs again what is no stretch of its own', function (array $side, array $again) {
    expect(ChannelLanguage::reruns('ur', $side))->toBe($again);
})->with([
    'under a minute together' => [[heard('ur', PLAIN_URDU), heard('en', PLAIN_ENGLISH, 29.0), heard('en', PLAIN_ENGLISH, 30.0), heard('ur', PLAIN_URDU)], [1 => 'ur', 2 => 'ur']],
    'a minute with Urdu in between' => [[heard('en', PLAIN_ENGLISH, 40.0), heard('ur', PLAIN_URDU), heard('en', PLAIN_ENGLISH, 40.0)], [0 => 'ur', 2 => 'ur']],
    // Whisper heard English and wrote Urdu: that piece is Urdu, and what stands on its two sides is no stretch.
    'a minute with Roman Urdu in between' => [[heard('en', PLAIN_ENGLISH, 40.0), heard('en', 'kya kar rahe ho, meeting kab hai?', 40.0), heard('en', PLAIN_ENGLISH, 40.0), heard('ur', PLAIN_URDU)], [0 => 'ur', 1 => 'ur', 2 => 'ur']],
    // Urdu that Whisper called Arabic: its letters say so.
    'a minute of Urdu called Arabic' => [[heard('ur', PLAIN_URDU), heard('ar', PLAIN_URDU, 40.0), heard('ar', PLAIN_URDU, 40.0)], [1 => 'ur', 2 => 'ur']],
    'a minute in two other languages' => [[heard('ur', PLAIN_URDU, 90.0), heard('ar', PLAIN_ARABIC, 35.0), heard('en', PLAIN_ENGLISH, 35.0)], [1 => 'ur', 2 => 'ur']],
    'a piece the person marked in between' => [[0 => heard('ur', PLAIN_URDU), 1 => heard('en', PLAIN_ENGLISH, 40.0), 3 => heard('en', PLAIN_ENGLISH, 40.0)], [1 => 'ur', 3 => 'ur']],
    'a language that is neither' => [[heard('ur', PLAIN_URDU), heard('fr', 'Je vous envoie le rapport demain.', 90.0)], [1 => 'ur']],
]);

it('goes on with a stretch over a piece in which nothing was said, and never runs that one again', function () {
    $side = [heard('ur', PLAIN_URDU, 90.0), heard('en', PLAIN_ENGLISH, 35.0), heard('en', '  ', 5.0), heard(null, '', 5.0), heard('en', PLAIN_ENGLISH, 35.0)];

    expect(ChannelLanguage::reruns('ur', $side))->toBe([]);
    // What was not said adds nothing to the minute.
    $side[4]['seconds'] = 20.0;
    expect(ChannelLanguage::reruns('ur', $side))->toBe([1 => 'ur', 4 => 'ur']);
});

it('does not end a stretch at an "Okay", and does not count it', function () {
    $ok = heard('en', 'Okay.', 2.0);
    $side = [heard('ur', PLAIN_URDU, 90.0), $ok, heard('ar', PLAIN_ARABIC, 30.0), $ok, heard('ar', 'نعم', 2.0), heard('ar', PLAIN_ARABIC, 30.0), $ok];

    // The two at its edges are on the Urdu side, as they were before.
    expect(ChannelLanguage::reruns('ur', $side))->toBe([1 => 'ur', 6 => 'ur'])
        ->and(ChannelLanguage::reruns('ur', [heard('ur', PLAIN_URDU, 90.0), $ok, heard('ur', PLAIN_URDU, 90.0)]))->toBe([1 => 'ur']);
    $side[5]['seconds'] = 27.0;
    expect(ChannelLanguage::reruns('ur', $side))->toBe([1 => 'ur', 2 => 'ur', 3 => 'ur', 4 => 'ur', 5 => 'ur', 6 => 'ur']);
});

it('believes one long piece alone only in English, because Whisper calls Urdu Arabic at times', function () {
    expect(ChannelLanguage::reruns('ur', [heard('ur', PLAIN_URDU), heard('ar', PLAIN_ARABIC, 300.0)]))->toBe([1 => 'ur'])
        ->and(ChannelLanguage::reruns('ar', [heard('ar', PLAIN_ARABIC), heard('ur', PLAIN_URDU, 300.0)]))->toBe([1 => 'ar'])
        ->and(ChannelLanguage::reruns('ur', [heard('ur', PLAIN_URDU), heard('en', PLAIN_ENGLISH, 60.0)]))->toBe([]);
});

it('runs nothing again on a side that is English, another language or silent', function (?string $main) {
    expect(ChannelLanguage::reruns($main, [heard('en', PLAIN_ENGLISH), heard('fr', 'Je vous envoie le rapport.'), heard('ur', 'ہاں جی')]))->toBe([]);
})->with(['en', 'fr', null]);

it('does not trust a two-word chunk heard as Urdu', function () {
    expect(ChannelLanguage::decide([heard('ur', 'ہاں جی'), heard('en', 'Right, see you tomorrow.')]))->toBe('en');
});

it('reads Urdu named as Arabic or Persian by its letters, and real Arabic as Arabic', function () {
    $urduAsArabic = heard('ar', 'میں نے آپ کو کل فون کیا تھا لیکن آپ نہیں تھے');
    $persian = heard(null, 'میں نے آپ کو کل فون کیا تھا');
    $arabic = heard('ar', 'مرحبا، سأرسل لك الفاتورة غداً إن شاء الله');

    expect(ChannelLanguage::evidence($urduAsArabic))->toBe('ur')
        ->and(ChannelLanguage::evidence($persian))->toBe('ur')
        ->and(ChannelLanguage::evidence($arabic))->toBe('ar')
        ->and(ChannelLanguage::decide([$arabic, heard('en', 'Okay, perfect.')]))->toBe('ar');
});

it('tells whether a finished transcript has Urdu in it, for the English only warning', function () {
    expect(ChannelLanguage::hasUrdu('ur', 'anything'))->toBeTrue()
        ->and(ChannelLanguage::hasUrdu('hi', ''))->toBeTrue()
        ->and(ChannelLanguage::hasUrdu(null, 'آپ کل کی meeting کب ہے'))->toBeTrue()
        ->and(ChannelLanguage::hasUrdu('en', 'kya kar rahe ho, theek hai'))->toBeTrue()
        ->and(ChannelLanguage::hasUrdu('en', 'Hello, the invoice is ready.'))->toBeFalse()
        ->and(ChannelLanguage::hasUrdu(null, ''))->toBeFalse();
});

it('reads Hindi letters as Urdu, and says nothing for a silent side', function () {
    expect(ChannelLanguage::evidence(heard('ur', 'नमस्ते आप कैसे हैं')))->toBe('ur')
        ->and(ChannelLanguage::decide([heard(null, ''), heard('en', '')]))->toBeNull()
        ->and(ChannelLanguage::rerunAs('ur', heard('en', '')))->toBeNull();
});
