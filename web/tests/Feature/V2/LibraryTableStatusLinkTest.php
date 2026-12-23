<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * BW-22: in the Library's Table view a finished recording shows no status (only a status that needs the person is
 * shown), and that empty cell was still the row's link: a link without words on every finished row (axe link-name) and
 * a Tab stop on nothing. The empty cell is no link now; a status that shows stays a link, as the rest of the row.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
});

/** The cells of the Status column in [$html], each with whether it is a link and its words. */
function statusCells(string $html): array
{
    preg_match_all('~<td\b[^>]*\bfi-ta-cell-status["\s][^>]*>(.*?)</td>~s', $html, $cells);

    return array_map(fn (string $cell): array => [
        'link' => preg_match('~<a\b~', $cell) === 1,
        'words' => trim(preg_replace('/\s+/', ' ', strip_tags($cell))),
    ], $cells[1]);
}

it('makes no link of a finished recording\'s empty Status cell, and keeps one where a status shows', function () {
    $owner = Fx::user();
    Fx::session($owner, null, ['title' => 'Budget review', 'status' => SessionStatus::Completed, 'started_at' => now()->subHour()]);
    Fx::session($owner, null, ['title' => 'Rate call', 'status' => SessionStatus::Processing, 'started_at' => now()->subHours(2)]);
    $this->actingAs($owner, 'web');

    $cells = statusCells(Livewire::test(ListCaptureSessions::class)->call('setLibraryLayout', 'table')->html());

    expect($cells)->toHaveCount(2)
        ->and($cells[0])->toBe(['link' => false, 'words' => ''])
        ->and($cells[1]['link'])->toBeTrue()
        ->and($cells[1]['words'])->not->toBe('');
});
