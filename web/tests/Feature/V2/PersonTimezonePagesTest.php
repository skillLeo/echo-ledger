<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Filament\Support\RecordingRow;
use App\Filament\Support\V2RecordingRow;
use App\Services\Library\LibraryFacets;
use App\Services\SettingsRepository;
use App\Support\Formats;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The console shows each person's times in their own zone (with its summer time), and its date filters count their
 * days; without a zone, the site's. Timestamps stay in UTC.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-23 06:00:00', 'UTC'));
    app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
    Filament::setCurrentPanel('app');
    $this->owner = Fx::user(['timezone' => 'America/New_York']);
    $this->summer = Fx::session($this->owner, null, ['title' => 'Summer call', 'source_app' => SourceApp::Zoom, 'source_device' => SourceDevice::Desktop,
        'started_at' => Carbon::parse('2026-07-01 16:00:00', 'UTC'), 'ended_at' => Carbon::parse('2026-07-01 16:30:00', 'UTC')]);
    $this->winter = Fx::session($this->owner, null, ['title' => 'Winter call', 'source_app' => SourceApp::Zoom, 'source_device' => SourceDevice::Desktop,
        'started_at' => Carbon::parse('2026-01-15 16:00:00', 'UTC'), 'ended_at' => Carbon::parse('2026-01-15 16:30:00', 'UTC')]);
    // Now (06:00 UTC) is the 23rd in both zones; 02:00 UTC is the 23rd in Karachi but still the 22nd in New York.
    $this->early = Fx::session($this->owner, null, ['title' => 'Early call', 'source_app' => SourceApp::Zoom, 'source_device' => SourceDevice::Desktop,
        'started_at' => Carbon::parse('2026-12-23 02:00:00', 'UTC'), 'ended_at' => Carbon::parse('2026-12-23 02:10:00', 'UTC')]);
});

it('shows a recording\'s time in the person\'s zone, summer time included', function () {
    $this->actingAs($this->owner, 'web');

    expect(V2RecordingRow::for($this->summer->fresh())['full_time'])->toBe('1 July 2026, 12:00 PM')
        ->and(V2RecordingRow::for($this->winter->fresh())['full_time'])->toBe('15 January 2026, 11:00 AM')
        ->and(RecordingRow::for($this->summer->fresh())['full_time'])->toContain('12:00 PM')
        ->and(Formats::local('2026-07-01 16:00:00')?->format('H:i T'))->toBe('12:00 EDT')
        // Stored as it was: UTC.
        ->and($this->summer->fresh()->started_at->utc()->format('H:i'))->toBe('16:00');
});

it('shows the site\'s zone to a person who has none', function () {
    $this->owner->forceFill(['timezone' => null])->save();
    $this->actingAs($this->owner->fresh(), 'web');

    expect(V2RecordingRow::for($this->summer->fresh())['full_time'])->toBe('1 July 2026, 9:00 PM');
});

it('counts Today in the person\'s own day', function () {
    $today = ['date' => ['op' => 'is', 'values' => ['today']]];
    $facets = app(LibraryFacets::class);

    $this->actingAs($this->owner, 'web');
    expect($facets->matchingIds((int) $this->owner->current_workspace_id, $this->owner->id, $today))->not->toContain($this->early->id);

    $this->owner->forceFill(['timezone' => 'Asia/Karachi'])->save();
    $this->actingAs($this->owner->fresh(), 'web');
    expect($facets->matchingIds((int) $this->owner->current_workspace_id, $this->owner->id, $today))->toContain($this->early->id);
});

it('heads the recording page with the person\'s time', function () {
    $html = (string) $this->actingAs($this->owner, 'web')->get('/app/sessions/'.$this->summer->id)->assertOk()->getContent();

    expect($html)->toContain('12:00 PM')->not->toContain('9:00 PM');
});
