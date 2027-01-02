<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Support\SettingsContext;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\SignUp;
use App\Services\Entitlements\Entitlements;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Home and the Library as the apps have them (bugs/PARITY.md, web rows): Home lists the last five recordings with Open
 * Library, and the new Library says how many days the free Pro trial has left.
 */

beforeEach(function () {
    Mail::fake();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    Plan::query()->where('key', 'pro')->update(['on_offer' => true, 'price_pkr' => 2999]);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
});

afterEach(fn () => Carbon::setTestNow());

/** A new account, past the welcome screen, signed in; on its free Pro trial while the trial is on. */
function homeParityPerson(string $email = 'sana@example.test'): User
{
    $user = app(SignUp::class)->create(['name' => 'Sana Malik', 'email' => $email, 'password' => Str::password(40)], emailVerified: true, via: 'code', acceptedTerms: true);
    app(Entitlements::class)->forget();
    $user->forceFill(['consent_seen_at' => now()])->save();
    test()->actingAs($user->fresh(), 'web');
    SettingsContext::forget();

    return $user->fresh();
}

it('lists the last five recordings on Home, newest first, each opening its page, with Open Library', function () {
    $user = homeParityPerson();
    $device = Fx::device($user);
    foreach (range(1, 6) as $i) {
        Fx::session($user, $device, ['title' => "Call number {$i}", 'started_at' => now()->subHours(10 - $i)]);
    }
    $binned = Fx::session($user, $device, ['title' => 'Binned call', 'started_at' => now()]);
    $binned->delete();
    $someoneElse = Fx::user();
    Fx::session($someoneElse, Fx::device($someoneElse), ['title' => 'Not their call', 'started_at' => now()]);
    $newest = $user->captureSessions()->where('title', 'Call number 6')->firstOrFail();

    $this->get('/app')->assertOk()
        ->assertSee('Recent recordings')->assertSee('Open Library')
        ->assertSeeInOrder(['Call number 6', 'Call number 5', 'Call number 4', 'Call number 3', 'Call number 2'])
        ->assertDontSee('Call number 1')->assertDontSee('Binned call')->assertDontSee('Not their call')
        ->assertSee('href="'.e(url('/app/sessions/'.$newest->id)).'"', false)
        ->assertSee('href="'.e(url('/app/sessions')).'"', false);
});

it('marks a failed recording on Home as the Library does, and leaves out a call still on the device', function () {
    Fx::fakeRecordingsDisk();
    $user = homeParityPerson();
    $device = Fx::device($user);
    $done = fn (string $title, int $hoursAgo, SessionStatus $status = SessionStatus::Completed) => Fx::session($user, $device, ['title' => $title,
        'started_at' => now()->subHours($hoursAgo), 'ended_at' => now()->subHours($hoursAgo)->addMinutes(3), 'status' => $status]);
    Fx::transcript($done('Finished call', 5));
    Fx::pendingRecording($done('Call with +92 300 1234567', 4, SessionStatus::Uploading), 'audio')->update(['upload_status' => UploadStatus::Failed, 'received_chunks' => []]);
    $done('Weekly sync', 3)->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Failed, 'error_code' => 'engine_error']);
    $done('WhatsApp call', 1, SessionStatus::Recording);

    $html = $this->get('/app')->assertOk()->getContent();

    expect($html)->toContain('Finished call')->toContain('Call with +92 300 1234567')->toContain('Weekly sync')
        ->not->toContain('WhatsApp call')
        ->and(substr_count($html, 'data-recent-status="failed"'))->toBe(2)
        ->and($html)->toContain('Transcription failed');
    $this->get('/app/sessions')->assertOk()->assertDontSee('WhatsApp call');
});

it('says where recordings will appear before there are any, and stays off the classic Home', function () {
    homeParityPerson();
    $this->get('/app')->assertOk()->assertSee('Your recordings appear here once you record a call or import a file.');

    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], [], 'off');
    }
    $this->get('/app')->assertOk()->assertDontSee('Recent recordings');
});

it('keeps Recent recordings from a member the console is closed to', function () {
    $owner = Fx::user();
    $team = Workspace::query()->findOrFail($owner->current_workspace_id);
    $member = Fx::user();
    app(Workspaces::class)->addMember($team, $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $team->id, 'consent_seen_at' => now()])->save();
    Fx::session($member, null, ['workspace_id' => $team->id, 'title' => 'Member call', 'started_at' => now()]);
    $this->actingAs($member->fresh(), 'web');

    $this->get('/app')->assertOk()->assertSee('Recent recordings')->assertSee('Member call');

    app(SettingsRepository::class)->set(ConsoleAccess::SETTING, false);
    $this->get('/app')->assertOk()->assertDontSee('Recent recordings')->assertDontSee('Member call');
});

it('says the free Pro trial\'s days left above the new Library, with See plans', function () {
    Carbon::setTestNow(now()->startOfSecond());
    homeParityPerson();

    $this->get('/app/sessions')->assertOk()->assertSee('7 days left in your free Pro trial')->assertSee('See plans')
        ->assertSee('data-trial-line="7"', false)->assertSee('href="'.e(EditProfile::settingsUrl('plan')).'"', false);

    Carbon::setTestNow(now()->addDays(6)->addHour());
    app(Entitlements::class)->forget();
    $this->get('/app/sessions')->assertOk()->assertSee('1 day left in your free Pro trial');
});

it('says nothing about a trial without one', function () {
    $user = homeParityPerson();
    Workspace::query()->whereKey($user->current_workspace_id)->update(['trial_ends_at' => null]);
    app(Entitlements::class)->forget();

    $this->get('/app/sessions')->assertOk()->assertDontSee('free Pro trial')->assertDontSee('data-trial-line', false);
});

it('reads the new lines in Urdu', function () {
    app()->setLocale('ur');
    expect(__('Recent recordings'))->toBe('حالیہ ریکارڈنگز')
        ->and(__('Open Library'))->toBe('لائبریری کھولیں')
        ->and(__('Your recordings appear here once you record a call or import a file.'))->toBe('کال ریکارڈ کرنے یا فائل امپورٹ کرنے کے بعد آپ کی ریکارڈنگز یہاں نظر آئیں گی۔')
        // Urdu wraps the number in invisible direction marks (B8).
        ->and(preg_replace('/[\x{2066}-\x{2069}]/u', '', trans_choice(':count day left in your free Pro trial|:count days left in your free Pro trial', 3, ['count' => 3])))->toBe('آپ کی مفت پرو آزمائش کے 3 دن باقی ہیں');
});
