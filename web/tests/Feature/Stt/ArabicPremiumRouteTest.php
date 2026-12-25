<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\FinalTranscriptCoordinator;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use App\Stt\LanguageRouter;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| GT-01: after a call, Arabic on every paid plan and the free trial goes to the best Arabic engine (ElevenLabs, first
| on Arabic's list), not to Whisper, also without premium engines. Only Arabic (`routing.open_premium_for`, Arabic when
| the console sets none); Urdu, English and Free (which has the server's Whisper) route as before. The engine that runs
| (LanguageRouter) and what the plan allows (Entitlements::allowsEngine) read the same rule. The plans are the ones the
| migrations ship, as a new install has them.
*/

beforeEach(function () {
    Queue::fake();
    Fx::fakeRecordingsDisk();
    $vault = app(CredentialVault::class);
    $vault->put('elevenlabs', 'api_key', 'el-test-key');
    $vault->put('groq', 'api_key', 'gsk_test_key_1234567890');
    $vault->put('assemblyai', 'api_key', 'aai_test_key_1234567890');
    $vault->put('soniox', 'api_key', 'soniox-test-key');
    // The shipped lists: Arabic starts with ElevenLabs, Urdu and English with Whisper on Groq.
    app(SettingsRepository::class)->set('routing.final', LanguageRouter::DEFAULT_FINAL_ROUTES);
});

afterEach(fn () => Fx::cleanupDisks());

function gt01Shipped(string $key): Plan
{
    return Plan::query()->where('key', $key)->firstOrFail();
}

function gt01On(User $user, Plan $plan, array $workspace = []): Workspace
{
    $space = Workspace::query()->findOrFail($user->current_workspace_id);
    $space->forceFill(['plan_id' => $plan->id, 'plan_expires_at' => null, ...$workspace])->save();
    app(Entitlements::class)->forget();

    return $space;
}

/** Puts [$user] on the shipped plan [$which], or on Free during its free trial of Pro (config site.trial.plan). */
function gt01Put(User $user, string $which): void
{
    $which === 'trial'
        ? gt01On($user, gt01Shipped('free'), ['trial_ends_at' => now()->addDays(5), 'trial_ended_at' => null])
        : gt01On($user, gt01Shipped($which));
}

/** The engine an after-call transcript of a [$language] recording by [$user] runs on, as stored in its `meta.route`. */
function gt01Route(User $user, string $language): string
{
    $session = Fx::session($user, Fx::device($user), ['language' => $language]);

    return app(FinalTranscriptCoordinator::class)->start($session, queued: true)->fresh()->meta['route']['used'];
}

/** Each plan the server ships, and the trial: what its people's Arabic, Urdu and English recordings run on after the call. */
dataset('plans', [
    // Personal (workspaces made before v1.5, not on offer): every feature, premium engines too, as before.
    'Personal' => ['personal', ['ar' => 'elevenlabs', 'ur' => 'groq', 'en' => 'groq']],
    // Free: the server's Whisper (120 minutes), costs nothing: as before, no premium engine for any language.
    'Free' => ['free', ['ar' => 'groq', 'ur' => 'groq', 'en' => 'groq']],
    // Pro: paid, transcription, no premium engines. Arabic now gets ElevenLabs; Urdu and English stay on Whisper.
    'Pro' => ['pro', ['ar' => 'elevenlabs', 'ur' => 'groq', 'en' => 'groq']],
    // Business: premium engines, ElevenLabs for Arabic as before; Urdu and English as their lists say.
    'Business' => ['business', ['ar' => 'elevenlabs', 'ur' => 'groq', 'en' => 'groq']],
    // The free trial: Pro's plan while it runs, so Pro's Arabic.
    'Pro trial' => ['trial', ['ar' => 'elevenlabs', 'ur' => 'groq', 'en' => 'groq']],
]);

it('covers every plan the server ships (a new plan needs its row above)', function () {
    expect(Plan::query()->orderBy('key')->pluck('key')->all())->toBe(['business', 'free', 'personal', 'pro'])
        // What makes Free free and Pro paid here (Plan::costsNothing): Free's label, Pro's "Ask for the price".
        ->and(gt01Shipped('free')->costsNothing())->toBeTrue()
        ->and(gt01Shipped('free')->allows('platform_transcription'))->toBeTrue()
        ->and(gt01Shipped('pro')->costsNothing())->toBeFalse()
        ->and(gt01Shipped('pro')->allows('premium_engines'))->toBeFalse()
        ->and(gt01Shipped('pro')->engineList())->not->toContain('elevenlabs');
});

it('runs each language of each plan on its engine after the call', function (string $which, array $expected) {
    $user = Fx::user();
    gt01Put($user, $which);
    expect(app(Entitlements::class)->plan((int) $user->current_workspace_id)->key)->toBe($which === 'trial' ? 'pro' : $which);

    foreach ($expected as $language => $engine) {
        expect(gt01Route($user, $language))->toBe($engine, "{$which}: a {$language} recording");
    }
})->with('plans');

it('lets the plan allow ElevenLabs exactly where the router may send a recording to it', function (string $which, array $expected) {
    $user = Fx::user();
    gt01Put($user, $which);
    $space = (int) $user->current_workspace_id;

    foreach (['ar', 'ur', 'en'] as $language) {
        $session = Fx::session($user, Fx::device($user), ['language' => $language]);
        $routed = in_array(SttProviderKey::ElevenLabs, app(LanguageRouter::class)->candidates($language, $session), true);
        $allowed = app(PlanLimits::class)->allowsEngine($space, (int) $user->id, SttProviderKey::ElevenLabs, $language);
        // Re-transcribe's choices (candidates) and what the plan allows never disagree.
        expect($routed)->toBe($allowed, "{$which}: {$language}")
            // Plans with premium engines allow ElevenLabs for every language; the others for Arabic only.
            ->and($allowed)->toBe($expected[$language] === 'elevenlabs' || in_array($which, ['personal', 'business'], true), "{$which}: {$language} allowed");
    }
})->with('plans');

it('opens nothing on the free trial once it has ended', function () {
    $user = Fx::user();
    gt01On($user, gt01Shipped('free'), ['trial_ends_at' => now()->subDay(), 'trial_ended_at' => null]);

    expect(gt01Route($user, 'ar'))->toBe('groq')
        ->and(app(PlanLimits::class)->allowsEngine((int) $user->current_workspace_id, (int) $user->id, SttProviderKey::ElevenLabs, 'ar'))->toBeFalse();
});

it('opens nothing on a paid plan without transcription on the server', function () {
    $user = Fx::user();
    $plan = gt01Shipped('pro');
    $plan->forceFill(['features' => [...(array) $plan->features, 'platform_transcription' => false]])->save();
    gt01On($user, $plan);

    expect(gt01Route($user, 'ar'))->toBe('groq')
        ->and(app(PlanLimits::class)->allowsEngine((int) $user->current_workspace_id, (int) $user->id, SttProviderKey::ElevenLabs, 'ar'))->toBeFalse();
});

it('never opens Gemini, the other premium engine, for Arabic', function () {
    $user = Fx::user();
    gt01Put($user, 'pro');
    app(CredentialVault::class)->put('gemini', 'api_key', 'gemini-test-key');
    $session = Fx::session($user, Fx::device($user), ['language' => 'ar']);

    expect(app(LanguageRouter::class)->candidates('ar', $session))->not->toContain(SttProviderKey::Gemini)
        ->and(app(PlanLimits::class)->allowsEngine((int) $user->current_workspace_id, (int) $user->id, SttProviderKey::Gemini, 'ar'))->toBeFalse();
});

it('follows the console: no language opened puts Pro\'s Arabic back on Whisper, Urdu opened makes ElevenLabs a choice for Urdu', function () {
    $user = Fx::user();
    gt01Put($user, 'pro');
    expect(app(SettingsRepository::class)->get('routing.open_premium_for'))->toBe(['ar']);

    app(SettingsRepository::class)->set('routing.open_premium_for', []);
    expect(gt01Route($user, 'ar'))->toBe('groq');

    app(SettingsRepository::class)->set('routing.open_premium_for', ['ar', 'ur']);
    // Urdu's own list starts with Whisper on Groq, so opening ElevenLabs only makes it a choice there (Re-transcribe).
    $urdu = Fx::session($user, Fx::device($user), ['language' => 'ur']);
    expect(gt01Route($user, 'ar'))->toBe('elevenlabs')
        ->and(gt01Route($user, 'ur'))->toBe('groq')
        ->and(app(LanguageRouter::class)->candidates('ur', $urdu))->toContain(SttProviderKey::ElevenLabs);
});

it('routes an Arabic recording on Auto to ElevenLabs once its language is heard as Arabic', function () {
    $user = Fx::user();
    gt01Put($user, 'pro');
    $session = Fx::session($user, Fx::device($user), ['language' => null]);

    // Auto starts on Auto's list (Whisper hears the language); TranscriptStore then routes the heard language again.
    expect(app(LanguageRouter::class)->final(null, SttUseCase::FinalTranscript, $session)->provider)->toBe(SttProviderKey::Groq)
        ->and(app(LanguageRouter::class)->final('ar', SttUseCase::FinalTranscript, $session)->provider)->toBe(SttProviderKey::ElevenLabs);
});
