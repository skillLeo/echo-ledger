<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\Settings;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Accounts\WebProof;
use App\Services\Assist\AssistBudget;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\PrepLimits;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\Screens\ScreenDescriptions;
use App\Services\SettingsRepository;
use App\Services\Titles\AutoTitles;
use App\Services\Titles\TitleWriter;
use App\Services\Usage\AiPause;
use App\Services\Usage\BudgetGuard;
use App\Services\Views\TranscriptViews;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

require_once __DIR__.'/../Assist/Support/assist_helpers.php';
require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
 * The month's AI stop (since launch, 2.3): at a share of the monthly US$ limit (90 % by default, Admin › Settings ›
 * Monthly limit) every new paid AI action waits until next month, while recording and transcription go on until the
 * limit itself. Checked when an action starts, never in the middle of an answer.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    assistRelaySetUp();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key_1234567890');
    Http::fake(['streaming.eu.assemblyai.com/v3/token*' => Http::response(['token' => 'tmp_stream_token'], 200)]);
    app(SettingsRepository::class)->set('budget.monthly_usd', 10.0);
    paidStreamingStarts();
});

/** What the whole server's transcription cost this month: [$usd]. */
function aiStopSpent(float $usd): void
{
    $someone = Fx::user();
    UsageLedgerEntry::query()->create([
        'user_id' => $someone->id, 'workspace_id' => $someone->current_workspace_id, 'source' => 'server', 'report_id' => 'seed-'.bin2hex(random_bytes(6)),
        'use_case' => 'final_transcript', 'provider' => 'assemblyai', 'duration_ms' => 60_000, 'channels' => 1, 'billed_ms' => 60_000,
        'unit_price_usd' => 0.26, 'cost_usd' => $usd, 'billable' => true, 'occurred_at' => now(),
    ]);
}

/** A finished Urdu call of [$device]'s person, untitled. */
function aiStopCall(Device $device): Transcript
{
    $session = Fx::session($device->user, $device, ['status' => 'completed', 'title' => null, 'workspace_id' => $device->workspace_id]);

    return Transcript::query()->create([
        'capture_session_id' => $session->id, 'kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur',
        'text' => "Me: Invoice kal bhej dena\nClient: Theek hai, kal subah", 'completed_at' => now(), 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'Invoice kal bhej dena'],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'Theek hai, kal subah'],
        ],
    ]);
}

/** A title writer that says what it was asked; the automatic title is its answer. */
function aiStopTitleWriter(): object
{
    $fake = new class implements TitleWriter
    {
        public int $calls = 0;

        public function title(string $transcript, string $language, bool $roman = false): array
        {
            $this->calls++;

            return ['title' => 'Invoice tomorrow', 'input_tokens' => 300, 'output_tokens' => 10, 'model' => 'claude-haiku-5-5'];
        }
    };
    app()->instance(TitleWriter::class, $fake);

    return $fake;
}

it('pauses the AI at 90 % of the monthly US$ limit while captions, dictation and transcription go on', function () {
    $device = assistPerson();
    $api = $this->api(Fx::token($device));
    aiStopSpent(8.9);
    expect(AiPause::on())->toBeFalse();

    aiStopSpent(0.3);
    expect(app(BudgetGuard::class)->limitReached())->toBeFalse()->and(app(BudgetGuard::class)->aiStopped())->toBeTrue()->and(AiPause::on())->toBeTrue();
    $grant = $api->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->json('grant_id');
    // Settled: an open session counts in the US$ limit at its full cost until it is reported (2.0.0-bx).
    $api->postJson('/api/usage', ['report_id' => 'rep-aistop-1', 'use_case' => 'dictation', 'provider' => 'assemblyai', 'streamed_ms' => 0, 'channels' => 1, 'grant_id' => $grant])->assertCreated();
    $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => Fx::session($device->user, $device, ['status' => 'recording', 'workspace_id' => $device->workspace_id])->id])->assertOk();

    // Live Assist and Practice do not start; a call keeps its captions.
    $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])
        ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('reason', AiPause::REASON)
        ->assertJsonPath('fallback', 'captions_only')->assertJsonPath('message', AiPause::LIVE_ASSIST);
    $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])
        ->assertStatus(402)->assertJsonPath('fallback', 'none')->assertJsonPath('message', AiPause::PRACTICE);
});

it('stops new views, screen descriptions, project AI, Get ready and automatic titles while paused', function () {
    $device = assistPerson('business');
    $api = $this->api(Fx::token($device));
    $call = aiStopCall($device);
    $writer = aiStopTitleWriter();
    fakeClientAi();
    aiStopSpent(9.5);

    $api->postJson("/api/transcripts/{$call->id}/views")->assertStatus(409)->assertJsonPath('code', 'views_unavailable')->assertJsonPath('message', AiPause::VIEWS);
    expect($call->fresh()->meta['views'])->toMatchArray(['status' => 'failed', 'error' => AiPause::VIEWS])
        ->and(app(ScreenDescriptions::class)->enabled())->toBeFalse();
    $api->postJson("/api/sessions/{$call->capture_session_id}/ask", ['question' => 'When is the invoice due?'])
        ->assertForbidden()->assertJsonPath('code', 'ai_budget_reached')->assertJsonPath('message', AiPause::AI);
    expect(fn () => app(PrepLimits::class)->assertBudget($device->workspace_id, $device->user_id))
        ->toThrow(fn (ApiError $e) => expect([$e->getStatusCode(), $e->apiCode(), $e->getMessage(), $e->extra()])->toBe([402, 'budget_exhausted', AiPause::GET_READY, ['reason' => AiPause::REASON]]));

    // A title is still made, from the first words, with nothing billed.
    $session = CaptureSession::query()->withoutGlobalScopes()->findOrFail($call->capture_session_id);
    app(AutoTitles::class)->make($session);
    expect($writer->calls)->toBe(0)->and($session->fresh()->title)->toBe(AutoTitles::firstWords(AutoTitles::plainText($call)))
        ->and(UsageLedgerEntry::query()->where('use_case', '!=', 'final_transcript')->count())->toBe(0);

    // Next month (or a higher limit), everything starts again.
    Queue::fake();
    app(SettingsRepository::class)->set('budget.monthly_usd', 100.0);
    expect(app(ScreenDescriptions::class)->enabled())->toBeTrue();
    $api->postJson("/api/transcripts/{$call->id}/views")->assertStatus(202)->assertJsonPath('status', 'making');
    app(ClientWorkspace::class)->assertCanSpend($device->workspace_id);
});

it('lets an answer on its way finish, and refuses only a suggestion that starts after the pause', function () {
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this);
    aiStopSpent(9.5);

    // An answer on its way may still take what it needs to finish.
    expect(app(AssistBudget::class)->reserve(assistSessionOf($id), 'answer', 'claude-haiku-5-5', 5, 'on-its-way'))->not->toBeNull();
    // A new one asked for is refused with the reason; an automatic one is not started.
    $asked = assistLive($api, $id, ['type' => 'help_now']);
    expect(assistNames($asked))->toBe(['error', 'end'])->and($asked[0]['data'])->toMatchArray(['code' => 'budget_exhausted', 'message' => AiPause::SUGGESTIONS])
        ->and(assistNames(assistLive($api, $id, ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'What is your notice period?', 'start_ms' => 1000, 'end_ms' => 4000])))->toBe(['end'])
        ->and($models->requests)->toBe([]);
});

it('gives the relay nothing to spend in its next token while paused: no new answer, no new look at the screen', function () {
    $api = $this->api(Fx::token(assistPerson()));
    $running = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated();
    expect(relayClaims($running->json('relay.token'))['budget']['cents_left'])->toBeGreaterThan(0);
    aiStopSpent(9.5);

    $claims = relayClaims($api->postJson('/api/assist/sessions/'.$running->json('session.id').'/token')->assertOk()->json('relay.token'));
    expect($claims['budget']['cents_left'])->toBe(0)->and($claims['budget'])->not->toHaveKey('light_at_cents')->and($claims['screen_looks_left'])->toBe(0);
});

it('stops everything at the limit itself, and the share is the admin\'s to set', function () {
    $device = assistPerson();
    $api = $this->api(Fx::token($device));
    app(SettingsRepository::class)->set('budget.ai_stop_percent', 100);
    aiStopSpent(9.5);
    expect(AiPause::on())->toBeFalse();

    aiStopSpent(0.5);
    expect(AiPause::on())->toBeTrue();
    $api->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertForbidden()->assertJsonPath('code', 'budget_exceeded');

    // No US$ limit: nothing pauses.
    app(SettingsRepository::class)->set('budget.monthly_usd', null);
    expect(AiPause::on())->toBeFalse();
});

it('lets the admin set the share the AI stops at, 1 to 100', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember(); // spend limits ask Confirm it's you (Security/AdminSpendProofTest)
    Filament::setCurrentPanel('app');

    Livewire::test(Settings::class)->assertFormSet(['ai_stop_percent' => 90]);
    foreach ([0, 101] as $wrong) {
        Livewire::test(Settings::class)->fillForm(['ai_stop_percent' => $wrong])->call('save')->assertHasFormErrors(['ai_stop_percent']);
    }
    Livewire::test(Settings::class)->fillForm(['ai_stop_percent' => 75])->call('save')->assertHasNoFormErrors();

    expect(app(SettingsRepository::class)->aiStopPercent())->toBe(75);
    aiStopSpent(7.5);
    expect(AiPause::on())->toBeTrue();
});

it('says what to do next in Urdu too', function () {
    foreach ([AiPause::VIEWS, AiPause::AI, AiPause::LIVE_ASSIST, AiPause::PRACTICE, AiPause::SUGGESTIONS, AiPause::GET_READY,
        TranscriptViews::MONTH_USED_UP, TranscriptViews::TOO_LONG] as $sentence) {
        $urdu = __($sentence, [], 'ur');
        expect($urdu)->not->toBe($sentence)->and(preg_match('/\p{Arabic}/u', $urdu))->toBe(1);
    }
});
