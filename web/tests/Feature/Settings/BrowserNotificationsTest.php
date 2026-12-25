<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Support\SettingsContext;
use App\Livewire\ActivityBell;
use App\Models\User;
use App\Services\Accounts\SettingsIndex;
use App\Services\Accounts\SettingsRegistry;
use App\Services\ActivityFeed;
use App\Services\BrowserNotifications;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * PARITY 95 on the console: Settings › Notifications shows the bell's new items as the browser's own notifications
 * while a console tab is open, as the apps' Notifications do (Show notifications, Play sounds, Quiet hours, Notify me
 * about, Send a test notification). Off until the person turns it on; per person; the page asks its browser.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
});

afterEach(fn () => Carbon::setTestNow());

/** A signed-in person with browser notifications as given. */
function browserNotifyPerson(array $settings = []): User
{
    $user = Fx::user(['name' => 'Ayesha Khan', 'consent_seen_at' => now()]);
    foreach ($settings as $key => $value) {
        BrowserNotifications::set($user, $key, $value);
    }
    test()->actingAs($user, 'web');
    SettingsContext::forget();

    return $user;
}

/** One item of the bell, as the server makes them. */
function browserNotifyItem(User $user, string $kind, string $title): void
{
    app(ActivityFeed::class)->post($user, $kind, $title, 'Open it to read.', null, 'heroicon-o-document-text');
}

it('starts off, keeps each setting per person, and refuses what isn\'t one', function () {
    $user = browserNotifyPerson();
    expect(BrowserNotifications::settings($user))->toBe(['kinds' => array_fill_keys(array_keys(BrowserNotifications::KINDS), true),
        'on' => false, 'sounds' => true, 'quiet' => false, 'from' => '22:00', 'to' => '07:00']);

    $user->forceFill(['console_preferences' => ['shell' => ['style' => 'dark']]])->save();
    expect(BrowserNotifications::set($user, 'on', true))->toBeTrue()
        ->and(BrowserNotifications::set($user, 'from', '23:15'))->toBeTrue()
        ->and(BrowserNotifications::set($user, 'from', '25:00'))->toBeFalse()
        ->and(BrowserNotifications::set($user, 'to', '7:00'))->toBeFalse()
        ->and(BrowserNotifications::set($user, 'on', 'yes'))->toBeFalse()
        ->and(BrowserNotifications::set($user, 'volume', true))->toBeFalse()
        ->and(BrowserNotifications::setKind($user, 'sharing', false))->toBeTrue()
        ->and(BrowserNotifications::setKind($user, 'recording', false))->toBeFalse();

    $fresh = $user->fresh();
    expect(BrowserNotifications::settings($fresh)['on'])->toBeTrue()
        ->and(BrowserNotifications::settings($fresh)['from'])->toBe('23:15')
        ->and(BrowserNotifications::settings($fresh)['kinds']['sharing'])->toBeFalse()
        ->and($fresh->console_preferences['shell'])->toBe(['style' => 'dark'])
        ->and(BrowserNotifications::settings(Fx::user())['on'])->toBeFalse();
});

it('sorts the bell\'s items into the apps\' kinds', function () {
    expect(BrowserNotifications::kindOf('transcript_ready'))->toBe('transcription')
        ->and(BrowserNotifications::kindOf('transcript_failed'))->toBe('transcription')
        ->and(BrowserNotifications::kindOf('views_ready'))->toBe('enhancement')
        ->and(BrowserNotifications::kindOf('notes_ready'))->toBe('enhancement')
        ->and(BrowserNotifications::kindOf('upload_failed'))->toBe('uploads')
        ->and(BrowserNotifications::kindOf('device_paired'))->toBe('account')
        ->and(BrowserNotifications::kindOf('storage_alert'))->toBe('usage')
        ->and(BrowserNotifications::kindOf('budget_reached'))->toBe('usage')
        ->and(BrowserNotifications::kindOf('shared_with_you'))->toBe('sharing')
        ->and(BrowserNotifications::kindOf('upgrade_approved'))->toBe('plan_payments')
        ->and(BrowserNotifications::kindOf('plan_ended'))->toBe('plan_payments')
        ->and(BrowserNotifications::kindOf('server_problem'))->toBe('other')
        ->and(BrowserNotifications::kindOf(null))->toBe('other');
});

it('hands the page the newest unread items of the kinds that are on, nothing while off', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $user = browserNotifyPerson();
    browserNotifyItem($user, 'transcript_ready', 'Transcript ready: Call with Bilal');
    expect(BrowserNotifications::fresh($user))->toBeNull();

    BrowserNotifications::set($user, 'on', true);
    BrowserNotifications::set($user, 'quiet', true);
    BrowserNotifications::setKind($user, 'sharing', false);
    Carbon::setTestNow(now()->subMinutes(11));
    browserNotifyItem($user, 'upload_failed', 'An old upload');
    Carbon::setTestNow(now()->addMinutes(11));
    browserNotifyItem($user, 'shared_with_you', 'Shared with you: Weekly call');
    browserNotifyItem($user, 'device_paired', 'New device: Galaxy S25');
    $user->notifications()->where('data->title', 'like', '%Galaxy%')->update(['read_at' => now()]);
    browserNotifyItem(Fx::user(), 'transcript_ready', 'Someone else\'s');

    $fresh = BrowserNotifications::fresh($user->fresh());
    $first = $user->notifications()->where('data->title', 'like', '%Bilal%')->firstOrFail();
    expect($fresh['now'])->toBe(now()->toIso8601ZuluString())
        ->and($fresh['sounds'])->toBeTrue()
        ->and($fresh['quiet'])->toBe(['from' => '22:00', 'to' => '07:00'])
        // Not the old one, the read one, the kind turned off or another person's.
        ->and(array_column($fresh['items'], 'title'))->toBe(['Transcript ready: Call with Bilal'])
        ->and($fresh['items'][0])->toBe(['tag' => 'el-'.$first->id.'-'.now()->toIso8601ZuluString(), 'at' => now()->toIso8601ZuluString(), 'kind' => 'transcription',
            'title' => 'Transcript ready: Call with Bilal', 'body' => 'Open it to read.', 'url' => route('notices.open', ['notification' => $first->id], absolute: false)]);
});

it('says names as they were typed: the page gets text in JSON, never markup', function () {
    $user = browserNotifyPerson(['on' => true]);
    browserNotifyItem($user, 'transcript_ready', 'Transcript ready: <b>Ali & Sons</b>');

    expect(BrowserNotifications::fresh($user->fresh())['items'][0]['title'])->toBe('Transcript ready: <b>Ali & Sons</b>');
    $this->getJson(route('notices.browser'))->assertOk()->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('items.0.title', 'Transcript ready: <b>Ali & Sons</b>');
});

it('answers the page\'s check with the person\'s own items while on, null while off, and nobody signed out', function () {
    $other = browserNotifyPerson(['on' => true]);
    browserNotifyItem($other, 'transcript_ready', 'Transcript ready: Not yours');
    $user = browserNotifyPerson();
    browserNotifyItem($user, 'transcript_ready', 'Transcript ready: Call with Bilal');

    $off = $this->get(route('notices.browser'))->assertOk();
    expect($off->getContent())->toBe('null')
        ->and($off->headers->get('Cache-Control'))->toContain('no-store');

    BrowserNotifications::set($user, 'on', true);
    $this->getJson(route('notices.browser'))->assertOk()->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.title', 'Transcript ready: Call with Bilal');

    // The script's address is the route's.
    expect(route('notices.browser', absolute: false))->toBe('/notices/browser')
        ->and(file_get_contents(resource_path('views/filament/browser-notify-script.blade.php')))->toContain("const url = '/notices/browser';");

    app('auth')->forgetGuards();
    $this->app['session']->flush();
    $this->getJson(route('notices.browser'))->assertUnauthorized();
});

it('puts the script on the console\'s pages only while they are on, and leaves the bell as it was', function () {
    browserNotifyPerson();
    expect((string) $this->get('/app')->assertOk()->getContent())->not->toContain('window.elBrowserNotify')
        ->and(Livewire::test(ActivityBell::class)->html())->toContain('wire:poll.30s')->not->toContain('keep-alive');

    browserNotifyPerson(['on' => true]);
    expect(substr_count((string) $this->get('/app')->assertOk()->getContent(), 'window.elBrowserNotify = read'))->toBe(1)
        ->and(Livewire::test(ActivityBell::class)->html())->not->toContain('keep-alive')->not->toContain('notices/browser');
});

it('shows the browser\'s rows on Settings › Notifications, greyed out while off', function () {
    browserNotifyPerson();
    $html = (string) $this->get('/app/settings/notifications')->assertOk()->getContent();
    expect($html)->toContain('id="setting-notifications.enabled"')->toContain('In this browser, while the console is open.')
        ->toContain('No notifications in quiet hours. They still wait in the bell.')
        ->toContain('Notify me about')->toContain('Send a test notification')
        ->toContain('A transcript is ready, or could not be made.')
        ->toMatch('~id="setting-notifications.sounds"[^>]*aria-checked="true"[^>]*\s+aria-disabled="true"~')
        ->toMatch('~id="el-notifications.quiet_from" type="time"[^>]*value="22:00"[^>]*disabled~')
        ->toContain('Email me about');
    foreach (array_keys(BrowserNotifications::KINDS) as $kind) {
        expect($html)->toContain('id="setting-notifications.kind.'.$kind.'"');
    }
    // Turning them on asks the browser first; off is a plain switch.
    expect($html)->toContain('x-on:click="turnOn()"')->toContain('Notification.requestPermission()');
});

it('saves each row from Settings, starts them in the tab when turned on, and resets them with the page', function () {
    $user = browserNotifyPerson();
    Livewire::test(EditProfile::class, ['subpage' => 'notifications'])
        ->call('setBrowserNotify', 'on', true)->assertReturned(true)
        ->call('setBrowserNotify', 'quiet', true)->assertReturned(true)
        ->call('setBrowserNotify', 'from', '21:30')->assertReturned(true)
        ->call('setBrowserNotify', 'from', 'late')->assertReturned(false)
        ->call('toggleNotifyKind', 'usage')
        ->call('toggleNotifyKind', 'nonsense');
    $settings = BrowserNotifications::settings($user->fresh());
    expect($settings['on'])->toBeTrue()->and($settings['quiet'])->toBeTrue()->and($settings['from'])->toBe('21:30')
        ->and($settings['kinds']['usage'])->toBeFalse()->and(array_keys($settings['kinds']))->toBe(array_keys(BrowserNotifications::KINDS));

    // Turned on, the script starts in this tab at once; turned off, nothing runs.
    $js = fn (bool $on): string => collect(Livewire::test(EditProfile::class, ['subpage' => 'notifications'])->call('setBrowserNotify', 'on', $on)->effects['xjs'] ?? [])
        ->pluck('expression')->implode("\n");
    expect($js(true))->toContain('window.elBrowserNotify = read')
        ->and($js(false))->not->toContain('elBrowserNotify');

    Livewire::test(EditProfile::class, ['subpage' => 'notifications'])->callAction('resetPage');
    expect(BrowserNotifications::settings($user->fresh())['on'])->toBeFalse()
        ->and($user->fresh()->console_preferences['browser_notifications'] ?? null)->toBeNull();
});

it('hands the items over in the reader\'s language, outside the console\'s panel as a real check is', function (string $language, string $title) {
    $user = browserNotifyPerson(['on' => true]);
    $user->forceFill(['console_preferences' => [...$user->console_preferences, 'shell' => ['app_language' => $language]]])->save();
    app(ActivityFeed::class)->post($user, 'transcript_ready', ActivityFeed::line('Transcript ready'), 'Call with Bilal', null, 'heroicon-o-document-text');
    Filament::setCurrentPanel(null);
    app()->setLocale('en');

    $this->getJson(route('notices.browser'))->assertOk()->assertJsonPath('items.0.title', $title)->assertJsonPath('items.0.body', 'Call with Bilal');
})->with(['Urdu' => ['ur', 'ٹرانسکرپٹ تیار ہے'], 'English' => ['en', 'Transcript ready']]);

it('says whether the test notification showed', function () {
    browserNotifyPerson(['on' => true]);
    Livewire::test(EditProfile::class, ['subpage' => 'notifications'])->call('browserTestShown', true)->assertNotified(__('Test notification sent'));
    Livewire::test(EditProfile::class, ['subpage' => 'notifications'])->call('browserTestShown', false)
        ->assertNotified(__('The browser didn\'t show it. Allow notifications for this site in your browser.'));
});

it('finds the rows in Settings search, in English and in Urdu', function () {
    browserNotifyPerson();
    $ids = fn (string $q): array => array_map(fn (array $hit): string => (string) $hit['entry']['id'],
        (new SettingsIndex(SettingsRegistry::entries()))->search($q)['settings']);
    expect($ids('quiet hours'))->toContain('notifications.quiet')
        ->and($ids('browser notifications'))->toContain('notifications.enabled')
        ->and($ids('test notification'))->toContain('notifications.test');
    app()->setLocale('ur');
    expect($ids('خاموش'))->toContain('notifications.quiet');
    app()->setLocale('en');
});

it('reads the page in Urdu, the apps\' words where they have them', function () {
    $desktop = json_decode((string) file_get_contents(base_path('../desktop/src/i18n/ur.json')), true);
    $web = json_decode((string) file_get_contents(base_path('lang/ur.json')), true);
    $shared = ['Show notifications', 'Play sounds', 'Quiet hours', 'Notify me about', 'Send a test notification', 'Test notification sent', 'Quiet hours from', 'Quiet hours to'];
    foreach (BrowserNotifications::KINDS as [$title, $description]) {
        $shared[] = $title;
        $shared[] = $description;
    }
    foreach ($shared as $key) {
        expect($web[$key] ?? null)->toBe($desktop[$key], $key);
    }
    app()->setLocale('ur');
    expect(__('settings_context.quiet_from'))->toBe($desktop['settings_context.quiet_from'])
        ->and(__('settings_context.quiet_to'))->toBe($desktop['settings_context.quiet_to'])
        ->and(__('In this browser, while the console is open.'))->toBe('اس براؤزر میں، جب تک کنسول کھلا ہو۔');
    app()->setLocale('en');
});

it('runs the page\'s script in Node: once each, quiet hours, permission, sounds', function () {
    $result = Process::path(base_path())->timeout(60)->run(['node', '--test', 'tests/js/browser-notify.test.mjs']);
    expect($result->successful())->toBeTrue($result->output().$result->errorOutput());
});
