<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\Login;
use App\Mail\EmailCodeMail;
use App\Mail\WelcomeMail;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\Welcome;
use App\Services\Entitlements\Trials;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The welcome email: once per account, to someone who made it themselves, queued for after the sign-up. An email code
 * or Google proves the address at once; a password sign-up is welcomed when the address is confirmed. Invited people
 * have their invitation instead. In the account's language, with the plan's own numbers, help and contact links,
 * a line on why it came, and nothing that tracks.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    Mail::fake();
});

function welcomeSignUp(string $email, string $via = 'code', ?string $language = null, ?WorkspaceInvitation $invitation = null): User
{
    return app(SignUp::class)->create(['name' => 'Hira Baig', 'email' => $email, 'password' => Str::password(40), 'google_id' => $via === 'google' ? 'g-'.Str::random(8) : null],
        $invitation, emailVerified: $via !== 'password', via: $via, acceptedTerms: true, language: $language);
}

/** The one welcome queued to [$email], rendered in its language. */
function welcomeHtml(string $email): string
{
    $html = null;
    Mail::assertQueued(WelcomeMail::class, function (WelcomeMail $mail) use ($email, &$html): bool {
        if ($mail->hasTo($email)) {
            $html = (string) $mail->render();
        }

        return true;
    });

    return (string) $html;
}

/** The welcome's words as a reader sees them, on one line, without the marks that keep a value's direction apart. */
function welcomeText(string $email): string
{
    $text = html_entity_decode(strip_tags(welcomeHtml($email)), ENT_QUOTES);

    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/\s+/u'], ['', ' '], $text));
}

it('welcomes a sign-up made with an email code at once, queued after the sign-up, in its language, and only once', function () {
    $user = welcomeSignUp('hira@example.test', language: 'ur');

    Mail::assertQueued(WelcomeMail::class, fn (WelcomeMail $mail): bool => $mail->hasTo('hira@example.test') && $mail->locale === 'ur' && $mail->afterCommit === true);
    expect(app(Welcome::class)->send($user->fresh()))->toBeFalse();
    event(new Verified($user->fresh()));

    Mail::assertQueuedCount(1);
    expect(AuditEvent::query()->where('user_id', $user->id)->where('event', Welcome::EVENT)->count())->toBe(1)
        ->and(welcomeHtml('hira@example.test'))->toContain('<html xmlns="http://www.w3.org/1999/xhtml" lang="ur" dir="rtl"')
        ->toContain(e(__('Welcome to :app', ['app' => 'EchoLedger'], 'ur')));
});

it('welcomes a Google sign-up at its first sign-in, in English unless the page was in Urdu', function () {
    welcomeSignUp('google.person@example.test', 'google');

    Mail::assertQueued(WelcomeMail::class, fn (WelcomeMail $mail): bool => $mail->hasTo('google.person@example.test') && $mail->locale === 'en');
});

it('welcomes a password sign-up only once its address is confirmed by the link', function () {
    $user = welcomeSignUp('password.person@example.test', 'password');
    Mail::assertNotQueued(WelcomeMail::class);

    $this->actingAs($user, 'web');
    $this->get(Filament::getPanel('app')->getVerifyEmailUrl($user))->assertRedirect();
    $this->get(Filament::getPanel('app')->getVerifyEmailUrl($user->fresh()))->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    Mail::assertQueued(WelcomeMail::class, 1);
});

it('welcomes an unconfirmed account when a sign-in code confirms its address', function () {
    $user = welcomeSignUp('unconfirmed@example.test', 'password');
    $user->forceFill(['has_password' => false])->save();
    Mail::assertNotQueued(WelcomeMail::class);

    $page = Livewire::test(Login::class)->fillForm(['email' => 'unconfirmed@example.test'])->call('authenticate')->assertHasNoFormErrors();
    $code = null;
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code): bool {
        $code = $mail->code;

        return true;
    });
    $page->fillForm(['code' => $code])->call('authenticate')->assertHasNoFormErrors();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    Mail::assertQueued(WelcomeMail::class, fn (WelcomeMail $mail): bool => $mail->hasTo('unconfirmed@example.test'));
});

it('does not welcome someone who came with an invitation, even when their address is confirmed later', function () {
    $owner = Fx::user();
    $workspace = Workspace::query()->findOrFail($owner->current_workspace_id);
    app(Invitations::class)->invite($workspace, $owner, 'invited@example.test', WorkspaceRole::Member);

    $guest = welcomeSignUp('invited@example.test', invitation: WorkspaceInvitation::query()->where('email', 'invited@example.test')->firstOrFail());
    event(new Verified($guest));

    expect($workspace->roleOf($guest))->toBe(WorkspaceRole::Member)
        ->and(app(Welcome::class)->send($guest))->toBeFalse();
    Mail::assertNotQueued(WelcomeMail::class);
});

it('states the plan with the plan\'s own numbers, and the trial while one runs', function () {
    Plan::defaultPlan()->forceFill(['monthly_minutes' => 123, 'storage_bytes' => 3 * 1024 ** 3])->save();
    Trials::plan()->forceFill(['monthly_minutes' => 1500, 'storage_bytes' => 50 * 1024 ** 3])->save();

    welcomeSignUp('trial@example.test');
    app(SettingsRepository::class)->set(Trials::SETTING, false);
    welcomeSignUp('free@example.test');
    welcomeSignUp('urdu@example.test', language: 'ur');

    $free = Plan::defaultPlan()->name;
    $pro = Trials::plan()->name;
    expect(welcomeText('trial@example.test'))->toContain("Your free 7-day {$pro} trial is on until")
        ->toContain('with 1,500 transcription minutes a month and 50 GB of storage. No payment needed.')
        ->and(welcomeText('free@example.test'))->toContain("You're on the {$free} plan, with 123 transcription minutes a month and 3 GB of storage.")
        ->not->toContain('trial')
        ->and(welcomeText('urdu@example.test'))->toContain("آپ {$free} پلان پر ہیں، جس میں ہر مہینے 123 ٹرانسکرپشن منٹ اور 3 GB اسٹوریج شامل ہیں۔");
});

it('leads to the apps, help and contact, says why it came, and has nothing that tracks', function () {
    welcomeSignUp('links@example.test');
    $html = welcomeHtml('links@example.test');
    $text = welcomeText('links@example.test');

    expect($html)->toContain('href="'.route('downloads').'"')->toMatch('/<a href="'.preg_quote(route('downloads'), '/').'" class="button button-primary"[^>]*>Get the apps<\/a>/')
        ->toContain('href="'.url('/app/help').'"')->toContain('href="'.route('site.contact').'"')
        ->toMatch('/<strong[^>]*>Get the apps<\/strong> for your phone and computer\./')
        ->toMatch('/<strong[^>]*>Record or upload<\/strong> your first call or meeting\./')
        ->toMatch('/<strong[^>]*>Ask about it<\/strong>: what was decided, who said what, what happens next\./')
        ->and($text)->toContain('Three steps to start:')->toContain('Questions? Help · Contact us')
        ->toContain('You get this email once, because you made an account with this address.')
        ->and($html)->not->toContain('utm_')->not->toContain('unsubscribe')
        ->and(substr_count($html, '<img'))->toBe(1)
        ->and($html)->toContain('mail-mark.png');
});
