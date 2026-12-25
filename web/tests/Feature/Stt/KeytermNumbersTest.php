<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientContact;
use App\Services\SettingsRepository;
use App\Stt\SttManager;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The words an engine is given for a call never carry a number; the vocabulary people saved keeps every word. All numbers
 * are invented.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id]);
});

it('gives an engine the project and shared words without those that carry a number', function () {
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['10Pearls', '۱۵٪', 'Zong 4G']);
    foreach (['Farah Khan', 'SAR 4,000', 'Tower 12'] as $term) {
        $this->client->keyterms()->create(['term' => $term]);
    }
    ClientContact::query()->create(['client_id' => $this->client->id, 'name' => 'Omar 0500000000']);

    expect(app(SttManager::class)->keytermsFor($this->client))->toBe(['Farah Khan', '10Pearls', 'Zong 4G'])
        ->and(app(SttManager::class)->keytermsFor(null))->toBe(['10Pearls', 'Zong 4G']);
});

it('logs how many words were left out and never which', function () {
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['Farah Khan', 'SAR 4,000', 'Tower 12']);
    Log::spy();

    app(SttManager::class)->keytermsFor(null);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Word hints with a number left out' && $context === ['count' => 2])->once();
});

it('logs nothing when no word was left out', function () {
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['Farah Khan', '10Pearls']);
    Log::spy();

    app(SttManager::class)->keytermsFor(null);

    Log::shouldNotHaveReceived('info');
});

it('keeps a saved word that carries a number when another word is added', function () {
    // The shared (no client) vocabulary is server-wide: its writer is the super admin.
    $this->device->user->forceFill(['is_super_admin' => true])->save();
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['10Pearls', 'Tower 12', 'SAR 4,000']);

    $this->asToken($this->token)->postJson('/api/vocabulary/keyterms', ['term' => 'Acme'])->assertCreated()
        ->assertJsonPath('keyterms', ['10Pearls', 'Tower 12', 'SAR 4,000', 'Acme']);
    expect(app(SettingsRepository::class)->globalKeyterms())->toBe(['10Pearls', 'Tower 12', 'SAR 4,000', 'Acme']);
});
