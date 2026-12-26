<?php

declare(strict_types=1);

use App\Services\Madad\Pack\Known;
use App\Services\Madad\TwoValues;

require_once __DIR__.'/Support/after_world.php';

/*
| "Two prices. Which one is right?" (docs/MADAD_API.md, MM-04a): one question before the next call, only about values that
| claim to be settled. A question about every number that was ever named would teach the person to skip them all.
*/

/** @return list<string>|null what is asked: the topic, then both values, the newer one first */
function twoAsked(array $story): ?array
{
    $ask = TwoValues::ask(Known::of($story['file']->fresh()));

    return $ask === null ? null : [$ask['topic']['id'], ...array_map(fn (array $fact): string => $fact['status'].' '.$fact['value']['value'], $ask['facts'])];
}

/** @return array<string, mixed> a value in riyals */
function twoSar(int|float $amount, string $unit = 'SAR', array $more = []): array
{
    return ['value' => ['kind' => 'amount', 'value' => $amount, 'unit' => $unit, ...$more]];
}

it('asks about a deal and a later yes to another price, with what the answer needs', function () {
    $story = packStory();
    expect(twoAsked($story))->toBeNull(); // One deal, and the older price in the quotation is behind it.

    $newer = packWaits($story['calls']['third'], $story['topics']['website'], 100_000, 'Six thousand then.', 6000);

    $ask = TwoValues::ask(Known::of($story['file']->fresh()));
    expect($ask['topic_id'])->toBe($story['topics']['website']->id)
        ->and($ask['topic'])->toBe(['id' => 'website', 'kind' => 'price', 'names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ']])
        ->and($ask['facts'])->toHaveCount(2)
        ->and($ask['facts'][0])->toMatchArray(['id' => $newer->id, 'status' => 'accepted', 'by' => 'me', 'yes_by' => 'them', 'value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'SAR']])
        ->and($ask['facts'][1])->toMatchArray(['id' => $story['facts']['website']->id, 'status' => 'agreed', 'answer' => 'right', 'tax' => 'plus'])
        ->and(array_column($ask['facts'], 'proof'))->each->not->toBeEmpty();
});

it('asks only when both could be right', function (Closure $more, ?array $asked) {
    $story = packStory();
    $more($story, $story['calls']['third'], $story['topics']['website']);

    expect(twoAsked($story))->toBe($asked);
})->with([
    'the same price again' => [fn (array $s, $call, $topic) => packWaits($call, $topic, 1000, 'Five thousand, yes.', 5000), null],
    'the same money under its other name' => [fn (array $s, $call, $topic) => packWaits($call, $topic, 1000, 'Five thousand, yes.', 5000, twoSar(5000, 'riyal')), null],
    'another kind of value' => [fn (array $s, $call, $topic) => packWaits($call, $topic, 1000, 'Ten percent.', 10, ['value' => ['kind' => 'percent', 'value' => 10]]), null],
    'the same number each month' => [fn (array $s, $call, $topic) => packWaits($call, $topic, 1000, 'Five thousand a month.', 5000, twoSar(5000, 'SAR', ['per' => 'month'])), ['website', 'accepted 5000', 'agreed 5000']],
    'only said' => [fn (array $s, $call, $topic) => packSaid($call, $topic, 1000, 'Six thousand, maybe.', twoSar(6000)), null],
    'only offered' => [fn (array $s, $call, $topic) => packSaid($call, $topic, 1000, 'Six thousand?', ['status' => 'offered', ...twoSar(6000)]), null],
    'a yes from before the deal' => [fn (array $s, $call, $topic) => packWaits($s['calls']['first'], $topic, 1000, 'Six thousand then.', 6000), null],
    'a newer paper' => [fn (array $s, $call, $topic) => packWritten($s['paper'], $topic, 1, 'Website 6,500 SAR', ['happened_at' => packTime('2026-12-20 09:00'), ...twoSar(6500)]), ['website', 'said 6500', 'agreed 5000']],
    'a paper the person called not important' => [fn (array $s, $call, $topic) => packWritten($s['paper'], $topic, 1, 'Website 6,500 SAR', ['happened_at' => packTime('2026-12-20 09:00'), 'verdict' => 'not_important', ...twoSar(6500)]), null],
    'a line that was edited since' => [fn (array $s, $call, $topic) => packWaits($call, $topic, 1000, 'Six thousand then.', 6000, ['proof_state' => 'waiting']), null],
    'three values: the two newest that differ' => [fn (array $s, $call, $topic) => [packWaits($call, $topic, 1000, 'Six thousand.', 6000), packWaits($call, $topic, 9000, 'No, seven thousand.', 7000)], ['website', 'accepted 7000', 'accepted 6000']],
]);

it('asks where there is no deal yet only when somebody said yes', function () {
    $story = packStory();
    $app = $story['topics']['app'];
    packWritten($story['paper'], $app, 2, 'App 2,000 SAR', twoSar(2000));
    packWritten($story['paper'], $app, 2, 'App 2,500 SAR', twoSar(2500));
    expect(twoAsked($story))->toBeNull(); // Two papers are two offers.

    packWaits($story['calls']['third'], $app, 1000, 'The app for three thousand.', 3000);
    expect(twoAsked($story))->toBeNull(); // Both papers were there when they said yes: they are behind it.

    packWritten($story['paper'], $app, 2, 'App 3,500 SAR', ['happened_at' => packTime('2026-12-20 09:00'), ...twoSar(3500)]);
    expect(twoAsked($story))->toBe(['mobile-app', 'said 3500', 'accepted 3000']);
});

it('asks one question at a time, about what was said last', function () {
    $story = packStory();
    ['calls' => $calls, 'topics' => $topics] = $story;
    packWaits($calls['third'], $topics['website'], 1000, 'Six thousand then.', 6000);
    packDeal($calls['first'], $topics['app'], 5000, 'Two thousand for the app.', 2000);
    packWaits($calls['third'], $topics['app'], 9000, 'Three thousand for the app.', 3000);
    expect(twoAsked($story)[0])->toBe('mobile-app');

    // "Later" for that one: the other one has its turn.
    Known::of($story['file'])->door->askedAbout($topics['app']->id);
    expect(twoAsked($story)[0])->toBe('website');
});

it('asks about two hours of one day with the hour in both, and not when they are the same hour', function (array $hour, ?array $asked) {
    $story = packStory();
    $topic = packTopic($story['file'], 'meeting', 'date', ['en' => 'Meeting']);
    $day = static fn (array $hour): array => ['value' => ['kind' => 'date', 'value' => '14-1', ...$hour]];
    packDeal($story['calls']['first'], $topic, 1000, 'We meet on 14 January at 7 pm.', 0, $day(['time' => 420, 'half' => 'pm']));
    packWaits($story['calls']['third'], $topic, 1000, 'So, 14 January then.', 0, $day($hour));

    $ask = TwoValues::ask(Known::of($story['file']->fresh()));
    expect($ask === null ? null : array_map(static fn (array $fact): array => [$fact['value'], $fact['time'] ?? null], $ask['facts']))->toBe($asked);
})->with([
    'seven in the morning' => [['time' => 420, 'half' => 'am'], [[['kind' => 'date', 'value' => ['day' => 14, 'month' => 1]], ['min' => 420, 'half' => 'am']], [['kind' => 'date', 'value' => ['day' => 14, 'month' => 1]], ['min' => 420, 'half' => 'pm']]]],
    'the same hour' => [['time' => 420, 'half' => 'pm'], null],
    'an hour without its half' => [['time' => 420], null],
    'no hour' => [[], null],
]);
