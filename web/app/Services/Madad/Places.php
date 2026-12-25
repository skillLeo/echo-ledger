<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\CallRules;
use DateTimeImmutable;
use DateTimeZone;
use Locale;
use RuntimeException;

/**
 * The places our user can choose from for a person (docs/MADAD_API.md, MM-05): every country, and the cities of the list that
 * the days off and the prayer times also know (services/madad-days/data/cities.json; ours is a copy, and a test compares
 * them). A place is written as the call record writes one side of a call.
 *
 * @phpstan-type Place array{country: string, city?: string, tz?: string}
 * @phpstan-type Names array{en: string, ar: string, ur: string}
 */
final class Places
{
    private const LANGUAGES = ['en', 'ar', 'ur'];

    /** @var array{cities: array<string, array{country: string, zone: string, en: string, ar: string, ur: string}>, codes: array<int|string, ?string>}|null */
    private static ?array $data = null;

    /**
     * The place with its time zone; null when there is no such country, or the city is not known there. A country whose
     * clocks do not all show the same has no time zone without a city.
     *
     * @return Place|null
     */
    public static function find(?string $country, ?string $city = null): ?array
    {
        $known = $city === null ? null : self::data()['cities'][$city] ?? null;
        $country ??= $known['country'] ?? null;
        if ($country === null || ! in_array($country, self::data()['codes'], true) || ($city !== null && $country !== ($known['country'] ?? null))) {
            return null;
        }

        return array_filter(['country' => $country, 'city' => $city, 'tz' => $known['zone'] ?? self::clock($country)], is_string(...));
    }

    /**
     * What a page writes for the place, in all three languages.
     *
     * @param  Place  $place
     * @return array{country_names: Names, city_names?: Names}
     */
    public static function names(array $place): array
    {
        $names = ['country_names' => self::country($place['country'])];
        if (isset($place['city'])) {
            $names['city_names'] = self::city($place['city']);
        }

        return $names;
    }

    /**
     * Everything there is to choose from.
     *
     * @return array{cities: list<array{id: string, country: string, names: Names}>, countries: list<array{id: string, names: Names}>}
     */
    public static function all(): array
    {
        $countries = array_values(array_unique(array_filter(self::data()['codes'])));
        sort($countries);

        return [
            'cities' => array_map(static fn (string $id): array => ['id' => $id, 'country' => self::data()['cities'][$id]['country'], 'names' => self::city($id)], array_keys(self::data()['cities'])),
            'countries' => array_map(static fn (string $id): array => ['id' => $id, 'names' => self::country($id)], $countries),
        ];
    }

    /** The country whose code a phone number begins with ("+92 …", "0092 …"). A number without its country code says nothing. */
    public static function ofNumber(?string $number): ?string
    {
        $digits = CallRules::normalizeNumber($number);
        if ($digits === null || ! str_starts_with($digits, '+') || strlen($digits) < 9) {
            return null;
        }
        $digits = substr($digits, 1);
        for ($length = 4; $length > 0; $length--) {
            if (array_key_exists(substr($digits, 0, $length), self::data()['codes'])) {
                return self::data()['codes'][substr($digits, 0, $length)];
            }
        }

        return null;
    }

    /** The one time zone of a country, when all its clocks show the same in winter and in summer. */
    private static function clock(string $country): ?string
    {
        $zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country);
        $clocks = array_map(static function (string $zone): string {
            $offset = static fn (string $day): int => (new DateTimeZone($zone))->getOffset(new DateTimeImmutable(gmdate('Y').$day, new DateTimeZone('UTC')));

            return $offset('-01-15').' '.$offset('-07-15');
        }, $zones);

        return count(array_unique($clocks)) === 1 ? $zones[0] : null;
    }

    /** @return Names */
    private static function city(string $id): array
    {
        return array_intersect_key(self::data()['cities'][$id], array_flip(self::LANGUAGES));
    }

    /** @return Names */
    private static function country(string $id): array
    {
        return array_combine(self::LANGUAGES, array_map(static fn (string $language): string => (string) Locale::getDisplayRegion('-'.$id, $language), self::LANGUAGES));
    }

    /** @return array{cities: array<string, array{country: string, zone: string, en: string, ar: string, ur: string}>, codes: array<int|string, ?string>} the codes with null for numbers of no country */
    private static function data(): array
    {
        if (self::$data === null) {
            $codes = [];
            foreach (self::file('calling_codes')['codes'] as $country => $beginnings) {
                foreach (explode(' ', $beginnings) as $beginning) {
                    $codes[$beginning] = $country === 'none' ? null : $country;
                }
            }
            self::$data = ['cities' => array_column(self::file('cities')['cities'], null, 'id'), 'codes' => $codes];
        }

        return self::$data;
    }

    /** @return array<string, mixed> */
    private static function file(string $name): array
    {
        $path = dirname(__DIR__, 3)."/resources/madad/places/{$name}.json";
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : throw new RuntimeException("The list of places {$name} cannot be read.");
    }
}
