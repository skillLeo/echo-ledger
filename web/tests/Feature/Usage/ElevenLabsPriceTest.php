<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\ShortNoteCheck;
use App\Services\Usage\UsageLedger;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// ElevenLabs is counted at its list price of 25 Dec 2026: US$0.20 an audio hour for a recording, 0.22 live, and 0.05 more
// with word hints, which most recordings have.

it('counts an hour of ElevenLabs at what it costs', function () {
    $settings = app(SettingsRepository::class);
    $user = Fx::user();

    $entry = app(UsageLedger::class)->recordVoiceNote($user->id, (int) $user->current_workspace_id, null, 'elevenlabs-price-1', SttProviderKey::ElevenLabs, 3_600_000, 3_600_000);

    expect($settings->priceFor(SttProviderKey::ElevenLabs, SttUseCase::FinalTranscript))->toBe(0.25)
        ->and($settings->priceFor(SttProviderKey::ElevenLabs, SttUseCase::LiveCaptions))->toBe(0.27)
        ->and((float) $entry?->cost_usd)->toBe(0.25);
});

it('moves the old prices of a saved table and keeps a price somebody typed', function (?array $elevenlabs, ?array $after) {
    $settings = app(SettingsRepository::class);
    DB::table('settings')->where('key', 'budget.prices')->delete();
    // Another engine's 0.27 is not ElevenLabs' to change.
    $others = ['assemblyai' => ['live_captions' => 0.47, 'final_transcript' => 0.27]];
    if ($elevenlabs !== null) {
        $settings->set('budget.prices', [...$others, 'elevenlabs' => $elevenlabs]);
    }

    (require database_path('migrations/2027_02_12_000001_count_elevenlabs_at_its_price.php'))->up();

    $stored = json_decode((string) DB::table('settings')->where('key', 'budget.prices')->value('value'), true);
    expect($stored)->toEqual($elevenlabs === null ? null : [...$others, 'elevenlabs' => $after]);
})->with([
    'the old defaults' => [
        ['live_captions' => 0.47, 'dictation' => 0.47, 'final_transcript' => 0.27, 'voice_note' => 0.27],
        ['live_captions' => 0.27, 'dictation' => 0.27, 'final_transcript' => 0.25, 'voice_note' => 0.25],
    ],
    'a typed price beside an old one' => [['final_transcript' => 0.3, 'voice_note' => 0.27], ['final_transcript' => 0.3, 'voice_note' => 0.25]],
    'a typed 0.27 for live' => [['live_captions' => 0.27, 'final_transcript' => 0.25], ['live_captions' => 0.27, 'final_transcript' => 0.25]],
    'no table saved' => [null, null],
]);

it('hears no clip earlier than before, though it costs less', function () {
    foreach (['elevenlabs', 'gemini', 'groq', 'soniox'] as $engine) {
        app(CredentialVault::class)->put($engine, 'api_key', "{$engine}-test-key-1234567890");
    }
    elevenLabsHearsCustomers(lists: false);
    geminiHearsCustomers();

    $order = app(ShortNoteCheck::class)->cheapest('en', []);

    expect($order)->toHaveCount(4)->and(end($order))->toBe(SttProviderKey::ElevenLabs);
});
