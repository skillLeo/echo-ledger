<?php

declare(strict_types=1);

use App\Services\Madad\SaidDay;
use App\Services\Madad\SaidWhen;

/*
 * Which day a line means (Madad MM-09c). The rows are shared with the Rust half (services/madad-days/tests/said.rs); each
 * expected day was worked out on a calendar. A new mistake becomes a new row first.
 */

/** @return array<string, array{0: array, 1: string, 2: string}> one entry for each line, named by its row and language */
function saidRows(): array
{
    $out = [];
    foreach (json_decode((string) file_get_contents(dirname(__DIR__, 3).'/services/madad-days/data/said_cases.json'), true)['rows'] as $row) {
        foreach ($row['say'] as $lang => $lines) {
            foreach ($lines as $n => $line) {
                $out["{$row['id']} {$lang} {$n}"] = [$row, $lang, $line];
            }
        }
    }

    return $out;
}

/** @return array{0: string, 1: list<array{0: string, 1: string}>, 2: bool, 3: bool, 4: bool, 5: ?string} */
function saidAnswer(SaidWhen $when): array
{
    return [$when->kind(), $when->days(), $when->expected, $when->open, $when->past, $when->lastMoment()?->toDateString()];
}

it('gives the day of every line in the shared list', function (array $row, string $lang, string $line) {
    expect(saidAnswer(SaidDay::when($line, $lang, $row['on'], $row['country'])))->toBe([$row['is'], $row['days'], $row['expected'], $row['open'], $row['past'], $row['last']]);
})->with(saidRows());

it('has at least sixty lines in each of the four writings', function () {
    $lines = array_count_values(array_column(saidRows(), 1));
    expect(array_keys($lines))->toEqualCanonicalizing(['en', 'ar', 'ur', 'ur-Latn'])->and(min($lines))->toBeGreaterThanOrEqual(60);
});

it('gives the last day that fits a kept fact', function (array $fact, string $saidAt, ?string $country, ?string $last) {
    expect(SaidDay::lastDay($fact, $saidAt, $country)?->toDateString())->toBe($last);
})->with([
    'the 15th' => [['kind' => 'date', 'value' => ['day' => 15]], '2026-12-01', 'SA', '2026-12-15'],
    '15 January' => [['kind' => 'date', 'value' => ['day' => 15, 'month' => 1]], '2026-12-01', 'SA', '2027-01-15'],
    '15 January 2028' => [['kind' => 'date', 'value' => ['day' => 15, 'month' => 1, 'year' => 2028]], '2026-12-01', 'SA', '2028-01-15'],
    'the 15th of Ramadan, and a day for the moon' => [['kind' => 'date', 'value' => ['day' => 15, 'month' => 'ramadan']], '2027-01-10', 'SA', '2027-02-23'],
    'the 30th of a Ramadan with 29 days' => [['kind' => 'date', 'value' => ['day' => 30, 'month' => 'ramadan']], '2027-01-10', 'SA', null],
    '30 February' => [['kind' => 'date', 'value' => ['day' => 30, 'month' => 2]], '2026-12-01', 'SA', null],
    'a date as the reader writes it' => [['kind' => 'date', 'value' => '29-2', 'unit' => '2028'], '2026-12-01', 'GB', '2028-02-29'],
    'Friday' => [['kind' => 'weekday', 'value' => 'friday'], '2026-12-01', 'PK', '2026-12-04'],
    'Friday, said on a Friday: two readings' => [['kind' => 'weekday', 'value' => 'friday'], '2026-12-04', 'PK', null],
    'tomorrow, at the end of a year' => [['kind' => 'day', 'value' => 'tomorrow'], '2026-12-31', 'PK', '2027-01-01'],
    'tomorrow, by the day where it was said' => [['kind' => 'day', 'value' => 'tomorrow'], '2026-12-31T23:50:00+00:00', 'GB', '2027-01-01'],
    'kal: two readings' => [['kind' => 'day', 'value' => 'kal'], '2026-12-31', 'PK', null],
    'next week' => [['kind' => 'day', 'value' => 'next week'], '2026-12-01', null, '2026-12-13'],
    'next week in Saudi Arabia' => [['kind' => 'day', 'value' => 'next week'], '2026-12-01', 'sa', '2026-12-12'],
    'next month' => [['kind' => 'day', 'value' => 'next month'], '2028-01-31', 'AE', '2028-02-29'],
    'December' => [['kind' => 'month', 'value' => 12], '2026-12-01', 'AE', '2026-12-31'],
    'before Eid, and a day for the moon' => [['kind' => 'event', 'value' => 'eid', 'unit' => 'before'], '2027-02-10', 'AE', '2027-03-09'],
    'after Eid has no last day' => [['kind' => 'event', 'value' => 'eid', 'unit' => 'after'], '2027-02-10', 'AE', null],
    'a length is no day' => [['kind' => 'duration', 'value' => 2, 'unit' => 'week'], '2026-12-01', 'AE', null],
    'a price is no day' => [['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'], '2026-12-01', 'AE', null],
]);

it('says which day "after Eid" begins, and takes a time in the zone of the speaker', function () {
    $after = SaidDay::fact(['kind' => 'event', 'value' => 'eid', 'unit' => 'after'], '2027-02-10', 'AE');
    expect(saidAnswer($after))->toBe(['day', [['2027-03-12', '2027-03-12']], true, true, false, null]);
    // 23:50 in London is 04:50 of the next day in Lahore.
    $said = new DateTimeImmutable('2026-12-31T23:50:00+00:00');
    expect(SaidDay::when('today', 'en', $said, 'GB')->days())->toBe([['2026-12-31', '2026-12-31']])
        ->and(SaidDay::when('today', 'en', $said->setTimezone(new DateTimeZone('Asia/Karachi')), 'PK')->days())->toBe([['2027-01-01', '2027-01-01']]);
});

it('gives the same answer whatever zone the server runs in', function () {
    $zone = date_default_timezone_get();
    try {
        foreach (['Pacific/Kiritimati', 'America/Los_Angeles', 'Europe/London'] as $other) {
            date_default_timezone_set($other);
            expect(SaidDay::when('in three days', 'en', '2027-03-26', 'GB')->lastMoment()?->toDateString())->toBe('2027-03-29');
        }
    } finally {
        date_default_timezone_set($zone);
    }
});

it('keeps the web copy of the table byte for byte the same as the shared one', function () {
    $file = '/said_days.json';
    expect(hash_file('sha256', dirname(__DIR__, 2).'/resources/madad/days'.$file))
        ->toBe(hash_file('sha256', dirname(__DIR__, 3).'/services/madad-days/data'.$file), 'copy services/madad-days/data/said_days.json to web/resources/madad/days/');
});
