<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Mail\SpendAlertMail;
use App\Models\Recording;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Assist\PrepVoice;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\ShortNoteCheck;
use App\Services\Usage\GeminiPrices;
use App\Services\Usage\UsageBreakdown;
use App\Services\Usage\UsageLedger;
use App\Services\Usage\UsageSummary;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Drivers\GeminiDriver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * Each Gemini model has its own price for tokens, and a price can start on a day (GeminiPrices): 3.6 Flash costs twice as
 * much from 1 January 2027. The ledger, the monthly limit, the check before a run and the spend alert follow by the clock
 * alone. A price the super admin typed in Settings still wins.
 */

const LAST_MINUTE = '2026-12-31 23:59:30';

const FIRST_MINUTE = '2027-01-01 00:00:30';

beforeEach(function () {
    Queue::fake();
    $this->travelTo(Carbon::parse(LAST_MINUTE, 'UTC'));
    [$this->device] = $this->enroll(platform: 'windows');
    app(SettingsRepository::class)->set('gemini.model', 'gemini-3.6-flash');
});

/** An hour's recording Gemini finished just now, with the tokens Google reported (none: null), and its row in the ledger. */
function geminiHour(object $test, ?array $tokens = ['prompt' => 116_000, 'output' => 18_000, 'thoughts' => 2_000], string $model = 'gemini-3.6-flash'): UsageLedgerEntry
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['final_provider' => 'gemini', 'language' => 'ur', 'duration_ms' => 3_600_000],
        ['channels' => 1, 'duration_ms' => 3_600_000]);
    /** @var Transcript $transcript */
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'gemini', 'status' => TranscriptStatus::Pending, 'language' => 'ur']);
    $meta = ['model' => $model, 'billed_audio_ms' => 3_600_000, ...($tokens === null ? [] : ['tokens' => $tokens])];

    return app(UsageLedger::class)->recordFinal($transcript, new NormalizedTranscript('x', [], 'ur', $meta));
}

it('knows each model\'s price on both sides of the day it changes', function (string $model, string $at, array $price) {
    expect(GeminiPrices::perMillion($model, Carbon::parse($at, 'UTC')))->toBe($price);
})->with([
    '3.1 Pro, December' => ['gemini-3.1-pro-preview', LAST_MINUTE, [2.0, 12.0]],
    '3.1 Pro, January' => ['gemini-3.1-pro-preview', FIRST_MINUTE, [2.0, 12.0]],
    '3.6 Flash, the last second of December' => ['gemini-3.6-flash', '2026-12-31 23:59:59', [0.75, 3.75]],
    '3.6 Flash, the first second of January' => ['gemini-3.6-flash', '2027-01-01 00:00:00', [1.5, 7.5]],
    'Carbon, 1 January' => ['gemini-4-carbon', FIRST_MINUTE, [4.0, 20.0]],
    'Carbon, 11 January' => ['gemini-4-carbon', '2027-01-11 23:59:59', [4.0, 20.0]],
    'Carbon, 12 January' => ['gemini-4-carbon', '2027-01-12 00:00:00', [5.0, 20.0]],
    'a model that is not listed, as the dearest' => ['gemini-5-pro', LAST_MINUTE, [4.0, 20.0]],
]);

it('has a price for every model Settings offers', function () {
    $listed = array_keys((new ReflectionClassConstant(GeminiPrices::class, 'PRICES'))->getValue());

    expect($listed)->toEqualCanonicalizing(GeminiDriver::SUGGESTED_MODELS);
});

it('counts a run before midnight at December\'s price and one after it at January\'s', function () {
    $december = geminiHour($this);
    $this->travelTo(Carbon::parse(FIRST_MINUTE, 'UTC'));
    $january = geminiHour($this);

    // 116,000 tokens in, 20,000 out with the thinking: at 0.75 / 3.75, then at 1.50 / 7.50 per million.
    expect((float) $december->cost_usd)->toBe(0.162)->and((float) $december->unit_price_usd)->toBe(0.162)
        ->and((float) $january->cost_usd)->toBe(0.324)->and((float) $january->unit_price_usd)->toBe(0.324)
        ->and([(int) $december->billed_ms, (int) $january->billed_ms])->toBe([3_600_000, 3_600_000]);
});

it('starts the monthly limit again at midnight, with January\'s price in January\'s month', function () {
    app(SettingsRepository::class)->set('budget.monthly_usd', 0.30);
    $server = fn (): array => app()->make(UsageSummary::class)->toArray();
    geminiHour($this);
    geminiHour($this);
    expect($server())->toMatchArray(['month' => '2026-12', 'cost_usd' => 0.32, 'limit_reached' => true]);

    $this->travelTo(Carbon::parse(FIRST_MINUTE, 'UTC'));
    expect($server())->toMatchArray(['month' => '2027-01', 'cost_usd' => 0.0, 'limit_reached' => false]);
    geminiHour($this);
    expect($server())->toMatchArray(['month' => '2027-01', 'cost_usd' => 0.32, 'limit_reached' => true]);
});

it('expects January\'s price of a run that is about to start, its answer included', function () {
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['final_provider' => 'gemini', 'duration_ms' => 3_600_000], ['channels' => 1, 'duration_ms' => 3_600_000]);
    $expected = fn (): float => app(PlanLimits::class)->estimatedCost($session, SttProviderKey::Gemini, 60);

    // An hour: 115,200 tokens of audio and about 20,000 of the answer.
    expect($expected())->toEqualWithDelta(0.1614, 0.00001);
    $this->travelTo(Carbon::parse(FIRST_MINUTE, 'UTC'));
    expect($expected())->toEqualWithDelta(0.3228, 0.00001);
});

it('adds both sides of midnight up in the spend alert\'s last 24 hours', function () {
    Mail::fake();
    Fx::superAdmin(['email' => 'boss@example.test']);
    config(['usage_alerts.daily_usd' => 0.48]);
    geminiHour($this);
    $this->artisan('usage:spend-alerts')->assertSuccessful();
    Mail::assertNothingQueued();

    $this->travelTo(Carbon::parse(FIRST_MINUTE, 'UTC'));
    geminiHour($this);
    $this->artisan('usage:spend-alerts')->assertSuccessful();

    // 0.162 and 0.324: neither passes the day's 0.48 alone.
    Mail::assertQueued(SpendAlertMail::class, 1);
});

it('counts Carbon at its own price, not at half of it', function () {
    app(SettingsRepository::class)->set('gemini.model', 'gemini-4-carbon');

    // 116,000 x 4.00 + 20,000 x 20.00 per million.
    expect((float) geminiHour($this, model: 'gemini-4-carbon')->cost_usd)->toBe(0.864)
        ->and(app(SettingsRepository::class)->priceFor(SttProviderKey::Gemini, SttUseCase::FinalTranscript))->toBe(0.8608);
});

it('counts the hour when Google reported no tokens', function (?array $tokens) {
    expect((float) geminiHour($this, $tokens)->cost_usd)->toBe(0.1614);
})->with(['no tokens' => [null], 'tokens of nothing' => [['prompt' => 0, 'output' => 0, 'thoughts' => 0]]]);

it('counts what Google charged also when the device declared no length, or hardly any', function (int $ms) {
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['final_provider' => 'gemini', 'duration_ms' => $ms], ['channels' => 1, 'duration_ms' => $ms]);
    /** @var Transcript $transcript */
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'gemini', 'status' => TranscriptStatus::Pending]);
    $meta = ['model' => 'gemini-3.6-flash', 'billed_audio_ms' => $ms, 'tokens' => ['prompt' => 2_000_000, 'output' => 1_000_000, 'thoughts' => 0]];

    $row = app(UsageLedger::class)->recordFinal($transcript, new NormalizedTranscript('x', [], 'ur', $meta))->refresh();

    expect((float) $row->cost_usd)->toBe(5.25)->and((float) $row->unit_price_usd)->toBeLessThan(1_000_000.0);
})->with([0, 1, 999, 1000]);

it('counts a file that is sent whole as long as its size plays, at least', function () {
    $length = fn (int $declared): int => PlanLimits::fileMs(new Recording(['mime' => 'audio/ogg', 'channels' => 1, 'duration_ms' => $declared, 'declared_size_bytes' => 1_250_000]));

    // 1.25 MB at the highest bitrate of its type is ten seconds.
    expect([$length(0), $length(60_000), $length(PHP_INT_MAX), PlanLimits::fileMs(null)])->toBe([10_000, 60_000, 86_400_000, 0]);
});

it('gives ElevenLabs no clip that Gemini heard before, though Gemini counts dearer now', function () {
    app(SettingsRepository::class)->set('gemini.model', 'gemini-3.1-pro-preview');
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el-test-key-1234567890');
    app(CredentialVault::class)->put('gemini', 'api_key', 'gemini-test-key-1234567890');
    elevenLabsHearsCustomers(lists: false);
    geminiHearsCustomers();
    $settings = app(SettingsRepository::class);

    expect($settings->priceFor(SttProviderKey::Gemini, SttUseCase::VoiceNote))->toBeGreaterThan($settings->priceFor(SttProviderKey::ElevenLabs, SttUseCase::VoiceNote))
        ->and(app(ShortNoteCheck::class)->cheapest('en', []))->toBe([SttProviderKey::Gemini, SttProviderKey::ElevenLabs])
        ->and(app(PrepVoice::class)->engine())->toBe(SttProviderKey::Gemini);
});

it('uses a price the super admin typed, for every model and on both sides of midnight', function () {
    app(SettingsRepository::class)->set('budget.prices', ['gemini' => ['final_transcript' => 0.4, 'voice_note' => 0.23]]);
    $price = fn (SttUseCase $use): float => app(SettingsRepository::class)->priceFor(SttProviderKey::Gemini, $use);

    expect((float) geminiHour($this)->cost_usd)->toBe(0.4)->and($price(SttUseCase::FinalTranscript))->toBe(0.4)
        // The saved page holds the default for the pair nobody changed: Google's price counts there.
        ->and($price(SttUseCase::VoiceNote))->toBe(0.1614);
    $this->travelTo(Carbon::parse(FIRST_MINUTE, 'UTC'));
    expect((float) geminiHour($this)->cost_usd)->toBe(0.4)->and($price(SttUseCase::VoiceNote))->toBe(0.3228);
});

it('shows the admin what each run cost, December\'s at December\'s price, until they type a price of their own', function () {
    geminiHour($this);
    $this->travelTo(Carbon::parse(FIRST_MINUTE, 'UTC'));
    geminiHour($this);
    $total = fn (): float => app()->make(UsageBreakdown::class)
        ->report(Carbon::parse('2026-12-01', 'UTC'), Carbon::parse('2027-02-01', 'UTC'))['totals']['cost_usd'];

    expect($total())->toBe(0.486);
    app(UsageBreakdown::class)->savePrices(['gemini' => ['final_hour' => 1.0]]);
    expect($total())->toBe(2.0);
});
