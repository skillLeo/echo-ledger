<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\CredentialVault;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;

/** Gives the user an authenticator secret and recovery codes; returns the secret and the codes in plain text. */
function accountsEnrolTotp(User $user): array
{
    $provider = AppAuthentication::make();
    $secret = $provider->generateSecret();
    $codes = ['alpha-recovery-0001', 'bravo-recovery-0002'];
    $provider->saveSecret($user, $secret);
    $provider->saveRecoveryCodes($user, $codes);

    return [$secret, $codes];
}

function accountsTotp(User $user, string $secret): string
{
    return AppAuthentication::make()->getCurrentCode($user, $secret);
}

/** API Credentials → Google sign-in filled in, and Google answering as the given person (no request leaves the test). */
function fakeGoogle(string $id = 'google-sub-1', string $email = 'person@example.test', string $name = 'Person Example', bool $verified = true): void
{
    app(CredentialVault::class)->put('google', 'client_id', '1234-test.apps.googleusercontent.com');
    app(CredentialVault::class)->put('google', 'client_secret', 'GOCSPX-test-secret-value');
    $user = (new GoogleUser)->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified])->map(['id' => $id, 'email' => $email, 'name' => $name]);
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('redirectUrl')->andReturnSelf();
    $provider->shouldReceive('scopes')->andReturnSelf();
    $provider->shouldReceive('with')->andReturnSelf();
    $provider->shouldReceive('redirect')->andReturn(new RedirectResponse('https://accounts.google.com/o/oauth2/auth?client_id=1234-test'));
    $provider->shouldReceive('user')->andReturn($user);
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('driver')->with('google')->andReturn($provider);
    Socialite::swap($factory);
}

/**
 * Comes back from Google as a new person and ticks "I am 18 or older" (GoogleController::adult). Where Google's answer made
 * no new account to ask for, the tick has nothing to do and the answer to Google is given back.
 */
function googleSignUp(object $test): TestResponse
{
    $answer = $test->get('/auth/google/callback');

    return $answer->headers->get('Location') === route('auth.google.adult') ? $test->post(route('auth.google.adult.store'), ['adult' => '1']) : $answer;
}

/** On SQLite, the database's comparison as production's: case and accents ignored, ß as ss. */
function foldingComparison(bool $on): void
{
    if (DB::connection()->getDriverName() !== 'sqlite') {
        return; // MariaDB and MySQL compare this way already.
    }
    $fold = static fn (string $s): string => mb_strtolower((string) preg_replace('/\p{Mn}/u', '', (string) Normalizer::normalize(str_replace('ß', 'ss', $s), Normalizer::FORM_D)));
    DB::connection()->getPdo()->sqliteCreateCollation('BINARY', $on ? static fn (string $a, string $b): int => strcmp($fold($a), $fold($b)) : static fn (string $a, string $b): int => strcmp($a, $b));
    // LOWER() too, for a query that compares LOWER(email): SQLite's own folds A to Z only, as the one put back does.
    DB::connection()->getPdo()->sqliteCreateFunction('LOWER', $on ? static fn (?string $s): ?string => $s === null ? null : $fold($s) : static fn (?string $s): ?string => $s === null ? null : strtolower($s), 1);
}
