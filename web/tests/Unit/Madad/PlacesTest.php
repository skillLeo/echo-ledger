<?php

declare(strict_types=1);

use App\Services\Madad\Places;

/*
| Where a person can be (docs/MADAD_API.md, MM-05): countries, the cities that the prayer times know, and what the code at
| the beginning of a phone number says. The numbers here are invented.
*/

it('gives a place its time zone, and refuses one that does not exist', function (?string $country, ?string $city, ?array $place) {
    expect(Places::find($country, $city))->toBe($place);
})->with([
    'a city alone' => [null, 'karachi', ['country' => 'PK', 'city' => 'karachi', 'tz' => 'Asia/Karachi']],
    'a city with its country' => ['GB', 'london', ['country' => 'GB', 'city' => 'london', 'tz' => 'Europe/London']],
    'a city that has no summer time in a country that has' => ['US', 'phoenix', ['country' => 'US', 'city' => 'phoenix', 'tz' => 'America/Phoenix']],
    'a country with one clock' => ['SA', null, ['country' => 'SA', 'tz' => 'Asia/Riyadh']],
    'a country without a city of ours' => ['TR', null, ['country' => 'TR', 'tz' => 'Europe/Istanbul']],
    'a country with two zones that always show the same' => ['DE', null, ['country' => 'DE', 'tz' => 'Europe/Berlin']],
    'a country with many clocks' => ['US', null, ['country' => 'US']],
    'a country whose islands have another clock' => ['ES', null, ['country' => 'ES']],
    'a city of another country' => ['SA', 'karachi', null],
    'a city nobody knows' => ['PK', 'atlantis', null],
    'the name of a city in place of its id' => ['PK', 'Karachi', null],
    'no country' => [null, null, null],
    'a country that does not exist' => ['XX', null, null],
    'a country in small letters' => ['pk', null, null],
    'words in place of a country' => ['Pakistan', null, null],
    'nothing where the country stands' => ['', null, null],
    'the entry for numbers of no country' => ['none', null, null],
]);

it('reads the country from the beginning of a number, only when it is there', function (?string $number, ?string $country) {
    expect(Places::ofNumber($number))->toBe($country);
})->with([
    'Pakistan' => ['+92 300 0000000', 'PK'],
    'Pakistan with 00' => ['0092 300 0000000', 'PK'],
    'Saudi Arabia' => ['+966-50-000-0000', 'SA'],
    'the Emirates' => ['+971 (50) 000 0000', 'AE'],
    'Britain with its zero' => ['+44 (0)20 7946 0000', 'GB'],
    'the United States' => ['+1 212 555 0100', 'US'],
    'Canada shares the code' => ['+1 (416) 555-0100', 'CA'],
    'Jamaica too' => ['+1 876 555 0100', 'JM'],
    'a free number belongs to no country' => ['+1 800 555 0100', null],
    'Russia' => ['+7 912 000 00 00', 'RU'],
    'Kazakhstan shares the code' => ['+7 701 000 0000', 'KZ'],
    'a number as people at home write it' => ['0300 0000000', null],
    'the code without a plus' => ['923000000000', null],
    'a code that no country has' => ['+999 00000000', null],
    'too short for a number' => ['+92 300', null],
    'no number' => ['James', null],
    'nothing' => [null, null],
]);

it('has a name in three languages and a known time zone for every country and city', function () {
    $all = Places::all();
    expect(count($all['cities']))->toBeGreaterThanOrEqual(32)->and(count($all['countries']))->toBeGreaterThan(220);
    foreach ([...$all['cities'], ...$all['countries']] as $place) {
        expect(array_keys($place['names']))->toBe(['en', 'ar', 'ur']);
        foreach ($place['names'] as $name) {
            // Without its name the code itself would stand there.
            expect($name)->not->toBe('')->not->toBe($place['id']);
        }
    }
    foreach ($all['countries'] as $country) {
        expect(DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country['id']))->not->toBe([], $country['id']);
    }
    foreach ($all['cities'] as $city) {
        $place = Places::find($city['country'], $city['id']);
        expect(DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $city['country']))->toContain($place['tz']);
    }
    expect(Places::names(['country' => 'PK', 'city' => 'karachi', 'tz' => 'Asia/Karachi']))->toBe([
        'country_names' => ['en' => 'Pakistan', 'ar' => 'باكستان', 'ur' => 'پاکستان'],
        'city_names' => ['en' => 'Karachi', 'ar' => 'كراتشي', 'ur' => 'کراچی'],
    ])->and(Places::names(['country' => 'PK']))->toBe(['country_names' => ['en' => 'Pakistan', 'ar' => 'باكستان', 'ur' => 'پاکستان']]);
});

it('has the same cities as the days off and the prayer times', function () {
    $shared = dirname(__DIR__, 4).'/services/madad-days/data/cities.json';
    if (! is_dir(dirname($shared, 2))) {
        $this->markTestSkipped('The crate of the days off (MM-09a) is not here yet.');
    }

    expect(file_get_contents(dirname(__DIR__, 3).'/resources/madad/places/cities.json'))->toBe(file_get_contents($shared));
});
