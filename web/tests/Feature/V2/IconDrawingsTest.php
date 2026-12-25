<?php

declare(strict_types=1);

use App\Services\Projects\ProjectLooks;
use App\Support\IconDrawings;
use App\Support\IconsAndColours;
use Illuminate\Support\Facades\Blade;

/*
 * The shared list's icons as the console draws them (contract 2.0.0-ce): the server's file is tokens/icons/labels.json as
 * it is, so a project's 30 icons are the ones the apps draw, and a name the console doesn't know draws nothing (a mark
 * then draws its initials).
 */

it('reads the same file the apps\' icons are made from', function () {
    expect(file_get_contents(resource_path(IconsAndColours::FILE)))->toBe(file_get_contents(base_path('../tokens/icons/labels.json')));
});

it('draws every icon of the list, and all 30 a project takes, on the console\'s icon grid', function () {
    foreach (IconsAndColours::icons() as $name) {
        expect(IconDrawings::svg($name))->toBeString()->toContain('viewBox="0 0 24 24"')->toContain('stroke-width="1.75"')->toContain('data-icon="'.$name.'"')->toContain('<path d="');
    }
    expect(array_filter(ProjectLooks::ICONS, IconDrawings::isProjectIcon(...)))->toHaveCount(30);
});

it('draws nothing for a name it doesn\'t know, and never as a project\'s one the contract doesn\'t give projects', function (mixed $name) {
    expect(IconDrawings::isProjectIcon($name))->toBeFalse();
})->with(['', 'not-an-icon', '"><script>', null, 7, 'cat']);

it('turns over only the icons that point along the reading direction', function () {
    $flipped = array_filter(IconsAndColours::icons(), fn (string $name): bool => str_contains((string) IconDrawings::svg($name), 'v2-icon-flip'));
    expect($flipped)->not->toBeEmpty()
        ->and(array_filter($flipped, fn (string $name): bool => IconDrawings::drawing($name)['directional'] !== true))->toBe([])
        ->and(IconDrawings::svg('star'))->not->toContain('v2-icon-flip');
});

it('names each choice in the page\'s language and finds it by its name, English and Urdu words', function () {
    $en = collect(IconDrawings::projectChoices('en'))->keyBy('name');
    $ur = collect(IconDrawings::projectChoices('ur'))->keyBy('name');

    expect($en->keys()->all())->toBe(ProjectLooks::ICONS)->and($en['building-store']['label'])->toBe('shop')->and($ur['building-store']['label'])->toBe('دکان')
        ->and($en['building-store']['words'])->toContain('building store')->toContain('shop')->toContain('دکان')->toBe($ur['building-store']['words'])
        ->and($ur->every(fn (array $c): bool => preg_match('/\p{Arabic}/u', $c['label']) === 1))->toBeTrue();
});

it('is drawn by x-el.v2.list-icon, with its caller\'s class, or not at all', function () {
    expect(trim(Blade::render('<x-el.v2.list-icon name="star" class="v2-x" />')))->toBe(IconDrawings::svg('star', 'v2-x'))
        ->and(trim(Blade::render('<x-el.v2.list-icon name="not-an-icon" />')))->toBe('');
});
