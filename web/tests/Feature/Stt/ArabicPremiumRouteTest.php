<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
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
| GT-01: once the console opens Arabic (`routing.open_premium_for`, nothing by default), Arabic on every paid plan and the
| free trial goes after a call to the best Arabic engine (ElevenLabs, first on Arabic's list), not to Whisper, also
| without premium engines. Urdu, English and Free (which has the server's Whisper) route as before. The engine that runs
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
    app(SettingsRepository::class)->set('routing.open_premium_for', ['ar']);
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
    geminiHearsCustomers();
    $session = Fx::session($user, Fx::device($user), ['language' => 'ar']);

    expect(app(LanguageRouter::class)->candidates('ar', $session))->not->toContain(SttProviderKey::Gemini)
        ->and(app(PlanLimits::class)->allowsEngine((int) $user->current_workspace_id, (int) $user->id, SttProviderKey::Gemini, 'ar'))->toBeFalse();
});

it('follows the console: no language opened puts Pro\'s Arabic back on Whisper, Urdu opened makes ElevenLabs a choice for Urdu', function () {
    $user = Fx::user();
    gt01Put($user, 'pro');
    expect(SettingsRepository::DEFAULTS['routing.open_premium_for'])->toBe([]);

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

it('routes every plan as without this switch while nothing is opened', function (string $which, string $arabic) {
    app(SettingsRepository::class)->set('routing.open_premium_for', []);
    geminiHearsCustomers();
    $user = Fx::user();
    gt01Put($user, $which);
    $start = function (?string $language, ?string $stored) use ($user): array {
        $session = Fx::session($user, Fx::device($user), ['language' => $language, 'final_provider' => $stored]);
        $transcript = app(FinalTranscriptCoordinator::class)->start($session, queued: true)->fresh();

        return [$transcript->provider, ...array_values($transcript->meta['route'])];
    };

    // [the engine that runs, meta.route: used, wanted, language, fallback], as v1.1 answers it.
    $premium = $arabic === 'elevenlabs';
    foreach ([null, 'groq', 'elevenlabs', 'gemini', 'assemblyai'] as $stored) {
        // Auto keeps the engine from when the recording was made, but for a premium one the plan does not allow (BW-102).
        $auto = ! $premium && in_array($stored, ['elevenlabs', 'gemini'], true) ? 'groq' : $stored ?? 'assemblyai';
        expect($start('ar', $stored))->toBe([$arabic, $arabic, 'elevenlabs', 'ar', $arabic !== 'elevenlabs'])
            ->and($start('ur', $stored))->toBe(['groq', 'groq', 'groq', 'ur', false])
            ->and($start('en', $stored))->toBe(['groq', 'groq', 'groq', 'en', false])
            ->and($start(null, $stored))->toBe([$auto, $auto, 'groq', null, false]);
    }
})->with([
    'Personal' => ['personal', 'elevenlabs'],
    'Free' => ['free', 'groq'],
    'Pro' => ['pro', 'groq'],
    'Business' => ['business', 'elevenlabs'],
    'Pro trial' => ['trial', 'groq'],
]);

/** What a recording of [$user] on Auto starts on, when it was made with the engine [$stored]: `meta.route`, with the engine. */
function gt01Auto(User $user, string $stored): array
{
    $session = Fx::session($user, Fx::device($user), ['language' => null, 'final_provider' => $stored]);
    $transcript = app(FinalTranscriptCoordinator::class)->start($session, queued: true)->fresh();
    $route = $transcript->meta['route'];
    // The route always names the engine that runs, and the session keeps that engine.
    expect($route['used'])->toBe($transcript->provider)->and($session->fresh()->final_provider)->toBe($transcript->provider);

    return [$transcript->provider, $route['wanted'], $route['fallback']];
}

it('does not keep ElevenLabs for a recording made as Arabic that is on Auto when it is transcribed', function (string $which, string $engine) {
    $user = Fx::user();
    gt01Put($user, $which);
    // Saved as audio in Arabic (its engine is chosen then), switched to Auto before anyone asked for the transcript.
    expect(gt01Auto($user, 'elevenlabs'))->toBe([$engine, 'groq', false]);
})->with([
    'Free' => ['free', 'groq'],
    'Pro' => ['pro', 'groq'],
    'Pro trial' => ['trial', 'groq'],
    // Premium engines: Auto keeps the engine chosen when the recording was made, as before.
    'Personal' => ['personal', 'elevenlabs'],
    'Business' => ['business', 'elevenlabs'],
]);

it('does not keep ElevenLabs for an Auto recording of the trial that is transcribed after it ended', function () {
    $user = Fx::user();
    gt01On($user, gt01Shipped('free'), ['trial_ends_at' => now()->subDay(), 'trial_ended_at' => null]);

    expect(gt01Auto($user, 'elevenlabs'))->toBe(['groq', 'groq', false]);
});

it('keeps an engine every plan has for an Auto recording, also when the list starts with another one now', function (string $which) {
    $user = Fx::user();
    gt01Put($user, $which);

    // Made when Auto's list started with AssemblyAI; it starts with Whisper now.
    expect(gt01Auto($user, 'assemblyai'))->toBe(['assemblyai', 'groq', false]);
})->with(['Free' => ['free'], 'Pro' => ['pro'], 'Business' => ['business']]);

it('takes the next engine the plan allows when the first one has no key', function () {
    $user = Fx::user();
    gt01Put($user, 'pro');
    $vault = app(CredentialVault::class);

    // Auto: ElevenLabs is not kept, Whisper has no key, Soniox is next.
    $vault->forget('groq', 'api_key');
    expect(gt01Auto($user, 'elevenlabs'))->toBe(['soniox', 'groq', true]);

    // Arabic: ElevenLabs has no key, Whisper is next; without both, Soniox.
    $vault->put('groq', 'api_key', 'gsk_test_key_1234567890');
    $vault->forget('elevenlabs', 'api_key');
    $arabic = function () use ($user): array {
        $session = Fx::session($user, Fx::device($user), ['language' => 'ar']);

        return app(FinalTranscriptCoordinator::class)->start($session, queued: true)->fresh()->meta['route'];
    };
    expect($arabic())->toBe(['used' => 'groq', 'wanted' => 'elevenlabs', 'language' => 'ar', 'fallback' => true]);
    $vault->forget('groq', 'api_key');
    expect($arabic())->toBe(['used' => 'soniox', 'wanted' => 'elevenlabs', 'language' => 'ar', 'fallback' => true]);
});

it('gives Pro\'s Arabic recording to Whisper when ElevenLabs fails, so it still gets its transcript', function () {
    $user = Fx::user();
    gt01Put($user, 'pro');
    $session = Fx::session($user, Fx::device($user), ['language' => 'ar']);
    $transcript = app(FinalTranscriptCoordinator::class)->start($session, queued: true);
    expect($transcript->provider)->toBe('elevenlabs');
    $transcript->update(['status' => TranscriptStatus::Failed, 'error_code' => TranscriptErrorCode::ProviderUnreachable->value, 'error' => 'ElevenLabs is down']);

    (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));

    $transcript->refresh();
    expect($transcript->provider)->toBe('groq')
        ->and($transcript->status)->toBe(TranscriptStatus::Pending)
        ->and($transcript->meta['route'])->toMatchArray(['used' => 'groq', 'wanted' => 'elevenlabs', 'fallback' => true])
        ->and($transcript->meta['route']['tried'][0]['engine'])->toBe('elevenlabs');
});
