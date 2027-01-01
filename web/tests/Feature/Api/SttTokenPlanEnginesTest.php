<?php

declare(strict_types=1);

use App\Http\Controllers\Api\SttTokenController;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\LiveTokenAnswer;
use App\Models\Plan;
use App\Models\SttGrant;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\AdmittedStart;
use App\Services\Usage\LiveTokenAnswers;
use App\Services\Usage\StreamingStarts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * Live captions and dictation follow the plan's engines (docs/API.md 2.0.0-ch): captions take the first engine on the
 * language's list the plan has, and a plan with no engine the server streams from (Free: Groq, the person's own key,
 * the computer) gets 403 feature_not_in_plan, except a practice's speech and captions during the person's own Live
 * Assist session.
 */

beforeEach(function () {
    // In the middle of a month, so a session that began minutes before (engineAssist()) counts in the same month.
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    [$this->device, $this->token] = $this->enroll(platform: 'macos');
    paidStreamingStarts();
    grantStreaming($this->device);
    $this->asToken($this->token);
    $this->configureAssemblyAi();
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el_test_key');
    Http::fake([
        'https://streaming.assemblyai.com/*' => Http::response(['token' => 'tmp_tok'], 200),
        'https://api.soniox.com/*' => Http::response(['api_key' => 'soniox_tmp', 'expires_at' => now()->addMinutes(15)->toAtomString()], 201),
    ]);
    // The tests make their own plans on offer: Free's launch engines, and Pro's.
    Plan::query()->update(['on_offer' => false, 'is_default' => false]);
    $this->free = enginePlan('free_engines', 0, ['own_groq', 'on_device', 'groq'], ['monthly_minutes' => 120,
        'assist_minutes' => 15, 'assist_usd' => 0.25, 'practice_minutes' => 600, 'practice_usd' => 10]);
    $this->pro = enginePlan('pro_engines', 10, ['own_groq', 'on_device', 'assemblyai', 'groq', 'soniox', 'azure_mai'], ['monthly_minutes' => 600]);
});

/**
 * A plan on offer with transcription on the server and [$engines].
 *
 * @param  list<string>  $engines
 * @param  array<string, mixed>  $attributes
 * @param  list<string>  $features
 */
function enginePlan(string $key, int $order, array $engines, array $attributes = [], array $features = []): Plan
{
    return Plan::query()->create(['key' => $key, 'name' => Str::headline($key), 'on_offer' => true, 'sort_order' => $order, 'engines' => $engines,
        'features' => array_merge(array_fill_keys(Plan::FEATURES, false), array_fill_keys(['platform_transcription', ...$features], true)), ...$attributes]);
}

function onEnginePlan(Device $device, Plan $plan): void
{
    Workspace::query()->whereKey($device->workspace_id)->update(['plan_id' => $plan->id]);
}

function engineRecording(Device $device): CaptureSession
{
    return CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id, 'workspace_id' => $device->workspace_id]);
}

/**
 * [$device]'s Live Assist session, started [$minutes] ago and refreshed [$quiet] minutes ago: beside [$recording] unless
 * it is a practice, running unless [$status] says otherwise.
 */
function engineAssist(Device $device, ?CaptureSession $recording, bool $practice = false, string $status = 'active', int $minutes = 5, int $quiet = 0): AssistSession
{
    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'capture_session_id' => $recording?->id, 'mode' => 'fast', 'practice' => $practice, 'platform' => 'desktop', 'status' => $status,
        'started_at' => now()->subMinutes($minutes), 'last_token_at' => now()->subMinutes($quiet), 'ended_at' => $status === 'active' ? null : now()->subMinute()]);
}

describe('a plan with no engine that streams', function () {
    it('refuses live captions and dictation as not in the plan, with the cheapest plan that has them, and grants nothing', function () {
        onEnginePlan($this->device, $this->free);
        $recording = engineRecording($this->device);

        $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'channels' => ['me', 'client']])
            ->assertForbidden()->assertExactJson(['code' => 'feature_not_in_plan', 'message' => SttTokenController::CAPTIONS_NOT_IN_PLAN,
                'feature' => 'live_captions', 'lowest_plan' => 'pro_engines']);
        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])
            ->assertForbidden()->assertExactJson(['code' => 'feature_not_in_plan', 'message' => SttTokenController::DICTATION_NOT_IN_PLAN,
                'feature' => 'dictation', 'lowest_plan' => 'pro_engines']);

        Http::assertNothingSent();
        expect(SttGrant::query()->count())->toBe(0)
            // Admin's Live sessions panel counts them as not in the plan, never as Other.
            ->and(LiveTokenAnswer::query()->pluck('outcome')->all())->toBe([LiveTokenAnswers::PLAN, LiveTokenAnswers::PLAN]);
    });

    it('names no plan when none on offer has an engine that streams', function () {
        onEnginePlan($this->device, $this->free);
        $this->pro->update(['on_offer' => false]);

        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()
            ->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('lowest_plan', null);
    });

    it('still says the monthly limit first once the plan\'s minutes are used', function () {
        onEnginePlan($this->device, $this->free);
        $this->free->update(['monthly_minutes' => 0]);

        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()->assertJsonPath('code', 'budget_exceeded');
    });

    it('keeps a practice\'s speech, on its own budget', function () {
        onEnginePlan($this->device, $this->free);
        $practice = engineAssist($this->device, null, practice: true);

        $this->postJson('/api/stt/token', ['use_case' => 'practice', 'session_id' => $practice->id])
            ->assertOk()->assertJsonPath('provider', 'assemblyai');
    });

    it('keeps live captions while the person\'s own Live Assist session runs beside the recording, and only then', function () {
        onEnginePlan($this->device, $this->free);
        $recording = engineRecording($this->device);
        $ask = fn () => $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'channels' => ['me', 'client']]);

        // A session that ended, or another person's beside the same recording, does not count.
        engineAssist($this->device, $recording, status: 'ended');
        $ask()->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
        [$other] = $this->enroll(platform: 'macos');
        AssistSession::query()->create(['workspace_id' => $other->workspace_id, 'user_id' => $other->user_id, 'device_id' => $other->id,
            'capture_session_id' => $recording->id, 'mode' => 'fast', 'practice' => false, 'platform' => 'desktop', 'status' => 'active',
            'started_at' => now()->subMinutes(5), 'last_token_at' => now()]);
        $ask()->assertForbidden();

        $assist = engineAssist($this->device, $recording);
        $grant = $ask()->assertOk()->assertJsonPath('provider', 'assemblyai')->json();
        // At most 5 minutes a grant (each next one checks the session again), and at most what is left of Free's 15.
        expect($grant['grants'][0]['max_session_seconds'] ?? null)->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(SttTokenController::ASSIST_CAPTIONS_SECONDS);
        // The ended session above used 4 of the 15 minutes; with this one at 9, 2 are left.
        $assist->update(['started_at' => now()->subMinutes(9)]);
        expect($ask()->assertOk()->json('grants.0.max_session_seconds'))->toBeGreaterThan(0)->toBeLessThanOrEqual(120);
        $assist->update(['started_at' => now()->subMinutes(5)]);
        // Dictation is not the call's captions.
        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()->assertJsonPath('feature', 'dictation');

        // A session still marked running whose app stopped refreshing it 21 minutes ago counts no more.
        $assist->update(['last_token_at' => now()->subMinutes(21)]);
        $ask()->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    });

    it('stops those captions once the month\'s Live Assist time or AI budget is used up', function () {
        onEnginePlan($this->device, $this->free);
        $recording = engineRecording($this->device);
        $ask = fn () => $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id]);

        $assist = engineAssist($this->device, $recording, minutes: 16);
        $ask()->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');

        $assist->update(['started_at' => now()->subMinutes(2)]);
        $ask()->assertOk();
        $this->free->update(['assist_usd' => 0]);
        $ask()->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    });

    it('gives an engine the server pays nothing for, whatever the plan', function () {
        onEnginePlan($this->device, $this->free);
        app(SettingsRepository::class)->set('provider.dictation', 'parakeet_local');

        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->assertJsonPath('provider', 'parakeet_local');
    });
});

describe('a plan with engines that stream', function () {
    it('gives Pro its captions and dictation on AssemblyAI', function () {
        onEnginePlan($this->device, $this->pro);
        $recording = engineRecording($this->device);

        $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id])->assertOk()->assertJsonPath('provider', 'assemblyai');
        $this->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->assertJsonPath('provider', 'assemblyai');
    });

    it('takes the first live engine on the language\'s list that the plan has', function () {
        app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key');
        onEnginePlan($this->device, enginePlan('soniox_only', 20, ['groq', 'soniox']));
        $recording = engineRecording($this->device);

        // AssemblyAI is the console's engine and first on every list; this plan has Soniox only.
        foreach (['en', 'ur', null] as $language) {
            $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'language' => $language, 'channels' => ['me'], 'protocols' => ['soniox_rt']])
                ->assertOk()->assertJsonPath('provider', 'soniox');
        }
    });

    it('has no live captions with ElevenLabs alone, which is for recordings only', function () {
        onEnginePlan($this->device, enginePlan('eleven_only', 20, ['groq', 'elevenlabs'], [], ['premium_engines']));

        $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => engineRecording($this->device)->id, 'language' => 'en'])
            ->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('lowest_plan', 'pro_engines');
        Http::assertNothingSent();
    });

    it('gives the Soniox stream in AssemblyAI\'s place only to a plan whose engines have Soniox', function () {
        app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key');
        $recording = engineRecording($this->device);
        $this->freezeTime();
        Cache::put(AdmittedStart::accountKey('assemblyai', intdiv(now()->getTimestamp(), 60)), (int) app(SettingsRepository::class)->get(StreamingStarts::SETTING), 120);
        $ask = fn () => $this->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'language' => 'en', 'protocols' => ['soniox_rt']]);

        onEnginePlan($this->device, enginePlan('no_soniox', 30, ['groq', 'assemblyai']));
        $ask()->assertStatus(429)->assertJsonPath('code', 'streaming_busy');

        onEnginePlan($this->device, $this->pro);
        $ask()->assertOk()->assertJsonPath('provider', 'soniox');
    });
});
