<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Services\SettingsRepository;
use App\Services\Usage\UsageLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// Azure MAI-Transcribe-2 is counted at its retail price (US$0.54 an audio hour), so the monthly limit, AI stops at and
// the plans' minutes never count it at a fifth of what it costs.

it('counts an hour of Azure MAI at US$0.54 in the usage ledger', function () {
    $settings = app(SettingsRepository::class);
    $user = Fx::user();

    $entry = app(UsageLedger::class)->recordVoiceNote($user->id, (int) $user->current_workspace_id, null, 'azure-price-1', SttProviderKey::AzureMai, 3_600_000, 3_600_000);

    expect($settings->priceFor(SttProviderKey::AzureMai, SttUseCase::FinalTranscript))->toBe(0.54)
        ->and($settings->priceFor(SttProviderKey::AzureMai, SttUseCase::VoiceNote))->toBe(0.54)
        ->and($entry)->not->toBeNull()
        ->and((float) $entry?->cost_usd)->toBe(0.54);
});

it('moves a saved price table\'s Azure 0.10 to 0.54, keeps a price an admin chose, and puts 0.10 back on rollback', function (?array $azure, ?array $after) {
    $migration = require database_path('migrations/2027_02_06_000001_count_azure_mai_at_its_price.php');
    $migration->down();
    $settings = app(SettingsRepository::class);
    DB::table('settings')->where('key', 'budget.prices')->delete();
    $others = ['assemblyai' => ['live_captions' => 0.45, 'final_transcript' => 0.26], 'groq' => ['voice_note' => 0.1]];
    if ($azure !== null) {
        $settings->set('budget.prices', [...$others, 'azure_mai' => $azure]);
    }
    $storedNow = fn (): mixed => json_decode((string) DB::table('settings')->where('key', 'budget.prices')->value('value'), true);

    $migration->up();
    $settings->flush();
    $raised = $storedNow();

    $migration->down();
    $settings->flush();

    if ($azure === null) {
        expect($raised)->toBeNull()->and($storedNow())->toBeNull();

        return;
    }
    expect($raised['azure_mai'])->toEqual($after)
        // Only Azure's pairs move: another provider's 0.1 (Groq's voice notes here) is not Azure's to change.
        ->and(array_diff_key($raised, ['azure_mai' => true]))->toEqual($others)
        ->and($storedNow()['azure_mai'])->toEqual($azure)
        ->and(Schema::hasTable('azure_mai_price_raised'))->toBeFalse();
})->with([
    'the old default on both' => [['final_transcript' => 0.1, 'voice_note' => 0.1], ['final_transcript' => 0.54, 'voice_note' => 0.54]],
    'a chosen price kept beside the old one' => [['final_transcript' => 0.3, 'voice_note' => 0.1], ['final_transcript' => 0.3, 'voice_note' => 0.54]],
    'already 0.54' => [['final_transcript' => 0.54, 'voice_note' => 0.54], ['final_transcript' => 0.54, 'voice_note' => 0.54]],
    'no table saved' => [null, null],
]);

it('keeps an admin\'s 0.54 on rollback when this step did not write it', function () {
    $migration = require database_path('migrations/2027_02_06_000001_count_azure_mai_at_its_price.php');
    $migration->down();
    $settings = app(SettingsRepository::class);
    $settings->set('budget.prices', ['azure_mai' => ['final_transcript' => 0.54, 'voice_note' => 0.1]]);

    $migration->up();
    $migration->down();
    $settings->flush();

    expect($settings->get('budget.prices'))->toEqual(['azure_mai' => ['final_transcript' => 0.54, 'voice_note' => 0.1]]);
});
