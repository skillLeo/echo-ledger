<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Services\ActionBadge;
use App\Services\ActivityFeed;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The bell and Activity's menu item show ActionBadge's number on every console page: one count of the person's unread
| notifications that need them, read once per request. The apps' badge (GET /api/badge) also says whether a failure
| is among them.
*/

/** The counts of the notifications that need the person [$run] makes (by their kind; the bell's list counts its own). */
function bellCountQueries(Closure $run): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $count = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/^select count\(\*\) as [`"]?aggregate[`"]? from [`"]notifications[`"].*viewData/', $q['query']) === 1)->count();
    DB::disableQueryLog();

    return $count;
}

/** Four notifications for [$user]: a failure, an upgrade reply, a finished transcript and a read limit notice. */
function bellNotices($user): void
{
    $feed = app(ActivityFeed::class);
    $feed->post($user, 'transcript_failed', 'Transcription failed', 'x', Fx::session($user), 'heroicon-o-exclamation-circle');
    $feed->post($user, 'upgrade_approved', 'You are on Pro now', 'x', null, 'heroicon-o-check-badge');
    $feed->post($user, 'transcript_ready', 'Transcript ready', 'x', Fx::session($user), 'heroicon-o-check-circle');
    $feed->post($user, 'budget_reached', 'Monthly limit reached', 'x', null, 'heroicon-o-exclamation-triangle');
    $user->notifications()->get()->first(fn ($n): bool => ActivityFeed::kindOf($n) === 'budget_reached')?->markAsRead();
}

it('counts the bell\'s number in one query, the same number as the apps\' badge', function () {
    $user = Fx::user();
    bellNotices($user);
    $badge = app(ActionBadge::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $count = $badge->count($user, 0);
    $queries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'notifications'))->count();
    DB::disableQueryLog();

    expect($queries)->toBe(1)
        ->and($count)->toBe(2)
        ->and($badge->badge($user, 0))->toBe(['count' => 2, 'label' => '2', 'tone' => 'danger']);
});

it('counts the bell\'s number once on a console page that shows it twice', function () {
    $user = Fx::user();
    bellNotices($user);
    $this->actingAs($user, 'web');

    expect(bellCountQueries(fn () => $this->get('/app/activity')->assertOk()))->toBe(1);
});

it('shows a notification read within the request in the number', function () {
    $user = Fx::user();
    bellNotices($user);
    $badge = app()->instance(ActionBadge::class, (new ActionBadge)->forRequest());
    expect($badge->count($user, 0))->toBe(2);

    $user->unreadNotifications()->get()->first(fn ($n): bool => ActivityFeed::kindOf($n) === 'transcript_failed')->markAsRead();
    expect($badge->count($user, 0))->toBe(1);

    app(ActivityFeed::class)->post($user, 'missed_recording', 'Call not recorded', 'x', null, 'heroicon-o-phone');
    expect($badge->count($user, 0))->toBe(2);

    $user->unreadNotifications()->get()->first(fn ($n): bool => ActivityFeed::kindOf($n) === 'missed_recording')->delete();
    expect($badge->count($user, 0))->toBe(1);
    app()->forgetInstance(ActionBadge::class);
});

it('shows a recording that starts or stops waiting within the request in the number', function () {
    $user = Fx::user();
    $workspace = (int) $user->current_workspace_id;
    $badge = app()->instance(ActionBadge::class, (new ActionBadge)->forRequest());
    expect($badge->count($user, $workspace))->toBe(0);

    [$kept, $discarded] = [Fx::session($user, null, ['status' => 'recording', 'ended_at' => now()]), Fx::session($user, null, ['status' => 'recording', 'ended_at' => now()])];
    expect($badge->count($user, $workspace))->toBe(2);

    $kept->update(['status' => SessionStatus::Uploading]);
    expect($badge->count($user, $workspace))->toBe(1);

    $discarded->delete();
    expect($badge->count($user, $workspace))->toBe(0);
    app()->forgetInstance(ActionBadge::class);
});

it('shows notifications changed many at once within the request in the number', function () {
    $user = Fx::user();
    $feed = app(ActivityFeed::class);
    $feed->post($user, 'missed_recording', 'Call not recorded', 'x', null, 'heroicon-o-phone');
    $user->notifications()->update(['data->viewData->missed_recording_id' => 'missed-1']);
    $badge = app()->instance(ActionBadge::class, (new ActionBadge)->forRequest());
    expect($badge->count($user, 0))->toBe(1);

    $feed->forgetMissedRecordings($user->id, ['missed-1']);
    expect($badge->count($user, 0))->toBe(0);
    app()->forgetInstance(ActionBadge::class);
});

it('gives code outside a request a bell number read afresh each time', function () {
    $user = Fx::user();
    bellNotices($user);
    $badge = app(ActionBadge::class);
    expect($badge->count($user, 0))->toBe(2);

    $user->unreadNotifications()->update(['read_at' => now()]);

    expect($badge->count($user, 0))->toBe(0);
});
