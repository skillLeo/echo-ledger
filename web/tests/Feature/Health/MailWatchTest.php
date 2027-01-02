<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Mail\EmailCodeMail;
use App\Mail\VerifyEmailMail;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\ActivityFeed;
use App\Services\CredentialVault;
use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use App\Services\Health\MailWatch;
use App\Services\MailSettings;
use App\Services\SettingsRepository;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Support\PretendMailServer\PretendMailServer;

uses(ApiClient::class);

/*
| From 31 December 2026 on the site could send no mail for hours and nobody was told. Since then every mail that fails for a
| reason of the site, and a look at the mail server every five minutes, open one problem: a red line on every page of Admin
| and one item in the bell of the super admins (App\Services\Health\MailWatch). It ends by itself.
*/

const MAIL_WATCH_PASSWORD = 'Right-pass-8821';

beforeEach(function (): void {
    $this->travelTo(now()->startOfMinute());
    $this->server = new PretendMailServer;
    $this->env = null;
});

afterEach(function (): void {
    $this->server->stop();
    $this->env?->stop();
});

/**
 * The mail account of Settings → Email, at the pretended server.
 *
 * @param  array<string, mixed>  $other
 */
function mailWatchAccount(object $test, array $other = [], string $password = MAIL_WATCH_PASSWORD): void
{
    app(CredentialVault::class)->put(...[...MailSettings::VAULT, $password]);
    app(SettingsRepository::class)->setMany(['mail.host' => '127.0.0.1', 'mail.port' => $test->server->port, 'mail.encryption' => 'none',
        'mail.username' => PretendMailServer::USER, 'mail.from_address' => 'codes@pretend.internal', ...$other]);
    app(MailSettings::class)->apply();
}

/**
 * The mailbox of the .env, which is the alarms' own, at a second pretended server, or at [$port]. To be called before
 * mailWatchAccount(), as the .env is there before anybody saves anything.
 *
 * @param  array<string, mixed>  $other
 */
function mailWatchEnv(object $test, string $does = 'takes', ?int $port = null, array $other = []): void
{
    $test->env = $port === null ? new PretendMailServer($does) : null;
    config(['mail.default' => 'smtp', 'mail.from' => ['address' => 'alarms@pretend.internal', 'name' => 'Alarms'], 'mail.mailers.smtp' => ['transport' => 'smtp', 'scheme' => null, 'url' => null,
        'host' => '127.0.0.1', 'port' => $port ?? $test->env->port, 'username' => 'alarms@pretend.internal', 'password' => 'Alarm-pass-5', 'timeout' => null, 'local_domain' => 'echoledger.test', ...$other]]);
    app()->forgetInstance(MailSettings::class);
    app()->forgetInstance('mail.manager');
    Mail::clearResolvedInstances();
}

/** A problem of the server that an alarm is to tell of. Whether somebody was told. */
function mailWatchAlarm(string $key = 'backup'): bool
{
    return ErrorAlerts::problem($key, 'Something did not finish', [], AlarmKind::Backup);
}

/** One mail of the site, sent at once. Whether it went. */
function mailWatchSend(string $to = 'person@mailbox.internal'): bool
{
    try {
        Mail::to($to)->sendNow(new EmailCodeMail('123456', 'sign_in', 10));

        return true;
    } catch (TransportExceptionInterface) {
        return false;
    }
}

/** [$to] was refused with [$said], as the answer to [$asked], through the mailbox of the site. */
function mailWatchRefused(string $to, string $said, string $asked = 'RCPT TO:<p@mailbox.internal>'): void
{
    $number = (int) substr($said, 0, 3);
    $e = new UnexpectedResponseException("Expected response code \"250\" but got code \"{$number}\", with message \"{$said}\".", $number);
    $e->appendDebug("[2027-01-02T07:00:00.000000Z] > MAIL FROM:<codes@pretend.internal>\n[2027-01-02T07:00:00.000000Z] < 250 Ok\n[2027-01-02T07:00:00.000000Z] > {$asked}\n[2027-01-02T07:00:00.000000Z] < {$said}\n");
    app(MailWatch::class)->failed($e, MailSettings::mailbox((array) config('mail.mailers.smtp')), [$to]);
}

function mailWatchSince(): ?int
{
    return app(MailWatch::class)->since()?->getTimestamp();
}

function mailWatchLine(): ScheduledEvent
{
    return collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'echoledger:mail-check'));
}

/** So many minutes as the server lives them: in each the schedule asks whether the check is due, and runs it when it is. */
function mailWatchMinutes(object $test, int $minutes): void
{
    $line = mailWatchLine();
    foreach (range(1, $minutes) as $_) {
        $test->travel(1)->minutes();
        if ($line->filtersPass(app())) {
            Artisan::call('echoledger:mail-check');
        }
    }
}

/** @return array<int, mixed> the items of the bell about the server, of [$user] */
function mailWatchBell(User $user): array
{
    return $user->notifications()->get()->filter(fn ($item): bool => ActivityFeed::kindOf($item) === ActivityFeed::SERVER_PROBLEM)->values()->all();
}

function mailWatchPage(): Testable
{
    Filament::setCurrentPanel('admin');

    return Livewire::test(Settings::class)->set('activeTab', 'email');
}

function mailWatchTestMail(): TestAction
{
    return TestAction::make('sendTestEmail')->schemaComponent('email.smtp-actions', schema: 'form');
}

describe('a mail that could not be sent', function (): void {
    it('is a problem of the site when the site is the reason', function (string $does, array $account): void {
        $this->server->does($does);
        mailWatchAccount($this, $account);

        expect(mailWatchSend())->toBeFalse()->and(mailWatchSince())->toBe(now()->getTimestamp());
    })->with([
        'the sign-in is refused' => ['refuses', []],
        'the server hangs up at once' => ['busy', []],
        'the server hangs up in the middle of the sign-in' => ['drops', []],
        'there is no encryption' => ['plain', ['mail.encryption' => 'tls']],
        'nobody listens there' => ['takes', ['mail.port' => 1]],
        'the sender is refused' => ['sender', []],
        'the sender is refused, said only at the recipient' => ['sender-late', []],
        'the server wants a sign-in for the mail' => ['locked', []],
    ]);

    it('is a problem of the site when the server never answers', function (): void {
        $this->server->does('silent');
        mailWatchAccount($this);
        config(['mail.mailers.smtp.timeout' => 1]);

        expect(mailWatchSend())->toBeFalse()->and(mailWatchSince())->not->toBeNull();
    });

    it('is none when only this recipient or these words were refused', function (string $does): void {
        $admin = Fx::superAdmin();
        $this->server->does($does);
        mailWatchAccount($this);
        mailWatchMinutes($this, 1);

        foreach (range(1, 10) as $_) {
            expect(mailWatchSend())->toBeFalse()->and(mailWatchSend('Another@mailbox.internal'))->toBeFalse()->and(mailWatchSend('another@mailbox.internal'))->toBeFalse();
        }
        mailWatchMinutes($this, 10);

        expect(mailWatchSince())->toBeNull()->and(mailWatchBell($admin))->toBe([]);
        $this->actingAs($admin, 'web')->get('/admin')->assertOk()->assertDontSee('data-mail-problem', false);
    })->with(['nobody:550', 'nobody:553', 'nobody:554', 'nobody:450', 'words']);

    it('is a problem of the site once three different people were refused in a row: a limit, or a blocked account', function (string $asked, string $said): void {
        $admin = Fx::superAdmin();
        mailWatchAccount($this);
        $refused = fn (string $to) => mailWatchRefused($to, $said, $asked);
        // The same two again and again, then one more: only the third one says that it is not the address.
        foreach (range(1, 6) as $_) {
            $refused('one@mailbox.internal');
            $refused('two@mailbox.internal');
        }
        expect(mailWatchSince())->toBeNull();
        // A mail that went out between them begins the row anew.
        mailWatchSend('somebody@mailbox.internal');
        $refused('three@mailbox.internal');
        $refused('one@mailbox.internal');
        expect(mailWatchSince())->toBeNull();
        $refused('two@mailbox.internal');
        expect(mailWatchSince())->not->toBeNull();

        // A good sign-in says nothing about it; a mail that goes ends it.
        mailWatchMinutes($this, 11);
        expect(mailWatchSince())->not->toBeNull()->and(mailWatchBell($admin)[0]->getAttribute('resolved_at'))->toBeNull();
        $note = (string) json_encode(Cache::store('array')->get('alarms:mail'));
        expect($note)->not->toContain('mailbox.internal')->not->toContain('one@')->not->toContain($said);
        expect(mailWatchSend())->toBeTrue()->and(mailWatchSince())->toBeNull();
    })->with([
        ['RCPT TO:<p@mailbox.internal>', '451 4.7.1 Ratelimit exceeded'],
        ['RCPT TO:<p@mailbox.internal>', '550 5.4.5 Daily user sending quota exceeded'],
        ['RCPT TO:<p@mailbox.internal>', '554 5.7.1 Relay access denied'],
        ['.', '554 5.7.1 Outgoing mail from this account is disabled'],
        ['RCPT TO:<p@mailbox.internal>', '553 5.1.8 <codes@pretend.internal>: Domain of address does not exist'],
        ['RCPT TO:<p@mailbox.internal>', '550 Account blocked for spam'],
    ]);

    it('never takes wrong addresses for a problem of the site, however many people mistype theirs', function (string $said): void {
        mailWatchAccount($this);
        foreach (range(1, 12) as $i) {
            mailWatchRefused("person{$i}@mailbox.internal", $said);
        }

        expect(mailWatchSince())->toBeNull();
    })->with([
        '550 5.1.1 <person@mailbox.internal>: Recipient address rejected: User unknown in virtual mailbox table',
        '550-5.1.1 The email account that you tried to reach does not exist.',
        '553 5.1.2 <person@mailbox.internal>: Recipient address rejected: Domain not found',
        '450 4.1.2 <person@mailbox.internal>: Recipient address rejected: Domain not found',
        '501 5.1.3 Bad recipient address syntax',
        '552 5.2.2 Mailbox full',
        '450 4.2.0 <person@mailbox.internal>: Recipient address rejected: Greylisted',
        '550 No such user here',
        '550 Unknown user',
        '550 Requested action not taken: mailbox unavailable',
        '553 sorry, that address does not exist',
        '550 <person@mailbox.internal>: no such domain',
    ]);

    it('forgets who was refused after a day', function (): void {
        mailWatchAccount($this);
        $limit = '451 4.7.1 Ratelimit exceeded';
        mailWatchRefused('one@mailbox.internal', $limit);
        $this->travel(20)->hours();
        mailWatchRefused('two@mailbox.internal', $limit);
        $this->travel(5)->hours();
        mailWatchRefused('three@mailbox.internal', $limit);
        expect(mailWatchSince())->toBeNull();

        $this->travel(18)->hours();
        mailWatchRefused('four@mailbox.internal', $limit);
        expect(mailWatchSince())->not->toBeNull();
    });

    it('hears of it by the mails of the site themselves, and one mail to several people is one', function (): void {
        $this->server->does('limit');
        mailWatchAccount($this);
        foreach (range(1, 3) as $_) {
            try {
                Mail::to(['a@mailbox.internal', 'b@mailbox.internal', 'c@mailbox.internal'])->sendNow(new EmailCodeMail('123456', 'sign_in', 10));
            } catch (TransportExceptionInterface) {
            }
        }
        expect(mailWatchSince())->toBeNull();
        mailWatchSend('d@mailbox.internal');
        mailWatchSend('e@mailbox.internal');
        expect(mailWatchSince())->not->toBeNull();
    });

    it('tells a refused sender from a refused recipient by what the server says, wherever it says it', function (string $asked, string $said, bool $ours): void {
        mailWatchAccount($this);
        $number = (int) substr($said, 0, 3);
        $e = new UnexpectedResponseException("Expected response code \"250\" but got code \"{$number}\", with message \"{$said}\".", $number);
        $e->appendDebug("[2027-01-02T07:00:00.000000Z] > MAIL FROM:<codes@pretend.internal>\n[2027-01-02T07:00:00.000000Z] < 250 Ok\n[2027-01-02T07:00:00.000000Z] > {$asked}\n[2027-01-02T07:00:00.000000Z] < {$said}\n");

        app(MailWatch::class)->failed($e, MailSettings::mailbox((array) config('mail.mailers.smtp')));

        expect(mailWatchSince() !== null)->toBe($ours);
    })->with([
        ['RCPT TO:<person@mailbox.internal>', '553 5.7.1 <codes@pretend.internal>: Sender address rejected: not owned by user codes', true],
        ['RCPT TO:<person@mailbox.internal>', '550 Sender verify failed', true],
        ['.', '550 5.7.60 SMTP; Client does not have permissions to send as this sender', true],
        ['RCPT TO:<person@mailbox.internal>', '530 5.7.0 Authentication required', true],
        ['RCPT TO:<person@mailbox.internal>', '550 5.1.1 <person@mailbox.internal>: Recipient address rejected: User unknown in virtual mailbox table', false],
        ['RCPT TO:<sender@mailbox.internal>', '550 5.1.1 <sender@mailbox.internal>: User unknown', false],
        ['RCPT TO:<person@mailbox.internal>', '550 5.7.1 The recipient does not take mail from this sender', false],
        ['RCPT TO:<person@mailbox.internal>', '451 4.7.1 Greylisted, please try again later', false],
        ['DATA', '554 5.5.1 Error: no valid recipients', false],
        ['.', '552 5.3.4 Message size exceeds fixed limit', false],
    ]);

    it('is heard of whichever way it goes: at once, as plain text, through the queue, as a notification', function (Closure $send): void {
        $this->server->does('refuses');
        mailWatchAccount($this);
        try {
            $send(Fx::user(['email' => 'person@mailbox.internal']));
        } catch (TransportExceptionInterface) {
        }

        expect(mailWatchSince())->not->toBeNull();
    })->with([
        'at once' => [fn (User $to) => Mail::to($to)->sendNow(new EmailCodeMail('123456', 'sign_in', 10))],
        'as plain text' => [fn (User $to) => Mail::raw('Hello', fn ($mail) => $mail->to($to->email)->subject('Hello'))],
        'through the queue' => [fn (User $to) => Mail::to($to)->queue(new VerifyEmailMail('https://ledger.test/verify/1'))],
        'as a notification' => [fn (User $to) => $to->notify(new class extends Notification
        {
            public function via(): array
            {
                return ['mail'];
            }

            public function toMail(): MailMessage
            {
                return (new MailMessage)->line('Hello');
            }
        })],
    ]);

    it('is one problem however many fail: one line in the log, one item for each super admin, and it keeps the time of the first', function (): void {
        $admins = [Fx::superAdmin(), Fx::superAdmin()];
        $person = Fx::user();
        $said = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$said): void {
            $said[] = $line->message;
        });
        $this->server->does('refuses');
        mailWatchAccount($this);
        $began = now()->getTimestamp();
        foreach (range(1, 12) as $i) {
            mailWatchSend("person{$i}@mailbox.internal");
            mailWatchMinutes($this, 1);
        }

        expect(mailWatchSince())->toBe($began)
            ->and(array_count_values($said))->toBe(['The site cannot send mail.' => 1])
            ->and(mailWatchBell($person))->toBe([]);
        foreach ($admins as $admin) {
            expect(mailWatchBell($admin))->toHaveCount(1)
                ->and(ActivityFeed::payload(mailWatchBell($admin)[0]))->toMatchArray(['title' => 'EchoLedger cannot send mail', 'read' => false, 'resolved' => false, 'repeat_count' => 1]);
        }
    });

    it('never turns into another error, and never stops a page, when it cannot be written down', function (): void {
        $this->server->does('refuses');
        mailWatchAccount($this);
        config(['echoledger.alerts.cache_store' => 'no-such-store']);

        expect(mailWatchSend())->toBeFalse()->and(mailWatchSince())->toBeNull()->and(app(MailWatch::class)->due())->toBeFalse();
        $this->actingAs(Fx::superAdmin(), 'web')->get('/admin')->assertOk();
        $this->server->does('takes');
        expect(mailWatchSend())->toBeTrue();
    });
});

describe('the look at the mail server', function (): void {
    it('signs in and hangs up, and sends no mail', function (): void {
        mailWatchAccount($this);

        $this->artisan('echoledger:mail-check')->expectsOutputToContain('The mail server lets the site in.')->assertSuccessful();

        expect($this->server->asked())->toBe(['CONNECT', 'EHLO', 'AUTH', 'QUIT'])->and(mailWatchSince())->toBeNull();
    });

    it('opens the problem before anybody needs a mail: within six minutes, in Admin and in the bell', function (string $does): void {
        $admin = Fx::superAdmin();
        mailWatchAccount($this);
        config(['mail.mailers.smtp.timeout' => 1]);
        mailWatchMinutes($this, 7);
        expect(mailWatchSince())->toBeNull();

        // Somebody changes the password at the provider, or the server goes away.
        $this->server->does($does);
        mailWatchMinutes($this, 5);

        expect(mailWatchSince())->not->toBeNull()->and(mailWatchBell($admin))->toHaveCount(1);
        $this->actingAs($admin, 'web')->get('/admin')->assertOk()->assertSee('data-mail-problem', false);
        // The computer app asks each minute, so it has it in the sixth. It knows which page of the website puts it right.
        $item = fn (): array => collect($this->api(Fx::token(Fx::device($admin)))->getJson('/api/activity')->assertOk()->json('data'))->firstWhere('kind', 'server_problem');
        expect($item())->toMatchArray(['title' => 'EchoLedger cannot send mail', 'body' => 'Sign-up and password mails do not arrive. On the website: Admin, Settings, Email.',
            'resolved' => false, 'read' => false, 'opens' => 'mail_settings']);
        $this->server->does('takes');
        mailWatchMinutes($this, 6);
        expect($item())->toMatchArray(['resolved' => true])->not->toHaveKey('opens');
    })->with(['the wrong password' => ['refuses'], 'it hangs up' => ['busy']]);

    it('does not wait longer than it is told to for a server that never answers, and that is a problem too', function (): void {
        $this->server->does('silent');
        mailWatchAccount($this);
        $began = hrtime(true);

        app(MailWatch::class)->look(1);

        expect((hrtime(true) - $began) / 1e9)->toBeLessThan(4.0)->and(mailWatchSince())->not->toBeNull()->and(MailWatch::SECONDS)->toBe(10);
    });

    it('comes every five minutes, in the background, and only from the schedule', function (): void {
        mailWatchAccount($this);
        mailWatchMinutes($this, 30);

        expect($this->server->heard('CONNECT'))->toBe(6)->and($this->server->heard('MAIL'))->toBe(0);
        $line = mailWatchLine();
        expect($line->expression)->toBe('* * * * *')->and($line->runInBackground)->toBeTrue()->and($line->withoutOverlapping)->toBeTrue();
    });

    it('comes less often after three refusals in a row, so that nobody locks the mailbox', function (): void {
        $this->server->does('refuses');
        mailWatchAccount($this);
        $looks = [];
        foreach (range(1, 120) as $minute) {
            $before = $this->server->heard('CONNECT');
            mailWatchMinutes($this, 1);
            if ($this->server->heard('CONNECT') > $before) {
                $looks[] = $minute;
            }
        }

        expect($looks)->toBe([1, 6, 11, 41, 71, 101]);
        // Let in once: every five minutes again.
        $this->server->does('takes');
        mailWatchMinutes($this, 11);
        $this->server->forget();
        mailWatchMinutes($this, 10);
        expect($this->server->heard('CONNECT'))->toBe(2);
    });

    it('goes on every five minutes when the server is only away: that locks nothing', function (): void {
        $this->server->does('busy');
        mailWatchAccount($this);
        mailWatchMinutes($this, 30);

        expect($this->server->heard('CONNECT'))->toBe(6);
    });

    it('is never done twice at the same time', function (): void {
        mailWatchAccount($this);
        $other = Cache::store('array')->lock(MailWatch::LOOKING, 60);
        $other->get();

        app(MailWatch::class)->look();
        expect($this->server->asked())->toBe([]);

        $other->release();
        app(MailWatch::class)->look();
        expect($this->server->heard('CONNECT'))->toBe(1);
    });

    it('is never done by a page: a page only reads what is known', function (): void {
        $admin = Fx::superAdmin();
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchMinutes($this, 1);
        $this->server->does('silent');
        $this->server->forget();
        $this->travel(2)->hours();

        $this->actingAs($admin, 'web')->get('/admin')->assertOk()->assertSee('data-mail-problem', false);
        $this->get(Settings::getUrl(panel: 'admin'))->assertOk();
        mailWatchPage()->assertOk();
        expect($this->server->asked())->toBe([]);
    });
});

describe('the end of it', function (): void {
    it('comes by itself when the right password is saved: looked at with the next minute, and everybody sees that it is over', function (): void {
        $admin = Fx::superAdmin();
        $this->actingAs($admin, 'web');
        $this->server->does('refuses');
        mailWatchAccount($this, password: 'Old-pass-1');
        mailWatchMinutes($this, 60); // long enough to be looked at only every half hour
        expect(mailWatchSince())->not->toBeNull();
        mailWatchMinutes($this, 5);

        $this->server->does('takes');
        $this->server->forget();
        WebProof::remember();
        mailWatchPage()->fillForm(['mail_password' => MAIL_WATCH_PASSWORD])->call('save')->assertHasNoFormErrors();
        $this->server->forget();
        mailWatchMinutes($this, 1);

        expect($this->server->asked())->toBe(['CONNECT', 'EHLO', 'AUTH', 'QUIT'])->and(mailWatchSince())->toBeNull();
        $this->get('/admin')->assertOk()->assertDontSee('data-mail-problem', false);
        $item = collect(mailWatchBell($admin->fresh()))->sole(fn ($item): bool => $item->getAttribute('dedupe_key') !== null);
        expect(ActivityFeed::payload($item))->toMatchArray(['title' => 'Fixed: EchoLedger can send mail again', 'resolved' => true, 'read' => true]);
    });

    it('is looked for at once after any save of the page, also when the password was put right at the provider', function (): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchMinutes($this, 60);
        $this->server->does('takes');
        mailWatchMinutes($this, 1);
        expect(mailWatchSince())->not->toBeNull();

        WebProof::remember();
        mailWatchPage()->call('save')->assertHasNoFormErrors();
        mailWatchMinutes($this, 1);
        expect(mailWatchSince())->toBeNull();
    });

    it('comes with a mail that went out', function (): void {
        $admin = Fx::superAdmin();
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchSend();
        mailWatchMinutes($this, 1);
        expect(mailWatchBell($admin)[0]->getAttribute('resolved_at'))->toBeNull();

        $this->server->does('takes');
        expect(mailWatchSend())->toBeTrue()->and(mailWatchSince())->toBeNull();
        mailWatchMinutes($this, 1);
        expect(mailWatchBell($admin)[0]->getAttribute('resolved_at'))->not->toBeNull();
    });

    it('does not ring when a mail failed once and the server is fine a minute later', function (): void {
        $admin = Fx::superAdmin();
        $this->server->does('busy');
        mailWatchAccount($this);
        mailWatchSend();
        $this->server->does('takes');
        mailWatchMinutes($this, 3);

        expect(mailWatchSince())->toBeNull()->and(mailWatchBell($admin))->toBe([]);
    });

    it('does not come with a good sign-in when it was the sender that was refused: only a mail that went out says that, or a save', function (string $does): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        $this->server->does($does);
        mailWatchAccount($this);
        mailWatchSend();
        mailWatchMinutes($this, 30);
        expect(mailWatchSince())->not->toBeNull();

        $this->server->does('takes');
        mailWatchMinutes($this, 10);
        expect(mailWatchSince())->not->toBeNull()->and(mailWatchSend())->toBeTrue()->and(mailWatchSince())->toBeNull();

        $this->server->does($does);
        mailWatchSend();
        $this->server->does('takes');
        WebProof::remember();
        mailWatchPage()->fillForm(['mail_from_address' => 'other@pretend.internal'])->call('save')->assertHasNoFormErrors();
        mailWatchMinutes($this, 1);
        expect(mailWatchSince())->toBeNull();
    })->with(['sender', 'sender-late', 'locked']);

    it('is never said while the next mail still fails: no save of something else and no busy moment ends a refused sender', function (string $does, Closure $meanwhile): void {
        $admin = Fx::superAdmin();
        $this->actingAs($admin, 'web');
        WebProof::remember();
        $this->server->does($does);
        mailWatchAccount($this);
        foreach (['person', 'another', 'third'] as $to) {
            mailWatchSend($to.'@mailbox.internal');
        }
        mailWatchMinutes($this, 1);
        expect(mailWatchBell($admin))->toHaveCount(1);

        $meanwhile($this);
        $this->server->does($does);
        mailWatchMinutes($this, 12); // good sign-ins
        expect(mailWatchSince())->not->toBeNull()->and(collect(mailWatchBell($admin))->sole(fn ($item): bool => $item->getAttribute('dedupe_key') !== null)->getAttribute('resolved_at'))->toBeNull()
            ->and(mailWatchSend())->toBeFalse();
    })->with(['sender', 'sender-late', 'limit'])->with([
        'another setting is saved' => [fn () => mailWatchPage()->fillForm(['mail_from_name' => 'Other name'])->call('save')->assertHasNoFormErrors()],
        'the page is saved as it is' => [fn () => mailWatchPage()->call('save')->assertHasNoFormErrors()],
        'the same password is typed again' => [fn () => mailWatchPage()->fillForm(['mail_password' => MAIL_WATCH_PASSWORD])->call('save')->assertHasNoFormErrors()],
        'the server is busy for a while' => [function (object $test): void {
            $test->server->does('busy');
            mailWatchMinutes($test, 6);
            mailWatchSend();
        }],
        'the sign-in is refused for a while' => [function (object $test): void {
            $test->server->does('refuses');
            mailWatchMinutes($test, 6);
        }],
    ]);

    it('comes with a good sign-in once the mail account or the sender is really another one', function (array $typed): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        WebProof::remember();
        $this->server->does('sender');
        mailWatchAccount($this);
        mailWatchSend();
        $this->server->does('takes');
        mailWatchMinutes($this, 6);
        expect(mailWatchSince())->not->toBeNull();

        mailWatchPage()->fillForm($typed)->call('save')->assertHasNoFormErrors();
        mailWatchMinutes($this, 1);
        expect(mailWatchSince())->toBeNull();
    })->with([
        'the password' => [['mail_password' => 'Another-pass-7']],
        'the user' => [['mail_username' => 'other@pretend.internal']],
        'the From address' => [['mail_from_address' => 'other@pretend.internal']],
        'the server' => [['mail_host' => 'localhost']],
    ]);

    it('does not come with a new password alone when everybody is refused: a blocked mailbox stays blocked', function (array $typed, bool $over): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        WebProof::remember();
        $this->server->does('limit');
        mailWatchAccount($this);
        foreach (['one', 'two', 'three'] as $to) {
            mailWatchSend($to.'@mailbox.internal');
        }
        expect(mailWatchSince())->not->toBeNull();

        mailWatchPage()->fillForm($typed)->call('save')->assertHasNoFormErrors();
        mailWatchMinutes($this, 6);
        expect(mailWatchSince() === null)->toBe($over);
    })->with([
        'a new password' => [['mail_password' => 'Another-pass-7'], false],
        'another From address' => [['mail_from_address' => 'other@pretend.internal'], false],
        'another mailbox' => [['mail_username' => 'other@pretend.internal', 'mail_password' => 'Another-pass-7'], true],
    ]);

    it('rings at most once an hour when it comes and goes', function (): void {
        $admin = Fx::superAdmin();
        mailWatchAccount($this);
        foreach (range(1, 4) as $_) {
            $this->server->does('busy');
            mailWatchMinutes($this, 5);
            $this->server->does('takes');
            mailWatchMinutes($this, 5);
        }
        expect(mailWatchBell($admin))->toHaveCount(1)->and(ActivityFeed::payload(mailWatchBell($admin)[0])['repeat_count'])->toBe(1);

        $this->travel(1)->hours();
        $this->server->does('busy');
        mailWatchMinutes($this, 5);
        expect(ActivityFeed::payload(mailWatchBell($admin)[0]))->toMatchArray(['repeat_count' => 2, 'read' => false, 'resolved' => false]);
    });
});

describe('the alarms', function (): void {
    beforeEach(fn () => config(['echoledger.alerts.email' => 'owner@mailbox.internal']));

    it('send no mail about it, and wait with all others until the server lets the site in again', function (): void {
        $this->server->does('refuses');
        mailWatchAccount($this);
        config(['queue.default' => 'database']);
        Mail::to('person@mailbox.internal')->queue(new VerifyEmailMail('https://ledger.test/verify/1'));
        foreach (range(1, 3) as $_) {
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--memory' => 4096]);
        }
        ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
        expect(ErrorAlerts::isOpen('mail'))->toBeTrue()->and(ErrorAlerts::isOpen('backup'))->toBeTrue();

        // An hour of it: nobody tries the wrong password but the look at the mail server.
        $this->server->forget();
        foreach (range(1, 60) as $_) {
            mailWatchMinutes($this, 1);
            Artisan::call('echoledger:alarms');
        }
        expect($this->server->heard('CONNECT'))->toBeLessThanOrEqual(5)->and($this->server->heard('MAIL'))->toBe(0);

        // It works again: what waited goes.
        $this->server->does('takes');
        foreach (range(1, 45) as $_) {
            mailWatchMinutes($this, 1);
            Artisan::call('echoledger:alarms');
        }
        expect(mailWatchSince())->toBeNull()->and($this->server->heard('TAKEN'))->toBe(2);
    });

    it('go on trying when it is only the sender that is refused: no password is at risk, and one that goes ends it', function (): void {
        $this->server->does('sender');
        mailWatchAccount($this);
        ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup);
        expect(mailWatchSince())->not->toBeNull();

        $this->server->does('takes');
        $this->travel(11)->minutes();
        Artisan::call('echoledger:alarms');
        expect($this->server->heard('TAKEN'))->toBe(1)->and(mailWatchSince())->toBeNull();
    });

    it('still tell a webhook while no mail goes', function (): void {
        config(['echoledger.alerts.webhook_url' => 'https://hook.example.test/x']);
        Http::fake(['hook.example.test/*' => Http::response('ok')]);
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchSend();

        expect(ErrorAlerts::problem('backup', 'The backup did not finish', [], AlarmKind::Backup))->toBeTrue();
        Http::assertSentCount(1);
    });
});

describe('the alarms and the mailbox of the .env, which is theirs', function (): void {
    beforeEach(fn () => config(['echoledger.alerts.email' => 'owner@mailbox.internal']));

    it('go through it when the mailbox of Admin refuses, and nothing else does', function (bool $known): void {
        mailWatchEnv($this);
        $this->server->does('refuses');
        mailWatchAccount($this);
        if ($known) {
            mailWatchMinutes($this, 1);
            $this->server->forget();
        }
        $said = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$said): void {
            $said[] = $line->message;
        });
        $went = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$went): void {
            $went[] = $event->message->getFrom()[0]->getAddress().' to '.$event->message->getTo()[0]->getAddress().', waits '.config('mail.mailers.'.MailSettings::TEST_MAILER.'.timeout');
        });

        expect(mailWatchAlarm())->toBeTrue()->and($this->env->heard('TAKEN'))->toBe(1)
            ->and($this->server->heard('CONNECT'))->toBe($known ? 0 : 1)
            ->and($said)->not->toContain('The mail about a problem of the server could not be sent.');

        // A mail to a customer never goes there, whichever way it is sent, and for them the line in Admin stays. That one failed
        // for good is an alarm again.
        expect(mailWatchSend())->toBeFalse()->and($this->env->heard('TAKEN'))->toBe(1);
        try {
            Mail::to('person@mailbox.internal')->queue(new VerifyEmailMail('https://ledger.test/verify/1'));
        } catch (TransportExceptionInterface) {
        }
        expect($went)->toBe(array_fill(0, 2, 'alarms@pretend.internal to owner@mailbox.internal, waits 15'))
            ->and($this->env->heard('TAKEN'))->toBe(2)->and(mailWatchSince())->not->toBeNull();
    })->with(['known before' => [true], 'found out by the alarm itself' => [false]]);

    it('go through it too when the other one is away or does not take our sender', function (string $does): void {
        mailWatchEnv($this);
        $this->server->does($does);
        mailWatchAccount($this);

        expect(mailWatchAlarm())->toBeTrue()->and($this->env->heard('TAKEN'))->toBe(1)->and(mailWatchSince())->not->toBeNull();
    })->with(['busy', 'sender']);

    it('are held back while both refuse, and nobody tries a wrong password again', function (): void {
        mailWatchEnv($this, 'refuses');
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchMinutes($this, 1);

        expect(mailWatchAlarm())->toBeFalse()->and(mailWatchAlarm('another'))->toBeFalse()->and(mailWatchAlarm('a third'))->toBeFalse()
            ->and($this->env->heard('CONNECT'))->toBe(1);
        $looks = 0;
        foreach (range(1, 30) as $_) {
            $looks += mailWatchLine()->filtersPass(app()) ? 1 : 0;
            mailWatchMinutes($this, 1);
            Artisan::call('echoledger:alarms');
        }
        expect($this->env->heard('CONNECT'))->toBe(1)->and($this->server->heard('CONNECT'))->toBeLessThanOrEqual(4);

        // Somebody has to find out that it works again: one try about every half hour, for all of them together.
        foreach (range(1, 120) as $_) {
            mailWatchMinutes($this, 1);
            Artisan::call('echoledger:alarms');
        }
        expect($this->env->heard('CONNECT'))->toBeGreaterThanOrEqual(4)->toBeLessThanOrEqual(5);
        $this->env->does('takes');
        foreach (range(1, 36) as $_) {
            mailWatchMinutes($this, 1);
            Artisan::call('echoledger:alarms');
        }
        expect($this->env->heard('TAKEN'))->toBe(3)->and(mailWatchSince())->not->toBeNull();
    });

    it('do not try the same mailbox a second time when it stands in both places', function (bool $known): void {
        mailWatchEnv($this, port: $this->server->port, other: ['username' => PretendMailServer::USER, 'auto_tls' => false]);
        $this->server->does('refuses');
        mailWatchAccount($this);
        if ($known) {
            mailWatchMinutes($this, 1);
        }
        $this->server->forget();

        expect(mailWatchAlarm())->toBeFalse()->and($this->server->heard('CONNECT'))->toBe($known ? 0 : 1);
    })->with(['known before' => [true], 'found out by the alarm itself' => [false]]);

    it('know the same mailbox however it is written down, and any other one', function (): void {
        $admin = fn (array $other = []): string => MailSettings::mailbox((array) MailSettings::mailerConfig(['mail.host' => 'mail.pretend.internal', 'mail.port' => 465, 'mail.encryption' => 'ssl',
            'mail.username' => PretendMailServer::USER, ...$other], 'one password'));
        $env = fn (array $other = []): string => MailSettings::mailbox(['transport' => 'smtp', 'scheme' => null, 'host' => 'Mail.pretend.internal', 'port' => '465', 'username' => PretendMailServer::USER, 'password' => 'another', ...$other]);

        expect($env())->toBe($admin())->and($env(['port' => 587]))->toBe($admin(['mail.port' => 587, 'mail.encryption' => 'tls']))
            ->and($env(['scheme' => 'smtps', 'port' => 2465]))->toBe($admin(['mail.port' => 2465]))
            ->and(array_unique([$env(), $env(['port' => 587]), $env(['host' => 'other.pretend.internal']), $env(['username' => 'alarms@pretend.internal']), $env(['port' => 587, 'auto_tls' => false]), $env(['port' => 587, 'scheme' => 'smtps'])]))->toHaveCount(6)
            ->and($env())->toMatch('/^[0-9a-f]{64}$/');
    });

    it('are not held back by an old note when the database cannot be read: then they go by the .env', function (): void {
        mailWatchEnv($this);
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchMinutes($this, 1);
        $this->server->forget();
        $before = config('database.default');
        config(['database.connections.away' => ['driver' => 'sqlite', 'database' => '/no/such/folder/db.sqlite'], 'database.default' => 'away']);
        try {
            expect(ErrorAlerts::problem('database', 'The database does not answer', [], AlarmKind::Database))->toBeTrue()
                ->and($this->env->heard('TAKEN'))->toBe(1)->and($this->server->asked())->toBe([]);
            // Also when that one was refused a moment ago: nothing is held back now.
            $this->env->does('refuses');
            Mail::purge('smtp'); // as another run of the server does: no connection that is signed in already
            expect(mailWatchAlarm('one'))->toBeFalse();
            $this->env->does('takes');
            $this->travel(11)->minutes();
            Artisan::call('echoledger:alarms');
            expect($this->env->heard('TAKEN'))->toBe(2);
        } finally {
            config(['database.default' => $before]);
        }
        // That one works, and it is not the one that the mails to customers go through.
        expect(mailWatchSince())->not->toBeNull();
    });

    it('that go by the .env because the database cannot be read do not say that the mailbox of Admin works again', function (): void {
        mailWatchEnv($this);
        $start = config('mail');
        $this->server->does('busy');
        mailWatchAccount($this);
        mailWatchSend();
        expect(mailWatchSince())->not->toBeNull();

        // Another run of the server begins with the .env, and the database does not say that there is another mailbox.
        config(['mail' => $start]);
        app()->forgetInstance(MailSettings::class);
        app()->forgetInstance('mail.manager');
        Mail::clearResolvedInstances();
        $before = config('database.default');
        config(['database.connections.away' => ['driver' => 'sqlite', 'database' => '/no/such/folder/db.sqlite'], 'database.default' => 'away']);
        try {
            expect(mailWatchAlarm())->toBeTrue()->and($this->env->heard('TAKEN'))->toBe(1);
        } finally {
            config(['database.default' => $before]);
        }
        expect(mailWatchSince())->not->toBeNull();
    });

    it('are not held back by a note about another mailbox once the settings are others', function (Closure $change): void {
        $this->env = new PretendMailServer('takes');
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchMinutes($this, 1);
        expect(mailWatchAlarm())->toBeFalse();
        $this->server->forget();

        $change($this);
        Artisan::call('echoledger:alarms');
        expect($this->env->heard('TAKEN') + $this->server->heard('TAKEN'))->toBe(1);
    })->with([
        'another server' => [fn (object $test) => app(SettingsRepository::class)->set('mail.port', $test->env->port)],
        'another user' => [function (object $test): void {
            $test->server->does('takes');
            app(SettingsRepository::class)->set('mail.username', 'other@pretend.internal');
        }],
        'another password, saved on the page' => [function (object $test): void {
            $test->server->does('takes');
            $test->actingAs(Fx::superAdmin(), 'web');
            WebProof::remember();
            mailWatchPage()->fillForm(['mail_password' => MAIL_WATCH_PASSWORD])->call('save')->assertHasNoFormErrors();
            // The page itself writes to the super admins about the change, with what was saved before.
            $test->server->forget();
        }],
    ]);

    it('that were held back go with the first good sign-in, and have not used up their place in the hour', function (): void {
        config(['echoledger.alerts.per_hour' => 1]);
        $this->travelTo(now()->startOfHour());
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchMinutes($this, 2);
        expect(mailWatchAlarm())->toBeFalse();
        foreach (range(1, 20) as $_) {
            mailWatchMinutes($this, 1);
            Artisan::call('echoledger:alarms');
        }
        $this->server->does('takes');
        app(MailWatch::class)->look();
        Artisan::call('echoledger:alarms');
        expect($this->server->heard('TAKEN'))->toBe(1);
    });

    it('that found out themselves that they are refused do not wait for their next try either', function (): void {
        $this->server->does('refuses');
        mailWatchAccount($this);
        expect(mailWatchAlarm())->toBeFalse();
        $this->travel(2)->minutes();

        $this->server->does('takes');
        app(MailWatch::class)->look();
        Artisan::call('echoledger:alarms');
        expect($this->server->heard('TAKEN'))->toBe(1);
    });

    it('that it is over is held back and sent in the same way', function (): void {
        mailWatchAccount($this);
        expect(mailWatchAlarm())->toBeTrue();
        $this->server->does('refuses');
        mailWatchMinutes($this, 6);
        $this->server->forget();
        ErrorAlerts::over('backup');
        Artisan::call('echoledger:alarms');
        expect($this->server->asked())->toBe([])->and(ErrorAlerts::isOpen('backup'))->toBeTrue();

        $this->server->does('takes');
        app(MailWatch::class)->look();
        Artisan::call('echoledger:alarms');
        expect($this->server->heard('TAKEN'))->toBe(1)->and(ErrorAlerts::isOpen('backup'))->toBeFalse();
    });

    it('leave a note that names no mailbox', function (): void {
        mailWatchEnv($this, 'refuses');
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchAlarm();

        $note = (string) json_encode(Cache::store('array')->get('alarms:mail'));
        expect(substr_count($note, '":'))->toBeGreaterThan(5);
        foreach (['pretend', 'the-mailbox', 'alarms@', '127.0.0.1', (string) $this->server->port, (string) $this->env->port] as $name) {
            expect($note)->not->toContain($name);
        }
    });
});

describe('the red line in Admin', function (): void {
    beforeEach(function (): void {
        $this->server->does('refuses');
        mailWatchAccount($this);
    });

    it('stands on every page, in one sentence with the way to the mail settings', function (): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
        $this->travelTo(Carbon::parse('2026-12-30 16:32:00', 'UTC'));
        mailWatchSend();
        Filament::setCurrentPanel('admin');
        $panel = Filament::getPanel('admin');
        // Every page that is open to them (some wait behind a flag), and a customer's own.
        $pages = [...array_map(fn (string $page): string => $page::getUrl(panel: 'admin'), array_filter($panel->getPages(), fn (string $page): bool => $page::canAccess())),
            ...array_map(fn (string $resource): string => $resource::getUrl(panel: 'admin'), array_values($panel->getResources())),
            CustomerResource::getUrl('view', ['record' => Fx::user()], panel: 'admin')];
        expect(count($pages))->toBeGreaterThan(20);

        $without = [];
        foreach ($pages as $page) {
            $html = (string) $this->get($page)->assertOk()->getContent();
            if (substr_count($html, 'data-mail-problem') !== 1) {
                $without[] = $page;
            }
        }
        expect($without)->toBe([]);

        $this->get('/admin')->assertSee("EchoLedger cannot send mail since 9:32\u{A0}PM.")->assertSee('Sign-up and password mails do not arrive.')->assertSee('Open the mail settings')
            ->assertSee(e(Settings::getUrl(['tab' => 'email'], panel: 'admin')), false)->assertSee('role="alert"', false);
        // The way there is a button, as the others of the panel are.
        $html = new DOMDocument;
        $html->loadHTML('<?xml encoding="utf-8"?>'.$this->get('/admin')->getContent(), LIBXML_NOERROR);
        $button = (new DOMXPath($html))->query('//*[@data-problem-line]//a');
        expect($button->length)->toBe(1)->and(trim($button->item(0)->textContent))->toBe('Open the mail settings')->and($button->item(0)->getAttribute('href'))->toBe(Settings::getUrl(['tab' => 'email'], panel: 'admin'))
            ->and(explode(' ', $button->item(0)->getAttribute('class')))->toContain('fi-btn');
        // The next day it says which day it was.
        $this->travel(1)->days();
        $this->get('/admin')->assertSee("EchoLedger cannot send mail since Dec 30, 9:32\u{A0}PM.");
    });

    it('is one design for every such problem: the sentence, what it means, and the way to repair it', function (): void {
        $html = view('filament.admin.problem-line', ['text' => 'Something <b>else</b> is broken.', 'button' => 'Open it', 'url' => '/admin/somewhere?a=1&b=2'])->render();

        expect($html)->toContain('data-problem-line role="alert"')->toContain('Something &lt;b&gt;else&lt;/b&gt; is broken.')->toContain('href="/admin/somewhere?a=1&amp;b=2"')->toContain('Open it')
            ->not->toContain('fi-callout-description')->not->toContain('data-mail-problem')
            ->and(view('filament.admin.problem-line', ['text' => 'A', 'more' => 'What it means.', 'button' => 'B', 'url' => '/'])->render())->toContain('What it means.');
    });

    it('opens the mail settings on their own tab, and any other word opens the first one', function (): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');

        Livewire::withQueryParams(['tab' => 'email'])->test(Settings::class)->assertSet('activeTab', 'email');
        Livewire::withQueryParams(['tab' => 'nothing'])->test(Settings::class)->assertSet('activeTab', 'general');
        Livewire::withQueryParams(['tab' => ['email']])->test(Settings::class)->assertSet('activeTab', 'general');
        Livewire::test(Settings::class)->assertSet('activeTab', 'general');
    });

    it('is for super admins only, and so is the item in the bell', function (): void {
        $admin = Fx::superAdmin();
        $support = Fx::user();
        $support->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'support')->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
        mailWatchSend();
        mailWatchMinutes($this, 1);

        $this->actingAs($support->fresh(), 'web')->get('/admin')->assertOk()->assertDontSee('data-mail-problem', false)->assertDontSee('cannot send mail');
        expect(mailWatchBell($support))->toBe([])->and(mailWatchBell($admin))->toHaveCount(1);

        // Who is none any more keeps nothing of it.
        $admin->forceFill(['is_super_admin' => false])->save();
        expect(mailWatchBell($admin))->toBe([]);
    });

    it('leaves the word to the older note when no mail is set up at all', function (): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        mailWatchSend();
        config(['mail.default' => 'log']);
        app()->forgetInstance(MailSettings::class);
        app(SettingsRepository::class)->set('mail.host', null);

        $this->get('/admin')->assertOk()->assertSee('data-mail-not-set-up', false)->assertDontSee('data-mail-problem', false);
        mailWatchMinutes($this, 6);
        $this->server->forget();
        mailWatchMinutes($this, 6);
        expect($this->server->asked())->toBe([])->and(app(MailWatch::class)->due())->toBeFalse();
    });
});

it('is red on the bell of every app while it is not read, as a failure is', function (): void {
    $admin = Fx::superAdmin();
    $badge = fn (): array => $this->api(Fx::token(Fx::device($admin)))->getJson('/api/badge')->assertOk()->json();
    $this->server->does('refuses');
    mailWatchAccount($this);
    mailWatchMinutes($this, 1);
    expect($badge())->toBe(['count' => 1, 'label' => '1', 'tone' => 'danger']);

    $admin->unreadNotifications()->get()->each->markAsRead();
    expect($badge())->toBe(['count' => 0, 'label' => null, 'tone' => 'accent']);
});

it('says it in Urdu to who reads the site in Urdu', function (): void {
    $admin = Fx::superAdmin();
    $this->server->does('refuses');
    mailWatchAccount($this);
    mailWatchMinutes($this, 1);
    $words = function () use ($admin): array {
        app()->setLocale('ur');
        $words = ActivityFeed::localized(mailWatchBell($admin)[0]);
        app()->setLocale('en');

        return $words;
    };
    // The name stands in marks that keep its direction.
    expect($words()['title'])->toContain('EchoLedger')->toEndWith(' ای میل نہیں بھیج سکتا')->and($words()['body'])->toMatch('/\p{Arabic}/u');

    $this->server->does('takes');
    mailWatchSend();
    mailWatchMinutes($this, 1);
    expect($words()['title'])->toMatch('/\p{Arabic}/u')->and($words()['body'])->toMatch('/\p{Arabic}/u');
});

it('writes neither an address nor the password nor a word of the mail server anywhere', function (string $does): void {
    config(['queue.default' => 'database', 'echoledger.alerts.email' => 'owner@mailbox.internal']);
    $admin = Fx::superAdmin(['email' => 'boss@mailbox.internal']);
    $written = '';
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$written): void {
        $written .= "\n".$line->message.' '.implode(' ', array_map(fn (mixed $one): string => $one instanceof Throwable ? (string) $one : (string) json_encode($one), $line->context));
    });
    $this->server->does($does);
    mailWatchAccount($this);
    Mail::to('person@mailbox.internal')->queue(new VerifyEmailMail('https://ledger.test/verify/1'));
    foreach (range(1, 3) as $_) {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--memory' => 4096]);
    }
    mailWatchMinutes($this, 10);
    Artisan::call('echoledger:mail-check');
    $written .= Artisan::output();
    Artisan::call('echoledger:alarms');
    $written .= Artisan::output().DB::table('failed_jobs')->sole()->exception.json_encode(array_map(fn ($item): array => $item->data, mailWatchBell($admin)));
    preg_match('/<div data-mail-problem.*?<\/a>/s', (string) $this->actingAs($admin, 'web')->get('/admin')->getContent(), $line);
    $written .= $line[0] ?? '';

    expect($written)->toContain(['refuses' => 'TransportException 535 at AUTH', 'drops' => 'TransportException at AUTH', 'sender' => 'UnexpectedResponseException 550 at MAIL', 'nobody:550' => 'UnexpectedResponseException 550 at RCPT'][$does]);
    foreach ([PretendMailServer::SAYS, 'postmaster', PretendMailServer::USER, 'the-mailbox', base64_encode(PretendMailServer::USER), 'pretend.internal', 'mailbox.internal', MAIL_WATCH_PASSWORD, base64_encode(MAIL_WATCH_PASSWORD), '127.0.0.1', 'rejected'] as $secret) {
        expect(str_contains($written, $secret))->toBeFalse("\"{$secret}\" stands in: {$written}");
    }
})->with(['refuses', 'drops', 'sender', 'nobody:550']);

it('leaves the transport as it was made: the same server, sign-in, encryption and time limit', function (): void {
    mailWatchAccount($this, ['mail.host' => 'mail.pretend.internal', 'mail.port' => 465, 'mail.encryption' => 'ssl']);
    $transport = Mail::mailer()->getSymfonyTransport();

    expect($transport)->toBeInstanceOf(EsmtpTransport::class)->and((string) $transport)->toBe('smtps://mail.pretend.internal')
        ->and($transport->getUsername())->toBe(PretendMailServer::USER)->and($transport->getPassword())->toBe(MAIL_WATCH_PASSWORD)
        ->and($transport->getStream()->isTLS())->toBeTrue()->and($transport->getStream()->getTimeout())->toBe(15.0)
        ->and($transport->getLocalDomain())->toBe('echoledger.test');
    app(SettingsRepository::class)->setMany(['mail.port' => 587, 'mail.encryption' => 'tls']);
    app(MailSettings::class)->apply();
    $transport = Mail::mailer()->getSymfonyTransport();
    expect($transport->isTlsRequired())->toBeTrue()->and($transport->isAutoTls())->toBeTrue()->and($transport->getStream()->isTLS())->toBeFalse();
});

describe('the tab Email while the site cannot send mail', function (): void {
    $sentences = ['The mail server refuses the password. Type the new password, then press Save settings.', 'The mail server does not answer. Look at the server name and the port.',
        'The encryption does not fit the mail server. Look at the port and the encryption.', 'The mail server does not accept the From address. Type the address of this mailbox, then press Save settings.',
        'The mail server lets us in, but refuses every mail. Ask the mail provider whether the mailbox is blocked or over its limit, then send a test email.'];

    it('says at its top what is wrong and what to do, in one sentence, never what the server said', function (string $does, array $account, int $says) use ($sentences): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        $this->server->does($does);
        mailWatchAccount($this, $account);
        mailWatchPage()->assertDontSee('data-mail-reason', false);
        foreach (['person', 'another', 'third'] as $to) {
            mailWatchSend($to.'@mailbox.internal');
        }

        $html = mailWatchPage()->assertSeeText($sentences[$says])->html();
        expect(substr_count($html, 'data-mail-reason='))->toBe(1)->and(strpos($html, 'data-mail-reason'))->toBeLessThan(strpos($html, 'SMTP server'))
            ->and($html)->not->toContain(PretendMailServer::SAYS)->not->toContain('postmaster');
        foreach (array_diff_key($sentences, [$says => '']) as $other) {
            expect($html)->not->toContain($other);
        }
    })->with([
        'the sign-in is refused' => ['refuses', [], 0],
        'the server wants a sign-in for the mail' => ['locked', [], 0],
        'the server hangs up' => ['busy', [], 1],
        'nobody listens there' => ['takes', ['mail.port' => 1], 1],
        'there is no encryption' => ['plain', ['mail.encryption' => 'tls'], 2],
        'the server wants encryption first' => ['tls-first', [], 2],
        'the sender is refused' => ['sender', [], 3],
        'the sender is refused, said only at the recipient' => ['sender-late', [], 3],
        'everybody is refused' => ['limit', [], 4],
    ]);

    it('goes with the problem, is not there while new settings wait for the look, and comes back when they are wrong too', function () use ($sentences): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchMinutes($this, 1);
        WebProof::remember();

        mailWatchPage()->assertSeeText($sentences[0])->fillForm(['mail_password' => 'Wrong-too'])->call('save')->assertHasNoFormErrors()->assertDontSeeText($sentences[0]);
        mailWatchMinutes($this, 1);
        mailWatchPage()->assertSeeText($sentences[0]);

        $this->server->does('takes');
        mailWatchSend();
        mailWatchPage()->assertDontSee('data-mail-reason', false);
    });

    it('follows the newest reason, and the time of the red line stays the first one', function () use ($sentences): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        $this->server->does('busy');
        mailWatchAccount($this);
        mailWatchSend();
        $began = mailWatchSince();
        mailWatchPage()->assertSeeText($sentences[1]);

        $this->server->does('refuses');
        mailWatchMinutes($this, 5);
        mailWatchPage()->assertSeeText($sentences[0])->assertDontSeeText($sentences[1]);
        expect(mailWatchSince())->toBe($began);
    });

    it('stays when something else was saved, and says the real reason again after a busy moment', function () use ($sentences): void {
        $this->actingAs(Fx::superAdmin(), 'web');
        $this->server->does('sender');
        mailWatchAccount($this);
        mailWatchSend();
        WebProof::remember();
        mailWatchPage()->fillForm(['mail_from_name' => 'Other name'])->call('save')->assertHasNoFormErrors()->assertSeeText($sentences[3]);

        $this->server->does('busy');
        mailWatchMinutes($this, 6);
        mailWatchPage()->assertSeeText($sentences[1]);
        $this->server->does('sender');
        mailWatchMinutes($this, 5);
        mailWatchPage()->assertSeeText($sentences[3]);
    });

    it('says it to super admins only, as the red line', function (): void {
        $role = StaffRole::query()->create(['key' => 'mail-desk', 'name' => 'Mail desk', 'permissions' => ['settings.manage'], 'is_system' => false]);
        $staff = Fx::user();
        $staff->forceFill(['staff_role_id' => $role->id, 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchSend();

        $this->actingAs($staff->fresh(), 'web');
        mailWatchPage()->assertOk()->assertDontSee('data-mail-reason', false);
    });
});

describe('a save of the mail settings', function (): void {
    beforeEach(function (): void {
        $this->admins = array_map(fn (string $name): User => Fx::superAdmin(['email' => $name.'@mailbox.internal']), ['boss', 'second', 'third']);
        $this->actingAs($this->admins[0], 'web');
        WebProof::remember();
        $this->save = function (string $password = 'New-pass-1'): float {
            $began = hrtime(true);
            mailWatchPage()->fillForm(['mail_password' => $password])->call('save')->assertHasNoFormErrors()->assertNotified('Settings saved');

            return (hrtime(true) - $began) / 1e9;
        };
        $this->told = fn (): array => array_map(fn (User $admin): int => $admin->notifications()->get()->filter(fn ($item): bool => $item->data['title'] === 'The mail server was changed')->count(), $this->admins);
    });

    it('does not ask the old mail server at all when it is known not to take our mail: the bell tells of the change', function (string $does): void {
        $this->server->does($does);
        mailWatchAccount($this);
        config(['mail.mailers.smtp.timeout' => 1]);
        mailWatchSend();
        expect(mailWatchSince())->not->toBeNull();
        Mail::purge(); // a save is another request: it has no connection yet
        $this->server->forget();

        expect(($this->save)())->toBeLessThan(3.0)->and($this->server->asked())->toBe([])->and(($this->told)())->toBe([1, 1, 1])
            ->and(app(CredentialVault::class)->get(...MailSettings::VAULT))->toBe('New-pass-1');
    })->with(['silent', 'refuses', 'busy']);

    it('tells them by mail in every other case, so that nobody can keep the warning back by making Admin red', function (string $does): void {
        $this->server->does($does);
        mailWatchAccount($this);
        foreach (['one', 'two', 'three'] as $to) {
            mailWatchSend($to.'@mailbox.internal');
        }
        expect(mailWatchSince())->not->toBeNull();
        $this->server->does('takes');
        $this->server->forget();

        ($this->save)();
        expect($this->server->heard('TAKEN'))->toBe(3)->and(($this->told)())->toBe([1, 1, 1]);
    })->with(['limit', 'sender', 'sender-late']);

    it('waits five seconds for it at the most, for all super admins together, and a slow server is no broken one', function (string $does, bool $broken): void {
        $this->server->does($does);
        mailWatchAccount($this);

        expect(($this->save)())->toBeLessThan(5.5)->and($this->server->heard('CONNECT'))->toBe(1)->and(($this->told)())->toBe([1, 1, 1])
            ->and(app(CredentialVault::class)->get(...MailSettings::VAULT))->toBe('New-pass-1')->and(mailWatchSince() !== null)->toBe($broken);
        // What was short for this one save is not short for the mails after it, also when nothing really changed.
        $this->server->does('takes');
        mailWatchSend(); // ends what is known, so that the next save asks the server again
        ($this->save)('New-pass-1');
        expect(config('mail.mailers.smtp.timeout'))->toBe(15)->and(Mail::mailer()->getSymfonyTransport()->getStream()->getTimeout())->toBe(15.0);
    })->with(['it never answers' => ['silent', false], 'it is slow' => ['slow', false], 'it refuses us' => ['refuses', true]]);

    it('tells all of them by mail when the old mail server takes it', function (): void {
        mailWatchAccount($this);

        ($this->save)();
        expect($this->server->heard('TAKEN'))->toBe(3)->and(($this->told)())->toBe([1, 1, 1]);
    });
});

describe('the test mail of the settings page', function (): void {
    beforeEach(fn () => $this->actingAs(Fx::superAdmin(), 'web'));

    it('says that the values are not saved yet when it went out with others than the saved ones, until they are saved', function (array $typed): void {
        mailWatchAccount($this, ['mail.from_name' => 'The team']);
        WebProof::remember();

        $page = mailWatchPage()->assertDontSee('This is not saved yet.')->fillForm($typed)
            ->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->assertNotified('Test email sent')
            ->assertSeeText('This is not saved yet. Click Save settings.');
        $page->set('activeTab', 'general')->set('activeTab', 'email')->assertSeeText('This is not saved yet. Click Save settings.');

        $page->call('save')->assertHasNoFormErrors()->assertDontSee('This is not saved yet.');
    })->with([
        'a new password' => [['mail_password' => 'Another-pass-7']],
        'another user' => [['mail_username' => 'other@pretend.internal', 'mail_password' => 'Another-pass-7']],
        'another sender' => [['mail_from_address' => 'other@pretend.internal']],
        'another name of the sender' => [['mail_from_name' => 'Somebody else']],
        'no password any more' => [['mail_password_forget' => true]],
    ]);

    it('saves where it says so: its last words are the page\'s own Save', function (): void {
        mailWatchAccount($this);
        $html = mailWatchPage()->fillForm(['mail_password' => 'Another-pass-7'])->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->html();

        // A submit button inside the page's form, as "Save settings" below it is.
        $page = new DOMDocument;
        $page->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
        $buttons = (new DOMXPath($page))->query('//form[@id="form"]//*[@data-mail-not-saved]//button[@type="submit"]');
        expect($buttons->length)->toBe(1)->and($buttons->item(0)->textContent)->toBe('Save settings');
    });

    it('says nothing of it when the values are the saved ones, and nobody is told to save what does not work', function (): void {
        mailWatchAccount($this);
        mailWatchPage()->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->assertNotified('Test email sent')->assertDontSee('This is not saved yet.');
        // The stored password typed once more, and the server's name in capitals, are nothing new.
        mailWatchPage()->fillForm(['mail_password' => MAIL_WATCH_PASSWORD])->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->assertDontSee('This is not saved yet.');

        $this->server->does('refuses');
        $page = mailWatchPage()->fillForm(['mail_password' => 'Wrong-pass-3'])->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])
            ->assertNotified('The test email was not sent')->assertDontSee('This is not saved yet.');
        // One that went out before it does not stand there any longer either.
        $this->server->does('takes');
        $page->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->assertSee('This is not saved yet.');
        $this->server->does('refuses');
        $page->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->assertDontSee('This is not saved yet.');
    });

    it('proves nothing about the site while its values are not the saved ones', function (): void {
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchPage()->fillForm(['mail_password' => 'Wrong-pass-3'])->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal']);
        expect(mailWatchSince())->toBeNull();

        mailWatchSend();
        $this->server->does('takes');
        mailWatchPage()->fillForm(['mail_password' => 'Right-but-not-saved'])->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->assertNotified('Test email sent');
        expect(mailWatchSince())->not->toBeNull();
    });

    it('ends the problem when it went out with the saved values, and opens it when it did not', function (): void {
        $this->server->does('refuses');
        mailWatchAccount($this);
        mailWatchPage()->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->assertNotified('The test email was not sent');
        expect(mailWatchSince())->not->toBeNull();

        $this->server->does('takes');
        mailWatchPage()->callAction(mailWatchTestMail(), ['to' => 'ops@mailbox.internal'])->assertNotified('Test email sent');
        expect(mailWatchSince())->toBeNull();
    });
});
