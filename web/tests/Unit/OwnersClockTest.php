<?php

declare(strict_types=1);

use App\Support\OwnersClock;
use Illuminate\Support\Carbon;

// What the owner of a page reads of an earlier call, an answer, a signature: a day of another year says its year.

afterEach(fn () => Carbon::setTestNow());

it('reads a day and a moment in the owner\'s own zone, in three languages', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
    $at = Carbon::parse('2026-12-08 20:55:00', 'UTC');

    expect(OwnersClock::day('en', 'UTC')($at))->toBe('Tue 8 Dec')
        ->and(OwnersClock::day('en', 'Asia/Karachi')($at))->toBe('Wed 9 Dec')
        ->and(OwnersClock::moment('en', 'UTC')($at->getTimestamp()))->toBe("Tue 8 Dec, 8:55\u{A0}PM")
        ->and(OwnersClock::day('ar', 'UTC')($at))->toBe('الثلاثاء 8 ديسمبر')
        ->and(OwnersClock::day('ur', 'UTC')($at))->toBe('منگل 8 دسمبر')
        ->and(OwnersClock::day('en', 'UTC')(null))->toBe('')
        ->and(OwnersClock::moment('ur', 'UTC')(null))->toBe('');
});

it('says the year of a day that is not in this one, as the owner\'s own zone has it', function () {
    // It is 2027 in Karachi, and still 2026 in Greenwich.
    Carbon::setTestNow(Carbon::parse('2026-12-31 20:30:00', 'UTC'));
    $at = Carbon::parse('2026-12-08 12:00:00', 'UTC');

    expect(OwnersClock::day('en', 'UTC')($at))->toBe('Tue 8 Dec')
        ->and(OwnersClock::day('en', 'Asia/Karachi')($at))->toBe('Tue 8 Dec 2026')
        ->and(OwnersClock::moment('en', 'Asia/Karachi')($at))->toBe("Tue 8 Dec 2026, 5:00\u{A0}PM")
        ->and(OwnersClock::day('ar', 'Asia/Karachi')($at))->toBe('الثلاثاء 8 ديسمبر 2026')
        ->and(OwnersClock::moment('ur', 'Asia/Karachi')($at))->toContain('منگل 8 دسمبر 2026، ')
        ->and(OwnersClock::day('en', 'UTC')(Carbon::parse('2027-01-05', 'UTC')))->toBe('Tue 5 Jan 2027');
});
