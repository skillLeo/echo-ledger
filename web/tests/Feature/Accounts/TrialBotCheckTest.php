<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\SignUpSettings;
use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Mail\EmailCodeMail;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\SignUp;
use App\Services\CredentialVault;
use App\Services\Entitlements\Trials;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/account_helpers.php';

/*
 * The free trial is not open to scripts (the pre-launch audit's S0). While the anti-bot check (Cloudflare Turnstile) is
 * on, a new account gets the trial only when its sign-up passed the check (the web sign-up page, or an app that sends
 * the check's answer) or came through Google; an account made through the API with no answer starts on Free, its one
 * trial still unclaimed. At most so many trials a day start from one network (Admin › Sign-up, 3 unless set), whatever
 * the check. Without the check's keys the trial starts as before (the deploy's preflight fails then in production).
 */

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
    Mail::fake();
    Http::preventStrayRequests();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    Plan::query()->where('key', 'pro')->update(['on_offer' => true, 'price_pkr' => 2999]);
    app(CredentialVault::class)->put('turnstile', 'site_key', '0x4AAAA-site');
    app(CredentialVault::class)->put('turnstile', 'secret_key', '0x4AAAA-secret');
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
});

/** The code of the newest email sent to [$email]. */
function botCheckCode(string $email): string
{
    $code = null;
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use ($email, &$code): bool {
        if ($mail->hasTo($email)) {
            $code = $mail->code;
        }

        return true;
    });

    return (string) $code;
}

/** A new account made through the API from [$ip], as an app or a script makes one: its code, then its name and the Terms. */
function botCheckApiSignUp(object $test, string $email, ?string $turnstile = null, string $ip = '203.0.113.7'): User
{
    $device = ['name' => 'S25 Ultra', 'platform' => 'android', 'app_version' => '1.6.0', 'os_version' => '16', 'install_id' => 'install-'.bin2hex(random_bytes(4))];
    $test->withServerVariables(['REMOTE_ADDR' => $ip]);
    $test->postJson('/api/auth/code', array_filter(['email' => $email, 'turnstile' => $turnstile]))->assertStatus(202);
    $token = (string) $test->postJson('/api/auth/code/verify', ['email' => $email, 'code' => botCheckCode($email), ...$device])->assertOk()->json('sign_up_token');
    $test->postJson('/api/auth/sign-up', ['sign_up_token' => $token, 'name' => 'Hira Baig', 'accept_terms' => true, ...$device])->assertCreated();

    return User::query()->where('email', $email)->firstOrFail();
}

function botCheckOnTrial(User $user): bool
{
    return Trials::endsAt(Workspace::query()->find($user->fresh()->current_workspace_id)) !== null;
}

it('starts an account a script makes with no anti-bot answer on Free, its one trial still unclaimed', function () {
    $user = botCheckApiSignUp($this, 'script.one@example.test');

    expect(botCheckOnTrial($user))->toBeFalse()
        ->and(DB::table('trial_claims')->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(AuditEvent::query()->where('event', 'trial_started')->exists())->toBeFalse();
});

it('gives the trial to a sign-up that passed the check: an app that sends the answer, and the web sign-up page', function () {
    expect(botCheckOnTrial(botCheckApiSignUp($this, 'app.person@example.test', turnstile: 'good-answer')))->toBeTrue();

    Filament::setCurrentPanel('app');
    $page = Livewire::test(Register::class)->fillForm(['email' => 'web.person@example.test'])->call('authenticate')->assertSet('step', Login::STEP_HUMAN)
        ->set('data.turnstile', 'good-answer')->call('authenticate')->assertSet('step', Login::STEP_CODE);
    $page->fillForm(['code' => botCheckCode('web.person@example.test')])->call('authenticate')->assertSet('step', Login::STEP_PROFILE)
        ->fillForm(['name' => 'Zara Khan', 'accept_terms' => true, 'adult' => true])->call('authenticate')->assertHasNoFormErrors();

    expect(botCheckOnTrial(User::query()->where('email', 'web.person@example.test')->firstOrFail()))->toBeTrue();
});

it('still gives the trial to a Google sign-up', function () {
    fakeGoogle('google-new-person', 'new.person@example.test', 'New Person');
    googleSignUp($this)->assertRedirect('/app');

    expect(botCheckOnTrial(User::query()->where('email', 'new.person@example.test')->firstOrFail()))->toBeTrue();
});

it('gives the trial as before while the anti-bot check is off', function () {
    app(SettingsRepository::class)->set('signup.turnstile', false);

    expect(botCheckOnTrial(botCheckApiSignUp($this, 'no.check@example.test')))->toBeTrue();
});

it('starts at most so many trials a day from one network, then Free; another network still gets one, and the next day this one', function () {
    app(SettingsRepository::class)->set(Trials::PER_IP_SETTING, 2);
    $first = botCheckApiSignUp($this, 'one@example.test', 'good-answer');
    $second = botCheckApiSignUp($this, 'two@example.test', 'good-answer');
    $third = botCheckApiSignUp($this, 'three@example.test', 'good-answer');
    $elsewhere = botCheckApiSignUp($this, 'four@example.test', 'good-answer', ip: '198.51.100.9');

    expect([botCheckOnTrial($first), botCheckOnTrial($second), botCheckOnTrial($third), botCheckOnTrial($elsewhere)])->toBe([true, true, false, true])
        // The third one's trial is not used up: the address had none.
        ->and(DB::table('trial_claims')->where('user_id', $third->id)->exists())->toBeFalse();

    $this->travel(25)->hours();
    expect(botCheckOnTrial(botCheckApiSignUp($this, 'five@example.test', 'good-answer')))->toBeTrue();
});

it('counts 3 trials a day from one network unless Admin › Sign-up says otherwise, and keeps the number staff give', function () {
    expect(app(Trials::class)->perIpDay())->toBe(3);

    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');
    Livewire::test(SignUpSettings::class)->assertSet('data.trials_per_ip_day', 3)
        ->set('data.trials_per_ip_day', 10)->call('save')->assertHasNoErrors();

    expect(app(Trials::class)->perIpDay())->toBe(10)
        ->and(app(SettingsRepository::class)->get(Trials::PER_IP_SETTING))->toBe(10);
});

/** The new account's own workspace. */
function botCheckOwn(User $user): Workspace
{
    return Workspace::query()->findOrFail($user->current_workspace_id);
}

it('gives the last trial of the day from one network to only one of two sign-ups at the same moment', function () {
    app(SettingsRepository::class)->set(Trials::PER_IP_SETTING, 1);
    $trials = app(Trials::class);
    [$first, $second] = [Fx::user(), Fx::user()];
    $started = [];
    // The second sign-up reaches the trial while the first is saving its claim, after the first passed the day's count.
    DB::listen(function (QueryExecuted $query) use (&$started, $trials, $second): void {
        if (! array_key_exists('second', $started) && str_contains(plainSql($query->sql), 'insert into trial_claims ')) {
            $started['second'] = null;
            $started['second'] = $trials->startFor($second, botCheckOwn($second), checked: true, ip: '203.0.113.9');
        }
    });
    $started['first'] = $trials->startFor($first, botCheckOwn($first), checked: true, ip: '203.0.113.9');

    expect($started)->toBe(['second' => false, 'first' => true])
        ->and(DB::table('trial_claims')->pluck('user_id')->all())->toBe([$first->id])
        ->and(botCheckOnTrial($second))->toBeFalse();
});

it('gives the day\'s place back when the claim fails, so the next sign-up from that network still gets the trial', function () {
    app(SettingsRepository::class)->set(Trials::PER_IP_SETTING, 1);
    $trials = app(Trials::class);
    $first = Fx::user(['email' => 'same.person@example.test']);
    // Another sign-up with the same address claims it between the check and the claim (the unique key refuses this one).
    $once = false;
    DB::listen(function (QueryExecuted $query) use (&$once, $first): void {
        if (! $once && str_contains($query->sql, 'trial_claims') && str_starts_with(strtolower($query->sql), 'select')) {
            $once = true;
            app(Trials::class)->remember(new User(['email' => $first->email]));
        }
    });

    expect($trials->startFor($first, botCheckOwn($first), checked: true, ip: '203.0.113.9'))->toBeFalse()
        ->and($trials->startFor($next = Fx::user(), botCheckOwn($next), checked: true, ip: '203.0.113.9'))->toBeTrue();
});

it('counts an IPv6 network by its /64 and an IPv4-mapped address as IPv4, so rotating addresses inside one gets no more trials', function () {
    app(SettingsRepository::class)->set(Trials::PER_IP_SETTING, 1);
    $trials = app(Trials::class);
    $start = fn (string $ip): bool => $trials->startFor($user = Fx::user(), botCheckOwn($user), checked: true, ip: $ip);

    expect($start('2001:db8:1:2::1'))->toBeTrue()
        ->and($start('2001:db8:1:2:ffff:eeee:dddd:cccc'))->toBeFalse()
        ->and($start('2001:db8:1:3::1'))->toBeTrue()
        ->and($start('203.0.113.20'))->toBeTrue()
        ->and($start('::ffff:203.0.113.20'))->toBeFalse()
        ->and($start('203.0.113.21'))->toBeTrue();
});
