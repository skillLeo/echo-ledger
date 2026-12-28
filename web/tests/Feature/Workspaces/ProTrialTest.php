<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\SignUpSettings;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Filament\Support\SettingsContext;
use App\Mail\EmailCodeMail;
use App\Mail\TrialEndedMail;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\SignUp;
use App\Services\ActivityFeed;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Trials;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Services\Staff\Customers;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| PR-H06: a 7-day free Pro trial for every new account, once per person (email address or Google account), with no
| payment details. It shows its days left, ends by itself onto Free (the hourly run tells the person), a plan bought
| meanwhile wins, and staff see who is on it.
*/

uses(ApiClient::class);

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
    Mail::fake();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    Plan::query()->where('key', 'pro')->update(['on_offer' => true, 'price_pkr' => 2999]);
});

afterEach(fn () => Carbon::setTestNow());

function trialSignUp(string $email, ?string $googleId = null): User
{
    $user = app(SignUp::class)->create(['name' => 'Hira Baig', 'email' => $email, 'password' => Str::password(40), 'google_id' => $googleId], emailVerified: true, via: $googleId !== null ? 'google' : 'code', acceptedTerms: true);
    app(Entitlements::class)->forget();

    return $user->fresh();
}

function trialWorkspace(User $user): Workspace
{
    return Workspace::query()->findOrFail($user->current_workspace_id);
}

it('gives a new account 7 days of Pro on its own workspace, with no payment and its own plan kept', function () {
    Carbon::setTestNow(now()->startOfSecond());
    $user = trialSignUp('hira@example.test');
    $workspace = trialWorkspace($user);

    expect($workspace->plan_id)->toBe(Plan::defaultPlan()->id)
        ->and($workspace->trial_ends_at?->toDateTimeString())->toBe(now()->addDays(7)->toDateTimeString())
        ->and(app(Entitlements::class)->plan($workspace->id)->key)->toBe('pro')
        ->and(app(Entitlements::class)->paidPlan($workspace->id)->key)->toBe(Plan::defaultPlan()->key)
        ->and(app(Entitlements::class)->allows($workspace->id, $user->id, 'platform_transcription'))->toBeTrue()
        ->and(UpgradeRequest::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('event', 'trial_started')->where('user_id', $user->id)->exists())->toBeTrue()
        ->and(DB::table('notifications')->where('notifiable_id', $user->id)->where('data', 'like', '%plan_trial%')->exists())->toBeTrue();
    // Only hashes are kept: the address itself is nowhere in the claims.
    expect(DB::table('trial_claims')->where('user_id', $user->id)->count())->toBe(1)
        ->and(json_encode(DB::table('trial_claims')->get()))->not->toContain('hira');
});

it('starts the trial from the console sign-up too', function () {
    Filament::setCurrentPanel('app');
    $page = Livewire::test(Register::class)->fillForm(['email' => 'zara@example.test'])->call('authenticate');
    $code = null;
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code): bool {
        $code = $mail->code;

        return true;
    });
    $page->fillForm(['code' => $code])->call('authenticate')->assertSet('step', Login::STEP_PROFILE)
        ->fillForm(['name' => 'Zara Khan', 'accept_terms' => true, 'adult' => true])->call('authenticate')->assertHasNoFormErrors();

    $user = User::query()->where('email', 'zara@example.test')->firstOrFail();
    expect(Trials::endsAt(trialWorkspace($user)))->not->toBeNull()
        ->and(app(Entitlements::class)->plan($user->current_workspace_id)->key)->toBe('pro');
});

it('gives the trial once per person: the same address (any case, plus part or Gmail dots) or Google account starts on Free', function (string $first, string $again) {
    $user = trialSignUp($first);
    expect(Trials::endsAt(trialWorkspace($user)))->not->toBeNull();
    // The account is deleted for good; its address may sign up again, without a second trial.
    $user->workspaces()->each(fn (Workspace $w) => $w->delete());
    $user->delete();

    $again = trialSignUp($again);
    expect(trialWorkspace($again)->trial_ends_at)->toBeNull()
        ->and(app(Entitlements::class)->plan($again->current_workspace_id)->key)->toBe(Plan::defaultPlan()->key);
})->with([
    'same address' => ['hira@example.test', 'hira@example.test'],
    'other case' => ['hira@example.test', 'HIRA@Example.test'],
    'plus part' => ['hira@example.test', 'hira+again@example.test'],
    'gmail dots' => ['hira.baig@gmail.com', 'hirabaig@googlemail.com'],
]);

it('gives no second trial to a Google account, whatever its address', function () {
    $first = trialSignUp('first@example.test', 'google-sub-1');
    $other = trialSignUp('second@example.test', 'google-sub-1x');
    expect(Trials::endsAt(trialWorkspace($other)))->not->toBeNull();
    $first->workspaces()->each(fn (Workspace $w) => $w->delete());
    $first->delete();

    $again = trialSignUp('third@example.test', 'google-sub-1');
    expect(trialWorkspace($again)->trial_ends_at)->toBeNull();

    // A Google account linked later to an account that had a trial counts too.
    $linked = trialSignUp('fourth@example.test');
    $linked->forceFill(['google_id' => 'google-sub-4'])->save();
    app(Trials::class)->linkGoogle($linked);
    expect(app(Trials::class)->claimed('someone-else@example.test', 'google-sub-4'))->toBeTrue();
});

it('gives no trial while it is switched off on Admin › Sign-up or in the config', function () {
    app(SettingsRepository::class)->set(Trials::SETTING, false);
    expect(trialWorkspace(trialSignUp('off@example.test'))->trial_ends_at)->toBeNull();

    app(SettingsRepository::class)->set(Trials::SETTING, null);
    config(['echoledger.site.trial.live' => false]);
    expect(trialWorkspace(trialSignUp('config-off@example.test'))->trial_ends_at)->toBeNull();
    // Nothing was claimed: once it is on again, these people still have their trial to come.
    expect(DB::table('trial_claims')->count())->toBe(0);
});

it('lets the staff switch the trial on and off on Admin › Sign-up', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');

    Livewire::test(SignUpSettings::class)->assertSee('Free Pro trial for 7 days')->assertSet('data.trial', true)
        ->set('data.trial', false)->call('save');
    expect(app(Trials::class)->on())->toBeFalse();
});

it('shows the days left in the console and to the apps', function () {
    $user = trialSignUp('days@example.test');
    // Past the welcome screen.
    $user->forceFill(['consent_seen_at' => now()])->save();
    $this->actingAs($user, 'web');
    Filament::setCurrentPanel('app');

    Carbon::setTestNow(now()->addDays(2)->addHour());
    SettingsContext::forget();
    $html = (string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent();
    expect($html)->toContain('data-plan-trial')->toContain('Free trial')->toContain('5 days left')
        ->toContain('After your trial you are on Free again. Then recordings older than 30 days move to Trash; we email you 3 days before')
        ->toContain('Upgrade to Pro');

    $device = Fx::device($user);
    $payload = $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()->json('plan');
    expect($payload['key'])->toBe('pro')->and($payload['trial']['days_left'])->toBe(5)->and($payload['trial']['after'])->toBe('free');
});

it('ends by itself onto Free: the plan stops at the minute, the hourly run tells the person once', function () {
    $user = trialSignUp('ends@example.test');
    $workspace = trialWorkspace($user);

    Carbon::setTestNow(now()->addDays(7)->addMinute());
    app(Entitlements::class)->forget();
    // Before the run: Free already applies.
    expect(app(Entitlements::class)->plan($workspace->id)->key)->toBe('free')
        ->and(app(Entitlements::class)->allows($workspace->id, $user->id, 'views'))->toBe(Plan::free()->allows('views'));

    $this->artisan('echoledger:end-trials')->expectsOutputToContain('1 trial(s) ended.')->assertSuccessful();
    expect(trialWorkspace($user)->trial_ended_at)->not->toBeNull()
        ->and(trialWorkspace($user)->plan_id)->toBe(Plan::free()->id)
        ->and(AuditEvent::query()->where('event', 'trial_ended')->exists())->toBeTrue();
    Mail::assertQueued(TrialEndedMail::class, fn (TrialEndedMail $mail): bool => $mail->hasTo('ends@example.test') && $mail->plan === 'Free' && $mail->trialPlan === 'Pro');
    expect(DB::table('notifications')->where('notifiable_id', $user->id)->where('data', 'like', '%has ended%')->exists())->toBeTrue();

    // Once only.
    $this->artisan('echoledger:end-trials')->expectsOutputToContain('0 trial(s) ended.');
    Mail::assertQueued(TrialEndedMail::class, 1);
});

it('runs every hour from the scheduler', function () {
    $events = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command);
    expect($events->contains(fn (?string $c): bool => str_contains((string) $c, 'echoledger:end-trials')))->toBeTrue();
});

it('lets a person on the trial buy Pro: a move up from Free, and the plan bought wins over the trial', function () {
    $user = trialSignUp('buyer@example.test');
    $workspace = trialWorkspace($user);

    $request = app(UpgradeRequests::class)->create($user, $workspace->id, 'pro', null);
    expect($request->status)->toBe(UpgradeRequest::PENDING)->and($request->direction)->toBe(UpgradeRequest::HIGHER)
        ->and($request->amount_due_pkr)->toBe(2999);
    app(UpgradeRequests::class)->approve($request, Fx::superAdmin(), 'pro', now()->addMonth());
    app(Entitlements::class)->forget();
    expect(app(Entitlements::class)->paidPlan($workspace->id)->key)->toBe('pro')
        ->and(app(Entitlements::class)->trialEndsAt($workspace->id))->toBeNull();

    // At the trial's end the plan bought stays, and nobody is told the trial ended.
    Carbon::setTestNow(now()->addDays(8));
    $this->artisan('echoledger:end-trials')->assertSuccessful();
    app(Entitlements::class)->forget();
    expect(app(Entitlements::class)->plan($workspace->id)->key)->toBe('pro');
    Mail::assertNotQueued(TrialEndedMail::class);
});

it('shows staff who is on the trial, and whose trial ended', function () {
    $on = trialSignUp('on-trial@example.test');
    $this->travel(8)->days();
    $off = trialSignUp('later@example.test');
    $this->travelBack();
    $this->travel(9)->days();
    $never = Fx::user();
    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListCustomers::class)->filterTable('trial', 'on')
        ->assertCanSeeTableRecords([$off])->assertCanNotSeeTableRecords([$on, $never]);
    Livewire::test(ListCustomers::class)->filterTable('trial', 'ended')
        ->assertCanSeeTableRecords([$on])->assertCanNotSeeTableRecords([$off, $never]);
    Livewire::test(ListCustomers::class)->assertSee('Trial, 6 days left')->assertSee('Trial ended');
});

it('posts its notices under one kind that opens Plan & billing', function () {
    expect(ActivityFeed::KINDS)->toContain(ActivityFeed::PLAN_TRIAL);
});

it('keeps the trial plan\'s days while it runs, and every recording when it ends (Free warns before anything goes)', function () {
    Plan::query()->where('key', 'free')->update(['retention_days' => 30, 'retention_from' => now()->subYear()]);
    Plan::query()->where('key', 'pro')->update(['retention_days' => 365, 'retention_from' => now()->subYear()]);
    // The console's general days out of the way: the plan's own days decide.
    app(SettingsRepository::class)->set('retention_days', 365);
    $user = trialSignUp('keeps@example.test');
    $old = Fx::session($user, null, ['created_at' => now()->subDays(40)]);
    $recent = Fx::session($user, null, ['created_at' => now()->subDays(10)]);

    // During the trial: Pro's 365 days, so a 40-day-old recording stays (Free's 30 would move it).
    retentionMovesEverything();
    $this->artisan('recordings:retention')->assertSuccessful();
    expect(CaptureSession::withTrashed()->withoutGlobalScopes()->whereKey($old->id)->value('deleted_at'))->toBeNull();

    // The trial ends: nothing goes at once; the 40-day-old one is only warned about first.
    Carbon::setTestNow(now()->addDays(7)->addMinute());
    $this->artisan('echoledger:end-trials')->assertSuccessful();
    app(SettingsRepository::class)->set('retention.dry_run', false);
    CaptureSession::query()->withoutGlobalScopes()->update(['retention_warned_at' => null]);
    $this->artisan('recordings:retention')->assertSuccessful();
    foreach ([$old, $recent] as $session) {
        expect(CaptureSession::withTrashed()->withoutGlobalScopes()->whereKey($session->id)->value('deleted_at'))->toBeNull();
    }
    expect(CaptureSession::query()->withoutGlobalScopes()->whereKey($old->id)->value('retention_warned_at'))->not->toBeNull()
        ->and(CaptureSession::query()->withoutGlobalScopes()->whereKey($recent->id)->value('retention_warned_at'))->toBeNull();
    Mail::assertQueued(TrialEndedMail::class, fn (TrialEndedMail $mail): bool => $mail->days === 30);
});

it('keys its hashes with their own stable key, so a new app key does not forget who had a trial', function () {
    config(['echoledger.hash_key' => 'trial-hash-key-for-tests']);
    $user = trialSignUp('stable@example.test');
    expect(DB::table('trial_claims')->where('user_id', $user->id)->value('digest'))->toBe(hash_hmac('sha256', 'email:stable@example.test', 'trial-hash-key-for-tests'));

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    expect(app(Trials::class)->claimed('stable@example.test'))->toBeTrue();

    // Without one, the app key (as before).
    config(['echoledger.hash_key' => null]);
    expect(Trials::hashKey())->toBe((string) config('app.key'));
});

it('reads the Trial column with each row of Customers, not once a row', function () {
    $on = trialSignUp('row-one@example.test');
    $never = Fx::user();
    $rows = CustomerResource::getEloquentQuery()->whereKey([$on->id, $never->id])->get()->keyBy('id');

    DB::flushQueryLog();
    DB::enableQueryLog();
    expect(app(Customers::class)->trialLine($rows[$on->id]))->toBe('Trial, 7 days left')
        ->and(app(Customers::class)->trialLine($rows[$never->id]))->toBeNull()
        ->and(DB::getQueryLog())->toBe([]);
});
