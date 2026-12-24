<?php

declare(strict_types=1);

use App\Enums\SourceDevice;
use App\Filament\Widgets\SessionsChart;
use App\Filament\Widgets\SourceStatsOverview;
use App\Filament\Widgets\StorageOverview;

/*
 * The home page's numbers load after the page (lazy widgets). Until they come, each shows its cards as quiet blocks of
 * the final size and grid, and the recordings chart its card and plot, not a spinner in a short box, so nothing jumps when
 * the numbers arrive (C10 item 2).
 */

it('shows the home page\'s stats as cards of their final size while they load, never a spinner', function (string $widget, int $cards, int $lines, bool $heading) {
    $html = (new $widget)->placeholder()->render();

    expect(substr_count($html, 'fi-wi-stats-overview-stat el-wsk-card'))->toBe($cards)
        // A line under the number only where the final card has one (Transcribed has none).
        ->and(substr_count($html, 'el-wsk-desc'))->toBe($lines)
        ->and(str_contains($html, 'el-wsk-heading'))->toBe($heading)
        // The box takes the cards' own height, and still tells a screen reader it is loading.
        ->and($html)->toContain('height: auto')->toContain('role="status"')->toContain('aria-busy="true"')
        ->not->toContain('class="fi-loading-placeholder"')->not->toContain('fi-loading-indicator')->not->toContain('animate-spin');
})->with([
    'sources, transcribed and this month' => [SourceStatsOverview::class, count(SourceDevice::cases()) + 2, count(SourceDevice::cases()) + 1, false],
    'storage, under its heading' => [StorageOverview::class, 2, 2, true],
]);

it('shows the recordings chart as its card, heading and plot of the final height while it loads, never a spinner', function () {
    $chart = new SessionsChart;
    $html = $chart->placeholder()->render();

    expect($html)->toContain('el-csk-head')
        // The plot is at most as tall as the chart (twice as wide as tall below that), with a quiet bar for each of its 14 days.
        ->toContain('class="el-csk-plot" style="--el-csk-most: '.(new ReflectionProperty(SessionsChart::class, 'maxHeight'))->getValue($chart).'"')
        ->and(substr_count($html, 'el-csk-bar'))->toBe(14)
        ->and($html)->toContain('height: auto')->toContain('role="status"')->toContain('aria-busy="true"')
        ->not->toContain('class="fi-loading-placeholder"')->not->toContain('fi-loading-indicator')->not->toContain('animate-spin');
});
