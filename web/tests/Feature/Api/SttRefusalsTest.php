<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\StaffRole;
use App\Models\SttRefusal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\CredentialVault;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use App\Stt\Drivers\AssemblyAiDriver;
use App\Stt\SttRefusals;
use Filament\Actions\Testing\TestAction;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../../Support/alarm_mails.php';

uses(ApiClient::class);

/*
| ADM-01: when AssemblyAI refuses live sessions because the account has no credit or does not accept the key, the admin
| knows before people complain: the apps report each refusal (POST /api/v1/stt/refusals), the server counts its own,
| the admin console shows a red banner for a day, and the super admins get at most one email a day while it goes on.
*/

/** [$n] refusals of [$kind], as an app reports them; [$by]: the account whose device reported them. */
function refused(int $n = 1, string $kind = 'no_credit', string $source = 'captions', ?User $by = null): void
{
    foreach (range(1, $n) as $_) {
        app(SttRefusals::class)->record($kind, $source, SttRefusals::REPORTER_APP, $by?->id);
    }
}

/** [$device], given an AssemblyAI streaming token just now: only such a device's reports count. */
function streamed(Device $device): Device
{
    app(SttRefusals::class)->noteGrant($device);

    return $device;
}

function adminHome(object $test, ?User $as = null): string
{
    return (string) $test->actingAs($as ?? Fx::superAdmin(), 'web')->get('/admin')->assertOk()->getContent();
}

/** The banner's own element in [$page], as served (the menu names API Credentials too, and the overview lists every owner). */
function bannerOf(string $page): string
{
    $at = strpos($page, 'data-stt-refusals');
    if ($at === false) {
        return '';
    }
    $start = (int) strrpos(substr($page, 0, $at), '<');
    preg_match('~<([a-z][a-z0-9-]*)~A', $page, $open, 0, $start);
    preg_match_all('~<(/?)'.$open[1].'\b[^>]*>~', $page, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $start);
    $depth = 0;
    foreach ($tags as $tag) {
        $depth += $tag[1][0] === '' ? 1 : -1;
        if ($depth === 0) {
            return substr($page, $start, $tag[0][1] + strlen($tag[0][0]) - $start);
        }
    }

    return substr($page, $start);
}

/** Staff with only [$permissions] (two-step sign-in on, as /admin needs). */
function refusalStaffWith(array $permissions): User
{
    $role = StaffRole::query()->create(['key' => 'k'.uniqid(), 'name' => 'Role '.uniqid(), 'permissions' => $permissions, 'is_system' => false]);
    $user = Fx::user();
    $user->forceFill(['staff_role_id' => $role->id, 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();

    return $user->fresh();
}

/** The emails the array mailer took (the tests that need a real send, not Mail::fake()). */
function sentEmails(): int
{
    return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->count();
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

    it('takes only the documented kinds and sources, and not Live Translate, which runs on another engine', function () {
        $token = Fx::token(streamed(Fx::device()));
        foreach ([
            [],
            ['kind' => 'no_credit'],
            ['source' => 'captions'],
            ['kind' => 'out_of_money', 'source' => 'captions'],
            ['kind' => 'no_credit', 'source' => 'desktop'],
            ['kind' => 'no_credit', 'source' => 'live_translate'],
            ['kind' => ['no_credit'], 'source' => 'captions'],
        ] as $body) {
            $this->api($token)->postJson('/api/v1/stt/refusals', $body)->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        }
        expect(SttRefusals::SOURCES)->toBe(['captions', 'assist', 'dictation', 'phone']);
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

    it('stops one account past 24 a minute, however many devices it signs in', function () {
        $person = Fx::user();
        $report = fn (string $token) => $this->api($token)->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'phone']);
        foreach ([Fx::token(streamed(Fx::device($person))), Fx::token(streamed(Fx::device($person)))] as $token) {
            foreach (range(1, 12) as $_) {
                $report($token)->assertNoContent();
            }
        }
        // A third device of the same account is past the account's 24, though its own count is still at 0.
        $report(Fx::token(streamed(Fx::device($person))))->assertTooManyRequests();
        // Another account has its own count.
        $report(Fx::token(streamed(Fx::device())))->assertNoContent();
        expect((int) SttRefusal::query()->sum('total'))->toBe(25);

        // A minute on, the account may report again.
        $this->travel(61)->seconds();
        $report(Fx::token(streamed(Fx::device($person))))->assertNoContent();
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

    it('counts a report only from a device the server gave an AssemblyAI streaming token, for as long as its session can last', function () {
        $report = fn (Device $device) => $this->api(Fx::token($device))->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'captions']);

        // Never given a token: the same 204, nothing counted, so no device can raise the admin's alert on its own.
        $report(Fx::device())->assertNoContent();
        expect(SttRefusal::query()->count())->toBe(0)->and(app(SttRefusals::class)->alert())->toBeNull();

        // A refusal near the end of the longest session one token opens (3 hours) still counts.
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $device = streamed(Fx::device());
        $this->travelTo(Carbon::parse('2026-12-10 12:59:00'));
        $report($device)->assertNoContent();
        $this->travelTo(Carbon::parse('2026-12-10 13:01:00'));
        $report($device)->assertNoContent();
        expect((int) SttRefusal::query()->sum('total'))->toBe(2)
            ->and(SttRefusals::GRANT_SECONDS)->toBeGreaterThan(AssemblyAiDriver::MAX_SESSION_SECONDS + AssemblyAiDriver::REDEEM_SECONDS);

        // More than four hours and a minute after the token, it is gone.
        $this->travelTo(Carbon::parse('2026-12-10 14:01:01'));
        $report($device)->assertNoContent();
        expect((int) SttRefusal::query()->sum('total'))->toBe(2);
    });

    it('believes a device after an AssemblyAI token from stt/token, not after a Live Translate token or another engine\'s', function () {
        app(CredentialVault::class)->put('assemblyai', 'api_key', 'assemblyai_test_key_1234567890');
        app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
        Http::fake(fn () => Http::response(['token' => 't', 'api_key' => 'k', 'expires_at' => now()->addMinutes(5)->toIso8601String()], 200));
        $report = fn (string $token) => $this->api($token)->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'captions'])->assertNoContent();

        $translate = Fx::token(Fx::device());
        $this->api($translate)->postJson('/api/live-translate/token', ['mode' => 'game', 'target_language' => 'en'])->assertOk()->assertJsonPath('provider', 'soniox');
        $report($translate);
        expect(SttRefusal::query()->count())->toBe(0);

        $assembly = Fx::token(Fx::device());
        $this->api($assembly)->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->assertJsonPath('provider', 'assemblyai');
        $report($assembly);
        expect((int) SttRefusal::query()->sum('total'))->toBe(1);

        app(SettingsRepository::class)->set('provider.dictation', 'whispercpp_local');
        $local = Fx::token(Fx::device());
        $this->api($local)->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->assertJsonPath('provider', 'whispercpp_local');
        $report($local);
        expect((int) SttRefusal::query()->sum('total'))->toBe(1);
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

    it('counts no credit and a bad key as the server\'s, answers 502 provider_error and keeps AssemblyAI\'s words out of the log', function () {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
            $logged[] = $e->message.' '.json_encode($e->context);
        });
        Http::fakeSequence('streaming.eu.assemblyai.com/*')
            ->push(['error' => 'Your current account balance is negative. Please top up to continue using the API.'], 400)
            ->push(['error' => 'Authentication error, API token missing/invalid'], 401)
            ->push(['error' => 'Internal error'], 500)
            ->push(['token' => 'tok_1'], 200);
        $device = Fx::device();
        $token = Fx::token($device);
        $session = CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id]);

        $this->api($token)->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $session->id])
            ->assertStatus(502)->assertJsonPath('code', 'provider_error');
        $this->api($token)->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertStatus(502)->assertJsonPath('code', 'provider_error');
        $this->api($token)->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertStatus(502)->assertJsonPath('code', 'provider_error');
        $this->api($token)->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->assertJsonPath('provider', 'assemblyai');

        $rows = SttRefusal::query()->orderBy('kind')->get();
        expect($rows->map->only(['kind', 'source', 'reporter', 'total'])->all())->toBe([
            ['kind' => 'bad_key', 'source' => 'dictation', 'reporter' => 'server', 'total' => 1],
            ['kind' => 'no_credit', 'source' => 'captions', 'reporter' => 'server', 'total' => 1],
        ]);
        // The refusals were logged (report() in SttTokenController), by their kind only.
        $all = implode("\n", $logged);
        expect($all)->toContain('refused the streaming token request (no_credit, HTTP 400)')
            ->toContain('refused the streaming token request (bad_key, HTTP 401)')
            ->not->toContain('balance is negative')->not->toContain('top up')->not->toContain('API token missing');
    });

    it('makes one mail of a refusal, with the cause that AssemblyAI gave, and says "over" only when it is', function (int $status, string $error, string $broken) {
        config(['echoledger.alerts.email' => 'owner@example.test']);
        User::factory()->create(['email' => 'owner@example.test', 'is_super_admin' => true]);
        Http::fake(['streaming.eu.assemblyai.com/*' => Http::response(['error' => $error], $status)]);
        $token = Fx::token(Fx::device());
        $ask = fn () => $this->api($token)->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertStatus(502);

        $ask();
        foreach (range(1, 4) as $_) {
            Artisan::call('stt:refusal-alert');
            Artisan::call('echoledger:alarms');
            $this->travel(15)->minutes();
            $ask();
        }

        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toBe('What is broken: '.$broken);
        expectThreeLines(alarmMails()[0]);
    })->with([
        'no credit, said with 400' => [400, 'Your current account balance is negative. Please top up.', 'AssemblyAI takes nothing more from us: the credit is used up.'],
        'no credit, said with 403' => [403, 'Insufficient funds', 'AssemblyAI takes nothing more from us: the credit is used up.'],
        'the key' => [401, 'Authentication error, API token missing/invalid', 'AssemblyAI does not accept our key.'],
        'a no without a reason' => [403, 'Forbidden', 'AssemblyAI does not accept our key.'],
    ]);

    it('tells of Soniox too when it gives no key for a live stream, and that it is over with the next key', function (int $status, string $broken) {
        config(['echoledger.alerts.email' => 'owner@example.test']);
        app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
        $refuses = true;
        Http::fake(['api.soniox.com/*' => function () use (&$refuses, $status) {
            return $refuses ? Http::response(['message' => 'Account of Ali Khan'], $status) : Http::response(['api_key' => 'temp:k', 'expires_at' => now()->addMinutes(5)->toIso8601String()], 201);
        }]);
        $ask = fn () => $this->api(Fx::token(Fx::device()))->postJson('/api/live-translate/token', ['mode' => 'game', 'target_language' => 'en']);

        $ask()->assertStatus(502);
        $ask()->assertStatus(502);
        // Nobody who waits for the translation waits for the mail.
        expect(alarmMails())->toBe([]);
        Artisan::call('echoledger:alarms');
        expect(alarmMails())->toHaveCount(1)->and(alarmMails()[0]['lines'][0])->toBe('What is broken: '.$broken)
            ->and(alarmMails()[0]['lines'][1])->toContain('live translation and the text of some recordings')->and(implode(' ', alarmMails()[0]['lines']))->not->toContain('Ali');
        expectThreeLines(alarmMails()[0]);

        $refuses = false;
        $this->travel(11)->minutes();
        $ask()->assertOk();
        Artisan::call('echoledger:alarms');
        expect(alarmMails())->toHaveCount(2)->and(alarmMails()[1]['lines'][1])->toBe('What the customer sees: It works again.');
    })->with([
        'no credit' => [402, 'Soniox takes nothing more from us: the credit is used up.'],
        'the key' => [401, 'Soniox does not accept our key.'],
    ]);

    it('still answers 502 provider_error when the count cannot be written', function () {
        Http::fake(['streaming.eu.assemblyai.com/*' => Http::response(['error' => 'Insufficient funds'], 400)]);
        Schema::drop('stt_refusals');

        $this->api(Fx::token(Fx::device()))->postJson('/api/stt/token', ['use_case' => 'dictation'])
            ->assertStatus(502)->assertJsonPath('code', 'provider_error');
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

describe('the alert', function () {
    it('takes its kinds only from refusals in the last day, though an older one is on the same day', function () {
        $this->travelTo(Carbon::parse('2026-12-10 08:00:00'));
        refused(1, 'bad_key');
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00'));
        refused(2);

        // 26 hours after the bad key, 22 after no credit.
        $this->travelTo(Carbon::parse('2026-12-11 10:00:00'));
        $alert = app(SttRefusals::class)->alert();
        expect($alert['kinds'])->toBe(['no_credit' => 2])->and($alert['count'])->toBe(2)->and($alert['server'])->toBe([]);
    });

    it('is none when every refusal it would show was there before it was hidden', function () {
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        refused(2);
        $row = SttRefusal::query()->sole();
        // Hidden a second before the refusal's own time, with that count in it already.
        app(SettingsRepository::class)->set(SttRefusals::CLEARED, ['at' => now()->subSecond()->toIso8601String(),
            'base' => [$row->day->toDateString().'|no_credit|captions|app' => 2]]);

        expect(app(SttRefusals::class)->alert())->toBeNull()
            ->and(adminHome($this))->not->toContain('data-stt-refusals');
    });

    it('shows its times in the console\'s time zone and 12-hour format, the zone by its abbreviation or else its name, never as +00:00', function () {
        app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        refused(1);
        app(SttRefusals::class)->clear();
        $this->travel(5)->minutes();
        refused(1);

        $html = adminHome($this);
        expect($html)->toContain('1 live session refused at Dec 10, 2:05 PM PKT (')
            ->not->toContain('+00:00')->not->toContain(' UTC')->not->toContain('refused since');

        app(SettingsRepository::class)->set('display.timezone', 'Asia/Dubai');
        expect(app(SttRefusals::class)->shown(now()))->toBe('Dec 10, 1:05 PM Asia/Dubai');
    });

    it('says when the first and the last refusal were, not when the count starts', function () {
        app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
        $this->travelTo(Carbon::parse('2026-12-10 10:12:00'));
        refused(2);
        $this->travelTo(Carbon::parse('2026-12-10 15:46:00'));
        refused(3);

        $alert = app(SttRefusals::class)->alert();
        expect($alert['first_at']->toIso8601String())->toBe('2026-12-10T10:12:00+00:00')
            ->and(adminHome($this))->toContain('5 live sessions refused, the first at Dec 10, 3:12 PM and the last at 8:46 PM PKT (')
            ->not->toContain('refused since');
    });

    it('counts from the first refusal after it was hidden, though the day\'s count has older ones', function () {
        app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        refused(2);
        $this->travelTo(Carbon::parse('2026-12-10 09:30:00'));
        app(SttRefusals::class)->clear();
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        refused(1);
        $this->travelTo(Carbon::parse('2026-12-10 11:00:00'));
        refused(1);

        $refusals = app(SttRefusals::class);
        $alert = $refusals->alert();
        expect($alert['count'])->toBe(2)->and($alert['first_at']->toIso8601String())->toBe('2026-12-10T10:00:00+00:00')
            ->and($refusals->when($alert['first_at'], $alert['last_at'], $alert['count']))
            ->toBe(', the first at Dec 10, 3:00 PM and the last at 4:00 PM PKT');

        // A deploy empties the cache; the first refusal after the hide is kept, and the next one does not take its place.
        Cache::flush();
        $this->travelTo(Carbon::parse('2026-12-10 13:00:00'));
        refused(1);
        $alert = app(SttRefusals::class)->alert();
        expect($alert['count'])->toBe(3)->and($alert['first_at']->toIso8601String())->toBe('2026-12-10T10:00:00+00:00')
            ->and(app(SttRefusals::class)->when($alert['first_at'], $alert['last_at'], $alert['count']))
            ->toBe(', the first at Dec 10, 3:00 PM and the last at 6:00 PM PKT');

        // The next hide starts again from its own first refusal.
        app(SttRefusals::class)->clear();
        $this->travel(10)->minutes();
        refused(2);
        $alert = app(SttRefusals::class)->alert();
        expect($alert['count'])->toBe(2)->and($alert['first_at']->toIso8601String())->toBe('2026-12-10T13:10:00+00:00');
    });

    it('says one time when the first and the last refusal fall in the same minute', function () {
        app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
        $this->travelTo(Carbon::parse('2026-12-10 10:12:05'));
        refused(1);
        $this->travelTo(Carbon::parse('2026-12-10 10:12:40'));
        refused(1, 'bad_key');

        expect(adminHome($this))->toContain('2 live sessions refused (1 for no credit, 1 for the key) at Dec 10, 3:12 PM PKT (');
    });

    it('names the year only when it is not this year, and the last one\'s date only on another day', function () {
        app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
        $this->travelTo(Carbon::parse('2026-12-31 18:00:00'));
        refused(1);
        $this->travelTo(Carbon::parse('2027-01-01 06:00:00'));
        refused(1, 'bad_key');

        $refusals = app(SttRefusals::class);
        $alert = $refusals->alert();
        expect($refusals->when($alert['first_at'], $alert['last_at'], $alert['count']))
            ->toBe(', the first at Dec 31, 2026, 11:00 PM and the last at Jan 1, 11:00 AM PKT')
            ->and($refusals->shown($alert['last_at']))->toBe('Jan 1, 11:00 AM PKT');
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
            ->toContain('2 live sessions refused at')->toContain(SttRefusals::DASHBOARD_URL)->toContain('Open AssemblyAI dashboard')
            ->toContain('I&#039;ve added credit')->toContain('Workspace › Settings › Billing');
        expect((string) $this->get(Settings::getUrl(panel: 'admin'))->assertOk()->getContent())->toContain('data-stt-refusals');

        // Only the apps can see no credit (AssemblyAI says it on the live session), and the banner says so; once the
        // server's own request is refused for it too, the banner says that instead.
        expect($html)->toContain('The server can&#039;t see this refusal itself')->toContain('code 1008')->not->toContain('was refused too');
        app(SttRefusals::class)->record('no_credit', 'dictation', SttRefusals::REPORTER_SERVER);
        expect(adminHome($this))->toContain('The server&#039;s own request to AssemblyAI was refused too')->not->toContain('can&#039;t see this refusal');

        // A day after the last one it goes by itself.
        $this->travel(25)->hours();
        expect(adminHome($this))->not->toContain('data-stt-refusals');
    });

    it('names a bad key, with API Credentials as its main button', function () {
        refused(1, 'bad_key', 'dictation');
        $html = bannerOf(adminHome($this));
        expect($html)->toContain('AssemblyAI does not accept the key')->toContain('1 live session refused at')
            ->toContain('I&#039;ve fixed the key')->not->toContain('I&#039;ve added credit')
            ->toContain('Only the apps reported it so far')
            ->toContain(ApiCredentials::getUrl(panel: 'admin'))
            // The main button comes first.
            ->and(strpos($html, ApiCredentials::getUrl(panel: 'admin')))->toBeLessThan(strpos($html, SttRefusals::DASHBOARD_URL));

        app(SttRefusals::class)->record('bad_key', 'dictation', SttRefusals::REPORTER_SERVER);
        expect(adminHome($this))->toContain('The server&#039;s own request to AssemblyAI was refused too')->not->toContain('Only the apps reported it');
    });

    it('names both when both are open, with credit first', function () {
        refused(2);
        refused(1, 'bad_key', 'dictation');
        $html = bannerOf(adminHome($this));
        expect($html)->toContain('Live sessions refused: no AssemblyAI credit, and the key is not accepted')
            ->toContain('3 live sessions refused (2 for no credit, 1 for the key) at')
            ->toContain('I&#039;ve added credit and fixed the key')
            ->and(strpos($html, SttRefusals::DASHBOARD_URL))->toBeLessThan(strpos($html, ApiCredentials::getUrl(panel: 'admin')));
    });

    it('shows API Credentials only to the staff who manage the credentials', function () {
        refused(1, 'bad_key');
        $settingsOnly = refusalStaffWith(['settings.manage']);

        $html = adminHome($this, $settingsOnly);
        expect($html)->toContain('data-stt-refusals')->toContain('Open AssemblyAI dashboard')
            ->not->toContain(ApiCredentials::getUrl(panel: 'admin'))
            ->and(adminHome($this, refusalStaffWith(['settings.manage', 'credentials.manage'])))->toContain(ApiCredentials::getUrl(panel: 'admin'));
    });

    it('says how many accounts reported it, and which to a super admin, each a link to its page', function (int $hour, int $minute) {
        $this->travelTo(now()->setTime($hour, $minute, 30));
        $firstDay = now()->toDateString();
        $ana = Fx::user(['email' => 'ana@example.test']);
        $omar = Fx::user(['email' => 'omar@example.test']);
        foreach ([$ana, $omar, $omar] as $person) {
            $this->api(Fx::token(streamed(Fx::device($person))))->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'phone'])->assertNoContent();
        }
        // Too many at once is not this alert's: its account is not counted.
        $this->api(Fx::token(streamed(Fx::device())))->postJson('/api/v1/stt/refusals', ['kind' => 'too_many', 'source' => 'phone'])->assertNoContent();

        $html = bannerOf(adminHome($this));
        expect($html)->toContain('Reported by 2 accounts.')
            ->toContain('ana@example.test')->toContain('omar@example.test')
            ->toContain(e(CustomerResource::getUrl('view', ['record' => $ana], panel: 'admin')))
            ->toContain(e(CustomerResource::getUrl('view', ['record' => $omar], panel: 'admin')));

        // Staff who manage settings but are not super admins see the count, not who.
        expect(bannerOf(adminHome($this, refusalStaffWith(['settings.manage', 'customers.view']))))->toContain('Reported by 2 accounts.')
            ->not->toContain('ana@example.test')->not->toContain('omar@example.test');

        // Hidden, then one more: only that account counts.
        app(SttRefusals::class)->clear();
        $this->travel(1)->minutes();
        $this->api(Fx::token(streamed(Fx::device($ana))))->postJson('/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'phone'])->assertNoContent();
        expect(bannerOf(adminHome($this)))->toContain('Reported by 1 account.')->toContain('ana@example.test')->not->toContain('omar@example.test');

        // The list is kept two days, in the cache only. Each day has its own: one minute before midnight, the last report is in the next one.
        expect(Cache::get("stt-refusals:reporters:{$firstDay}"))->toHaveKeys([$ana->id, $omar->id])
            ->and(Cache::get('stt-refusals:reporters:'.now()->toDateString()))->toHaveKey($ana->id);
    })->with(['at noon' => [12, 0], 'over midnight' => [23, 59]]);

    it('goes with "I\'ve added credit", writes it to the activity log, and comes back with the next refusal, counting from then', function () {
        refused(4);
        $admin = Fx::superAdmin();
        $this->actingAs($admin, 'web');
        Livewire::test(Dashboard::class)
            ->callAction(TestAction::make('sttCreditAdded')->schemaComponent('stt-refusals'))
            ->assertHasNoActionErrors();
        expect(adminHome($this))->not->toContain('data-stt-refusals');

        $event = AuditEvent::query()->where('event', 'stt_refusals_cleared')->sole();
        expect($event->user_id)->toBe($admin->id)->and($event->summary)->toBe('Hid the refused live sessions alert')
            ->and(AuditLog::EVENTS['stt_refusals_cleared'])->toBe('Refused live sessions alert hidden');

        $this->travel(5)->minutes();
        refused(1);
        expect(adminHome($this))->toContain('data-stt-refusals')->toContain('1 live session refused at');
    });

    it('is only for the staff who manage settings', function () {
        refused(1);
        $support = Fx::user();
        $support->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'support')->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();

        expect(adminHome($this, $support->fresh()))->not->toContain('data-stt-refusals')
            ->and(adminHome($this))->toContain('data-stt-refusals');
    });
});

describe('the email', function () {
    it('goes to the super admins one time however many refusals come, and one time when it is over', function () {
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $owner = Fx::superAdmin();
        $other = Fx::superAdmin();
        Fx::user(); // not a super admin
        $run = function (): int {
            Artisan::call('stt:refusal-alert');

            return count(alarmMails());
        };

        expect($run())->toBe(0);
        refused(3);
        expect($run())->toBe(2)->and(array_column(alarmMails(), 'to'))->toEqualCanonicalizing([$owner->email, $other->email]);
        expectThreeLines(alarmMails()[0]);
        expect(alarmMails()[0]['lines'][0])->toBe('What is broken: AssemblyAI takes nothing more from us: the credit is used up.')
            ->and(alarmMails()[0]['lines'][2])->toContain('Only you can pay.');

        // More refusals the same day and the next: still the same problem.
        $this->travel(3)->hours();
        refused(2);
        expect($run())->toBe(2);
        $this->travelTo(Carbon::parse('2026-12-11 10:00:00'));
        refused(1);
        expect($run())->toBe(2);

        // A day without one says only that it was quiet: nobody has seen that it works.
        $this->travelTo(Carbon::parse('2026-12-12 13:00:00'));
        expect($run())->toBe(2);
        Artisan::call('echoledger:alarms');
        expect($run())->toBe(4)->and(alarmMails()[2]['subject'])->toContain('Quiet')->and($run())->toBe(4);
        expectThreeLines(alarmMails()[2]);
    });

    it('does not open again for an old refusal what is over, only for a new one', function (string $how) {
        config(['echoledger.alerts.email' => 'owner@example.test']);
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        Fx::superAdmin()->forceFill(['email' => 'owner@example.test'])->save();
        refused(1);
        Artisan::call('stt:refusal-alert');
        expect(alarmMails())->toHaveCount(1);
        $this->travel(1)->hours();
        if ($how === 'closed by hand') {
            Artisan::call('echoledger:alarms', ['--done' => array_values(app(Alarms::class)->open())[0]['number']]);
        }

        // The Overview shows the refusal for a day. Every 15 minutes a text comes from AssemblyAI, for 26 hours.
        foreach (range(1, 26 * 4) as $_) {
            if ($how === 'a finished text') {
                ErrorAlerts::companyWorks('assemblyai', now()->getTimestamp());
            }
            Artisan::call('echoledger:alarms');
            Artisan::call('stt:refusal-alert');
            $this->travel(15)->minutes();
        }
        expect(array_map(fn (array $mail): string => explode(' ', $mail['subject'])[3], alarmMails()))->toBe(['Problem', 'Over']);

        // Another kind of refusal is not this one; a new one is.
        refused(1, 'bad_key');
        Artisan::call('stt:refusal-alert');
        expect(alarmMails())->toHaveCount(3)->and(alarmMails()[2]['lines'][0])->toContain('does not accept our key');
        refused(1);
        Artisan::call('stt:refusal-alert');
        expect(alarmMails())->toHaveCount(4)->and(alarmMails()[3]['lines'][0])->toContain('the credit is used up');
    })->with(['a finished text', 'closed by hand']);

    it('keeps the end of one kind when the other goes on', function () {
        config(['echoledger.alerts.email' => 'owner@example.test']);
        Fx::superAdmin()->forceFill(['email' => 'owner@example.test'])->save();
        refused(1);
        Artisan::call('stt:refusal-alert');
        Artisan::call('echoledger:alarms', ['--done' => array_values(app(Alarms::class)->open())[0]['number']]);
        $this->travel(2)->hours();
        refused(1, 'bad_key');
        Artisan::call('stt:refusal-alert');
        Artisan::call('stt:refusal-alert');
        expect(array_column(array_column(alarmMails(), 'lines'), 0))->toHaveCount(3)->and(alarmMails()[2]['lines'][0])->toContain('does not accept our key');
    });

    it('is one for no credit and one for the key: two problems', function () {
        Fx::superAdmin();
        refused(2);
        refused(1, 'bad_key', 'phone');
        Artisan::call('stt:refusal-alert');
        expect(array_column(array_column(alarmMails(), 'lines'), 0))->toEqualCanonicalizing([
            'What is broken: AssemblyAI takes nothing more from us: the credit is used up.', 'What is broken: AssemblyAI does not accept our key.']);
    });

    it('goes to no suspended super admin', function () {
        $active = Fx::superAdmin();
        Fx::superAdmin()->forceFill(['suspended_at' => now()])->save();
        refused(1);

        Artisan::call('stt:refusal-alert');
        expect(array_column(alarmMails(), 'to'))->toBe([$active->email]);
    });

    it('tries again when it could not be sent, and says it in the super admins\' Activity meanwhile', function () {
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $admin = Fx::superAdmin();
        $down = true;
        $tries = 0;
        Event::listen(MessageSending::class, function () use (&$down, &$tries): void {
            $tries++;
            if ($down) {
                throw new TransportException('Connection could not be established with host "smtp.example.test:587"');
            }
        });
        refused(2);

        Artisan::call('stt:refusal-alert');
        expect(sentEmails())->toBe(0);
        $item = $admin->notifications()->sole();
        expect(ActivityFeed::kindOf($item))->toBe(ActivityFeed::SERVER_PROBLEM)
            ->and(htmlspecialchars_decode($item->data['title'], ENT_QUOTES))->toBe('Live sessions refused: no AssemblyAI credit')
            ->and(htmlspecialchars_decode($item->data['body'], ENT_QUOTES))->toContain('The email about it could not be sent')
            ->and($item->read_at)->toBeNull();

        // A mailer that fails is not asked every minute; the Activity item stays one.
        $this->travel(5)->minutes();
        Artisan::call('echoledger:alarms');
        Artisan::call('stt:refusal-alert');
        expect($tries)->toBe(1)->and($admin->notifications()->count())->toBe(1);

        // Ten minutes after the try it goes out, and the next run resolves the Activity item.
        $down = false;
        $this->travel(6)->minutes();
        Artisan::call('echoledger:alarms');
        expect(sentEmails())->toBe(1);
        Artisan::call('stt:refusal-alert');
        expect(sentEmails())->toBe(1)->and(DatabaseNotification::query()->sole()->getAttribute('resolved_at'))->not->toBeNull();
    });

    it('resolves the Activity item about an email that could not be sent once the alert is over', function () {
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        Fx::superAdmin();
        Event::listen(MessageSending::class, function (): void {
            throw new TransportException('Connection could not be established with host "smtp.example.test:587"');
        });
        refused(1);
        Artisan::call('stt:refusal-alert');
        expect(DatabaseNotification::query()->sole()->getAttribute('resolved_at'))->toBeNull();

        // A day with no refusal: the alert is over, and so is the item, though no email ever went out.
        $this->travel(25)->hours();
        Artisan::call('stt:refusal-alert');
        expect(app(SttRefusals::class)->alert())->toBeNull()->and(sentEmails())->toBe(0)
            ->and(DatabaseNotification::query()->sole()->getAttribute('resolved_at'))->not->toBeNull();
    });

    it('sends no second email after a deploy empties the cache', function () {
        $folder = sys_get_temp_dir().'/el-alarms-'.bin2hex(random_bytes(6));
        config(['echoledger.alerts.cache_store' => 'alerts', 'cache.stores.alerts.path' => $folder, 'cache.stores.alerts.lock_path' => $folder]);
        Fx::superAdmin();
        refused(1);
        Artisan::call('stt:refusal-alert');
        expect(sentEmails())->toBe(1);

        // optimize:clear, then a new refusal two hours later: no email.
        Cache::flush();
        $this->travel(2)->hours();
        refused(1);
        Artisan::call('stt:refusal-alert');
        expect(sentEmails())->toBe(1);
        File::deleteDirectory($folder);
    });

    it('sends one email when two runs go at the same moment', function () {
        Fx::superAdmin();
        refused(1);
        $nested = false;
        // The second run starts while the first is sending.
        Event::listen(MessageSending::class, function () use (&$nested): void {
            if (! $nested) {
                $nested = true;
                Artisan::call('stt:refusal-alert');
            }
        });

        Artisan::call('stt:refusal-alert');
        expect($nested)->toBeTrue()->and(sentEmails())->toBe(1);
    });

    it('is over when the admin says the credit was added, and says nothing more until a new refusal an hour later', function () {
        Fx::superAdmin();
        refused(2);
        Artisan::call('stt:refusal-alert');
        app(SttRefusals::class)->clear();
        Artisan::call('stt:refusal-alert');
        expect(sentEmails())->toBe(2)->and(alarmMails()[1]['subject'])->toContain('Over');

        $this->travel(1)->minutes();
        refused(1);
        Artisan::call('stt:refusal-alert');
        expect(sentEmails())->toBe(2);
        $this->travel(1)->hours();
        Artisan::call('echoledger:alarms');
        expect(sentEmails())->toBe(3);
    });

    it('tells of too many live sessions at once, with the run of the next minute', function () {
        config(['echoledger.alerts.email' => 'owner@example.test']);
        refused(1, 'too_many');
        expect(sentEmails())->toBe(0);
        Artisan::call('echoledger:alarms');
        expect(sentEmails())->toBe(1)->and(alarmMails()[0]['lines'][0])->toContain('AssemblyAI has no room for more from us');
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
