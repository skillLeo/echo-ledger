<?php

declare(strict_types=1);

use App\Enums\SourceDevice;
use App\Filament\Widgets\SourceStatsOverview;
use App\Filament\Widgets\StorageOverview;

/*
 * The home page's numbers load after the page (lazy widgets). Until they come, each shows its cards as quiet blocks of
 * the final size and grid, not a spinner in a short box, so nothing jumps when the numbers arrive (C10 item 2).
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
