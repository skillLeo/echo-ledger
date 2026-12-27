<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\TwoValues;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Support/gate_world.php';

/*
| "On the 14th of January at 19:00" is in the evening. The number reader knows that, and the day that is kept with the hour must know it
| too: without its half of the day, 19:00 is seven in the morning as well. An hour that nobody gave a half stays open, and is never given one.
*/

/** @return array<string, mixed>|null the kept value of a day said in a call, or written in a paper */
function timeOfDayKept(string $text, string $lang, string $source = 'call'): ?array
{
    $lines = $source === 'call' ? Lines::ofCall(gateSegments(["me: {$text}"], $lang)) : gatePage([$text]);

    return Gates::run($source, $lines, [new Claim($lines[array_key_first($lines)]->ref, rtrim($text, '.۔'), 'date', 'offered')], Carbon::parse('2026-12-01 10:00', 'UTC'))->facts[0]?->value?->toArray();
}

it('keeps the half of the day with the hour of a day', function (string $lang, string $text, int $minutes, string $half) {
    foreach (['call', 'document'] as $source) {
        $value = timeOfDayKept($text, $lang, $source);
        expect($value['kind'] ?? null)->toBe('date')->and([$value['time'] ?? null, $value['half'] ?? null])->toBe([$minutes, $half], "{$source}: {$text}");
    }
})->with([
    ['en', 'The meeting is on 14 January at 19:00.', 420, 'pm'],
    ['en', 'The meeting is on 14 January at 13:30.', 90, 'pm'],
    ['en', 'The meeting is on 14 January at 7 in the evening.', 420, 'pm'],
    ['en', 'The meeting is on 14 January at 7 pm.', 420, 'pm'],
    ['en', 'The meeting is on 14 January at 7 am.', 420, 'am'],
    ['en', 'The meeting is on 14 January at 12 pm.', 720, 'pm'],
    ['ar', 'الاجتماع يوم 14 يناير الساعة 19:00.', 420, 'pm'],
    ['ar', 'الاجتماع يوم 14 يناير الساعة 13:30.', 90, 'pm'],
    ['ar', 'الاجتماع يوم 14 يناير الساعة 7 مساء.', 420, 'pm'],
    ['ar', 'الاجتماع يوم 14 يناير الساعة 1 ظهرا.', 60, 'pm'],
    ['ar', 'الاجتماع يوم 14 يناير الساعة 7 الصبح.', 420, 'am'],
    ['ur', 'میٹنگ 14 جنوری کو 19:00 بجے ہے۔', 420, 'pm'],
    ['ur', 'میٹنگ 14 جنوری کو 13:30 بجے ہے۔', 90, 'pm'],
    ['ur', 'میٹنگ 14 جنوری کو شام سات بجے ہے۔', 420, 'pm'],
    ['ur', 'میٹنگ 14 جنوری کو رات نو بجے ہے۔', 540, 'pm'],
    ['ur', 'میٹنگ 14 جنوری کو صبح سات بجے ہے۔', 420, 'am'],
]);

it('gives no half to an hour that nobody gave one', function (string $lang, string $text) {
    foreach (['call', 'document'] as $source) {
        expect(timeOfDayKept($text, $lang, $source))->toBe(['kind' => 'date', 'value' => '14-1'], "{$source}: {$text}");
    }
})->with([
    ['en', 'The meeting is on 14 January at seven.'],
    ['en', 'The meeting is on 14 January at 7:00.'],
    ['ar', 'الاجتماع يوم 14 يناير الساعة سبعة.'],
    ['ur', 'میٹنگ 14 جنوری کو سات بجے ہے۔'],
]);

it('keeps the half of an hour that stands alone, and shows it', function (string $lang, string $text, array $shown) {
    foreach (['call', 'document'] as $source) {
        expect(Known::value(timeOfDayKept($text, $lang, $source) ?? []))->toBe(['kind' => 'time', 'value' => $shown], "{$source}: {$text}");
    }
})->with([
    ['en', 'The meeting is at 19:00.', ['min' => 420, 'half' => 'pm']],
    ['ar', 'الاجتماع الساعة 19:00.', ['min' => 420, 'half' => 'pm']],
    ['ur', 'میٹنگ 19:00 بجے ہے۔', ['min' => 420, 'half' => 'pm']],
    ['en', 'The meeting is at 7:00.', ['min' => 420]],
]);

it('tells seven in the evening from seven in the morning when two are compared', function () {
    $evening = timeOfDayKept('The meeting is on 14 January at 19:00.', 'en', 'document');
    expect(TwoValues::isSame($evening, timeOfDayKept('The meeting is on 14 January at 7 in the evening.', 'en')))->toBeTrue()
        ->and(TwoValues::isSame($evening, timeOfDayKept('الاجتماع يوم 14 يناير الساعة 7 مساء.', 'ar')))->toBeTrue()
        ->and(TwoValues::isSame($evening, timeOfDayKept('میٹنگ 14 جنوری کو شام سات بجے ہے۔', 'ur')))->toBeTrue()
        ->and(TwoValues::isSame($evening, timeOfDayKept('The meeting is on 14 January at 7:00 am.', 'en')))->toBeFalse()
        ->and(TwoValues::isSame($evening, timeOfDayKept('The meeting is on 14 January at 8 pm.', 'en')))->toBeFalse()
        // Nobody said which half, or no hour at all: that is no difference.
        ->and(TwoValues::isSame($evening, timeOfDayKept('The meeting is on 14 January at seven.', 'en')))->toBeTrue()
        ->and(TwoValues::isSame($evening, timeOfDayKept('The meeting is on 14 January.', 'en')))->toBeTrue()
        // A day that was kept before the half was: its hour can be both.
        ->and(TwoValues::isSame($evening, ['kind' => 'date', 'value' => '14-1', 'time' => 420]))->toBeTrue()
        ->and(TwoValues::isSame($evening, ['kind' => 'date', 'value' => '14-1', 'time' => 480]))->toBeFalse();
});

it('keeps an Arabic word of a page to its last letter, also when that is a hamza', function (string $text, string $day) {
    $passed = Gates::run('document', gatePage([$text]), [new Claim('P1:L1', rtrim($text, '.'), 'date', 'offered')], Carbon::parse('2026-12-01 10:00', 'UTC'));

    expect($passed->facts[0]->value?->toArray())->toBe(['kind' => 'weekday', 'value' => $day])->and($passed->facts[0]->quote->text())->toBe($text);
})->with([['التسليم يوم الثلاثاء.', 'tuesday'], ['التسليم يوم الأربعاء.', 'wednesday'], ['التسليم يوم الخميس.', 'thursday']]);
