<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceDevice;
use App\Enums\WorkspaceRole;
use App\Filament\Pages\GetTheApps;
use App\Filament\Resources\CaptureSessions\Widgets\FirstDayWidget;
use App\Filament\Support\FirstDay;
use App\Filament\Support\SettingsContext;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\SignUp;
use App\Services\Entitlements\Entitlements;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The first day above the new Library, as the apps' Library has it (bugs/PARITY.md row 65): what EchoLedger is for,
 * Get started's steps ticked by what the server knows, and the sample recording.
 */

beforeEach(function () {
    Mail::fake();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
});

/** A new account, past the welcome screen, signed in. */
function firstDayNewcomer(string $email = 'hina@example.test'): User
{
    $user = app(SignUp::class)->create(['name' => 'Hina Qureshi', 'email' => $email, 'password' => Str::password(40)], emailVerified: true, via: 'code', acceptedTerms: true);
    app(Entitlements::class)->forget();
    $user->forceFill(['consent_seen_at' => now()])->save();
    // The same person the console sees, so what the test writes is what the widget reads; a second person in a test
    // starts a session of their own.
    $user = $user->fresh();
    test()->flushSession();
    test()->actingAs($user, 'web');
    SettingsContext::forget();

    return $user;
}

it('asks a newcomer what EchoLedger is for above the Library, with the steps and the sample, and decides it once', function () {
    $user = firstDayNewcomer();

    $this->get('/app/sessions')->assertOk()
        ->assertSee('data-first-day', false)->assertSee('Get started')->assertSee('aria-label="Hide Get started"', false)
        ->assertSee('What will you use EchoLedger for?')
        ->assertSeeInOrder(['Calls', 'WhatsApp, phone and Zoom calls', 'Meetings', 'Teams, Meet and Zoom meetings', 'Interviews', 'Practice, and get ready for the real one', 'Not now'])
        ->assertSeeInOrder(['Sign in your first device', 'To do', 'Make a test recording', 'To do', 'Explore a sample recording', 'To do'])
        ->assertDontSee('Practice an interview')
        ->assertSee('href="'.e(GetTheApps::getUrl()).'"', false)
        ->assertSee("\$dispatch('el-upload-pick')", false)
        // The sample is the apps' made-up call, in the page only.
        ->assertSee('Sample recording')->assertSee('WhatsApp call with Bilal · 1 min')
        ->assertSee('Both: check the website together on 14 January')
        ->assertSee(e("Great. I'll share the price list on Monday, and we check it together on the 14th."), false);

    expect(FirstDay::state($user->fresh()))->toBe(['eligible' => true, 'use' => null, 'sample' => false, 'hidden' => false])
        ->and(CaptureSession::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('never shows the first day to someone already using EchoLedger, even after they delete their recordings and sign out', function () {
    $user = firstDayNewcomer();
    $device = Fx::device($user);
    $recording = Fx::session($user, $device, ['title' => 'Old call']);

    $this->get('/app/sessions')->assertOk()->assertDontSee('data-first-day', false)->assertDontSee('What will you use EchoLedger for?');
    // Nothing is written for them when the page is drawn.
    expect($user->fresh()->console_preferences)->toBeNull();

    // Deleted (in Recently deleted) and signed out still count.
    $recording->delete();
    $device->signOut('self');
    $this->get('/app/sessions')->assertOk()->assertDontSee('data-first-day', false);
    Livewire::test(FirstDayWidget::class)->assertDontSee('Get started');

    // A device alone is enough too.
    $other = firstDayNewcomer('omar@example.test');
    Fx::device($other);
    $this->get('/app/sessions')->assertOk()->assertDontSee('data-first-day', false);
    expect(FirstDay::decide($other->fresh()))->toBeFalse();
});

it('keeps the answer, adds Practice an interview for interviews pointing to the apps, and Not now asks no more', function () {
    $user = firstDayNewcomer();
    FirstDay::decide($user);

    Livewire::test(FirstDayWidget::class)->call('answer', 'podcasts')->assertSee('What will you use EchoLedger for?');
    expect(FirstDay::state($user->fresh())['use'])->toBeNull();

    Livewire::test(FirstDayWidget::class)->call('answer', 'interviews')
        ->assertDontSee('What will you use EchoLedger for?')
        ->assertSeeInOrder(['Practice an interview', 'To do', 'Get the apps', 'Sign in your first device']);
    expect(FirstDay::state($user->fresh())['use'])->toBe('interviews');
    $this->get('/app/sessions')->assertOk()->assertSee('Practice an interview')->assertDontSee('What will you use EchoLedger for?');

    $skipper = firstDayNewcomer('bilal@example.test');
    FirstDay::decide($skipper);
    Livewire::test(FirstDayWidget::class)->call('notNow')->assertDontSee('What will you use EchoLedger for?')->assertDontSee('Practice an interview');
    expect(FirstDay::state($skipper->fresh())['use'])->toBe('skipped');
});

it('ticks each step from what the server knows and goes once every step is done', function () {
    $user = firstDayNewcomer();
    FirstDay::decide($user);
    FirstDay::answer($user, 'interviews');

    $device = Fx::device($user);
    Livewire::test(FirstDayWidget::class)->assertSeeInOrder(['Practice an interview', 'To do', 'Sign in your first device', 'Done', 'Make a test recording', 'To do']);

    Fx::session($user, $device, ['title' => 'First call']);
    AssistSession::query()->create(['workspace_id' => $user->current_workspace_id, 'user_id' => $user->id, 'mode' => 'fast', 'practice' => true,
        'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subMinutes(20), 'ended_at' => now()->subMinutes(10), 'seconds_used' => 600]);
    $widget = Livewire::test(FirstDayWidget::class)
        ->assertSeeInOrder(['Practice an interview', 'Done', 'Sign in your first device', 'Done', 'Make a test recording', 'Done', 'Explore a sample recording', 'To do']);

    // Closing the sample ticks the last step: the card goes.
    $widget->call('sampleSeen')->assertDontSee('Get started');
    expect(FirstDay::state($user->fresh())['sample'])->toBeTrue();
    $this->get('/app/sessions')->assertOk()->assertDontSee('data-first-day', false);
});

it('folds to one line while a file is on its way, and counts Upload as done then', function () {
    $user = firstDayNewcomer();
    FirstDay::decide($user);
    Livewire::test(FirstDayWidget::class)->assertSee('way: false, begun: false', false);

    Fx::session($user, null, ['title' => 'Site visit', 'origin' => CaptureSession::ORIGIN_IMPORTED, 'source_device' => SourceDevice::Web, 'status' => SessionStatus::Uploading]);
    // Drawn so at once, before the page's script says it (el-way): nothing jumps.
    $card = Livewire::test(FirstDayWidget::class)->assertSee('way: true, begun: true', false)->assertSee('1 of 3 done')->html();
    expect($card)->toMatch('/id="first-day-more"[^>]*\shidden\s*>/');
});

it('hides Get started for good with ×', function () {
    $user = firstDayNewcomer();
    $this->get('/app/sessions')->assertOk()->assertSee('data-first-day', false);

    Livewire::test(FirstDayWidget::class)->call('hide')->assertDontSee('Get started');
    expect(FirstDay::state($user->fresh())['hidden'])->toBeTrue();
    $this->get('/app/sessions')->assertOk()->assertDontSee('data-first-day', false);
});

it('keeps the first day off the small console and the classic Library, and leaves other preferences alone', function () {
    $owner = Fx::user();
    $team = Workspace::query()->findOrFail($owner->current_workspace_id);
    $member = firstDayNewcomer('sara@example.test');
    app(Workspaces::class)->addMember($team, $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $team->id, 'console_preferences' => ['shell' => ['style' => 'dark']]])->save();
    $this->actingAs($member->fresh(), 'web');

    $this->get('/app/sessions')->assertOk()->assertDontSee('data-first-day', false);
    Livewire::test(FirstDayWidget::class)->call('answer', 'calls')->call('hide');
    expect($member->fresh()->console_preferences)->toBe(['shell' => ['style' => 'dark']]);

    $newcomer = firstDayNewcomer('zara@example.test');
    $newcomer->forceFill(['console_preferences' => ['shell' => ['style' => 'dark']]])->save();
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], [], 'off');
    }
    $this->actingAs($newcomer->fresh(), 'web');
    $this->get('/app/sessions')->assertOk()->assertDontSee('data-first-day', false);

    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->get('/app/sessions')->assertOk()->assertSee('data-first-day', false);
    expect($newcomer->fresh()->console_preferences)->toBe(['shell' => ['style' => 'dark'], 'first_day' => ['eligible' => true]]);
});

it('reads the first day in Urdu', function () {
    FirstDay::decide(firstDayNewcomer());
    app()->setLocale('ur');
    // The name comes from the brand, held apart from the Urdu around it.
    expect(__('What will you use :brand for?', ['brand' => 'EchoLedger']))->toBe("آپ \u{2068}EchoLedger\u{2069} کس کام کے لیے استعمال کریں گے؟")
        ->and(__('Explore a sample recording'))->not->toBe('Explore a sample recording')
        ->and(__('Sign in your first device'))->toBe('اپنی پہلی ڈیوائس پر سائن اِن کریں');

    Livewire::test(FirstDayWidget::class)->assertSee(__('What will you use :brand for?', ['brand' => 'EchoLedger']))->assertSee(__('Hide Get started'))
        ->assertSee(__('WhatsApp call with Bilal · 1 min'))->assertDontSee('Make a test recording');
});
