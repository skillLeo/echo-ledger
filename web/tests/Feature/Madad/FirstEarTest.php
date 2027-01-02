<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\LiveTokenAnswer;
use App\Models\Plan;
use App\Models\SttGrant;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\UnsavedCalls;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\SttGrants;
use App\Services\Workspaces\Workspaces;
use App\Stt\Drivers\AssemblyAiDriver;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The live streams of a translated call (docs/MADAD_API.md, MA-06a): what the engine is told for each side, who gets them,
| and how many calls at the same time. All names and words are invented.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(ApiClient::class);

const EAR1_SIDES = ['me' => ['language' => 'ur', 'chosen' => true, 'into' => 'ar'], 'client' => ['language' => 'ar', 'into' => 'ur']];

beforeEach(function (): void {
    $this->freezeSecond();
    madadOpen(base_path('routes/madad'));
    madadFlag(['gt_captions', 'md_window'], true);
    app(CredentialVault::class)->put('soniox', 'api_key', 'ACCOUNT-KEY');
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_secret');
    $this->keys = 0;
    $this->sonioxSays = fn () => Http::response(['api_key' => 'STREAM-KEY-'.(++$this->keys)], 201);
    Http::fake([
        'api.soniox.com/v1/auth/temporary-api-key' => fn (ClientRequest $request) => ($this->sonioxSays)($request),
        'streaming.eu.assemblyai.com/v3/token*' => Http::response(['token' => 'aai_tmp'], 200),
    ]);
    $this->device = ear1Person();
});

/** A device with an app that knows this address; its person is on [$plan]. */
function ear1Person(string $plan = 'pro'): Device
{
    $device = Fx::device();
    $device->forceFill(['app_version' => '2.3.0'])->save();
    callChecksFor($device, [], $plan);

    return $device->refresh();
}

function ear1Call(Device $device, array $attributes = []): CaptureSession
{
    return Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $device->workspace_id, ...$attributes]);
}

/** @param  array<string, mixed>  $more */
function ear1Ask(Device $device, CaptureSession|string $call, array $more = []): TestResponse
{
    return test()->api(Fx::token($device))->postJson('/api/madad/calls/'.($call instanceof CaptureSession ? $call->id : $call).'/ear1', ['sides' => EAR1_SIDES, 'reports_all' => true, ...$more]);
}

/** The same question to today's address. */
function ear1AskToday(Device $device, CaptureSession|string $call, array $more = []): TestResponse
{
    return test()->api(Fx::token($device))->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $call instanceof CaptureSession ? $call->id : $call,
        'channels' => ['me', 'client'], 'reports_all' => true, ...$more]);
}

/** The app reports that the streams of [$answer] have ended. */
function ear1Report(Device $device, TestResponse $answer): void
{
    test()->api(Fx::token($device))->postJson('/api/usage', ['report_id' => 'ear1-'.$answer->json('grant_id'), 'use_case' => 'live_captions', 'provider' => 'soniox',
        'streamed_ms' => 0, 'channels' => 2, 'grant_id' => $answer->json('grant_id')])->assertCreated();
}

/** A project of [$device]'s person with these names. */
function ear1File(Device $device, array $names): Client
{
    $file = Fx::client($device->user, 'Harbour Works');
    $file->forceFill(['workspace_id' => $device->workspace_id])->save();
    $file->keyterms()->createMany(array_map(fn (string $name): array => ['term' => $name], $names));

    return $file;
}

/** The first message to the engine for a side with these hints. */
function ear1First(array $hints, bool $strict, string $into): array
{
    return [
        'model' => 'stt-rt-v6',
        'audio_format' => 'pcm_s16le',
        'sample_rate' => 16000,
        'num_channels' => 1,
        'enable_endpoint_detection' => true,
        'language_hints' => $hints,
        'language_hints_strict' => $strict,
        'enable_language_identification' => true,
        'max_endpoint_delay_ms' => 1000,
        'translation' => ['type' => 'one_way', 'target_language' => $into],
    ];
}

describe('what the engine is told', function (): void {
    it('hears a side in its language and translates it', function (array $side, array $first): void {
        $call = ear1Call($this->device);
        foreach (['me', 'client'] as $name) {
            $answer = ear1Ask($this->device, $call, ['sides' => [$name => $side]])->assertOk();

            expect($answer->json('grants'))->toHaveCount(1)
                ->and($answer->json('grants.0.channel'))->toBe($name)
                ->and($answer->json('grants.0.init_messages'))->toBe([$first]);
        }
    })->with([
        'Arabic to English' => [['language' => 'ar', 'chosen' => true, 'into' => 'en'], ear1First(['ar', 'en'], true, 'en')],
        'Arabic to Urdu' => [['language' => 'ar-AE', 'chosen' => true, 'into' => 'ur'], ear1First(['ar', 'en'], true, 'ur')],
        'Urdu to English' => [['language' => 'ur', 'chosen' => true, 'into' => 'en'], ear1First(['ur', 'en'], true, 'en')],
        'Urdu to Arabic' => [['language' => 'ur', 'chosen' => true, 'into' => 'ar'], ear1First(['ur', 'en'], true, 'ar')],
        'English to Arabic' => [['language' => 'en', 'chosen' => true, 'into' => 'ar'], ear1First(['en'], true, 'ar')],
        'English to Urdu' => [['language' => 'en', 'chosen' => true, 'into' => 'ur'], ear1First(['en'], true, 'ur')],
        // Nobody chose it: a hint, so that words in another language are not lost.
        'a guessed language' => [['language' => 'ar', 'into' => 'en'], ear1First(['ar', 'en'], false, 'en')],
        'Auto' => [['language' => null, 'into' => 'en'], ear1First(['ar', 'ur', 'en'], false, 'en')],
        'Auto cannot be chosen strictly' => [['language' => 'auto', 'chosen' => true, 'into' => 'ur'], ear1First(['ar', 'ur', 'en'], false, 'ur')],
    ]);

    it('answers in the shape of today\'s address, with a key for each side beside its first message and never in it', function (): void {
        $call = ear1Call($this->device);
        $answer = ear1Ask($this->device, $call)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        expect(array_keys($answer->json()))->toBe([...array_keys(ear1AskToday($this->device, $call)->assertOk()->json()), 'translate'])
            ->and($answer->json('provider'))->toBe('soniox')
            ->and($answer->json('translate'))->toBe('on')
            ->and($answer->json('expires_at'))->toBe(now()->addSeconds(15)->toAtomString())
            ->and(array_column($answer->json('grants'), 'channel'))->toBe(['me', 'client'])
            ->and(array_column($answer->json('grants'), 'api_key'))->toBe(['STREAM-KEY-1', 'STREAM-KEY-2'])
            ->and(array_column($answer->json('grants'), 'protocol'))->toBe(['soniox_rt_header', 'soniox_rt_header'])
            ->and(array_column($answer->json('grants'), 'ws_url'))->toBe(array_fill(0, 2, 'wss://stt-rt.soniox.com/transcribe-websocket'))
            // Shorter pieces than today's captions send: each word is there sooner.
            ->and(array_column($answer->json('grants'), 'audio'))->toBe(array_fill(0, 2, ['encoding' => 'pcm_s16le', 'sample_rate' => 16000, 'channels' => 1, 'frame_ms' => 20]))
            // Each side has its own language, and the other one's words to translate into.
            ->and($answer->json('grants.0.init_messages.0'))->toBe(ear1First(['ur', 'en'], true, 'ar'))
            ->and($answer->json('grants.1.init_messages.0'))->toBe(ear1First(['ar', 'en'], false, 'ur'))
            ->and($answer->getContent())->not->toContain('ACCOUNT-KEY');
        foreach ($answer->json('grants') as $grant) {
            expect(json_encode($grant['init_messages']))->not->toContain('api_key')->not->toContain('STREAM-KEY');
        }
    });

    it('ends each stream after 15 minutes, also while the server gives long grants, and keeps the grant its report comes under', function (bool $short): void {
        app(SettingsRepository::class)->set(SttGrants::SHORT_SETTING, $short);
        $answer = ear1Ask($this->device, ear1Call($this->device), ['sample_rate' => 48000])->assertOk();

        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $sent): bool => $sent->data() === ['usage_type' => 'transcribe_websocket', 'expires_in_seconds' => 15, 'single_use' => true, 'max_session_duration_seconds' => 900]);
        $kept = SttGrant::query()->sole();
        expect($kept->id)->toBe($answer->json('grant_id'))
            ->and([$kept->kind, $kept->use_case, $kept->provider, $kept->channels, $kept->length_seconds, $kept->reports_all])->toBe(['captions', 'live_captions', 'soniox', 2, 900, true])
            ->and($answer->json('grants.0.max_session_seconds'))->toBe(900)
            ->and($answer->json('grants.0.init_messages.0.sample_rate'))->toBe(48000);
    })->with(['short grants' => [true], 'long grants' => [false]]);

    it('ends each stream sooner when the person has less left', function (): void {
        ear1Used($this->device, 598);
        $answer = ear1Ask($this->device, ear1Call($this->device))->assertOk();

        // Two minutes for two streams are one each, and the five minutes every grant has on top.
        expect(array_column($answer->json('grants'), 'max_session_seconds'))->toBe([360, 360])
            ->and(SttGrant::query()->sole()->length_seconds)->toBe(360);
        Http::assertSent(fn (ClientRequest $sent): bool => $sent['max_session_duration_seconds'] === 360);
    });

    it('hears the names of the call better and never translates them, and says none of them in a log', function (): void {
        $said = '';
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$said): void {
            $said .= $event->message.json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $file = ear1File($this->device, ['Marker Nameson', 'ماركر نيمسون', 'Studio 54', 'SAR 9,750']);
        $call = ear1Call($this->device);
        $answer = ear1Ask($this->device, $call, ['file_id' => $file->id])->assertOk();
        foreach ([0, 1] as $side) {
            $context = $answer->json("grants.{$side}.init_messages.0.context");
            // Never a number, also while the server's own switch for that (gt_numbers) is off.
            expect($context['terms'])->toContain('Marker Nameson', 'ماركر نيمسون', 'Studio')->and(implode(' ', $context['terms']))->not->toMatch('/\d/')
                ->and($context['translation_terms'])->toBe(array_map(fn (string $name): array => ['source' => $name, 'target' => $name], $context['terms']));
        }
        // Every way in which the engine or a limit says no writes a line of its own.
        foreach ([fn () => Http::response(['error_message' => 'Marker Nameson'], 503), fn () => Http::response([], 201), fn () => throw new RuntimeException('something else broke')] as $says) {
            $this->sonioxSays = $says;
            ear1Ask($this->device, $call, ['file_id' => $file->id])->assertServerError();
            Cache::flush();
        }
        config(['madad.MA-06a.open_streams' => 1]);
        ear1Ask($this->device, $call, ['file_id' => $file->id])->assertStatus(503);

        expect($said)->toContain('something else broke')->toContain('gave no key')->toContain('as many are open')
            ->not->toContain('Marker')->not->toContain('ماركر')->not->toContain('Nameson')->not->toContain('KEY')->not->toContain($call->id);
    });

    it('sends as many names as the engine takes, the first ones first', function (): void {
        $names = array_map(fn (int $n): string => 'Name '.str_repeat(chr(97 + $n % 26), 40).chr(97 + intdiv($n, 26)), range(0, 199));
        $file = ear1File($this->device, $names);
        $context = ear1Ask($this->device, ear1Call($this->device), ['file_id' => $file->id])->assertOk()->json('grants.0.init_messages.0.context');

        $chars = array_sum(array_map(mb_strlen(...), $context['terms'])) * 3;
        expect($chars)->toBeLessThanOrEqual(9000)->toBeGreaterThan(8800)
            ->and($context['terms'])->toBe(array_slice($names, 0, count($context['terms'])));
    });

    it('hears only the sides the server\'s settings leave on', function (string $setting, ?array $sides): void {
        app(SettingsRepository::class)->set('captions.channels', $setting);
        $answer = ear1Ask($this->device, ear1Call($this->device))->assertOk();

        expect(array_column($answer->json('grants'), 'channel'))->toBe($sides ?? [])
            ->and($answer->json('translate'))->toBe($sides === null ? 'off' : 'on')
            ->and($answer->json('mode'))->toBe($sides === null ? 'off' : 'cloud');
        Http::assertSentCount(count($sides ?? []));
    })->with([['both', ['me', 'client']], ['client_only', ['client']], ['off', null]]);

    it('takes no other side, language or field', function (array $sides): void {
        ear1Ask($this->device, ear1Call($this->device), ['sides' => $sides])->assertStatus(422);
        Http::assertNothingSent();
    })->with([
        'no side' => [[]],
        'another side' => [['them' => ['into' => 'ur']]],
        'a list' => [['me', 'client']],
        'no language to translate into' => [['client' => ['language' => 'ar']]],
        'one we do not translate into' => [['client' => ['into' => 'fr']]],
        'a field we do not know' => [['client' => ['into' => 'ur', 'prompt' => 'x']]],
    ]);
});

describe('who gets it', function (): void {
    it('is not there without the door, the flags or the plan, and today\'s address never changes', function (): void {
        $call = ear1Call($this->device);
        // A new id for each grant is all that may differ.
        $today = function () use ($call): string {
            Cache::flush();
            $answer = ear1AskToday($this->device, $call)->assertOk();

            return str_replace((string) $answer->json('grant_id'), 'ID', (string) $answer->getContent());
        };
        $open = $today();
        ear1Ask($this->device, $call)->assertOk();

        madadFlag('gt_captions', false);
        ear1Ask($this->device, $call)->assertOk(); // the new call window needs it too
        madadFlag('md_window', false);
        ear1Ask($this->device, $call)->assertNotFound();
        expect($today())->toBe($open);

        madadFlag('gt_captions', true);
        config(['madad.open' => false]);
        ear1Ask($this->device, $call)->assertNotFound();
        expect($today())->toBe($open);

        config(['madad.open' => true]);
        $sent = Http::recorded(fn (ClientRequest $sent): bool => str_contains($sent->url(), 'soniox'))->count();
        $free = ear1Person('free');
        ear1Ask($free, ear1Call($free))->assertStatus(403)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'call_translate')->assertJsonPath('lowest_plan', 'pro');
        expect(Http::recorded(fn (ClientRequest $sent): bool => str_contains($sent->url(), 'soniox'))->count())->toBe($sent);
    });

    it('refuses what today\'s address refuses, in the same words', function (Closure $because, int $status, string $code): void {
        $call = ear1Call($this->device);
        // `$because` may name another call, and fields for each of the two addresses.
        $names = $because($this->device, $call);
        [$asked, $here, $today] = (is_array($names) ? $names : []) + [$call, [], []];
        ear1Counted();
        $old = ear1AskToday($this->device->fresh(), $asked, $today)->assertStatus($status)->assertJsonPath('code', $code);
        $counted = ear1Counted();
        $new = ear1Ask($this->device->fresh(), $asked, $here)->assertStatus($status);

        expect($new->json())->toBe($old->json())->and($new->headers->get('Retry-After'))->toBe($old->headers->get('Retry-After'));
        Http::assertNothingSent();
        // Admin counts both under the same reason (too many questions are turned away before the count, there and here).
        expect(ear1Counted())->toBe($counted)->and($counted)->toHaveCount($code === 'rate_limited' ? 0 : 1);
    })->with([
        'too many questions' => [function (Device $d): void {
            for ($i = 0; $i < 30; $i++) {
                test()->api(Fx::token($d))->postJson('/api/stt/token')->assertStatus(422);
            }
        }, 429, 'rate_limited'],
        'may only view' => [function (Device $d): void {
            $team = Workspace::query()->findOrFail($d->workspace_id);
            app(Workspaces::class)->addMember($team, Fx::user(), WorkspaceRole::Owner);
            DB::table('workspace_user')->where(['workspace_id' => $team->id, 'user_id' => $d->user_id])->update(['role' => WorkspaceRole::Viewer->value]);
        }, 403, 'not_allowed'],
        'a call of somebody else' => [fn (): array => [ear1Call(Fx::device())], 404, 'session_not_found'],
        'a call of their other device' => [fn (Device $d): array => [ear1Call(Fx::device($d->user, ['workspace_id' => $d->workspace_id]))], 404, 'session_not_found'],
        'over' => [fn (Device $d, CaptureSession $c) => $c->forceFill(['status' => SessionStatus::Uploading])->save(), 409, 'session_not_recording'],
        'left open since four hours' => [fn (Device $d, CaptureSession $c) => $c->forceFill(['created_at' => now()->subHours(4)])->save(), 409, 'session_not_recording'],
        'a project of somebody else' => [function (Device $d, CaptureSession $c): array {
            $id = Fx::client(Fx::user())->id;

            return [$c, ['file_id' => $id], ['client_id' => $id]];
        }, 404, 'client_not_found'],
        'an app that does not report every stream' => [function (Device $d, CaptureSession $c): array {
            app(SettingsRepository::class)->set(SttGrants::REPORTS_SETTING, true);

            return [$c, ['reports_all' => false], ['reports_all' => false]];
        }, 403, 'not_allowed'],
        'the server\'s month is used up' => [function (Device $d): void {
            app(SettingsRepository::class)->set('budget.monthly_minutes', 10);
            ear1Used($d, 10);
        }, 403, 'budget_exceeded'],
        'the person\'s minutes are used up' => [fn (Device $d) => ear1Used($d, 600), 403, 'limit_reached'],
        'no engine for live captions in the plan' => [function (Device $d): void {
            $plan = Plan::query()->create(['key' => 'ear1-none', 'name' => 'No live engine', 'on_offer' => false, 'sort_order' => 90, 'engines' => ['own_groq', 'on_device', 'groq'],
                'monthly_minutes' => 600, 'features' => [...array_fill_keys(Plan::FEATURES, false), 'platform_transcription' => true, 'call_translate' => true]]);
            Workspace::query()->whereKey($d->workspace_id)->update(['plan_id' => $plan->id]);
            app(Entitlements::class)->forget();
        }, 403, 'feature_not_in_plan'],
        'too many live sessions without a report' => [function (Device $d): void {
            app(SettingsRepository::class)->set(SttGrants::SETTING, 1);
            app(SttGrants::class)->note($d, SttGrants::KIND_DICTATION, 'dictation', 'assemblyai', 1, 600, 600);
        }, 429, 'live_sessions_open'],
    ]);
});

/** What Admin counted since the last look: kind and outcome of each answer. */
function ear1Counted(): array
{
    $counted = LiveTokenAnswer::query()->orderBy('id')->get()->map(fn (LiveTokenAnswer $one): string => "{$one->kind} {$one->outcome}")->all();
    LiveTokenAnswer::query()->delete();

    return $counted;
}

/** [$minutes] of transcription [$device]'s person used this month. */
function ear1Used(Device $device, int $minutes): void
{
    UsageLedgerEntry::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'source' => 'server', 'report_id' => 'ear1-used', 'use_case' => 'final_transcript',
        'provider' => 'assemblyai', 'duration_ms' => $minutes * 60_000, 'channels' => 1, 'billed_ms' => $minutes * 60_000, 'unit_price_usd' => 0, 'cost_usd' => 0, 'billable' => true,
        'occurred_at' => now()]);
}

describe('how many at the same time', function (): void {
    it('has room for 24 calls as it comes: the launch needs streams of the same engine too', function (): void {
        foreach (range(1, 24) as $_) {
            $device = ear1Person();
            ear1Ask($device, ear1Call($device))->assertOk();
        }
        ear1Ask($this->device, ear1Call($this->device))->assertStatus(503)->assertJsonPath('code', 'translation_unavailable');
        expect(config('madad.MA-06a.open_streams'))->toBe(48);
        // Two streams each, and each of the 24 calls may start four times: a fifth of the 1,000 that Soniox opens in a minute.
        expect(2 * config('madad.MA-06a.starts_per_minute.site'))->toBe(200);
    });

    it('has room for five calls when the engine\'s ten streams are all for it, and for the next one when a call has ended', function (Closure $ends): void {
        config(['madad.MA-06a.open_streams' => 10]);
        Exceptions::fake();
        $calls = [];
        foreach (range(1, 5) as $_) {
            $device = ear1Person();
            $calls[] = [$device, $call = ear1Call($device), ear1Ask($device, $call)->assertOk()];
        }
        $sent = Http::recorded()->count();
        $sixth = ear1Call($this->device);
        $answer = ear1Ask($this->device, $sixth)->assertStatus(503)->assertJsonPath('code', 'translation_unavailable')->assertJsonPath('fallback', 'captions_only')
            ->assertJsonPath('retry_after_ms', 30_000)->assertHeader('Retry-After', '30');
        expect($answer->json('message'))->toBe('Translation isn\'t available right now. Captions continue.')
            ->and(Http::recorded()->count())->toBe($sent, 'the engine is not even asked');
        Exceptions::assertNothingReported();
        // Its captions go on without a translation, at once.
        ear1AskToday($this->device, $sixth)->assertOk()->assertJsonPath('provider', 'assemblyai');

        // A call that is on already gets its next streams, however full it is. The old ones keep their places until they
        // have ended.
        ear1Ask($calls[1][0], $calls[1][1])->assertOk();
        ear1Report($calls[1][0], $calls[1][2]);
        ear1Ask($this->device, $sixth)->assertStatus(503);

        $ends(...$calls[2]);
        ear1Ask($this->device, $sixth)->assertOk();
        $late = ear1Person();
        ear1Ask($late, ear1Call($late))->assertStatus(503);
    })->with([
        'the recording is over' => [fn (Device $d, CaptureSession $c, TestResponse $a) => $c->forceFill(['status' => SessionStatus::Completed])->save()],
        'the app reported its streams' => [fn (Device $d, CaptureSession $c, TestResponse $a) => ear1Report($d, $a)],
        'the recording was deleted' => [fn (Device $d, CaptureSession $c, TestResponse $a) => $c->forceDelete()],
    ]);

    it('counts the streams of captions and dictation at the same engine too, once the count is on', function (bool $on): void {
        app(SettingsRepository::class)->setMany([EngineRoom::SETTING => $on, EngineRoom::setting('soniox') => 10]);
        // Four calls with captions at this engine: 8 of its 10 streams, and 2 are for calls that are on.
        foreach (range(1, 4) as $_) {
            app(SttGrants::class)->note(ear1Person(), SttGrants::KIND_CAPTIONS, 'live_captions', 'soniox', 2, 900, 960, true);
        }
        $sent = Http::recorded()->count();
        $answer = ear1Ask($this->device, $call = ear1Call($this->device));
        if (! $on) {
            $answer->assertOk();

            return;
        }
        $answer->assertStatus(503)->assertJsonPath('code', 'translation_unavailable')->assertJsonPath('fallback', 'captions_only')->assertHeader('Retry-After', '30');
        expect(Http::recorded()->count())->toBe($sent, 'the engine is not even asked');

        SttGrant::query()->orderBy('id')->first()->forceFill(['reported_at' => now()])->save();
        ear1Ask($this->device, $call)->assertOk();
        expect(app(EngineRoom::class)->open('soniox'))->toBe(8, 'a start that has its grant counts once');
        // The call is on: its next streams come, however full the engine is.
        ear1Ask($this->device, $call)->assertOk();
        SttGrant::query()->whereNull('reported_at')->update(['channels' => 2]);
        expect(app(EngineRoom::class)->open('soniox'))->toBe(10);
    })->with(['on' => true, 'off, as before' => false]);

    it('never goes past the number of a server for our own tests, not even for a call that is on', function (?string $most, int $status): void {
        config(['echoledger.soniox_streams_at_most' => $most]);
        app(SettingsRepository::class)->setMany([EngineRoom::SETTING => true, EngineRoom::setting('soniox') => 3]);
        ear1Ask($this->device, $call = ear1Call($this->device))->assertOk();
        ear1Ask($this->device, $call)->assertStatus($status);
        expect(app(EngineRoom::class)->open('soniox'))->toBe($status === 200 ? 4 : 2);
    })->with(['the customers\' server: a call that is on goes on' => [null, 200], 'a server for our tests' => ['3', 503]]);

    it('holds no place at the engine for a start that got no key', function (): void {
        app(SettingsRepository::class)->set(EngineRoom::SETTING, true);
        $this->sonioxSays = fn () => Http::response([], 503);
        ear1Ask($this->device, ear1Call($this->device))->assertStatus(503);
        expect(app(EngineRoom::class)->open('soniox'))->toBe(0);
    });

    it('says whether the captions could go on at another engine, should this one refuse its streams as full', function (): void {
        $engines = fn (int $assemblyAi, bool $on = true) => app(SettingsRepository::class)->setMany([EngineRoom::SETTING => $on, EngineRoom::setting('assemblyai') => $assemblyAi]);
        $engines(6);
        $first = ear1Ask($this->device, ear1Call($this->device))->assertOk()->assertJsonPath('provider', 'soniox')->assertJsonPath('other_engine', true);

        // Three calls fill the other engine, also what it keeps for calls that are on.
        foreach (range(1, 3) as $_) {
            app(SttGrants::class)->note(ear1Person(), SttGrants::KIND_CAPTIONS, 'live_captions', 'assemblyai', 2, 900, 960, true);
        }
        $other = ear1Person();
        ear1Ask($other, ear1Call($other))->assertOk()->assertJsonPath('other_engine', false);
        ear1Report($this->device, $first);
        $engines(6, on: false);
        $third = ear1Person();
        ear1Ask($third, ear1Call($third))->assertOk()->assertJsonMissingPath('other_engine');
    });

    it('never gives a device the engine that has just refused it, and its captions go on at the other one', function (): void {
        app(SettingsRepository::class)->set(EngineRoom::SETTING, true);
        $first = ear1Ask($this->device, $call = ear1Call($this->device))->assertOk();
        ear1Report($this->device, $first);
        ear1AskToday($this->device, $call, ['changes_engine' => true, 'protocols' => ['soniox_rt_header'], 'refused' => 'soniox'])->assertOk()->assertJsonPath('provider', 'assemblyai');

        ear1Ask($this->device, $call)->assertStatus(503)->assertJsonPath('code', 'translation_unavailable');
        $other = ear1Person();
        ear1Ask($other, ear1Call($other))->assertOk();
        $this->travel(EngineRoom::REFUSED_SECONDS + 1)->seconds();
        ear1Ask($this->device, $call)->assertOk();
    });

    it('lets a translated call that is on use what the other engine keeps for such calls', function (): void {
        app(SettingsRepository::class)->setMany([EngineRoom::SETTING => true, EngineRoom::setting('assemblyai') => 4]);
        app(SttGrants::class)->note(ear1Person(), SttGrants::KIND_CAPTIONS, 'live_captions', 'assemblyai', 2, 900, 960, true);
        $asks = ['changes_engine' => true, 'refused' => 'soniox'];

        ear1AskToday($this->device, ear1Call($this->device), $asks)->assertStatus(429)->assertJsonPath('code', 'engines_full');
        $other = ear1Person();
        ear1Ask($other, $call = ear1Call($other))->assertOk()->assertJsonPath('other_engine', true);
        ear1AskToday($other, $call, $asks)->assertOk()->assertJsonPath('provider', 'assemblyai');
    });

    it('lets a person have one translated call at a time, and everybody else theirs', function (Closure $ends): void {
        $first = ear1Ask($this->device, $call = ear1Call($this->device))->assertOk();
        $sent = Http::recorded()->count();
        // On the same device, on another one and in another workspace.
        $laptop = Fx::device($this->device->user, ['workspace_id' => $this->device->workspace_id]);
        $elsewhere = Fx::device($this->device->user, ['workspace_id' => app(Workspaces::class)->createFor($this->device->user, 'Second office')->id]);
        callChecksFor($elsewhere, [], 'pro');
        foreach ([$this->device, $laptop, $elsewhere->refresh()] as $device) {
            ear1Ask($device, ear1Call($device))->assertStatus(503)->assertJsonPath('code', 'translation_unavailable')->assertHeader('Retry-After', '30');
        }
        expect(Http::recorded()->count())->toBe($sent, 'the engine is not even asked');
        $other = ear1Person();
        ear1Ask($other, ear1Call($other))->assertOk();

        $ends($this->device, $call, $first);
        ear1Ask($laptop, ear1Call($laptop))->assertOk();
    })->with([
        'the recording is over' => [fn (Device $d, CaptureSession $c, TestResponse $a) => $c->forceFill(['status' => SessionStatus::Completed])->save()],
        'the app reported its streams' => [fn (Device $d, CaptureSession $c, TestResponse $a) => ear1Report($d, $a)],
    ]);

    it('counts a stream that was taken over from until it has ended', function (): void {
        config(['madad.MA-06a.open_streams' => 4]);
        $old = ear1Ask($this->device, $call = ear1Call($this->device))->assertOk();
        ear1Ask($this->device, $call)->assertOk();
        $other = ear1Person();
        ear1Ask($other, $its = ear1Call($other))->assertStatus(503);

        ear1Report($this->device, $old);
        ear1Ask($other, $its)->assertOk();
    });

    it('gives a side one stream beside the one it has, and the next when the old one has ended', function (): void {
        config(['madad.MA-06a.starts_per_minute' => array_fill_keys(['device', 'user', 'workspace', 'site'], 50)]);
        $call = ear1Call($this->device);
        $client = ['sides' => ['client' => ['into' => 'ur']]];
        $old = ear1Ask($this->device, $call, $client)->assertOk();
        ear1Ask($this->device, $call, $client)->assertOk();
        $sent = Http::recorded()->count();
        ear1Ask($this->device, $call, $client)->assertStatus(503)->assertJsonPath('code', 'translation_unavailable')->assertHeader('Retry-After', '30');
        ear1Ask($this->device, $call)->assertStatus(503); // both sides, and one of them has two
        expect(Http::recorded()->count())->toBe($sent);
        ear1Ask($this->device, $call, ['sides' => ['me' => ['into' => 'ur']]])->assertOk(); // its other side has none yet

        ear1Report($this->device, $old);
        ear1Ask($this->device, $call, $client)->assertOk();
        ear1Ask($this->device, $call, $client)->assertStatus(503);
    });

    it('stops a person whose app says of each stream that it ended at once, and nobody else', function (): void {
        // Room for three calls, so that only the person's own number says no here.
        config(['madad.MA-06a.open_streams' => 6, 'madad.MA-06a.starts_per_minute' => array_fill_keys(['device', 'user', 'workspace', 'site'], 50)]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            if (str_contains($event->message, 'ranslated streams')) {
                $logged[] = [$event->message, $event->context];
            }
        });
        foreach (range(1, 8) as $_) {
            ear1Report($this->device, ear1Ask($this->device, ear1Call($this->device))->assertOk());
            $this->travel(10)->seconds();
        }
        $sent = Http::recorded()->count();
        $laptop = Fx::device($this->device->user, ['workspace_id' => $this->device->workspace_id]);
        foreach ([$this->device, $laptop] as $device) {
            // The first two streams are over for certain 915 seconds after their start, 80 of which have passed.
            ear1Ask($device, ear1Call($device))->assertStatus(503)->assertJsonPath('code', 'translation_unavailable')->assertHeader('Retry-After', '835');
        }
        expect(Http::recorded()->count())->toBe($sent)
            ->and($logged)->toBe([
                // Once, when they pass eight: whose flag to look at, and no name.
                ['One person started many translated streams in a quarter of an hour', ['person' => $this->device->user_id, 'started' => 10]],
                ...array_fill(0, 2, ['Translated streams held back: one person started too many in a quarter of an hour', ['started' => 16, 'streams' => 2]]),
            ]);
        foreach ([ear1Person(), ear1Person()] as $other) {
            ear1Ask($other, ear1Call($other))->assertOk();
        }

        $this->travel(834)->seconds();
        ear1Ask($this->device, $call = ear1Call($this->device))->assertStatus(503)->assertHeader('Retry-After', '1');
        $this->travel(1)->seconds();
        ear1Ask($this->device, $call)->assertOk();
        ear1Ask($this->device, $call)->assertStatus(503)->assertHeader('Retry-After', '10');
    });

    it('translates five short calls in a quarter of an hour: that is an ordinary customer', function (): void {
        foreach (range(1, 5) as $_) {
            ear1Report($this->device, ear1Ask($this->device, $call = ear1Call($this->device))->assertOk());
            $call->forceFill(['status' => SessionStatus::Completed])->save();
            $this->travel(170)->seconds();
        }
    });

    it('lets a call go on that lost both its streams twice and then moves to the next ones in time', function (): void {
        $call = ear1Call($this->device);
        $last = ear1Ask($this->device, $call)->assertOk();
        foreach ([120, 120, 645] as $later) {
            $this->travel($later)->seconds();
            $next = ear1Ask($this->device, $call)->assertOk();
            ear1Report($this->device, $last);
            $last = $next;
        }
    });

    it('does not count what the engine gave no key for', function (): void {
        config(['madad.MA-06a.starts_per_minute' => array_fill_keys(['device', 'user', 'workspace', 'site'], 50)]);
        $works = $this->sonioxSays;
        $this->sonioxSays = fn () => Http::response([], 503);
        $call = ear1Call($this->device);
        foreach (range(1, 9) as $_) {
            ear1Ask($this->device, $call)->assertStatus(503)->assertHeader('Retry-After', '30');
        }
        $this->sonioxSays = $works;
        ear1Ask($this->device, $call)->assertOk();
    });

    it('frees a place when the time of its stream is over, though nobody said so', function (): void {
        config(['madad.MA-06a.open_streams' => 2]);
        ear1Ask($this->device, ear1Call($this->device))->assertOk();
        $other = ear1Person();
        $this->travel(914)->seconds(); // 15 minutes, and the 15 seconds in which its key opens a stream
        ear1Ask($other, $call = ear1Call($other))->assertStatus(503);
        $this->travel(1)->seconds();
        ear1Ask($other, $call)->assertOk();
    });

    it('counts streams, not calls: one side is one', function (): void {
        config(['madad.MA-06a.open_streams' => 3]);
        ear1Ask($this->device, $call = ear1Call($this->device))->assertOk();
        $second = ear1Person();
        ear1Ask($second, ear1Call($second))->assertStatus(503);
        ear1Ask($second, $its = ear1Call($second), ['sides' => ['client' => ['into' => 'ur']]])->assertOk();
        ear1Ask($second, $its, ['sides' => ['me' => ['into' => 'ur']]])->assertStatus(503);
        // The sides of a call that is on move to new streams, one after the other, though all places are taken.
        ear1Ask($this->device, $call, ['sides' => ['client' => ['into' => 'ur']]])->assertOk();
        ear1Ask($this->device, $call, ['sides' => ['me' => ['into' => 'ur']]])->assertOk();
        ear1Ask($second, $its, ['sides' => ['me' => ['into' => 'ur']]])->assertStatus(503);
    });

    it('gives the place back when no stream came of it', function (Closure $says): void {
        config(['madad.MA-06a.open_streams' => 2]);
        Exceptions::fake();
        $works = $this->sonioxSays;
        $this->sonioxSays = $says;
        ear1Ask($this->device, ear1Call($this->device))->assertStatus(503)->assertJsonPath('code', 'translation_unavailable')->assertHeader('Retry-After', '30');
        Exceptions::assertNothingReported();
        expect(SttGrant::query()->count())->toBe(0);

        $this->sonioxSays = $works;
        $other = ear1Person();
        ear1Ask($other, ear1Call($other))->assertOk();
    })->with([
        'the engine is down' => [fn () => Http::response(['error_message' => 'unavailable'], 503)],
        'it refuses our key' => [fn () => Http::response(['error_message' => 'bad key'], 401)],
        'it cannot be reached' => [fn () => Http::failedConnection()],
        'it sends no key' => [fn () => Http::response(['expires_at' => 'later'], 201)],
    ]);

    it('says the same while the server has no key or the plan not this engine', function (Closure $without, int $wait, string $counted): void {
        $without($this->device);
        ear1Ask($this->device, ear1Call($this->device))->assertStatus(503)->assertJsonPath('code', 'translation_unavailable')
            ->assertJsonPath('retry_after_ms', $wait * 1000)->assertHeader('Retry-After', (string) $wait);
        Http::assertNothingSent();
        expect(ear1Counted())->toBe([$counted]);
    })->with([
        'no key' => [fn () => app(CredentialVault::class)->forget('soniox', 'api_key'), 30, 'captions busy'],
        // The answer stays the same for the whole call.
        'another engine only' => [function (Device $d): void {
            Plan::query()->where('key', 'pro')->update(['engines' => json_encode(['assemblyai'])]);
            app(Entitlements::class)->forget();
        }, 3600, 'captions plan'],
    ]);

    it('counts for Admin what was given and what was held back, and nothing where the address is not there', function (): void {
        config(['madad.MA-06a.open_streams' => 2]);
        ear1Ask($this->device, ear1Call($this->device))->assertOk();
        $other = ear1Person();
        ear1Ask($other, ear1Call($other))->assertStatus(503);
        expect(ear1Counted())->toBe(['captions granted', 'captions busy']);

        madadFlag(['gt_captions', 'md_window'], false);
        ear1Ask($other, ear1Call($other))->assertNotFound();
        expect(ear1Counted())->toBe([]);
    });

    it('keeps a call\'s own place when its next stream does not come', function (): void {
        config(['madad.MA-06a.open_streams' => 2]);
        ear1Ask($this->device, $call = ear1Call($this->device))->assertOk();
        $works = $this->sonioxSays;
        $this->sonioxSays = fn () => Http::response([], 503);
        ear1Ask($this->device, $call)->assertStatus(503);

        // The old stream still runs.
        $this->sonioxSays = $works;
        $other = ear1Person();
        ear1Ask($other, ear1Call($other))->assertStatus(503);
    });

    it('starts only so many in a minute, for each device, person, workspace and for all', function (string $scope): void {
        config(['madad.MA-06a.open_streams' => 100, 'madad.MA-06a.calls_per_person' => 100, 'madad.MA-06a.streams_per_person' => 100, 'madad.MA-06a.starts_per_minute' => [...['device' => 50, 'user' => 50, 'workspace' => 50, 'site' => 50], $scope => 2]]);
        $sameUser = Fx::device($this->device->user, ['workspace_id' => $this->device->workspace_id]);
        $mate = Fx::user();
        $team = Workspace::query()->findOrFail($this->device->workspace_id);
        app(Workspaces::class)->addMember($team, $mate);
        app(Workspaces::class)->switchTo($mate, $team);
        $sameWorkspace = Fx::device($mate->refresh(), ['workspace_id' => $team->id]);
        // Each of them shares one thing less with the first device.
        $shares = ['device' => $this->device, 'user' => $sameUser, 'workspace' => $sameWorkspace, 'site' => ear1Person()];
        ear1Ask($this->device, ear1Call($this->device))->assertOk();
        ear1Ask($this->device, ear1Call($this->device))->assertOk();
        $this->travel(20)->seconds();

        $counts = false;
        foreach ($shares as $with => $device) {
            $counts = $counts || $with === $scope;
            // The limit holds for all who share it, and for nobody who does not.
            $expected = array_search($with, array_keys($shares), true) <= array_search($scope, array_keys($shares), true) ? 503 : 200;
            $answer = ear1Ask($device, ear1Call($device))->assertStatus($expected);
            if ($expected === 503) {
                $answer->assertJsonPath('code', 'translation_unavailable')->assertHeader('Retry-After', '40');
            }
        }
        expect($counts)->toBeTrue();
        $this->travel(41)->seconds();
        ear1Ask($this->device, ear1Call($this->device))->assertOk();
    })->with(['device', 'user', 'workspace', 'site']);

    it('waits a moment when the list of streams is busy', function (): void {
        Sleep::fake(syncWithCarbon: true);
        $lock = Cache::lock('madad-ear1:open:lock', 60);
        expect($lock->get())->toBeTrue();
        ear1Ask($this->device, ear1Call($this->device))->assertStatus(503)->assertHeader('Retry-After', '2');
        Http::assertNothingSent();
        $lock->release();
        ear1Ask($this->device, ear1Call($this->device))->assertOk();
    });
});

/*
| A call read without saving (GT-17) has translated captions too: they keep nothing of it. It is no recording, so its own
| row says whether it runs.
*/
describe('a call read without saving', function (): void {
    beforeEach(function (): void {
        madadFlag('gt_read_only', true);
        $this->unsaved = (string) $this->api(Fx::token($this->device))->postJson('/api/sessions', ['client_ref' => 'read-only-1', 'keep' => 'nothing'])->assertCreated()->json('session.id');
    });

    it('gets its streams, and nothing of it is a recording', function (): void {
        $answer = ear1Ask($this->device, $this->unsaved)->assertOk()->assertJsonPath('translate', 'on')->assertJsonCount(2, 'grants');
        ear1Report($this->device, $answer);

        expect(CaptureSession::withTrashed()->withoutGlobalScopes()->count())->toBe(0)
            ->and((string) json_encode([SttGrant::query()->get(), UsageLedgerEntry::query()->withoutGlobalScopes()->get()]))->not->toContain($this->unsaved);
    });

    it('holds its places like any other call, until it has ended', function (): void {
        ear1Ask($this->device, $this->unsaved)->assertOk();
        $laptop = Fx::device($this->device->user, ['workspace_id' => $this->device->workspace_id]);
        ear1Ask($laptop, $next = ear1Call($laptop))->assertStatus(503)->assertJsonPath('code', 'translation_unavailable');
        ear1Ask($this->device, $this->unsaved)->assertOk(); // its next streams, beside the first ones
        ear1Ask($this->device, $this->unsaved)->assertStatus(503);

        $this->api(Fx::token($this->device))->deleteJson("/api/sessions/{$this->unsaved}?forever=1")->assertNoContent();
        ear1Ask($laptop, $next)->assertOk();
    });

    it('gets none for somebody else, on another device, after four hours or once it has ended', function (Closure $because): void {
        $asks = $because($this->device, $this->unsaved) ?? $this->device;
        $answer = ear1Ask($asks, $this->unsaved);

        expect([$answer->status(), $answer->json('code')])->toBeIn([[404, 'session_not_found'], [409, 'keep_nothing']]);
        Http::assertNothingSent();
    })->with([
        'somebody else' => [fn (): Device => ear1Person()],
        'another device' => [fn (Device $d): Device => Fx::device($d->user, ['workspace_id' => $d->workspace_id])],
        'four hours' => [function (Device $d, string $id): void {
            test()->travel(UnsavedCalls::MAX_HOURS)->hours();
        }],
        'ended' => [function (Device $d, string $id): void {
            test()->api(Fx::token($d))->deleteJson("/api/sessions/{$id}?forever=1")->assertNoContent();
        }],
    ]);
});

describe('the model in the usage ledger', function (): void {
    it('is the one each engine was granted with, whatever the settings say when the report comes', function (): void {
        config(['echoledger.stt_fallback.soniox_model' => 'stt-rt-of-today']);
        $call = ear1Call($this->device);
        // English alone takes another model than the one every other stream runs on.
        app(SettingsRepository::class)->set('assemblyai.fast_english', true);
        $today = ear1AskToday($this->device, $call, ['language' => 'en'])->assertOk()->assertJsonPath('provider', 'assemblyai');
        parse_str((string) parse_url((string) $today->json('grants.0.ws_url'), PHP_URL_QUERY), $asked);
        ear1Ask($this->device, $call)->assertOk()->assertJsonPath('grants.0.init_messages.0.model', 'stt-rt-v6');
        expect($asked['speech_model'])->not->toBe(AssemblyAiDriver::STREAMING_MODEL);

        $model = function (string $engine, string $for = 'live_captions') use ($call): ?string {
            $id = "model-{$engine}-{$for}";
            test()->api(Fx::token($this->device))->postJson('/api/usage', ['report_id' => $id, 'use_case' => $for, 'provider' => $engine,
                'session_id' => $call->id, 'streamed_ms' => 60_000, 'channels' => 1])->assertCreated();

            return UsageLedgerEntry::query()->where('report_id', $id)->sole()->model;
        };
        expect($model('soniox'))->toBe('stt-rt-v6')
            ->and($model('assemblyai'))->toBe($asked['speech_model'])
            // Nothing was granted for it in this call: the settings answer.
            ->and($model('soniox', 'dictation'))->toBe('stt-rt-of-today');
    });

    it('still knows the name a call was given before the update', function (): void {
        $call = ear1Call($this->device);
        Cache::put('stt-granted-model:'.$call->id, 'u3-rt-pro', 3600);
        foreach (['assemblyai' => 'u3-rt-pro', 'soniox' => config('echoledger.stt_fallback.soniox_model')] as $engine => $model) {
            test()->api(Fx::token($this->device))->postJson('/api/usage', ['report_id' => "before-{$engine}", 'use_case' => 'live_captions', 'provider' => $engine,
                'session_id' => $call->id, 'streamed_ms' => 60_000, 'channels' => 1])->assertCreated();
            expect(UsageLedgerEntry::query()->where('report_id', "before-{$engine}")->sole()->model)->toBe($model);
        }
    });
});
