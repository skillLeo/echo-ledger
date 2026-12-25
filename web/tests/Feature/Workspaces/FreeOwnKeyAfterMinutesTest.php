<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Widgets\PlanLimitWidget;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\FinalTranscriptCoordinator;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Audio\AudioPrep;
use App\Support\SitePricing;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

/*
| Free's month (docs/API.md "Usage and monthly limit"): 120 minutes made on the platform, then the person's own Groq key
| when they saved one. Without a key a recording waits, as before. A paid plan never turns to a person's key. Groq is
| faked: nothing leaves the test.
*/

uses(InteractsWithDeviceApi::class);

const AFTER_KEY = 'gsk_own_person_key_ABCDEFGH1234567890_7c2e';

const AFTER_SERVER_KEY = 'gsk_server_key_11111111111111111111';

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['consent_seen_at' => now()]);
    [$this->device, $this->token] = $this->enroll($this->user);
    Plan::free()->forceFill(['monthly_minutes' => 120, 'engines' => ['own_groq', 'on_device', 'groq'],
        'features' => [...(array) Plan::free()->features, 'platform_transcription' => true]])->save();
    Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => Plan::free()->id]);
    app(CredentialVault::class)->put('groq', 'api_key', AFTER_SERVER_KEY);
    app(SettingsRepository::class)->set('routing.final', ['en' => ['groq']]);
    // No ffmpeg: Groq gets the whole file.
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return false;
        }
    });
    $this->sent = [];
    Http::fake(['api.groq.com/openai/v1/audio/transcriptions' => function (HttpRequest $r) {
        $this->sent[] = substr((string) ($r->header('Authorization')[0] ?? ''), 7);

        return Http::response(['task' => 'transcribe', 'language' => 'english', 'text' => 'Hello there.', 'segments' => [
            ['id' => 0, 'start' => 0.0, 'end' => 2.0, 'text' => 'Hello there.', 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01],
        ], 'words' => []], 200);
    }]);
});

function afterMinutesUsed(object $test, int $minutes): void
{
    UsageLedgerEntry::query()->create([
        'user_id' => $test->device->user_id, 'workspace_id' => $test->device->workspace_id, 'source' => 'server', 'report_id' => 'seed-'.bin2hex(random_bytes(6)),
        'use_case' => 'final_transcript', 'provider' => 'groq', 'duration_ms' => $minutes * 60_000, 'channels' => 1, 'billed_ms' => $minutes * 60_000,
        'unit_price_usd' => 0.1, 'cost_usd' => 0.01, 'billable' => true, 'occurred_at' => now(),
    ]);
}

function afterMinutesKey(object $test): void
{
    $test->user->forceFill(['transcription_key' => AFTER_KEY, 'transcription_key_provider' => 'groq', 'transcription_key_last4' => '7c2e'])->save();
}

function afterMinutesSession(object $test, int $minutes, array $attributes = []): CaptureSession
{
    return $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => 'en', 'final_provider' => 'groq', 'duration_ms' => $minutes * 60_000, ...$attributes],
        ['channels' => 1, 'duration_ms' => $minutes * 60_000]);
}

function afterMinutesRun(object $test, int $minutes): Transcript
{
    $transcript = app(FinalTranscriptCoordinator::class)->start(afterMinutesSession($test, $minutes));
    dispatch_sync(new TranscribeFinalJob($transcript->id));

    return $transcript->refresh();
}

describe('a Free recording once the month\'s minutes are used', function () {
    it('goes on with the person\'s own key, which bills nothing and counts no minutes', function () {
        afterMinutesKey($this);
        afterMinutesUsed($this, 120);

        $transcript = afterMinutesRun($this, 5);

        expect($transcript->status)->toBe(TranscriptStatus::Completed)->and($transcript->provider)->toBe('groq')
            ->and($transcript->meta['own_key'] ?? false)->toBeTrue()
            ->and($this->sent)->not->toBeEmpty()->each->toBe(AFTER_KEY);
        $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('transcript_id', $transcript->id)->firstOrFail();
        expect($row->billable)->toBeFalse()->and($row->source)->toBe('own_key')
            ->and(app(PlanLimits::class)->minutesUsed($this->device->workspace_id))->toBe(120.0);
    });

    it('uses the minutes first: one that still fits is made for the person, one that does not takes the key', function () {
        afterMinutesKey($this);
        afterMinutesUsed($this, 110);

        expect(afterMinutesRun($this, 30)->meta['own_key'] ?? false)->toBeTrue()
            ->and($this->sent)->each->toBe(AFTER_KEY);
        $this->sent = [];
        expect(afterMinutesRun($this, 10)->meta['own_key'] ?? false)->toBeFalse()
            ->and($this->sent)->not->toBeEmpty()->each->toBe(AFTER_SERVER_KEY);
    });

    it('sends the first of two at once on the minutes and the second on the key, whichever job runs first', function () {
        afterMinutesKey($this);
        afterMinutesUsed($this, 100);
        $make = fn (): Transcript => afterMinutesSession($this, 15)->transcripts()->create(['kind' => 'final', 'provider' => 'groq', 'status' => TranscriptStatus::Pending, 'language' => 'en']);
        $first = $make();
        $this->travel(1)->seconds();
        $second = $make();

        dispatch_sync(new TranscribeFinalJob($second->id));
        dispatch_sync(new TranscribeFinalJob($first->id));

        expect($second->fresh()->meta['own_key'] ?? false)->toBeTrue()->and($first->fresh()->meta['own_key'] ?? false)->toBeFalse()
            ->and($this->sent)->toBe([AFTER_KEY, AFTER_SERVER_KEY]);
    });

    it('waits without a key, as before, and sends nothing', function () {
        afterMinutesUsed($this, 120);

        $transcript = afterMinutesRun($this, 5);

        expect($transcript->status)->toBe(TranscriptStatus::Failed)->and($transcript->error_code)->toBe('budget_exceeded')->and($this->sent)->toBe([]);
    });

    it('is made on the minutes again in the next month', function () {
        afterMinutesKey($this);
        afterMinutesUsed($this, 120);
        $this->travelTo(Carbon::parse('2027-01-02 10:00:00', 'UTC'));

        expect(afterMinutesRun($this, 5)->meta['own_key'] ?? false)->toBeFalse()->and($this->sent)->each->toBe(AFTER_SERVER_KEY);
    });

    it('never takes the key on a paid plan, nor for the server\'s own monthly limit', function () {
        afterMinutesKey($this);
        app(SettingsRepository::class)->set('budget.monthly_minutes', 10);
        afterMinutesUsed($this, 10);
        expect(afterMinutesRun($this, 5)->error_code)->toBe('budget_exceeded');

        app(SettingsRepository::class)->set('budget.monthly_minutes', null);
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        $pro->forceFill(['monthly_minutes' => 10])->save();
        Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => $pro->id]);
        app()->forgetInstance(Entitlements::class);

        expect(afterMinutesRun($this, 5)->error_code)->toBe('budget_exceeded')->and($this->sent)->toBe([]);
    });
});

describe('Transcribe on an audio-only recording', function () {
    beforeEach(fn () => afterMinutesUsed($this, 110));

    it('starts with the key where the minutes do not reach, and says it uses none', function () {
        afterMinutesKey($this);
        $long = afterMinutesSession($this, 30, ['status' => SessionStatus::AudioOnly, 'transcribe' => false]);
        $short = afterMinutesSession($this, 6, ['status' => SessionStatus::AudioOnly, 'transcribe' => false]);
        $other = afterMinutesSession($this, 6, ['status' => SessionStatus::AudioOnly, 'transcribe' => false]);
        $ids = [$long->id, $short->id, $other->id];

        // 10 minutes left: the 30-minute one takes the key, then one of 6 minutes fits and the other does not.
        $this->asToken($this->token)->postJson('/api/sessions/transcribe-estimate', ['ids' => $ids])->assertOk()
            ->assertJsonPath('minutes', 6)->assertJsonPath('minutes_left', 10)
            ->assertJsonPath('items', [['id' => $long->id, 'minutes' => 0], ['id' => $short->id, 'minutes' => 6], ['id' => $other->id, 'minutes' => 0]]);
        $this->asToken($this->token)->postJson('/api/sessions/transcribe', ['ids' => $ids])->assertSuccessful()
            ->assertJsonPath('started', $ids)->assertJsonPath('minutes', 6);

        $own = fn (CaptureSession $s): bool => (bool) ($s->finalTranscript()->firstOrFail()->meta['own_key'] ?? false);
        expect([$own($long), $own($short), $own($other)])->toBe([true, false, true]);
    });

    it('is refused without a key, all or none, as before', function () {
        $long = afterMinutesSession($this, 30, ['status' => SessionStatus::AudioOnly, 'transcribe' => false]);

        $this->asToken($this->token)->postJson('/api/sessions/transcribe', ['ids' => [$long->id]])->assertForbidden()
            ->assertJsonPath('code', 'budget_exceeded')->assertJsonPath('minutes_needed', 30)->assertJsonPath('minutes_left', 10);
    });
});

describe('the web console on Free', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('app');
        $this->actingAs($this->user, 'web');
    });

    it('has the key page, which says when the key is used', function () {
        $this->get('/app/settings/transcription-key')->assertOk()->assertSee('Groq key')
            ->assertSee('Free includes 120 transcription minutes a month. After that, your recordings are transcribed with your own free Groq key.')
            ->assertDontSee('On a plan without included transcription');

        afterMinutesKey($this);
        SettingsContext::forget();
        $this->get('/app/settings/transcription-key')->assertOk()->assertSee('Ending in 7c2e')
            ->assertSee('Used once this month&#039;s 120 minutes are used up.', false)->assertDontSee('isn&#039;t used now', false);
    });

    it('says the key goes on, in place of a pause, once the minutes are used', function () {
        afterMinutesUsed($this, 120);
        $line = fn (): ?string => UpgradeFlow::meters(new SettingsContext($this->user->fresh()))[0]['line'];
        expect($line())->toBe('Transcription is paused until 1 Jan.')->and(PlanLimitWidget::reached())->toBe('minutes');

        afterMinutesKey($this);
        SettingsContext::forget();
        expect($line())->toBe('Your own Groq key is used until 1 Jan.')->and(PlanLimitWidget::reached())->toBeNull();
    });

    it('tells the apps which plan goes on with the person\'s key', function () {
        $says = fn () => $this->asToken($this->token)->getJson('/api/me/entitlements')->assertOk()->json('plan.own_key_after_minutes');
        expect($says())->toBeTrue();

        Plan::free()->forceFill(['price_usd' => 10])->save();
        expect($says())->toBeFalse();
    });

    it('never asks for a key on Free, whose transcripts need none', function () {
        expect(PlanLimitWidget::reached())->toBeNull();
        $this->get('/app/get-the-apps')->assertOk()->assertDontSee('This plan transcribes with your own Groq key.');
    });
});

describe('the public pages', function () {
    $cell = fn (): string|bool => collect(SitePricing::comparison([Plan::free()]))->firstWhere('label', 'Transcription on EchoLedger')['values'][0];

    it('say 120 minutes a month, then the own Groq key, while Free has them', function () use ($cell) {
        expect($cell())->toBe('120 minutes a month, then your own Groq key')
            ->and((string) $this->get('/privacy')->getContent())->toContain('<strong>Free plan:</strong> 120 minutes a month, then your own Groq key.')
            // The language of a visit stays for the rest of a test, so the Urdu page comes last.
            ->and((string) $this->get('/pricing?lang=ur')->getContent())->toContain("ہر مہینے \u{2068}120\u{2069} منٹ، پھر آپ کی اپنی Groq کلید");
    });

    it('promise nothing Free does not have', function () use ($cell) {
        freeOnOwnKey();

        expect($cell())->toBeFalse()->and((string) $this->get('/privacy')->getContent())->not->toContain('then your own Groq key');
    });
});
