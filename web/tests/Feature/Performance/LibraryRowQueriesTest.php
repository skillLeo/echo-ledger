<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Widgets\V2RecentRecordingsWidget;
use App\Models\CaptureSession;
use App\Services\InterfaceFlags;
use App\Services\RetentionPolicy;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The new Library's rows say "Audio · N days left" (RetentionPolicy::expiresAt), which needs to know whether a
| transcript of the recording is still being made. The list reads that for the whole page with its rows, so a page of
| recordings costs the same few queries however many rows it shows.
*/

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 11:42:00', 'UTC'));
    $this->owner = Fx::user();
    $this->device = Fx::device($this->owner);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

/** How many times [$render] asks about one recording's transcripts being made. */
function transcribingLookups(Closure $render): int
{
    $count = 0;
    DB::listen(function ($query) use (&$count): void {
        if (str_contains($query->sql, 'from `transcripts` where `capture_session_id` = ?') || str_contains($query->sql, 'from "transcripts" where "capture_session_id" = ?')) {
            $count++;
        }
    });
    $render();

    return $count;
}

it('reads which recordings are being transcribed once for the Library page and Home, not once a row', function () {
    foreach (range(1, 12) as $i) {
        Fx::session($this->owner, $this->device, ['title' => "Call {$i}", 'source_app' => SourceApp::PhoneCall, 'started_at' => Carbon::now()->subHours($i)]);
    }

    expect(transcribingLookups(fn () => Livewire::test(ListCaptureSessions::class)->html()))->toBe(0)
        ->and(transcribingLookups(fn () => Livewire::test(V2RecentRecordingsWidget::class)->html()))->toBe(0);
});

it('still gives no Trash countdown to a recording whose transcript is being made', function () {
    $done = Fx::session($this->owner, $this->device, ['title' => 'Done call', 'started_at' => Carbon::now()->subHour(), 'duration_ms' => 60_000]);
    Fx::transcript($done, 'Assalam o alaikum.');
    $busy = Fx::session($this->owner, $this->device, ['title' => 'Busy call', 'started_at' => Carbon::now()->subHours(2), 'duration_ms' => 60_000]);
    Fx::transcript($busy)->forceFill(['status' => TranscriptStatus::Processing, 'text' => null])->save();
    $expires = app(RetentionPolicy::class)->expiresAt($done->fresh());
    CaptureSession::query()->withoutGlobalScopes()->whereKey([$done->id, $busy->id])->update(['retention_warned_at' => $expires->copy()->subDays(3)]);
    Carbon::setTestNow($expires->copy()->subDays(3));

    $html = Livewire::test(ListCaptureSessions::class)->html();
    preg_match('~data-recording="'.$done->id.'".*?</time>~s', $html, $doneRow);
    preg_match('~data-recording="'.$busy->id.'".*?</time>~s', $html, $busyRow);

    expect($doneRow[0] ?? '')->toContain('data-days-left')
        ->and($busyRow[0] ?? '')->not->toBe('')->not->toContain('data-days-left')
        ->and(app(RetentionPolicy::class)->expiresAt($busy->fresh()))->toBeNull();
});
