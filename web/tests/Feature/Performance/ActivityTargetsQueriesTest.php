<?php

declare(strict_types=1);

use App\Filament\Pages\Activity;
use App\Models\CaptureSession;
use App\Services\ActivityFeed;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Activity makes an item a button only when it opens something: a recording's item while the recording is still in the
| Library (NoticeTargets). The page reads which of its recordings are still there once for the whole list.
*/

beforeEach(function () {
    Filament::setCurrentPanel('app');
});

/** How many times [$run] asks whether one recording is in the Library. */
function libraryChecks(Closure $run): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $count = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/^select exists\(select \* from [`"]capture_sessions[`"]/', $q['query']) === 1)->count();
    DB::disableQueryLog();

    return $count;
}

it('reads which recordings are still in the Library once for the whole Activity page', function () {
    $owner = Fx::user();
    foreach (range(1, 12) as $i) {
        app(ActivityFeed::class)->post($owner, 'transcript_ready', 'Transcript ready', "Call {$i}", Fx::session($owner, null, ['title' => "Call {$i}"]), 'heroicon-o-check-circle');
    }
    $this->actingAs($owner, 'web');

    expect(libraryChecks(fn () => $this->get(Activity::getUrl(panel: 'app'))->assertOk()))->toBe(0);
});

it('still makes a recording\'s item a button only while the recording is in the Library', function () {
    $owner = Fx::user();
    $kept = Fx::session($owner, null, ['title' => 'Kept call']);
    $gone = Fx::session($owner, null, ['title' => 'Gone call']);
    app(ActivityFeed::class)->post($owner, 'transcript_ready', 'Transcript ready', 'Kept call', $kept, 'heroicon-o-check-circle');
    app(ActivityFeed::class)->post($owner, 'transcript_ready', 'Transcript ready', 'Gone call', $gone, 'heroicon-o-check-circle');
    CaptureSession::query()->withoutGlobalScopes()->whereKey($gone->id)->delete();
    $ids = fn (string $body): string => (string) $owner->notifications()->get()->first(fn ($n): bool => str_contains(json_encode($n->data), $body))?->id;
    $this->actingAs($owner, 'web');

    $html = (string) $this->get(Activity::getUrl(panel: 'app'))->assertOk()->getContent();

    expect($html)->toContain('<button type="button" class="el-row el-row-btn" wire:click="open(\''.$ids('Kept call').'\')"')
        ->not->toContain('wire:click="open(\''.$ids('Gone call').'\')"');
});
