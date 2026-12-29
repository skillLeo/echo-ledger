<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Facts\Passed;
use App\Services\Madad\Facts\TwoWays;

require_once __DIR__.'/Support/gate_world.php';

/*
| What two engines heard differently is no fact, and it is not lost either: the gates give it out beside the facts, with both readings.
| Only what passes every gate with the words of the first engine alone is there. All people, days and prices are invented.
*/

/** @param  list<string|array<int|string, mixed>>  $lines */
function twoWays(string $lang, array $lines, Claim ...$claims): Passed
{
    return Gates::run('call', Lines::ofCall(gateSegments($lines, $lang)), array_values($claims));
}

/** @return list<array{0: string, 1: string}> the words of both readings */
function twoWaysWords(Passed $passed): array
{
    return array_map(static fn (TwoWays $one): array => [$one->first->quote->text(), $one->words], $passed->doubts);
}

function twoWaysClaim(string $quote, string $kind, array $names = [], string $ref = 'L1', ?string $yes = null): Claim
{
    return new Claim($ref, $quote, $kind, 'offered', topic: 'T1', topicWords: $names, yesRef: $yes === null ? null : 'L2', yesQuote: $yes);
}

it('keeps what the second engine heard differently beside the facts, with both readings', function (string $lang, string $kind, string $line, string $second, mixed $one, mixed $other) {
    $heard = twoWays($lang, [["them: {$line}", 'second' => $second]], twoWaysClaim($line, $kind));

    expect($heard->facts)->toBe([])->and($heard->dropped)->toBe(['unclear' => 1])
        ->and(twoWaysWords($heard))->toBe([[$line, $second]])
        ->and($heard->doubts[0]->first)->kind->toBe($kind)->status->toBe('offered')->topic->toBe('T1')
        ->and($heard->doubts[0]->first->value?->value)->toBe($one)
        ->and($heard->doubts[0]->second)->not->toBeNull()->kind->toBe($kind)
        ->and($heard->doubts[0]->second->value?->value)->toBe($other);
    // The first engine alone, or both of them the same: a fact as before, and no doubt.
    foreach ([null, $line] as $same) {
        $sure = twoWays($lang, [array_filter(["them: {$line}", 'second' => $same])], twoWaysClaim($line, $kind));
        expect($sure->doubts)->toBe([])->and($sure->facts)->toHaveCount(1)->and($sure->dropped)->toBe([]);
    }
})->with([
    'en: a promise' => ['en', 'promise', 'We will deliver it by 21 August.', 'We will deliver it by 25 August.', '21-8', '25-8'],
    'ar: a promise' => ['ar', 'promise', 'نسلمك الموقع يوم 21 أغسطس.', 'نسلمك الموقع يوم 25 أغسطس.', '21-8', '25-8'],
    'ur: a promise' => ['ur', 'promise', 'ہم 21 اگست تک بھیج دیں گے۔', 'ہم 25 اگست تک بھیج دیں گے۔', '21-8', '25-8'],
    'en: a day' => ['en', 'date', 'Delivery is on 21 August.', 'Delivery is on 25 August.', '21-8', '25-8'],
    'ar: a day' => ['ar', 'date', 'التسليم يوم 21 أغسطس.', 'التسليم يوم 25 أغسطس.', '21-8', '25-8'],
    'ur: a day' => ['ur', 'date', 'ڈیلیوری 21 اگست کو ہے۔', 'ڈیلیوری 25 اگست کو ہے۔', '21-8', '25-8'],
    'en: a price' => ['en', 'price', 'The website is 5,000 riyals.', 'The website is 9,000 riyals.', 5000, 9000],
    'ar: a price' => ['ar', 'price', 'الموقع 5000 ريال.', 'الموقع 9000 ريال.', 5000, 9000],
    'ur: a price' => ['ur', 'price', 'ویب سائٹ 5000 ریال کی ہے۔', 'ویب سائٹ 9000 ریال کی ہے۔', 5000, 9000],
    'en: a condition' => ['en', 'condition', 'If you pay 5,000 riyals first, we start.', 'If you pay 9,000 riyals first, we start.', null, null],
    'ar: a condition' => ['ar', 'condition', 'إذا دفعت 5000 ريال نبدأ.', 'إذا دفعت 9000 ريال نبدأ.', null, null],
    'ur: a condition' => ['ur', 'condition', 'اگر آپ 5000 ریال دیں تو ہم شروع کریں گے۔', 'اگر آپ 9000 ریال دیں تو ہم شروع کریں گے۔', null, null],
]);

it('finds it at each of the four places where the second engine speaks against a fact', function (string $kind, string $line, string $second, array $names) {
    $heard = twoWays('en', [["me: {$line}", 'second' => $second]], twoWaysClaim($line, $kind, $names));

    expect($heard->facts)->toBe([])->and(twoWaysWords($heard))->toBe([[$line, $second]]);
})->with([
    'the value' => ['price', 'The website is 5,000 riyals.', 'The website is 9,000 riyals.', ['website']],
    'the hour of a day' => ['date', 'Delivery is on 21 August at 3 pm.', 'Delivery is on 21 August at 5 pm.', []],
    'included' => ['scope', 'The hosting is included.', 'The hosting is not included.', ['hosting']],
    'a promise' => ['promise', 'We will deliver it on Sunday.', 'We will deliver it on Monday.', []],
]);

it('says when the second reading is no such fact at all', function (string $kind, string $line, string $second) {
    $heard = twoWays('en', [["them: {$line}", 'second' => $second]], twoWaysClaim($line, $kind));

    expect(twoWaysWords($heard))->toBe([[$line, $second]])->and($heard->doubts[0]->second)->toBeNull();
})->with([
    'a not' => ['price', 'We can do it for 5,000 riyals.', 'We can not do it for 5,000 riyals.'],
    'two sums' => ['price', 'The website is 5,000 riyals.', 'The website is 5,000 or 6,000 riyals.'],
]);

it('asks nothing where both engines heard the same, only written in another way', function (string $lang, string $kind, string $line, string $second) {
    $heard = twoWays($lang, [["them: {$line}", 'second' => $second]], twoWaysClaim($line, $kind));

    // The gates refuse it as before, but there are no two things to choose from.
    expect($heard->doubts)->toBe([])->and($heard->facts)->toBe([])->and($heard->dropped)->toBe(['unclear' => 1]);
})->with([
    'marks of Arabic' => ['ar', 'quantity', 'طبعًا، اللغتين موجودة من أول يوم وبدون زيادة في السعر.', 'طبعاً، اللغتين موجودة من أول يوم وبدون زيادة في السعر.'],
    'other stops' => ['ur', 'payment', 'کوئی مسئلہ نہیں، آدھا پہلے۔ اور آدھا مال ملنے کے بعد۔', 'کوئی مسئلہ نہیں آدھا پہلے اور آدھا مال ملنے کے بعد'],
    'only how sure it was said' => ['en', 'payment', 'You pay about half first.', 'You pay half first.'],
    'a number in words' => ['ur', 'quantity', '1 جوڑے کی قیمت 85 ریال ہے۔', 'ایک جوڑے کی قیمت پچاسی ریال ہے'],
]);

it('asks with the whole sentence when only a "not" beside the quoted words was heard by one of them', function (string $lang, string $line, string $second, string $quote) {
    expect(twoWaysWords(twoWays($lang, [["them: {$line}", 'second' => $second]], twoWaysClaim($quote, 'price'))))->toBe([[$line, $second]]);
})->with([
    'en' => ['en', 'We can do the website for 5,000 riyals.', 'We can not do the website for 5,000 riyals.', '5,000 riyals'],
    'ar' => ['ar', 'نقدر نعمل الموقع بـ 5000 ريال.', 'ما نقدر نعمل الموقع بـ 5000 ريال.', 'الموقع بـ 5000 ريال'],
    'ur' => ['ur', 'ہم ویب سائٹ 5000 ریال میں بنا سکتے ہیں۔', 'ہم ویب سائٹ 5000 ریال میں نہیں بنا سکتے۔', 'ویب سائٹ 5000 ریال میں'],
]);

it('still asks where one sign makes another number', function () {
    expect(twoWaysWords(twoWays('en', [['them: The deposit is 4.5 percent.', 'second' => 'The deposit is 45 percent.']], twoWaysClaim('The deposit is 4.5 percent.', 'payment'))))->toBe([['The deposit is 4.5 percent.', 'The deposit is 45 percent.']]);
});

it('shows of a long line only the sentence that is meant, of both readings', function (string $line, string $second, string $quote, array $words) {
    expect(twoWaysWords(twoWays('en', [["them: {$line}", 'second' => $second]], twoWaysClaim($quote, 'promise'))))->toBe([$words]);
})->with([
    'the last sentence' => ['It was nice today. We will send it by 21 August.', 'It was nice to day. We will send it by 25 August.', 'We will send it by 21 August.', ['We will send it by 21 August.', 'We will send it by 25 August.']],
    'the first sentence' => ['We will send it by 21 August. Thank you, see you soon.', 'We will send it by 25 August. Thank you.', 'We will send it by 21 August.', ['We will send it by 21 August.', 'We will send it by 25 August.']],
    'the second engine heard fewer sentences' => ['Good. We will send it by 21 August. Bye.', 'We will send it by 25 August.', 'We will send it by 21 August.', ['We will send it by 21 August.', 'We will send it by 25 August.']],
]);

it('pairs each of two sums with its own', function () {
    $line = 'The website is 50,000 riyals and the app is 30,000 riyals.';
    $heard = twoWays('en', [["them: {$line}", 'second' => 'The website is 15,000 riyals and the app is 30,000 riyals.']],
        new Claim('L1', 'The website is 50,000 riyals', 'price', 'offered', topic: 'website', topicWords: ['website']), new Claim('L1', 'the app is 30,000 riyals', 'price', 'offered', topic: 'app', topicWords: ['app']));

    expect($heard->facts)->toHaveCount(1)->and($heard->facts[0])->topic->toBe('app')
        ->and($heard->doubts)->toHaveCount(1)->and($heard->doubts[0]->first)->topic->toBe('website')
        ->and($heard->doubts[0]->first->value->value)->toBe(50000)->and($heard->doubts[0]->second->value->value)->toBe(15000);
});

it('keeps the yes of the other side with it', function () {
    $heard = twoWays('en', [['them: The website is 5,000 riyals.', 'second' => 'The website is 9,000 riyals.'], 'me: Okay, agreed.'], twoWaysClaim('The website is 5,000 riyals.', 'price', ['website'], yes: 'Okay, agreed.'));

    expect($heard->facts)->toBe([])->and($heard->doubts)->toHaveCount(1)->and($heard->doubts[0]->first)->status->toBe('accepted')->and($heard->doubts[0]->first->yes->text())->toBe('Okay, agreed');
});

it('asks about it above all when the first engine was not sure itself, for only then a second one is asked', function (string $lang, string $line, string $second, array $unsure, bool $isUncertain, int|string $first, int|string $other, string $kind) {
    $heard = twoWays($lang, [["them: {$line}", 'second' => $second, 'unsure' => $unsure, ...($isUncertain ? ['uncertain' => true] : [])], 'me: Hm.'], twoWaysClaim($line, $kind));

    expect($heard->facts)->toBe([])->and($heard->doubts)->toHaveCount(1)
        ->and($heard->doubts[0]->first->value->value)->toBe($first)->and($heard->doubts[0]->second->value->value)->toBe($other)->and(twoWaysWords($heard))->toBe([[$line, $second]]);
})->with([
    'en' => ['en', 'The website is 5,000 riyals.', 'The website is 9,000 riyals.', ['5,000'], false, 5000, 9000, 'price'],
    'en, another word' => ['en', 'The website is 5,000 riyals.', 'The website is 9,000 riyals.', ['website'], false, 5000, 9000, 'price'],
    'en, the whole line' => ['en', 'We will send it by 21 August.', 'We will send it by 25 August.', [], true, '21-8', '25-8', 'promise'],
    'ar' => ['ar', 'الموقع بخمسة آلاف ريال.', 'الموقع بتسعة آلاف ريال.', ['بخمسة'], false, 5000, 9000, 'price'],
    'ar, the whole line' => ['ar', 'الموقع بخمسة آلاف ريال.', 'الموقع بتسعة آلاف ريال.', [], true, 5000, 9000, 'price'],
    'ur' => ['ur', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ نو ہزار ریال کی ہے۔', ['پانچ'], false, 5000, 9000, 'price'],
    'ur, the whole line' => ['ur', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ نو ہزار ریال کی ہے۔', [], true, 5000, 9000, 'price'],
]);

it('gives nothing out that the first engine alone does not prove', function (array $line, string $quote, string $kind) {
    $heard = twoWays('en', [$line, 'me: Hm.'], twoWaysClaim($quote, $kind));

    expect($heard->facts)->toBe([])->and($heard->doubts)->toBe([]);
})->with([
    'the first engine was not sure of the word, and nobody heard it again' => [['them: The website is 5,000 riyals.', 'unsure' => ['5,000']], 'The website is 5,000 riyals.', 'price'],
    'nor of the line' => [['them: The website is 5,000 riyals.', 'uncertain' => true], 'The website is 5,000 riyals.', 'price'],
    'not sure of the word, and the second one heard the same' => [['them: The website is 5,000 riyals.', 'second' => 'So the website is 5,000 riyals.', 'unsure' => ['5,000']], 'The website is 5,000 riyals.', 'price'],
    'it was turned down' => [['them: We can not do it for 5,000 riyals.', 'second' => 'We can not do it for 9,000 riyals.'], 'We can not do it for 5,000 riyals.', 'price'],
    'a range' => [['them: It is 5,000 to 6,000 riyals.', 'second' => 'It is 5,000 to 9,000 riyals.'], 'It is 5,000 to 6,000 riyals.', 'price'],
    'the quote does not stand there' => [['them: The website is 5,000 riyals.', 'second' => 'The website is 9,000 riyals.'], 'The app is 7,000 riyals.', 'price'],
]);

it('gives the same thing out once, and none that both have heard in the same line', function () {
    $line = 'We will send it by 21 August.';
    $twice = twoWays('en', [["them: {$line}", 'second' => 'We will send it by 25 August.']], twoWaysClaim($line, 'promise'), twoWaysClaim('We will send it by 21 August', 'promise'));
    expect($twice->doubts)->toHaveCount(1);
});

it('lets go of it when the same side takes it back or corrects itself right after, as of every fact', function (string $kind, string $line, string $second, array $then, ?string $later) {
    $claims = [twoWaysClaim($line, $kind), ...($later === null ? [] : [twoWaysClaim($later, $kind, ref: 'L2')])];
    $alone = twoWays('en', ["them: {$line}", ...$then], ...$claims);
    $both = twoWays('en', [["them: {$line}", 'second' => $second], ...$then], ...$claims);
    $words = static fn (Passed $passed): array => array_map(static fn (Found $fact): string => $fact->quote->line->ref, $passed->facts);

    expect($words($alone))->toBe($later === null ? [] : ['L2'])->and($words($both))->toBe($words($alone))->and($both->doubts)->toBe([]);
})->with([
    'a price' => ['price', 'It is 4,000 riyals.', 'It is 7,000 riyals.', ['them: Sorry, not 4,000 but 5,000 riyals.'], '5,000 riyals'],
    'a promise that is taken back' => ['promise', 'We will deliver it on 21 August.', 'We will deliver it on 25 August.', ['them: No, that is not possible.'], null],
    'a promise with another day' => ['promise', 'We will deliver it on 21 August.', 'We will deliver it on 25 August.', ['them: Sorry, on 27 August.'], null],
]);

it('asks about no more than twenty of one call', function () {
    $lines = $claims = [];
    for ($n = 1; $n <= 180; $n++) {
        $lines[] = $n % 6 === 0 ? ['them: We will send it by 21 August.', 'second' => 'We will send it by 25 August.'] : 'me: Yes, and then we looked at the garden.';
        $n % 6 === 0 ? $claims[] = twoWaysClaim('We will send it by 21 August.', 'promise', ref: "L{$n}") : null;
    }

    expect(twoWays('en', $lines, ...$claims)->doubts)->toHaveCount(20);
});

it('is as quick as before in a call of three hours', function () {
    $lines = $claims = [];
    for ($n = 1; $n <= 2000; $n++) {
        $lines[] = $n % 10 === 0 ? ['them: We will send it by 21 August.', 'second' => 'We will send it by 25 August.'] : 'me: Yes, and then we looked at the garden and at the wall behind it.';
        $n % 10 === 0 ? $claims[] = twoWaysClaim('We will send it by 21 August.', 'promise', ref: "L{$n}") : null;
    }
    // The time of the processor: what else the computer does meanwhile is not counted.
    $seconds = static fn (array $used): float => $used['ru_utime.tv_sec'] + $used['ru_stime.tv_sec'] + ($used['ru_utime.tv_usec'] + $used['ru_stime.tv_usec']) / 1e6;
    $began = $seconds(getrusage());
    twoWays('en', $lines, ...$claims);

    expect($seconds(getrusage()) - $began)->toBeLessThan(5.0);
});
