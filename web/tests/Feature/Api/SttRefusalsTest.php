<?php

declare(strict_types=1);

use App\Enums\SttUseCase;
use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\Settings;
use App\Mail\SttRefusalMail;
use App\Models\Device;
use App\Models\StaffRole;
use App\Models\SttRefusal;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Usage\StreamingGrants;
use App\Services\Workspaces\Workspaces;
use App\Stt\Data\StreamingRequest;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\SttRefusals;
use Filament\Actions\Testing\TestAction;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\RequestException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

/*
| ADM-01: when AssemblyAI refuses live sessions because the account has no credit or does not accept the key, the admin
| knows before people complain: the apps report each refusal (POST /api/v1/stt/refusals), the server counts its own,
| the admin console shows a red banner for a day, and the super admins get at most one email a day while it goes on.
*/

/** [$n] refusals of [$kind], as an app reports them. */
function refused(int $n = 1, string $kind = 'no_credit', string $source = 'captions'): void
{
    foreach (range(1, $n) as $_) {
        app(SttRefusals::class)->record($kind, $source);
    }
}

/** [$device], given a streaming token just now: only such a device's reports count. */
function streamed(Device $device): Device
{
    app(StreamingGrants::class)->note($device);

    return $device;
}

function adminHome(object $test): string
{
    return (string) $test->actingAs(Fx::superAdmin(), 'web')->get('/admin')->assertOk()->getContent();
}

describe('the report', function () {
    it('counts a refusal per day, kind and source, with nothing about the person or the provider\'s words', function () {
        $token = Fx::token(streamed(Fx::device()));
        $this->api($token)->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'captions'])->assertNoContent();
        $this->api($token)->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'captions'])->assertNoContent();
        $this->api($token)->postJson('/api/v1/stt/refusals', ['kind' => 'too_many', 'source' => 'phone'])->assertNoContent();

        $rows = SttRefusal::query()->orderBy('kind')->get();
        expect($rows)->toHaveCount(2)
            ->and($rows[0]->only(['kind', 'source', 'reporter', 'total']))->toBe(['kind' => 'no_credit', 'source' => 'captions', 'reporter' => 'app', 'total' => 2])
            ->and($rows[0]->day->toDateString())->toBe(now()->toDateString())
            ->and($rows[1]->only(['kind', 'source', 'total']))->toBe(['kind' => 'too_many', 'source' => 'phone', 'total' => 1])
            // The table holds counts only: no person, device, workspace or text.
            ->and(Schema::getColumnListing('stt_refusals'))->toEqualCanonicalizing(['id', 'day', 'kind', 'source', 'reporter', 'total', 'last_at', 'created_at', 'updated_at']);
    });

    it('takes only the documented kinds and sources', function () {
        $token = Fx::token(streamed(Fx::device()));
        foreach ([
            [],
            ['kind' => 'no_credit'],
            ['source' => 'captions'],
            ['kind' => 'out_of_money', 'source' => 'captions'],
            ['kind' => 'no_credit', 'source' => 'desktop'],
            ['kind' => ['no_credit'], 'source' => 'captions'],
        ] as $body) {
            $this->api($token)->postJson('/api/v1/stt/refusals', $body)->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        }
        foreach (SttRefusals::KINDS as $kind) {
            // A device of its own for each kind: one device may send 12 a minute.
            $device = Fx::token(streamed(Fx::device()));
            foreach (SttRefusals::SOURCES as $source) {
                $this->api($device)->postJson('/api/v1/stt/refusals', ['kind' => $kind, 'source' => $source])->assertNoContent();
            }
        }
        expect(SttRefusal::query()->count())->toBe(count(SttRefusals::KINDS) * count(SttRefusals::SOURCES));
    });

    // Without a token: 401, as every device route (Security/ApiAuthenticationTest).
    it('needs a device token with stt:token, and stops a device past 12 a minute', function () {
        $device = streamed(Fx::device());
        $this->api(Fx::token(Fx::device(), ['config:read', 'library:read']))->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'captions'])->assertForbidden();

        $token = Fx::token($device);
        foreach (range(1, 12) as $_) {
            $this->api($token)->postJson('/api/v1/stt/refusals', ['kind' => 'bad_key', 'source' => 'dictation'])->assertNoContent();
        }
        $this->api($token)->postJson('/api/v1/stt/refusals', ['kind' => 'bad_key', 'source' => 'dictation'])->assertTooManyRequests();
        // Another device has its own count.
        $this->api(Fx::token(streamed(Fx::device())))->postJson('/api/v1/stt/refusals', ['kind' => 'bad_key', 'source' => 'dictation'])->assertNoContent();
        expect((int) SttRefusal::query()->sum('total'))->toBe(13);
    });

    it('answers every workspace alike and tells no device anything about another', function () {
        $a = Fx::token(streamed(Fx::device(Fx::user())));
        $b = Fx::token(streamed(Fx::device(Fx::user())));
        $first = $this->api($a)->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'assist']);
        $second = $this->api($b)->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'assist']);

        // One server-wide count; neither answer carries a body.
        expect($first->status())->toBe(204)->and($first->getContent())->toBe('')
            ->and($second->status())->toBe(204)->and($second->getContent())->toBe('')
            ->and(SttRefusal::query()->sole()->total)->toBe(2);
    });

    it('counts a report only from a device the server gave a streaming token in this hour or the one before', function () {
        $report = fn (Device $device) => $this->api(Fx::token($device))->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'captions']);

        // Never given a token: the same 204, nothing counted, so no device can raise the admin's alert on its own.
        $report(Fx::device())->assertNoContent();
        expect(SttRefusal::query()->count())->toBe(0)->and(app(SttRefusals::class)->alert())->toBeNull();

        $device = streamed(Fx::device());
        $report($device)->assertNoContent();
        $this->travel(61)->minutes();
        $report($device)->assertNoContent();
        expect((int) SttRefusal::query()->sum('total'))->toBe(2);

        // Two hours on, the token is long gone.
        $this->travel(2)->hours();
        $report($device)->assertNoContent();
        expect((int) SttRefusal::query()->sum('total'))->toBe(2);
    });

    it('refuses a viewer, who gets no streaming token either', function () {
        $owner = Fx::device();
        $viewer = Fx::user();
        $team = Workspace::query()->findOrFail($owner->workspace_id);
        app(Workspaces::class)->addMember($team, $viewer, WorkspaceRole::Viewer);
        app(Workspaces::class)->switchTo($viewer, $team);
        $device = streamed(Fx::device($viewer->fresh()));

        $this->api(Fx::token($device))->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'captions'])
            ->assertForbidden()->assertJsonPath('code', 'not_allowed');
        expect(SttRefusal::query()->count())->toBe(0);
    });
});

describe('the server\'s own token request', function () {
    beforeEach(function () {
        app(CredentialVault::class)->put('assemblyai', 'api_key', 'assemblyai_test_key_1234567890');
    });

    $grant = fn (SttUseCase $useCase = SttUseCase::LiveCaptions) => app(AssemblyAiDriver::class)->streamingGrant(new StreamingRequest(useCase: $useCase, channels: ['me'], sampleRate: 16000, language: null, keyterms: []));

    it('counts no credit and a bad key as the server\'s, and nothing else', function () use ($grant) {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
            $logged[] = $e->message.' '.json_encode($e->context);
        });
        Http::fakeSequence('streaming.assemblyai.com/*')
            ->push(['error' => 'Your current account balance is negative. Please top up to continue using the API.'], 400)
            ->push(['error' => 'Authentication error, API token missing/invalid'], 401)
            ->push(['error' => 'Internal error'], 500)
            ->push(['token' => 'tok_1'], 200);

        foreach ([SttUseCase::LiveCaptions, SttUseCase::Dictation, SttUseCase::LiveCaptions] as $useCase) {
            expect(fn () => $grant($useCase))->toThrow(RequestException::class);
        }
        expect($grant()->provider)->toBe('assemblyai');

        $rows = SttRefusal::query()->orderBy('kind')->get();
        expect($rows->map->only(['kind', 'source', 'reporter', 'total'])->all())->toBe([
            ['kind' => 'bad_key', 'source' => 'dictation', 'reporter' => 'server', 'total' => 1],
            ['kind' => 'no_credit', 'source' => 'captions', 'reporter' => 'server', 'total' => 1],
        ]);
        foreach ($logged as $line) {
            expect($line)->not->toContain('balance is negative');
        }
    });

    it('reads AssemblyAI\'s answers as the research notes give them', function () {
        $kind = fn (int $status, string $error): ?string => AssemblyAiDriver::refusalKind(new Illuminate\Http\Client\Response(new Response($status, [], json_encode(['error' => $error]))));

        expect($kind(401, 'Authentication error, API token missing/invalid'))->toBe('bad_key')
            ->and($kind(403, 'API key is disabled'))->toBe('bad_key')
            ->and($kind(402, 'Payment required'))->toBe('no_credit')
            ->and($kind(400, 'Insufficient funds'))->toBe('no_credit')
            ->and($kind(429, 'Too many requests'))->toBeNull()
            ->and($kind(500, 'Internal error'))->toBeNull();
    });
});

describe('the admin\'s banner', function () {
    it('shows on the dashboard and on Settings while there was a no-credit or bad-key refusal in the last day', function () {
        expect(adminHome($this))->not->toContain('data-stt-refusals');
        // Too many at once passes on its own: no banner.
        refused(3, 'too_many');
        expect(adminHome($this))->not->toContain('data-stt-refusals');

        refused(2);
        $html = adminHome($this);
        expect($html)->toContain('data-stt-refusals')->toContain('Live sessions refused: no AssemblyAI credit')
            ->toContain('2 live sessions refused since')->toContain(SttRefusals::BILLING_URL)->toContain('I&#039;ve added credit');
        expect((string) $this->get(Settings::getUrl(panel: 'admin'))->assertOk()->getContent())->toContain('data-stt-refusals');

        // Reported by the apps only, and said so; once the server is refused too, the banner says that instead.
        expect($html)->toContain('Only the apps reported it so far')->not->toContain('was refused too');
        app(SttRefusals::class)->record('no_credit', 'dictation', SttRefusals::REPORTER_SERVER);
        expect(adminHome($this))->toContain('The server&#039;s own request to AssemblyAI was refused too')->not->toContain('Only the apps reported it');

        // A day after the last one it goes by itself.
        $this->travel(25)->hours();
        expect(adminHome($this))->not->toContain('data-stt-refusals');
    });

    it('names a bad key and points to API Credentials', function () {
        refused(1, 'bad_key', 'dictation');
        $html = adminHome($this);
        expect($html)->toContain('AssemblyAI does not accept the key')->toContain('1 live session refused since')
            ->toContain('API Credentials')->toContain('I&#039;ve fixed the key');
    });

    it('goes with "I\'ve added credit" and comes back with the next refusal, counting from then', function () {
        refused(4);
        $this->actingAs(Fx::superAdmin(), 'web');
        Livewire::test(Dashboard::class)
            ->callAction(TestAction::make('sttCreditAdded')->schemaComponent('stt-refusals'))
            ->assertHasNoActionErrors();
        expect(adminHome($this))->not->toContain('data-stt-refusals');

        $this->travel(5)->minutes();
        refused(1);
        expect(adminHome($this))->toContain('data-stt-refusals')->toContain('1 live session refused since');
    });

    it('is only for the staff who manage settings', function () {
        refused(1);
        $support = Fx::user();
        $support->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'support')->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();

        expect((string) $this->actingAs($support->fresh(), 'web')->get('/admin')->assertOk()->getContent())->not->toContain('data-stt-refusals')
            ->and(adminHome($this))->toContain('data-stt-refusals');
    });
});

describe('the email', function () {
    it('goes to the super admins at most once a day, and only while new refusals come', function () {
        Mail::fake();
        $owner = Fx::superAdmin();
        $other = Fx::superAdmin();
        Fx::user(); // not a super admin
        $run = fn () => Artisan::call('stt:refusal-alert');

        $run();
        Mail::assertNothingSent();

        refused(3);
        $run();
        Mail::assertSent(SttRefusalMail::class, 2);
        Mail::assertSent(SttRefusalMail::class, fn (SttRefusalMail $mail): bool => $mail->hasTo($owner->email)
            && $mail->envelope()->subject === config('app.name').': live sessions refused, no AssemblyAI credit');
        Mail::assertSent(SttRefusalMail::class, fn (SttRefusalMail $mail): bool => $mail->hasTo($other->email));

        // More refusals the same day: no second email.
        $this->travel(3)->hours();
        refused(2);
        $run();
        Mail::assertSent(SttRefusalMail::class, 2);

        // A day after the email, with refusals since it: one more.
        $this->travel(22)->hours();
        refused(1);
        $run();
        Mail::assertSent(SttRefusalMail::class, 4);

        // A day later again, with nothing new since: none.
        $this->travel(25)->hours();
        $run();
        Mail::assertSent(SttRefusalMail::class, 4);
    });

    it('says no credit and a bad key in plain words, with the counts and no provider text', function () {
        refused(2);
        refused(1, 'bad_key', 'phone');
        $alert = app(SttRefusals::class)->alert();
        $mail = new SttRefusalMail($alert['kinds'], $alert['since']->format('Y-m-d H:i T'), $alert['last_at']->format('Y-m-d H:i T'), SttRefusals::BILLING_URL, url('/admin'));

        $html = $mail->render();
        expect($mail->envelope()->subject)->toEndWith('live sessions refused, no AssemblyAI credit')
            ->and($html)->toContain('refused 2 live sessions')->toContain('no credit left')
            ->toContain('refused 1 live session')->toContain('does not accept the server')
            ->toContain('Workspace › Settings › Billing')->toContain(SttRefusals::BILLING_URL)
            ->toContain('Only the apps reported it so far');
        $confirmed = new SttRefusalMail($alert['kinds'], 'then', 'now', SttRefusals::BILLING_URL, url('/admin'), true);
        expect($confirmed->render())->toContain('own request to AssemblyAI was refused too')->not->toContain('Only the apps reported it');
    });

    it('sends nothing after the admin said the credit was added, until a new refusal', function () {
        Mail::fake();
        Fx::superAdmin();
        refused(2);
        app(SttRefusals::class)->clear();

        Artisan::call('stt:refusal-alert');
        Mail::assertNothingSent();
        $this->travel(1)->minutes();
        refused(1);
        Artisan::call('stt:refusal-alert');
        Mail::assertSent(SttRefusalMail::class, 1);
    });

    it('is on the schedule every 15 minutes', function () {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e): bool => str_contains((string) $e->command, 'stt:refusal-alert'));
        expect($event)->not->toBeNull()->and($event->expression)->toBe('*/15 * * * *');
    });
});

it('keeps the counts 90 days', function () {
    refused(1);
    $this->travel(91)->days();
    refused(1);
    Artisan::call('model:prune', ['--model' => [SttRefusal::class]]);
    expect(SttRefusal::query()->count())->toBe(1);
});
