<?php

declare(strict_types=1);

use App\Support\PhoneNumber;

/*
| One number however it is written: the local way, with its country's code, with 00, or in Arabic digits. Every number
| here is invented.
*/

function sameNumbers(string $a, string $b): bool
{
    [$a, $b] = [PhoneNumber::read($a), PhoneNumber::read($b)];

    return $a?->same($b) === true && $b?->same($a) === true;
}

/** A number as it is written at home, and with its country's code: Gulf mobiles and landlines, Pakistan, the UK, and some more. */
const HOME_AND_ABROAD = [
    'Saudi Arabia, mobile' => ['050 123 4567', '+966 50 123 4567'],
    'Saudi Arabia, landline' => ['011 234 5678', '+966 11 234 5678'],
    'Emirates, mobile' => ['050-123-4567', '+971 50 123 4567'],
    'Emirates, landline' => ['04 123 4567', '+971 4 123 4567'],
    'Qatar' => ['3312 3456', '+974 3312 3456'],
    'Bahrain' => ['3612 3456', '+973 3612 3456'],
    'Kuwait' => ['5012 3456', '+965 5012 3456'],
    'Oman' => ['9212 3456', '+968 9212 3456'],
    'Pakistan, mobile' => ['0300-1234567', '+92 300 1234567'],
    'Pakistan, landline' => ['(042) 3512 3456', '+92 42 3512 3456'],
    'United Kingdom, mobile' => ['07700 900123', '+44 7700 900123'],
    'United Kingdom, landline' => ['020 7946 0958', '+44 (0)20 7946 0958'],
    'United States' => ['(415) 555-0100', '+1 415 555 0100'],
    'India' => ['098765 43210', '+91 98765 43210'],
    'Germany' => ['01512 3456789', '+49 1512 3456789'],
    'France' => ['06 12 34 56 78', '+33 6 12 34 56 78'],
    'China' => ['138 1234 5678', '+86 138 1234 5678'],
    'Denmark' => ['32 12 34 56', '+45 32 12 34 56'],
];

it('is the same number at home and from abroad', function (string $home, string $abroad) {
    $digits = (string) preg_replace('/\(0\)|\D+/', '', $abroad);

    expect(sameNumbers($home, $abroad))->toBeTrue()
        ->and(sameNumbers($home, '00'.$digits))->toBeTrue()
        ->and(sameNumbers($abroad, '00 '.$digits))->toBeTrue()
        // As some phones hand it over: the country's code without its +.
        ->and(sameNumbers($abroad, $digits))->toBeTrue()
        ->and(PhoneNumber::read($home)?->country)->toBeNull()
        ->and(PhoneNumber::read($abroad)?->key)->toBe(PhoneNumber::read($home)?->key);
})->with(HOME_AND_ABROAD);

it('finds a stored number under one of its keys, whichever way each was written', function (string $home, string $abroad) {
    $ways = [$home, $abroad, (string) preg_replace('/\(0\)|\D+/', '', $abroad)];
    foreach ($ways as $stored) {
        foreach ([$home, $abroad] as $called) {
            expect(PhoneNumber::read($called)?->keys())->toContain($called === $home && $stored === $ways[2] ? PhoneNumber::read($home)?->key : PhoneNumber::read($stored)?->key);
        }
    }
})->with(array_slice(HOME_AND_ABROAD, 0, 12));

it('keeps the numbers of two countries apart, also where they look alike at home', function (string $a, string $b, string $home) {
    expect(sameNumbers($a, $b))->toBeFalse()->and(sameNumbers($a, $home))->toBeTrue()->and(sameNumbers($b, $home))->toBeTrue();
})->with([
    ['+966 50 123 4567', '+971 50 123 4567', '050 123 4567'],
    ['+974 3312 3456', '+973 3312 3456', '3312 3456'],
    ['+965 9212 3456', '+968 9212 3456', '9212 3456'],
    ['+92 300 1234567', '+44 300 123 4567', '0300 1234567'],
    ['+92 300 1234567', '+1 300 123 4567', '0300 1234567'],
]);

it('is another number when one digit is', function () {
    expect(sameNumbers('050 123 4567', '+966 50 123 4568'))->toBeFalse()
        ->and(sameNumbers('0300 1234567', '+92 301 1234567'))->toBeFalse()
        ->and(sameNumbers('3312 3456', '+974 3312 3457'))->toBeFalse();
});

it('reads Arabic and Urdu digits', function () {
    expect(sameNumbers('٠٥٠ ١٢٣ ٤٥٦٧', '+966 50 123 4567'))->toBeTrue()->and(sameNumbers('۰۳۰۰ ۱۲۳۴۵۶۷', '+92 300 1234567'))->toBeTrue()
        ->and(PhoneNumber::read('+٩٦٦ ٥٠ ١٢٣ ٤٥٦٧')?->written())->toBe('+966501234567');
});

it('is written to compare with its country, or without one when none is known', function () {
    expect(PhoneNumber::read('00966 (0)50 123 4567')?->written())->toBe('+966501234567')
        ->and(PhoneNumber::read('966501234567')?->written())->toBe('+966501234567')
        ->and(PhoneNumber::read('050 123 4567')?->written())->toBe('501234567')
        ->and(PhoneNumber::read('0300-1234567')?->written())->toBe('3001234567')
        // Ten digits at home are no country and a number, though Oregon's code is the Emirates'.
        ->and(PhoneNumber::read('(971) 234-5678')?->written())->toBe('9712345678');
});

it('is no phone number when it is too short or none at all', function (?string $text) {
    expect(PhoneNumber::read($text))->toBeNull();
})->with([null, '', '12', '15', 'Omar', '000000', '+', 'bytes that are no text' => "\xB1\x31"]); // named: the byte itself would stand in the test's name and break the report of the whole run

it('reads a number that was dialled from America or Australia', function (string $home, string $abroad) {
    $digits = (string) preg_replace('/\(0\)|\D+/', '', $abroad);
    expect(sameNumbers('0011 '.$digits, $abroad))->toBeTrue()->and(sameNumbers('0011 '.$digits, $home))->toBeTrue();
    // From America only where it can't be a number at home.
    if (strlen($digits) >= 11) {
        expect(sameNumbers('011 '.$digits, $abroad))->toBeTrue()->and(sameNumbers('011 '.$digits, $home))->toBeTrue()
            ->and(PhoneNumber::read('011 '.$digits)?->written())->toBe(PhoneNumber::read($abroad)?->written());
    }
})->with(HOME_AND_ABROAD);

it('leaves the numbers at home that begin with 011 as they are', function (string $home, string $abroad) {
    expect(PhoneNumber::read($home)?->country)->toBeNull()->and(sameNumbers($home, $abroad))->toBeTrue();
})->with([
    'Riyadh' => ['011 234 5678', '+966 11 234 5678'],
    'Delhi' => ['011 2345 6789', '+91 11 2345 6789'],
    'Leeds' => ['0113 496 0123', '+44 113 496 0123'],
]);

it('compares the last of two numbers that stand in one field, and takes no country from the first', function (string $both, string $last) {
    expect(PhoneNumber::read($both)?->country)->toBeNull()->and(sameNumbers($both, $last))->toBeTrue();
})->with([
    'with their country' => ['+92 300 1234567, +92 321 7654321', '+92 321 7654321'],
    'one of them abroad' => ['+966 50 123 4567 / 0321 7654321', '0321 7654321'],
    'after 011' => ['011 234 5678 / 0321 7654321', '+92 321 7654321'],
    'after 00' => ['0092 300 1234567 0092 321 7654321', '+92 321 7654321'],
]);

it('takes a country from the longest number there is', function () {
    expect(PhoneNumber::read('+49 1512 34567890 1')?->country)->toBe('49')->and(PhoneNumber::read('+49 1512 34567890 12')?->country)->toBeNull();
});
