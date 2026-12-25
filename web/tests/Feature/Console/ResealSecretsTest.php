<?php

declare(strict_types=1);

use App\Console\Commands\ResealSecrets;
use App\Models\AssistTurn;
use App\Models\AuditEvent;
use App\Models\Credential;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/*
 * echoledger:reseal-secrets: after an APP_KEY change, seals stored secrets again with the new key, opening them with
 * the old one from APP_PREVIOUS_KEYS. A dry run without --apply; counts only, never a value.
 */

/** Makes [$key] the app key and [$previous] the older ones, as APP_KEY and APP_PREVIOUS_KEYS would. */
function resealUseKeys(string $key, array $previous = []): void
{
    config(['app.key' => $key, 'app.previous_keys' => $previous]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

function resealNewKey(): string
{
    return 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
}

it('finds every encrypted column from the models\' casts, the two-step secret included', function () {
    $found = ResealSecrets::encryptedColumns();

    expect($found[Credential::class])->toBe(['value'])
        ->and($found[User::class])->toContain('transcription_key', 'email_restore', 'app_authentication_secret', 'app_authentication_recovery_codes')
        ->and($found[AssistTurn::class])->toBe(['text']);
});

it('counts without changing anything, then seals the old key\'s values with the new one, printing no value', function () {
    $old = resealNewKey();
    $new = resealNewKey();
    resealUseKeys($old);
    $user = User::factory()->create(['transcription_key' => 'gsk_reseal_test_user_key']);
    $credential = Credential::query()->create(['provider' => 'groq', 'key' => 'api_key', 'value' => 'sk-reseal-test-old']);
    $sealedBefore = DB::table('credentials')->where('id', $credential->id)->value('value');

    resealUseKeys($new, [$old]);
    Credential::query()->create(['provider' => 'anthropic', 'key' => 'api_key', 'value' => 'sk-reseal-test-new']);

    $this->artisan('echoledger:reseal-secrets')
        ->expectsOutputToContain('credentials.value: 1 current key, 1 old key, 0 unreadable')
        ->expectsOutputToContain('users.transcription_key: 0 current key, 1 old key, 0 unreadable')
        ->expectsOutputToContain('Run again with --apply')
        ->doesntExpectOutputToContain('sk-reseal-test')
        ->doesntExpectOutputToContain('gsk_reseal')
        ->assertExitCode(0);
    expect(DB::table('credentials')->where('id', $credential->id)->value('value'))->toBe($sealedBefore)
        ->and(AuditEvent::query()->where('event', 'secrets_resealed')->exists())->toBeFalse();

    $this->artisan('echoledger:reseal-secrets', ['--apply' => true])
        ->expectsOutputToContain('credentials.value: 1 current key, 1 old key (1 sealed again), 0 unreadable')
        ->expectsOutputToContain('Keep APP_PREVIOUS_KEYS until 3 hours after the last run that sealed something again')
        ->doesntExpectOutputToContain('sk-reseal-test')
        ->assertExitCode(0);
    expect(AuditEvent::query()->where('event', 'secrets_resealed')->count())->toBe(1);

    // The check before the old key goes says the same: wait first, then remove it.
    $this->artisan('echoledger:reseal-secrets')
        ->expectsOutputToContain(' current key, 0 old key, 0 unreadable.')
        ->expectsOutputToContain('Then run this once more. If it still counts 0 for the old key, remove APP_PREVIOUS_KEYS')
        ->assertExitCode(0);

    // Without the old key everything opens with the new one alone, and there is nothing left to keep.
    resealUseKeys($new);
    expect(Credential::query()->find($credential->id)->value)->toBe('sk-reseal-test-old')
        ->and($user->fresh()->transcription_key)->toBe('gsk_reseal_test_user_key');
    $this->artisan('echoledger:reseal-secrets')
        ->expectsOutputToContain('0 old key')
        ->expectsOutputToContain('Nothing stored needs an old key now.')
        ->doesntExpectOutputToContain('Keep APP_PREVIOUS_KEYS')
        ->assertExitCode(0);
});

it('fails and says so when a value opens with no key it was given', function () {
    $lost = resealNewKey();
    resealUseKeys($lost);
    Credential::query()->create(['provider' => 'groq', 'key' => 'api_key', 'value' => 'sk-reseal-test-lost']);
    resealUseKeys(resealNewKey());

    $this->artisan('echoledger:reseal-secrets', ['--apply' => true])
        ->expectsOutputToContain('credentials.value: 0 current key, 0 old key (0 sealed again), 1 unreadable')
        ->expectsOutputToContain('APP_PREVIOUS_KEYS is empty')
        ->expectsOutputToContain('Keep every old key')
        ->assertExitCode(1);
});
