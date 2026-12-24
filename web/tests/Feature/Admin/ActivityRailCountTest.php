<?php

declare(strict_types=1);

use App\Filament\Pages\Activity;
use App\Livewire\Shell\Sidebar;
use App\Services\ActivityFeed;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Activity's Mark as read and Mark all as read change the "needs you" number on the rail at once, without another page
 * (BW-57): the page tells the rail to draw itself again, which reads the number again. In the classic sidebar and the
 * new frame, in English and Urdu.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
});

/** The person, in [$language], with two failures waiting on Activity, and the rail as their page draws it. */
function railCountStart(object $test, string $language, bool $frame): array
{
    if ($frame) {
        foreach (InterfaceFlags::UI_V2 as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
    }
    $user = Fx::user();
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    app(ActivityFeed::class)->post($user, 'transcript_failed', 'Transcription failed', 'Budget review', null, 'heroicon-o-exclamation-circle');
    app(ActivityFeed::class)->post($user, 'upload_failed', 'Upload failed', 'Call with Omar', null, 'heroicon-o-exclamation-circle');
    $test->actingAs($user->fresh(), 'web');
    app()->setLocale($language);

    return [$user->notifications()->pluck('id')->all(), Livewire::test(Sidebar::class)];
}

/** The number on the rail's Activity item (null when it shows none), checking its spoken label is in the page's language. */
function railCount(Testable $rail): ?int
{
    preg_match('~<a [^>]*href="'.preg_quote(Activity::getUrl(), '~').'"[^>]*>.*?</a>~s', $rail->html(), $item);
    expect($item)->not->toBeEmpty('the rail has Activity');
    if (! preg_match('~<span class="(?:v2-sr|el-sr)">([^<]*)</span>(\d+)</span>~', $item[0], $badge)) {
        return null;
    }
    expect(trim($badge[1]))->toBe(trim(__(', needs you:')));

    return (int) $badge[2];
}

it('lowers the rail\'s number when one item is marked as read, without another page', function (string $language, bool $frame) {
    [$ids, $rail] = railCountStart($this, $language, $frame);
    expect(railCount($rail))->toBe(2);

    Livewire::test(Activity::class)->call('markRead', $ids[0])->assertDispatched('refresh-sidebar');
    $rail->dispatch('refresh-sidebar');

    expect(railCount($rail))->toBe(1);
})->with([
    'English' => ['en', false],
    'Urdu' => ['ur', false],
    'English, new frame' => ['en', true],
    'Urdu, new frame' => ['ur', true],
]);

it('takes the rail\'s number away when everything is marked as read, without another page', function (string $language, bool $frame) {
    [, $rail] = railCountStart($this, $language, $frame);
    expect(railCount($rail))->toBe(2);

    Livewire::test(Activity::class)->callAction('markAllRead')->assertDispatched('refresh-sidebar');
    $rail->dispatch('refresh-sidebar');

    expect(railCount($rail))->toBeNull();
})->with([
    'English' => ['en', false],
    'Urdu' => ['ur', false],
    'English, new frame' => ['en', true],
    'Urdu, new frame' => ['ur', true],
]);

it('lowers the rail\'s number from an item\'s right-click Mark as read too', function () {
    [$ids, $rail] = railCountStart($this, 'en', true);
    expect(railCount($rail))->toBe(2);

    Livewire::test(Activity::class)->call('objectAction', 'activity', 'activity.markRead', $ids[0])->assertDispatched('refresh-sidebar');
    $rail->dispatch('refresh-sidebar');

    expect(railCount($rail))->toBe(1);
});

it('lowers the rail\'s number when an item is opened, whether it leads somewhere or not', function () {
    [$ids, $rail] = railCountStart($this, 'en', true);
    expect(railCount($rail))->toBe(2);

    Livewire::test(Activity::class)->call('open', $ids[0])->assertDispatched('refresh-sidebar');
    $rail->dispatch('refresh-sidebar');

    expect(railCount($rail))->toBe(1);
});

it('leaves the rail alone when the item is not the person\'s own', function () {
    [, $rail] = railCountStart($this, 'en', false);
    $other = Fx::user();
    app(ActivityFeed::class)->post($other, 'transcript_failed', 'Transcription failed', 'x', null, 'heroicon-o-exclamation-circle');

    Livewire::test(Activity::class)->call('markRead', (string) $other->notifications()->value('id'))->assertNotDispatched('refresh-sidebar');

    expect(railCount($rail))->toBe(2)->and($other->unreadNotifications()->count())->toBe(1);
});
