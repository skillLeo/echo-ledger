<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\ApiCredentials;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientPlace;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountEraser;
use App\Services\Assist\RelayHealth;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\LibraryOrganiser;
use App\Services\Madad\CallKeys;
use App\Services\Madad\CallRights;
use App\Services\Madad\CallTicket;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use App\Services\Usage\AiPause;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The ticket of a captioned call (docs/MADAD_API.md): who gets one, what it says, what it holds back, and the key that
| signs it. The relay's side checks the same finished ticket (fixtures/call_ticket.json).
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once __DIR__.'/Support/pack_world.php';

const TICKET_RULE = ['kind' => 'price', 'op' => 'at_least', 'text' => 'Not below 4,321 SAR', 'value' => ['kind' => 'amount', 'value' => 4321, 'unit' => 'SAR']];

uses(ApiClient::class, AdminTestHelpers::class);

beforeEach(function (): void {
    $this->freezeSecond();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    callTicketsSetUp();
    $this->device = Fx::device();
    callChecksFor($this->device);
});

/** A call [$device] is recording now. */
function runningCall(Device $device, array $attributes = []): CaptureSession
{
    return Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $device->workspace_id, 'title' => 'SECRET-TITLE', ...$attributes]);
}

/** @param  array<string, mixed>  $asked */
function askTicket(Device $device, CaptureSession|string $call, array $asked = []): TestResponse
{
    // The relay said a moment ago that it takes tickets, however far the test has moved the clock.
    callTicketsSetUp();

    return test()->api(Fx::token($device))->postJson('/api/madad/calls/'.($call instanceof CaptureSession ? $call->id : $call).'/ticket', $asked);
}

function signedKeysCall(string $secret = ASSIST_SECRET): TestResponse
{
    return callQuestion('GET', '/api/internal/madad/call-keys', secret: $secret);
}

/** The name of the key [$ticket] was signed with. */
function ticketKid(string $ticket): string
{
    return json_decode((string) base64_decode(strtr(explode('.', $ticket)[0], '-_', '+/')), true)['kid'];
}

/** [$cents] the checks of [$user] cost. */
function checksCost(User $user, int $cents, array $attributes = []): void
{
    UsageLedgerEntry::query()->create(['workspace_id' => $user->current_workspace_id, 'user_id' => $user->id, 'source' => 'server', 'report_id' => 'checks/'.Str::ulid(),
        'use_case' => CallTicket::USE_CASE, 'provider' => 'azure_mai', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0,
        'cost_usd' => $cents / 100, 'billable' => true, 'occurred_at' => now(), ...$attributes]);
}

describe('a relay on the same computer', function (): void {
    /** Asks for a ticket while the server runs as [$env] and its relay's address is [$address]. */
    $asked = function (string $env, string $address): TestResponse {
        app(CallKeys::class)->ready() || app(CallKeys::class)->rotate();
        app(SettingsRepository::class)->set('relay.url', $address);
        app()->detectEnvironment(fn (): string => $env);
        try {
            return test()->api(Fx::token(test()->device))->postJson('/api/madad/calls/'.runningCall(test()->device)->id.'/ticket');
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    };

    it('stands in the ticket of a server that runs beside it', function (string $env) use ($asked): void {
        expect($asked($env, 'ws://127.0.0.1:8090')->assertOk()->json('url'))->toBe('ws://127.0.0.1:8090/v1/call');
    })->with(['local', 'testing']);

    it('never stands in the ticket of any other server, even where it was set', function (string $env) use ($asked): void {
        $answer = $asked($env, 'ws://127.0.0.1:8090');
        expect($answer->status())->toBe(503)->and($answer->getContent())->not->toContain('127.0.0.1');
    })->with(['production', 'staging', 'Local', '']);

    it('is that number with a port and nothing else', function (string $address) use ($asked): void {
        $answer = $asked('local', $address);
        expect($answer->status())->toBe(503)->and($answer->getContent())->not->toContain('ws:');
    })->with([
        'ws://localhost:8090', 'ws://127.0.0.2:8090', 'ws://10.0.0.1:8090', 'ws://127.0.0.1', 'ws://127.0.0.1:0', 'ws://127.0.0.1:65536', 'ws://127.0.0.1:8090/elsewhere',
        'ws://127.0.0.1:8090@10.0.0.1', "ws://127.0.0.1:8090\n", 'http://127.0.0.1:8090', '127.0.0.1:8090', 'ws://[::1]:8090',
    ]);

    it('leaves a server with a public relay as it was', function (string $env) use ($asked): void {
        app(SettingsRepository::class)->set('relay.url', 'relay.example.com');
        callTicketsSetUp();
        expect($asked($env, 'relay.example.com')->assertOk()->json('url'))->toBe('wss://relay.example.com/v1/call');
    })->with(['local', 'production']);
});

describe('what a ticket says', function (): void {
    it('names the person, the workspace, the call, the device and each right, and nothing a person could be known by', function (): void {
        $call = runningCall($this->device);
        $answer = askTicket($this->device, $call, ['langs' => ['me' => 'ur', 'them' => 'ar-AE']])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        expect(array_keys($answer->json()))->toBe(['url', 'token', 'expires_at', 'rights', 'file_id', 'file_v'])
            ->and($answer->json('url'))->toBe('wss://relay.example.com/v1/call')
            ->and($answer->json('expires_at'))->toBe(now()->addSeconds(900)->toAtomString());
        $claims = callClaims($answer->json('token'));
        expect($claims['jti'])->toMatch('/^[0-9A-Za-z]{26}$/');
        unset($claims['jti']);
        expect($claims)->toBe([
            'iss' => 'echoledger', 'aud' => 'madad-call', 'sub' => (string) $this->device->user_id, 'ws' => (string) $this->device->workspace_id,
            'sid' => $call->id, 'dev' => (string) $this->device->id, 'iat' => now()->getTimestamp(), 'exp' => now()->getTimestamp() + 900,
            'n' => 1, 'rights' => ['ear2', 'again', 'checks', 'sentences', 'web', 'agreed'], 'langs' => ['me' => 'ur', 'them' => 'ar-AE'],
            // The checks that found fewer than 90 of 100 problems (CheckSwitchesTest).
            'quiet' => [1, 2, 3, 4, 6], 'cents' => 150,

        ]);
        $text = (string) $answer->getContent().json_encode($claims);
        foreach (['SECRET-TITLE', $this->device->user->name, $this->device->user->email] as $private) {
            expect($text)->not->toContain($private);
        }
    });

    it('signs as the finished example that the relay tests against', function (): void {
        $example = json_decode((string) file_get_contents(__DIR__.'/fixtures/call_ticket.json'), true);

        expect(CallKeys::ticket($example['claims'], $example['header']['kid'], (string) hex2bin($example['seed_hex'])))->toBe($example['ticket']);
    });

    it('counts the tickets of a call, also two of the same second', function (): void {
        $call = runningCall($this->device);
        $first = callClaims(askTicket($this->device, $call)->json('token'));
        $second = callClaims(askTicket($this->device, $call)->json('token'));

        expect([$first['n'], $second['n']])->toBe([1, 2])->and($first['iat'])->toBe($second['iat'])->and($first['jti'])->not->toBe($second['jti'])
            ->and(callClaims(askTicket($this->device, runningCall($this->device))->json('token'))['n'])->toBe(1);
    });

    it('leaves out only the right that is missing', function (Closure $without, array $missing): void {
        $without($this->device);
        $answer = askTicket($this->device, runningCall($this->device))->assertOk();

        expect($answer->json('rights'))->toBe(array_values(array_diff(['ear2', 'again', 'checks', 'sentences', 'web', 'agreed'], $missing)))
            ->and(callClaims($answer->json('token'))['rights'])->toBe($answer->json('rights'))
            ->and(MadadCall::acrossPeople()->sole()->rights)->toBe($answer->json('rights'));
    })->with([
        'the second ear, its flag off' => [fn (Device $d) => callChecksFor($d, array_diff(CALL_FLAGS, ['md_ear2'])), ['ear2']],
        'listen again, its flag off' => [fn (Device $d) => callChecksFor($d, array_diff(CALL_FLAGS, ['gt_doubt'])), ['again']],
        'agreed, its flag off' => [fn (Device $d) => callChecksFor($d, array_diff(CALL_FLAGS, ['md_agreed'])), ['agreed']],
        'checks and what comes with them, their flag off' => [fn (Device $d) => callChecksFor($d, array_diff(CALL_FLAGS, ['md_check'])), ['checks', 'sentences', 'web']],
        'the second ear, no engine open' => [fn () => config(['madad.MA-04d.rights.ear2.engines' => ['munsit', 'echonova', 'openai']]), ['ear2']],
        'listen again, no engine open' => [fn () => config(['madad.MA-04d.rights.again.engines' => ['openai']]), ['again']],
        'checks, no engine open' => [fn () => config(['madad.MA-04d.rights.checks.engines' => ['openai']]), ['checks']],
        'sentences, no engine open' => [fn () => config(['madad.MA-04d.rights.sentences.engines' => ['gemini']]), ['sentences']],
        'web, no engine at all' => [fn () => config(['madad.MA-04d.rights.web.engines' => []]), ['web']],
        'agreed, not given to this person' => [function (Device $d): void {
            config(['madad.MA-04d.rights.agreed.feature' => 'live_translate']);
            $d->user->forceFill(['entitlement_overrides' => ['features' => ['live_translate' => false]]])->save();
        }, ['agreed']],
        'agreed, its feature written wrong' => [fn () => config(['madad.MA-04d.rights.agreed.feature' => 'call_translation']), ['agreed']],
        'web, its line left out of the settings' => [fn () => config(['madad.MA-04d.rights.web' => null]), ['web']],
    ]);

    it('lets the second ear hear every line of our user only with its own switch, and only at a company with room', function (): void {
        $rights = fn (): array => askTicket($this->device, runningCall($this->device))->assertOk()->json('rights');
        $today = ['ear2', 'again', 'checks', 'sentences', 'web', 'agreed'];
        expect(InterfaceFlags::defaultAvailability('md_ear2_me'))->toBe('off')->and($rights())->toBe($today);

        madadFlag('md_ear2_me', true);
        expect($rights())->toBe([...$today, 'ear2_me']);

        // Without the second ear itself it is nothing, and it opens no call alone.
        callChecksFor($this->device, array_diff(CALL_FLAGS, ['md_ear2']));
        expect($rights())->toBe(array_values(array_diff($today, ['ear2'])));
        callChecksFor($this->device, []);
        askTicket($this->device, runningCall($this->device))->assertForbidden()->assertJsonPath('code', 'turned_off');

        // Groq hears ten lines a minute: these lines would take them from those with a number in them.
        callChecksFor($this->device);
        expect(config('madad.MA-04d.rights.ear2.engines'))->toContain('groq')
            ->and(config('madad.MA-04d.rights.ear2_me.engines'))->toBe(array_values(array_diff(config('madad.MA-04d.rights.ear2.engines'), ['groq'])));
        foreach (config('madad.MA-04d.rights.ear2_me.engines') as $company) {
            expect(config("madad.MA-14a.limits.{$company}.a_minute") ?? 100)->toBeGreaterThanOrEqual(100, $company);
        }
        config(['madad.MA-04d.rights.ear2.engines' => ['groq'], 'madad.MA-04d.rights.ear2_me.engines' => []]);
        openEngines();
        expect($rights())->not->toContain('ear2_me');
    });

    it('lets a model translate a line for whoever has the translated captions, also without a single check', function (): void {
        madadFlag('gt_captions', true);
        $every = ['ear2', 'again', 'checks', 'sentences', 'web', 'agreed', 'translate'];
        expect(CallRights::ALL)->toBe([...$every, 'ear2_me', 'every_line'])
            ->and(askTicket($this->device, runningCall($this->device))->assertOk()->json('rights'))->toBe($every);

        callChecksFor($this->device, []);
        $answer = askTicket($this->device, runningCall($this->device))->assertOk();
        expect($answer->json('rights'))->toBe(['translate'])
            ->and(callClaims($answer->json('token')))->toMatchArray(['rights' => ['translate'], 'cents' => 150]);
    });

    it('lets no model translate a line when one thing for it is missing', function (Closure $without, int $status, string $code): void {
        madadFlag('gt_captions', true);
        callChecksFor($this->device, []);
        $without($this->device);

        askTicket($this->device->fresh(), runningCall($this->device))->assertStatus($status)->assertJsonPath('code', $code)->assertJsonMissingPath('token');
    })->with([
        'its flag off' => [fn () => madadFlag('gt_captions', false), 403, 'turned_off'],
        'its line left out of the settings' => [fn () => config(['madad.MA-04d.rights.translate' => null]), 403, 'turned_off'],
        'a plan without translated captions' => [fn (Device $d) => callChecksFor($d, [], 'free'), 403, 'feature_not_in_plan'],
        'taken from this person' => [fn (Device $d) => $d->user->forceFill(['entitlement_overrides' => ['features' => ['call_translate' => false]]])->save(), 403, 'feature_not_in_plan'],
        'no model may get words of a call' => [fn () => config(['madad.MA-04d.engines_not_allowed' => ['anthropic']]), 503, 'provider_not_configured'],
    ]);

    it('keeps the file chosen for the call, with a new number for each other choice', function (): void {
        $call = runningCall($this->device);
        $file = fn (array $asked = []): array => array_intersect_key(callClaims(askTicket($this->device, $call, $asked)->assertOk()->json('token')), ['file_id' => 1, 'file_v' => 1]);
        [$first, $second] = [Fx::client($this->device->user, 'SECRET-CLIENT'), Fx::client($this->device->user, 'Other')];

        expect($file())->toBe([])
            ->and($file(['file_id' => $first->id]))->toBe(['file_id' => $first->id, 'file_v' => 1])
            ->and($file())->toBe(['file_id' => $first->id, 'file_v' => 1])
            ->and($file(['file_id' => $first->id]))->toBe(['file_id' => $first->id, 'file_v' => 1])
            ->and($file(['file_id' => $second->id, 'file_v' => 1]))->toBe(['file_id' => $second->id, 'file_v' => 2])
            ->and($file(['file_id' => null, 'file_v' => 2]))->toBe([])
            ->and($file(['file_id' => $first->id, 'file_v' => 3]))->toBe(['file_id' => $first->id, 'file_v' => 4]);
    });

    it('takes each pick of the app in turn, which sends no number the first time', function (): void {
        $call = runningCall($this->device);
        $says = fn (array $asked): array => array_intersect_key(callClaims(askTicket($this->device, $call, $asked)->assertOk()->json('token')), ['file_id' => 1, 'file_v' => 1]);
        [$first, $second] = [Fx::client($this->device->user, 'First'), Fx::client($this->device->user, 'Second')];

        // The bodies of the computer's Choice::asks (desktop/src-tauri/src/hearing/app.rs): a person, nobody, as before.
        expect($says(['file_id' => $first->id]))->toBe(['file_id' => $first->id, 'file_v' => 1])
            ->and($says(['file_id' => $second->id]))->toBe(['file_id' => $second->id, 'file_v' => 2])
            ->and($says([]))->toBe(['file_id' => $second->id, 'file_v' => 2])
            ->and($says(['file_id' => null]))->toBe([])
            ->and($says(['file_id' => $first->id]))->toBe(['file_id' => $first->id, 'file_v' => 4]);
    });

    it('says when something of the file was saved or went last, so that the relay asks for a pack that is older', function (Closure $before, Closure $change): void {
        [$call, $file] = [runningCall($this->device), Fx::client($this->device->user, 'SECRET-CLIENT')];
        $says = fn (array $asked = []): mixed => callClaims(askTicket($this->device, $call, $asked)->assertOk()->json('token'))['pack_v'] ?? null;
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
        $there = $before($file, $door);
        expect($says())->toBeNull()->and($says(['file_id' => $file->id]))->toBeInt();
        $this->travel(1)->minutes();
        $pack = CallPack::of($file->fresh())['version'];
        expect($says())->toBeLessThanOrEqual($pack);

        $this->travel(1)->minutes();
        $change($file, $door, $there);

        expect($says())->toBeGreaterThan($pack);
        $this->travel(1)->minutes();
        expect($says())->toBeLessThanOrEqual(CallPack::of($file->fresh())['version']);
    })->with([
        'a new topic' => [fn () => null, fn (Client $file, ProjectFacts $door) => $door->saveTopic('logo', 'price', ['en' => 'Logo'], 'user')],
        'a new rule' => [fn () => null, fn (Client $file, ProjectFacts $door) => $door->addRule(TICKET_RULE)],
        'a rule that is taken away' => [fn (Client $file, ProjectFacts $door) => $door->addRule(TICKET_RULE), fn (Client $file, ProjectFacts $door, string $rule) => $door->removeRule($rule)],
        'another name of the file' => [fn () => null, fn (Client $file) => $file->update(['name' => 'Other'])],
        'where the other side is' => [fn () => null, fn (Client $file) => ClientPlace::query()->create(['workspace_id' => $file->workspace_id, 'user_id' => $file->user_id, 'client_id' => $file->id, 'country' => 'PK', 'city' => 'karachi'])],
        'a call that goes to the bin' => [fn (Client $file) => packCall($file, '2026-12-20 10:00'), fn (Client $file, ProjectFacts $door, CaptureSession $gone) => $gone->delete()],
    ]);

    it('has a pack asked for again that was made while something was being saved', function (): void {
        [$call, $file] = [runningCall($this->device), Fx::client($this->device->user, 'SECRET-CLIENT')];
        $this->travel(1)->minutes();
        ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id)->addRule(TICKET_RULE);
        $this->travel(2)->seconds();

        expect(callClaims(askTicket($this->device, $call, ['file_id' => $file->id])->assertOk()->json('token'))['pack_v'])->toBeGreaterThan(CallPack::of($file->fresh())['version']);
    });

    it('leaves a move on the website alone when the app asks with what it knew before', function (bool $toInbox): void {
        $call = runningCall($this->device);
        [$first, $second, $third] = array_map(fn (string $name) => Fx::client($this->device->user, $name), ['First', 'Second', 'Third']);
        $file = fn (array $asked): array => array_intersect_key(callClaims(askTicket($this->device, $call, $asked)->assertOk()->json('token')), ['file_id' => 1, 'file_v' => 1]);
        $row = fn (): array => MadadCall::acrossPeople()->sole()->only(['client_id', 'file_version']);
        $file(['file_id' => $first->id, 'file_v' => 0]);
        $call->fresh()->update(['client_id' => $first->id]);
        app(LibraryOrganiser::class)->update($call->fresh(), ['client_id' => $toInbox ? null : $second->id]);
        $moved = ['client_id' => $toInbox ? null : $second->id, 'file_version' => 2];
        expect($row())->toBe($moved);

        // The app still has the first one: with its number, and with one that never was.
        $says = $toInbox ? [] : ['file_id' => $second->id, 'file_v' => 2];
        foreach ([1, 3] as $knew) {
            expect($file(['file_id' => $first->id, 'file_v' => $knew]))->toBe($says)->and($row())->toBe($moved);
        }
        expect($file(['file_id' => null, 'file_v' => 1]))->toBe($says)->and($row())->toBe($moved);

        // Who has seen the move may pick again.
        expect($file(['file_id' => $third->id, 'file_v' => 2]))->toBe(['file_id' => $third->id, 'file_v' => 3]);
        foreach ([-1, '2', 1.5] as $wrong) {
            askTicket($this->device, $call, ['file_id' => $first->id, 'file_v' => $wrong])->assertUnprocessable();
        }
    })->with(['to another project' => false, 'back to the Inbox' => true]);

    it('names the choice that counts beside each ticket, and leaves a move alone when a pick is told again because its answer was lost', function (): void {
        $call = runningCall($this->device);
        [$first, $second] = [Fx::client($this->device->user, 'First'), Fx::client($this->device->user, 'Second')];
        $says = fn (array $asked = []): array => array_intersect_key(askTicket($this->device, $call, $asked)->assertOk()->json(), ['file_id' => 1, 'file_v' => 1]);
        $moves = fn (?Client $to) => app(LibraryOrganiser::class)->update($call->fresh(), ['client_id' => $to?->id]);
        expect($says())->toBe(['file_id' => null, 'file_v' => 0]);

        // The bodies of the two apps: a pick without a number, and with the last one they heard when they tell it again.
        expect($says(['file_id' => $first->id]))->toBe(['file_id' => $first->id, 'file_v' => 1]);
        $call->fresh()->update(['client_id' => $first->id]);
        $moves($second);
        expect($says(['file_id' => $first->id, 'file_v' => 0]))->toBe(['file_id' => $second->id, 'file_v' => 2]);
        $moves(null);
        expect($says(['file_id' => $first->id, 'file_v' => 0]))->toBe(['file_id' => null, 'file_v' => 3])
            ->and($says())->toBe(['file_id' => null, 'file_v' => 3])
            // Picked after the move, it is the newest.
            ->and($says(['file_id' => $first->id]))->toBe(['file_id' => $first->id, 'file_v' => 4]);
    });

    it('lets the newer one count when a pick is told again: the pick, or the move on the website', function (array $story, ?string $counts): void {
        $call = runningCall($this->device);
        $files = array_map(fn (string $name): string => Fx::client($this->device->user, $name)->id, ['A' => 'First', 'B' => 'Second', 'C' => 'Third']);
        $says = fn (array $asked): array => askTicket($this->device, $call, $asked)->assertOk()->json();
        $knew = $says(['file_id' => $files['A']])['file_v'];
        $call->fresh()->update(['client_id' => $files['A']]);

        [$picked, $picked_at] = [null, null];
        foreach ($story as [$does, $to]) {
            $this->travel(20)->seconds();
            $file = $to === null ? null : $files[$to];
            if ($does === 'website') {
                app(LibraryOrganiser::class)->update($call->fresh(), ['client_id' => $file]);

                continue;
            }
            if ($does === 'is heard' || $does === 'asks') {
                $knew = $says($does === 'asks' ? [] : ['file_id' => $file])['file_v'];

                continue;
            }
            [$picked, $picked_at] = [$file, now()];
            if ($does === 'arrives') {
                $says(['file_id' => $file]); // The app never hears the answer.
            }
        }
        $this->travel(20)->seconds();
        $told = ['file_id' => $picked, 'file_v' => $knew, 'file_ms' => (int) $picked_at->diffInMilliseconds(now())];
        $answer = $says($told);

        $expected = $counts === null ? null : $files[$counts];
        $row = MadadCall::acrossPeople()->sole();
        expect($answer['file_id'])->toBe($expected)->and($row->client_id)->toBe($expected)->and($answer['file_v'])->toBe($row->file_version);
        // Told once more it changes nothing.
        expect(array_intersect_key($says($told), ['file_id' => 1, 'file_v' => 1]))->toBe(array_intersect_key($answer, ['file_id' => 1, 'file_v' => 1]));
    })->with([
        'moved, then picked, and the pick never came' => [[['website', 'B'], ['is lost', 'C']], 'C'],
        'picked, and the answer was lost, then moved' => [[['arrives', 'C'], ['website', 'B']], 'B'],
        'picked, and the pick never came, then moved' => [[['is lost', 'C'], ['website', 'B']], 'B'],
        'taken out of its project, then picked' => [[['website', null], ['is lost', 'C']], 'C'],
        'picked, then taken out of its project' => [[['is lost', 'C'], ['website', null]], null],
        'moved, then "no file" was picked' => [[['website', 'B'], ['is lost', null]], null],
        'two picks, and only the older one came' => [[['arrives', 'B'], ['is lost', 'C']], 'C'],
        'moved between two picks' => [[['arrives', 'C'], ['website', 'B'], ['is lost', 'C']], 'C'],
        'moved two times, picked in between' => [[['website', 'B'], ['is lost', 'C'], ['website', 'A']], 'A'],
        // The call has no file then, and a move on the website gives it none: it is newer than the pick all the same.
        'taken out, picked, then moved' => [[['website', null], ['is lost', 'C'], ['website', 'B']], null],
        'the same, and the app knew that it was taken out' => [[['website', null], ['asks', null], ['is lost', 'C'], ['website', 'B']], null],
        'taken out, picked, then moved to the very same one' => [[['website', null], ['is lost', 'B'], ['website', 'B']], 'B'],
        'the call has no file, picked, then taken out of its project' => [[['is heard', null], ['is lost', 'C'], ['website', null]], null],
        'picked, then moved to the one that counts already' => [[['is heard', 'C'], ['is lost', 'B'], ['website', 'C']], 'C'],
        // The app asks once more when it finds a file it had told itself, with the number of the choice that counts.
        'picked, then moved, and the app knows the number of the move' => [[['is lost', 'C'], ['website', 'B'], ['asks', null]], 'B'],
        'moved, then picked, with the number of the move' => [[['website', 'B'], ['asks', null], ['is lost', 'C']], 'C'],
    ]);

    it('leaves the choice alone when nobody knows which one is newer', function (): void {
        $call = runningCall($this->device);
        [$first, $second, $third] = array_map(fn (string $name) => Fx::client($this->device->user, $name), ['First', 'Second', 'Third']);
        $says = fn (array $asked): array => array_intersect_key(askTicket($this->device, $call, $asked)->assertOk()->json(), ['file_id' => 1, 'file_v' => 1]);
        $says(['file_id' => $first->id]);
        $call->fresh()->update(['client_id' => $first->id]);
        app(LibraryOrganiser::class)->update($call->fresh(), ['client_id' => $second->id]);
        $chosen = MadadCall::acrossPeople()->sole()->file_chosen_ms;
        expect($chosen)->toBe((int) now()->getTimestampMs());
        $moved = ['file_id' => $second->id, 'file_v' => 2];

        $this->travel(30)->seconds();
        // An app that does not say when it was picked, and the very same moment.
        foreach ([[], ['file_ms' => 30_000]] as $when) {
            expect($says(['file_id' => $third->id, 'file_v' => 1, ...$when]))->toBe($moved);
        }
        // A ticket is no choice, and the time of the choice stays.
        expect(MadadCall::acrossPeople()->sole()->file_chosen_ms)->toBe($chosen);
        // A choice from before the server kept the time.
        MadadCall::acrossPeople()->toBase()->update(['file_chosen_ms' => null]);
        expect($says(['file_id' => $third->id, 'file_v' => 1, 'file_ms' => 5]))->toBe($moved);
        foreach ([-1, '2', 1.5] as $wrong) {
            askTicket($this->device, $call, ['file_id' => $third->id, 'file_v' => 1, 'file_ms' => $wrong])->assertUnprocessable();
        }
    });

    it('does not find a file of somebody else, and gives no ticket and changes no choice', function (): void {
        $call = runningCall($this->device);
        $own = Fx::client($this->device->user, 'Own');
        askTicket($this->device, $call, ['file_id' => $own->id])->assertOk();
        $mate = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($this->device->workspace_id), $mate);
        app(Workspaces::class)->switchTo($mate, Workspace::query()->findOrFail($this->device->workspace_id));

        foreach ([Fx::client(Fx::user())->id, Fx::client($mate->refresh())->id, Fx::MISSING_ID] as $foreign) {
            askTicket($this->device, $call, ['file_id' => $foreign])->assertNotFound()->assertJsonPath('code', 'file_not_found')->assertJsonMissingPath('token');
        }
        expect(MadadCall::acrossPeople()->sole())->client_id->toBe($own->id)->file_version->toBe(1)->tickets->toBe(1);
    });

    it('takes only language tags', function (): void {
        $call = runningCall($this->device);
        foreach (['Arabic', 'ar_AE', "ar\nur", 'x', 'ar-AE; drop'] as $language) {
            askTicket($this->device, $call, ['langs' => ['them' => $language]])->assertUnprocessable();
        }
        askTicket($this->device, $call, ['langs' => ['us' => 'ar']])->assertUnprocessable();
        expect(callClaims(askTicket($this->device, $call, ['langs' => ['me' => 'ur-Latn-PK', 'them' => null]])->json('token'))['langs'])->toBe(['me' => 'ur-Latn-PK']);
    });
});

describe('who gets one', function (): void {
    it('answers the same for every call that is not this device\'s own in this workspace', function (): void {
        $user = $this->device->user;
        $team = Workspace::query()->findOrFail($this->device->workspace_id);
        $mate = Fx::user();
        app(Workspaces::class)->addMember($team, $mate);
        app(Workspaces::class)->switchTo($mate, $team);
        $stranger = Fx::device();
        $second = Fx::device($user, ['workspace_id' => $team->id]);
        $calls = [
            'nobody has' => Fx::MISSING_ID,
            'no id' => 'x',
            'another workspace' => runningCall($stranger),
            'a teammate' => runningCall(Fx::device($mate->refresh(), ['workspace_id' => $team->id])),
            'their other device' => runningCall($second),
            // Over, and not theirs: the answer must not say that it is over.
            'a stranger, over' => runningCall($stranger, ['status' => SessionStatus::Completed]),
        ];
        $answers = array_map(fn ($call) => askTicket($this->device, $call)->assertNotFound()->assertJsonMissingPath('token')->getContent(), $calls);

        expect(array_unique($answers))->toHaveCount(1)->and(MadadCall::acrossPeople()->count())->toBe(0);
    });

    it('does not find the call from the same person\'s other workspace', function (): void {
        $call = runningCall($this->device);
        $other = Workspace::query()->findOrFail(Fx::user()->current_workspace_id);
        app(Workspaces::class)->addMember($other, $this->device->user);
        $there = Fx::device($this->device->user, ['workspace_id' => $other->id]);
        callChecksFor($there);

        askTicket($there, $call)->assertNotFound()->assertJsonPath('code', 'session_not_found');
        // Also when the very device that records was moved there.
        $this->device->forceFill(['workspace_id' => $other->id])->save();
        askTicket($this->device->fresh(), $call)->assertNotFound()->assertJsonPath('code', 'session_not_found');
        expect(MadadCall::acrossPeople()->count())->toBe(0);
    });

    it('says why there is none, in one order, and writes and holds nothing', function (Closure $because, int $status, string $code, array $more = []): void {
        $call = runningCall($this->device);
        $because($this->device, $call);
        $answer = askTicket($this->device->fresh(), $call);

        $answer->assertStatus($status)->assertJsonPath('code', $code)->assertJsonMissingPath('token')->assertJsonMissingPath('url');
        foreach ($more as $path => $value) {
            $answer->assertJsonPath($path, $value);
        }
        expect(MadadCall::acrossPeople()->count())->toBe(0);
    })->with([
        // Everything else is wrong as well: what stands first decides.
        'over' => [function (Device $d, CaptureSession $c): void {
            $c->forceFill(['status' => SessionStatus::Completed])->save();
            callChecksFor($d, [], 'free');
        }, 409, 'session_not_recording'],
        'left open since four hours' => [fn (Device $d, CaptureSession $c) => $c->forceFill(['created_at' => now()->subHours(4)])->save(), 409, 'session_not_recording'],
        'may only view' => [function (Device $d): void {
            $team = Workspace::query()->findOrFail($d->workspace_id);
            app(Workspaces::class)->addMember($team, Fx::user(), WorkspaceRole::Owner);
            DB::table('workspace_user')->where(['workspace_id' => $team->id, 'user_id' => $d->user_id])->update(['role' => WorkspaceRole::Viewer->value]);
            callChecksFor($d, [], 'free');
        }, 403, 'not_allowed'],
        'every flag off' => [fn (Device $d) => callChecksFor($d, [], 'free'), 403, 'turned_off', ['feature' => 'call_checks']],
        'not in the plan' => [function (Device $d): void {
            callChecksFor($d, CALL_FLAGS, 'free');
            app(CredentialVault::class)->forget(CallKeys::PROVIDER, CallKeys::CURRENT);
        }, 403, 'feature_not_in_plan', ['feature' => 'call_translate', 'lowest_plan' => 'pro']],
        'AI paused for everybody' => [function (): void {
            app(SettingsRepository::class)->set('budget.monthly_usd', 10.0);
            checksCost(Fx::user(), 950);
            expect(AiPause::on())->toBeTrue();
        }, 402, 'budget_exhausted', ['reason' => 'ai_paused', 'fallback' => 'captions_only']],
        'the month used up' => [fn (Device $d) => checksCost($d->user, 1000), 402, 'budget_exhausted', ['reason' => 'month', 'fallback' => 'captions_only']],
        'the call used up' => [fn (Device $d, CaptureSession $c) => checksCost($d->user, 150, ['capture_session_id' => $c->id]), 402, 'budget_exhausted', ['reason' => 'call', 'fallback' => 'captions_only']],
        'no engine open' => [fn () => config(['madad.MA-04d.engines_not_allowed' => ['anthropic', 'azure_mai', 'groq', 'munsit', 'echonova', 'openai', 'elevenlabs', 'gemini']]), 503, 'provider_not_configured'],
        'no relay' => [fn () => app(SettingsRepository::class)->set('relay.url', null), 503, 'provider_not_configured'],
    ]);

    it('gives none to a relay that is built for the owner\'s trial, unless this server is the trial\'s too', function (): void {
        $call = runningCall($this->device);
        $ask = fn (): TestResponse => $this->api(Fx::token($this->device))->postJson("/api/madad/calls/{$call->id}/ticket");
        app(RelayHealth::class)->record(['ok' => true, 'version' => '1.0.2', 'features' => ['companion', 'call', 'trial']]);
        expect(config('madad.MX-43.is_trial'))->toBeFalse();
        $ask()->assertStatus(503)->assertJsonPath('code', 'relay_unavailable')->assertJsonPath('fallback', 'captions_only');
        // The page that follows a call would show the same cards.
        expect(fn () => app(CallTicket::class)->view($this->device->user, (int) $this->device->workspace_id, $call->id))->toThrow(ApiError::class, 'Checks are paused.');

        config(['madad.MX-43.is_trial' => true]);
        $ask()->assertOk()->assertJsonStructure(['token']);
        // A trial server works with an ordinary relay as before.
        app(RelayHealth::class)->record(['ok' => true, 'version' => '1.0.2', 'features' => ['companion', 'call']]);
        $ask()->assertOk();
    });

    it('gives none while there is no key, or while the relay does not say it takes them', function (): void {
        $call = runningCall($this->device);
        $ask = fn (): TestResponse => $this->api(Fx::token($this->device))->postJson("/api/madad/calls/{$call->id}/ticket");
        foreach ([['ok' => true, 'version' => '1.0.2', 'features' => ['companion']], ['ok' => false, 'features' => ['call']]] as $report) {
            app(RelayHealth::class)->record($report);
            $ask()->assertStatus(503)->assertJsonPath('code', 'relay_unavailable');
        }
        app(CredentialVault::class)->forget(CallKeys::PROVIDER, CallKeys::CURRENT);
        $ask()->assertStatus(503)->assertJsonPath('code', 'provider_not_configured');
        expect(MadadCall::acrossPeople()->count())->toBe(0);
    });

    it('gives a removed person no new ticket', function (): void {
        $team = Workspace::query()->findOrFail(Fx::user()->current_workspace_id);
        app(Workspaces::class)->addMember($team, $this->device->user);
        app(Workspaces::class)->switchTo($this->device->user, $team);
        $device = Fx::device($this->device->user->refresh(), ['workspace_id' => $team->id]);
        callChecksFor($device);
        $call = runningCall($device);
        $token = Fx::token($device);
        $ask = function () use ($token, $call): TestResponse {
            callTicketsSetUp();

            return $this->api($token)->postJson("/api/madad/calls/{$call->id}/ticket");
        };
        $ask()->assertOk();

        app(Workspaces::class)->removeMember($team, $device->user);
        $ask()->assertUnauthorized();
        expect(MadadCall::acrossPeople()->sole()->tickets)->toBe(1);
    });

    it('takes 30 a minute from one person, on all their devices together', function (): void {
        $call = runningCall($this->device);
        $second = Fx::device($this->device->user, ['workspace_id' => $this->device->workspace_id]);
        for ($i = 0; $i < 30; $i++) {
            askTicket($this->device, $call)->assertOk();
        }
        $refused = askTicket($second, runningCall($second))->assertStatus(429)->assertJsonPath('code', 'rate_limited');
        expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);

        $other = Fx::device();
        callChecksFor($other);
        askTicket($other, runningCall($other))->assertOk();
        $this->travel(61)->seconds();
        askTicket($this->device, $call)->assertOk();
    });
});

describe('the money held back', function (): void {
    // How money is held is the same whatever the sums are: a month of 300 cents, a call of 50. Today's sums: SpendingTest.
    beforeEach(fn () => config(['madad.MA-04d.ticket_cents' => 50, 'madad.MA-04d.month_cents_all' => []]));

    $held = fn (): array => MadadCall::acrossPeople()->orderBy('created_at')->orderBy('capture_session_id')->pluck('held_cents')->all();

    it('holds once for a call, however many tickets it gets', function () use ($held): void {
        $call = runningCall($this->device);
        foreach (range(1, 8) as $n) {
            expect(callClaims(askTicket($this->device, $call)->assertOk()->json('token')))->n->toBe($n)->cents->toBe(50);
        }
        expect($held())->toBe([50])->and(app(CallTicket::class)->left($this->device->user))->toBe(250);
    });

    it('does not count what a call holds itself against its own next ticket', function () use ($held): void {
        config(['madad.MA-04d.month_cents' => 60]);
        $call = runningCall($this->device);
        foreach (range(1, 3) as $n) {
            expect(callClaims(askTicket($this->device, $call)->assertOk()->json('token'))['cents'])->toBe(50);
        }
        expect($held())->toBe([50])->and(callClaims(askTicket($this->device, runningCall($this->device))->assertOk()->json('token'))['cents'])->toBe(10);
    });

    it('never holds more for several calls than is left', function () use ($held): void {
        config(['madad.MA-04d.month_cents' => 120]);
        $cents = array_map(fn (): int => callClaims(askTicket($this->device, runningCall($this->device))->assertOk()->json('token'))['cents'], range(1, 3));
        expect($cents)->toBe([50, 50, 20])->and(array_sum($held()))->toBe(120);

        askTicket($this->device, runningCall($this->device))->assertStatus(402)->assertJsonPath('code', 'budget_exhausted');
        expect(array_sum($held()))->toBe(120);
        // Another person's money is their own.
        $other = Fx::device();
        callChecksFor($other);
        expect(callClaims(askTicket($other, runningCall($other))->json('token'))['cents'])->toBe(50);
    });

    it('locks the person before it reads what is left', function (): void {
        $call = runningCall($this->device);
        $asked = [];
        DB::listen(function ($query) use (&$asked): void {
            $asked[] = $query->sql;
        });
        askTicket($this->device, $call)->assertOk();
        $first = array_find_key($asked, fn (string $sql): bool => str_contains($sql, 'madad_calls'));

        expect($asked[$first - 1])->toContain('from', 'users', 'limit 1');
        if (DB::connection()->getDriverName() !== 'sqlite') {
            expect($asked[$first - 1])->toContain('for update');
        }
    });

    it('gives it back a minute after the call is over, and never while it goes on', function (): void {
        $call = runningCall($this->device);
        askTicket($this->device, $call)->assertOk();
        $left = fn (): int => app(CallTicket::class)->left($this->device->user);

        // The call goes on without a ticket: its next one needs the money.
        $this->travel(3600)->seconds();
        expect($left())->toBe(250);
        askTicket($this->device, $call)->assertOk();
        $call->forceFill(['status' => SessionStatus::Completed])->save();
        // The relay hears it with its next question, and may spend until then.
        $this->travel(59)->seconds();
        expect($left())->toBe(250);
        $this->travel(2)->seconds();
        expect($left())->toBe(300);
        // Its recording gets a title much later: nothing is held for that.
        $this->travel(900)->seconds();
        $call->forceFill(['title' => 'x'])->save();
        expect($left())->toBe(300);
    });

    it('has money for many short calls, one after another', function (): void {
        foreach (range(1, 10) as $n) {
            $call = runningCall($this->device);
            expect(callClaims(askTicket($this->device, $call)->assertOk()->json('token'))['cents'])->toBe(50);
            $call->forceFill(['status' => SessionStatus::Completed])->save();
            $this->travel(61)->seconds();
        }
    });

    it('says when only the other calls hold what is left', function (): void {
        foreach (range(1, 6) as $n) {
            askTicket($this->device, runningCall($this->device))->assertOk();
        }
        askTicket($this->device, runningCall($this->device))->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('reason', 'held');
        expect(app(CallTicket::class)->left($this->device->user))->toBe(0);
    });

    it('lets one call spend 50 cents in all, however many tickets it gets', function (): void {
        $call = runningCall($this->device);
        foreach ([[0, 50], [20, 30], [28.5, 1]] as [$reported, $left]) {
            checksCost($this->device->user, 0, ['capture_session_id' => $call->id, 'cost_usd' => $reported / 100]);
            expect(callClaims(askTicket($this->device, $call)->assertOk()->json('token'))['cents'])->toBe($left);
        }
        // Part of a cent counts as a whole one: 49.5 cents leave nothing.
        checksCost($this->device->user, 1, ['capture_session_id' => $call->id]);
        askTicket($this->device, $call)->assertStatus(402)->assertJsonPath('reason', 'call');
        // The person's next call has its own.
        expect(callClaims(askTicket($this->device, runningCall($this->device))->assertOk()->json('token'))['cents'])->toBe(50);
    });

    it('gives it back for a call that was never closed, and for one in the trash', function (): void {
        $open = runningCall($this->device);
        askTicket($this->device, $open)->assertOk();
        $trashed = runningCall($this->device);
        askTicket($this->device, $trashed)->assertOk();
        $trashed->delete();
        expect(app(CallTicket::class)->left($this->device->user))->toBe(200);

        $this->travel(931)->seconds();
        expect(app(CallTicket::class)->left($this->device->user))->toBe(250);
        $this->travel(4)->hours();
        expect(app(CallTicket::class)->left($this->device->user))->toBe(300);
    });

    it('counts what the checks cost this month, also for a recording that is gone', function (): void {
        $gone = runningCall($this->device);
        checksCost($this->device->user, 270, ['capture_session_id' => $gone->id]);
        checksCost($this->device->user, 90, ['occurred_at' => now()->subMonthsNoOverflow(1)->startOfMonth()]);
        checksCost($this->device->user, 90, ['use_case' => 'live_captions']);
        checksCost(Fx::user(), 200);
        $left = fn (): int => app(CallTicket::class)->left($this->device->user);

        expect($left())->toBe(30);
        $gone->forceDelete();
        expect($left())->toBe(30)->and(callClaims(askTicket($this->device, runningCall($this->device))->json('token'))['cents'])->toBe(30);
    });

    it('outlives its recording, and goes with its person and its workspace', function (Closure $delete, int $left): void {
        $call = runningCall($this->device);
        askTicket($this->device, $call, ['file_id' => Fx::client($this->device->user)->id])->assertOk();
        expect(MadadCall::acrossPeople()->count())->toBe(1);
        $delete($call);

        expect(DB::table('madad_calls')->count())->toBe($left);
    })->with([
        'its recording' => [fn (CaptureSession $c) => DB::table('capture_sessions')->where('id', $c->id)->delete(), 1],
        'its person' => [fn (CaptureSession $c) => DB::table('users')->where('id', $c->user_id)->delete(), 0],
        'its account, as the app erases it' => [fn (CaptureSession $c) => app(AccountEraser::class)->erase(User::query()->findOrFail($c->user_id)), 0],
        'its workspace, as the app erases it' => [function (CaptureSession $c): void {
            $owner = User::query()->findOrFail($c->user_id);
            app(Workspaces::class)->createFor($owner, 'Another one');
            app(WorkspaceEraser::class)->erase(Workspace::query()->findOrFail($c->workspace_id), $owner);
            expect(DB::table('users')->where('id', $owner->id)->exists())->toBeTrue();
        }, 0],
    ]);

    it('holds the money of a call whose recording was erased for good until its ticket ends', function (): void {
        $call = runningCall($this->device);
        askTicket($this->device, $call)->assertOk();
        $left = fn (): int => app(CallTicket::class)->left($this->device->user);
        expect($left())->toBe(250);
        $call->forceDelete();

        expect($left())->toBe(250)->and(app(CallTicket::class)->left(Fx::user()))->toBe(300);
        $this->travel(CallTicket::SECONDS + CallTicket::LEEWAY_SECONDS - 1)->seconds();
        expect($left())->toBe(250);
        $this->travel(1)->seconds();
        expect($left())->toBe(300);
    });

    it('is pruned a few days after its last ticket when its recording is gone, and not before', function (): void {
        [$gone, $kept, $trashed] = [runningCall($this->device), runningCall($this->device), runningCall($this->device)];
        foreach ([$gone, $kept, $trashed] as $call) {
            askTicket($this->device, $call)->assertOk();
        }
        $gone->forceDelete();
        $trashed->delete();
        $prune = function (): array {
            $this->artisan('model:prune', ['--model' => [MadadCall::class]])->assertSuccessful();

            return DB::table('madad_calls')->pluck('capture_session_id')->all();
        };

        $this->travel(MadadCall::KEEP_DAYS)->days();
        expect($prune())->toHaveCount(3);
        $this->travel(CallTicket::SECONDS + 1)->seconds();
        expect($prune())->toEqualCanonicalizing([$kept->id, $trashed->id]);
    });

    it('is in no way of deleting a workspace or a file', function (): void {
        $rules = collect(Schema::getForeignKeys('madad_calls'))->mapWithKeys(fn (array $key): array => [$key['columns'][0] => strtolower($key['on_delete'])]);

        expect($rules->all())->toEqualCanonicalizing(['workspace_id' => 'cascade', 'user_id' => 'cascade', 'client_id' => 'set null'])->not->toHaveKey('capture_session_id')
            ->and($rules['workspace_id'])->toBe('cascade')->and($rules['client_id'])->toBe('set null');
    });

    it('keeps the call when its file is deleted, without the file', function (): void {
        $call = runningCall($this->device);
        $file = Fx::client($this->device->user);
        askTicket($this->device, $call, ['file_id' => $file->id])->assertOk();
        DB::table('clients')->where('id', $file->id)->delete();

        expect(callClaims(askTicket($this->device, $call)->assertOk()->json('token')))->not->toHaveKeys(['file_id', 'file_v']);
    });
});

describe('the ticket that can only read', function (): void {
    it('has its own audience and role, no right, no money and no file, and writes nothing', function (): void {
        $call = runningCall($this->device);
        $ticket = app(CallTicket::class)->view($this->device->user, $this->device->workspace_id, $call->id);
        $claims = callClaims($ticket['token']);
        expect($claims['jti'])->toHaveLength(26);
        unset($claims['jti']);
        // Reading costs nothing: the month's stop does not end it.
        app(SettingsRepository::class)->set('budget.monthly_usd', 10.0);
        checksCost(Fx::user(), 950);
        expect(AiPause::on())->toBeTrue()->and(app(CallTicket::class)->view($this->device->user, $this->device->workspace_id, $call->id))->toHaveKey('token');

        expect($claims)->toBe(['iss' => 'echoledger', 'aud' => 'madad-view', 'sub' => (string) $this->device->user_id, 'ws' => (string) $this->device->workspace_id,
            'sid' => $call->id, 'dev' => (string) $this->device->id, 'iat' => now()->getTimestamp(), 'exp' => now()->getTimestamp() + 900, 'role' => 'viewer', 'rights' => []])
            ->and(MadadCall::acrossPeople()->count())->toBe(0);
    });

    it('is only for the call\'s own person', function (): void {
        $team = Workspace::query()->findOrFail($this->device->workspace_id);
        $member = Fx::user();
        app(Workspaces::class)->addMember($team, $member);
        app(Workspaces::class)->switchTo($member, $team);
        $device = Fx::device($member->refresh(), ['workspace_id' => $team->id]);
        callChecksFor($device);
        $call = runningCall($device);
        $view = fn (User $user, int $workspace) => app(CallTicket::class)->view($user, $workspace, $call->id);

        // The workspace's owner, a stranger, and the person themselves in another workspace.
        foreach ([[$this->device->user, $team->id], [Fx::user(), $team->id], [$member, Fx::user()->current_workspace_id]] as [$user, $workspace]) {
            expect(fn () => $view($user, $workspace))->toThrow(ApiError::class, 'Session not found.');
        }
        expect($view($member, $team->id))->toHaveKey('token');
        $call->forceFill(['status' => SessionStatus::Completed])->save();
        expect(fn () => $view($member, $team->id))->toThrow(ApiError::class, 'This call is over.');
    });
});

describe('the key', function (): void {
    it('gives the relay the public half only, and an empty list without a key', function (): void {
        $answer = signedKeysCall()->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $stored = json_decode((string) app(CredentialVault::class)->get(CallKeys::PROVIDER, CallKeys::CURRENT), true);
        $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair((string) base64_decode($stored['seed'])));

        expect($answer->json())->toBe(['keys' => [['kid' => $stored['kid'], 'alg' => 'EdDSA', 'public' => rtrim(strtr(base64_encode($public), '+/', '-_'), '=')]]])
            ->and($stored['kid'])->toMatch('/^[A-Za-z0-9]{8}$/')->and($answer->json('keys.0.public'))->toHaveLength(43)
            ->and($answer->getContent())->not->toContain($stored['seed']);

        app(CredentialVault::class)->forget(CallKeys::PROVIDER, CallKeys::CURRENT);
        expect(signedKeysCall()->assertOk()->json())->toBe(['keys' => []]);
    });

    it('opens nothing but calls: a request of the relay signed with it is refused', function (): void {
        $stored = json_decode((string) app(CredentialVault::class)->get(CallKeys::PROVIDER, CallKeys::CURRENT), true);
        foreach ([$stored['seed'], (string) base64_decode($stored['seed']), signedKeysCall()->json('keys.0.public')] as $key) {
            signedKeysCall($key)->assertUnauthorized();
        }
    });

    it('is kept encrypted', function (): void {
        $row = DB::table('credentials')->where('provider', CallKeys::PROVIDER)->sole();
        $stored = json_decode((string) app(CredentialVault::class)->get(CallKeys::PROVIDER, CallKeys::CURRENT), true);

        expect($row->value)->not->toContain($stored['seed'])->not->toContain($stored['kid']);
    });

    it('goes on signing with the old key until the relay has the new one, and keeps the old one for its last tickets', function (): void {
        $call = runningCall($this->device);
        $kid = fn (): string => ticketKid(askTicket($this->device, $call)->assertOk()->json('token'));
        $given = fn (): array => array_column(signedKeysCall()->assertOk()->json('keys'), 'kid');
        [$old] = $given();

        app(CallKeys::class)->rotate();
        expect($kid())->toBe($old);
        [$new, $second] = $given();
        expect($new)->not->toBe($old)->and($second)->toBe($old);

        // Given is not yet received: the answer was lost, and the relay asks again after 30 seconds.
        foreach (range(1, 4) as $try) {
            $this->travel(30)->seconds();
            expect($kid())->toBe($old)->and($given())->toBe([$new, $old]);
        }
        $this->travel(59)->seconds();
        expect($kid())->toBe($old);
        // A minute of silence: it has read the list.
        $this->travel(1)->seconds();
        expect($kid())->toBe($new);

        // Its next look, 10 minutes after the last, does not start that again, and the old key is still there.
        $this->travel(540)->seconds();
        expect($given())->toBe([$new, $old])->and($kid())->toBe($new);
        $this->travel(960 - 540 - 1)->seconds();
        expect($given())->toBe([$new, $old]);
        $this->travel(2)->seconds();
        expect($given())->toBe([$new])->and(DB::table('credentials')->where('provider', CallKeys::PROVIDER)->count())->toBe(1);
    });

    it('never has a third key: one the relay never got is replaced, and a change under way is waited for', function (): void {
        $given = fn (): array => array_column(app(CallKeys::class)->give(), 'kid');
        [$old] = $given();
        app(CallKeys::class)->rotate();
        [$lost] = $given();
        app(CallKeys::class)->rotate();
        [$new, $second] = $given();
        expect($second)->toBe($old)->and($new)->not->toBe($lost);

        $this->travel(61)->seconds();
        expect(fn () => app(CallKeys::class)->rotate())->toThrow(ApiError::class, 'The last change of this key is still under way. Try again in 16 minutes. For a stolen key: end the old key now');
        expect($given())->toBe([$new, $old]);
        $this->travel(960)->seconds();
        app(CallKeys::class)->rotate();
        expect($given())->toHaveCount(2)->and($given()[1])->toBe($new);
    });

    it('ends an old key at once when somebody may have it', function (): void {
        $call = runningCall($this->device);
        $kid = fn (): string => ticketKid(askTicket($this->device, $call)->assertOk()->json('token'));
        $old = $kid();
        app(CallKeys::class)->rotate();
        expect($kid())->toBe($old);

        app(CallKeys::class)->endPrevious();
        expect($kid())->not->toBe($old)->and(array_column(signedKeysCall()->json('keys'), 'kid'))->toBe([$kid()]);
        // And there is room for another change at once.
        app(CallKeys::class)->rotate();
        expect(app(CallKeys::class)->hasPrevious())->toBeTrue();
    });

    it('writes no key, no name of one and no ticket into a log', function (): void {
        $said = '';
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$said): void {
            $said .= $event->message.json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $stored = json_decode((string) app(CredentialVault::class)->get(CallKeys::PROVIDER, CallKeys::CURRENT), true);
        $token = askTicket($this->device, runningCall($this->device))->json('token');
        signedKeysCall();
        app(CallKeys::class)->rotate();
        report(new RuntimeException('something else broke'));

        expect($said)->toContain('something else broke')->not->toContain($stored['seed'])->not->toContain($stored['kid'])->not->toContain($token);
    });
});

describe('Admin › API Credentials', function (): void {
    it('shows the button only while the door is open', function (): void {
        $this->provesOnSignIn = true;
        config(['madad.open' => false]);
        $this->signInAsAdmin();
        $this->panelComponent(ApiCredentials::class)->assertActionHidden('newCallKey');
        config(['madad.open' => true]);
        $this->panelComponent(ApiCredentials::class)->assertActionVisible('newCallKey');
    });

    it('makes a key without showing it', function (): void {
        config(['madad.open' => true]);
        app(CredentialVault::class)->forget(CallKeys::PROVIDER, CallKeys::CURRENT);
        $this->provesOnSignIn = true;
        $admin = $this->signInAsAdmin();
        $page = $this->panelComponent(ApiCredentials::class)->callAction('newCallKey')->assertHasNoActionErrors()->assertNotified('New key made');
        $stored = json_decode((string) app(CredentialVault::class)->get(CallKeys::PROVIDER, CallKeys::CURRENT), true);

        expect(app(CallKeys::class)->ready())->toBeTrue()
            ->and((int) DB::table('credentials')->where('provider', CallKeys::PROVIDER)->value('updated_by'))->toBe($admin->id);
        foreach ([$page->html(), (string) json_encode($page->snapshot), $this->get('/admin/api-credentials')->assertOk()->getContent()] as $output) {
            expect($output)->not->toContain($stored['seed'])->not->toContain($stored['kid']);
        }
    });

    it('ends the old key from the page, and shows that button only while there is one', function (): void {
        config(['madad.open' => true]);
        $this->provesOnSignIn = true;
        $this->signInAsAdmin();
        $page = $this->panelComponent(ApiCredentials::class)->assertActionHidden('endOldCallKey');
        $page->callAction('newCallKey')->assertActionVisible('endOldCallKey')->callAction('endOldCallKey')->assertNotified('The old key has ended')->assertActionHidden('endOldCallKey');

        expect(app(CallKeys::class)->hasPrevious())->toBeFalse()->and(app(CallKeys::class)->ready())->toBeTrue();
    });

    it('asks who it is first', function (): void {
        config(['madad.open' => true]);
        $this->provesOnSignIn = false;
        $this->signInAsAdmin();
        $before = app(CredentialVault::class)->get(CallKeys::PROVIDER, CallKeys::CURRENT);
        $this->panelComponent(ApiCredentials::class)->callAction('newCallKey', ['proof' => 'wrong'])->assertHasActionErrors(['proof']);

        expect((new CredentialVault)->get(CallKeys::PROVIDER, CallKeys::CURRENT))->toBe($before);
    });
});
