<?php

declare(strict_types=1);

use App\Services\Madad\Pack\LikelyNames;

/*
 * The names in two alphabets that the first engine of a call is told. All names are invented.
 */

/** @return list<string> "source > target" of what is told */
function toldNames(?string $speaks, string $into, array $names, array $more = []): array
{
    $names = array_map(static fn (array $name): array => ['id' => 'n-1', 'kind' => 'person', ...$name], $names);

    return array_map(static fn (array $term): string => "{$term['source']} > {$term['target']}", LikelyNames::heard($names, $more, $speaks, $into, 9000));
}

it('tells no name with a day, a month, a price or a number word', function (string $name) {
    expect(toldNames('en', 'en', [['en' => $name], ['en' => 'Omar']]))->toBe(['Omar > Omar'])
        ->and(toldNames('en', 'en', [], [$name, 'Omar']))->toBe(['Omar > Omar']);
})->with(['Monday', 'June', 'April Johnson', 'Khalid Three', 'Half Price Store', 'Budget five thousand', 'مطعم سبعة', 'خالد شباط', 'منگل خان']);

it('looks at both sides of a name, and never tells one without the other', function () {
    $names = [['en' => 'Sitta Trading', 'ar' => 'ستة للتجارة'], ['en' => 'Omar', 'ar' => 'عمر']];

    expect(toldNames('en', 'ar', $names))->toBe(['Omar > عمر'])
        ->and(toldNames('ar', 'en', $names))->toBe(['عمر > Omar'])
        // Nobody knows yet what is spoken: every alphabet goes, but not this one.
        ->and(toldNames(null, 'ar', $names))->toBe(['Omar > عمر', 'عمر > عمر']);
});

it('tells every other name as it is, also one with a sign that no engine takes', function () {
    $names = ['Khalid Al Mansoori', 'Al-Noor Trading', "O'Brien", 'مي زيادة', 'رابعہ خان', 'Fa<r>ah'];

    expect(toldNames('en', 'en', array_map(static fn (string $name): array => ['en' => $name], $names)))
        ->toBe(array_map(static fn (string $name): string => "{$name} > {$name}", $names));
});
