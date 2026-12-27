<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\Entitlements\PlanChange;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\PlanLimits;
use App\Support\SitePricing;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Madad GT-16: the paid feature `call_translate`, "Translated captions". On for Pro, Business and the trial, off for Free
| and locked there with the usual feature_not_in_plan. People see it nowhere while the flag gt_captions is off: not in
| the apps' entitlements, the plan cards, the console or the website. The registry shows it to the people it is on for
| (Features::keys($person)); the website and the plan cards show it once it is on for everyone. Every test says itself
| whether the flag is on, so the file reads the same in a flags-on run. What the plans hold: Database/TranslatedCaptions-
| MigrationTest.
*/

uses(ApiClient::class);

beforeEach(function () {
    Mail::fake();
    Fx::fakeRecordingsDisk();
    // Each test starts with the flag off, whichever flags the run itself turned on (TEST_FLAGS_ON).
    translatedCaptionsFlag(false);
    // Nothing else is hidden here: a premium engine is on.
    premiumEngineOn();
});

afterEach(fn () => Fx::cleanupDisks());

/** The feature's flag (gt_captions) on for everyone, for [$userIds] only, or off. */
function translatedCaptionsFlag(bool $everyone, array $userIds = []): void
{
    app(InterfaceFlags::class)->set(Features::FLAGGED['call_translate'], $everyone, 0, [], $userIds);
    app(InterfaceFlags::class)->forget();
}

function translatedCaptionsPlan(string $key): Plan
{
    return Plan::query()->where('key', $key)->firstOrFail();
}

function translatedCaptionsOn(Plan $plan): void
{
    $person = Fx::user();
    Workspace::query()->whereKey($person->current_workspace_id)->update(['plan_id' => $plan->id]);
    app(Entitlements::class)->forget();
    test()->person = $person;
}

describe('which plans have it', function () {
    it('is on for Pro, Business and the trial plan, and off for Free and the default plan', function () {
        $trial = (string) config('echoledger.site.trial.plan', 'pro');

        expect(translatedCaptionsPlan('pro')->allows('call_translate'))->toBeTrue()
            ->and(translatedCaptionsPlan('business')->allows('call_translate'))->toBeTrue()
            ->and(translatedCaptionsPlan($trial)->allows('call_translate'))->toBeTrue()
            ->and(translatedCaptionsPlan('free')->allows('call_translate'))->toBeFalse()
            ->and(Plan::defaultPlan()->allows('call_translate'))->toBeFalse()
            // Every plan above names it outright: no plan has it only because it never named it.
            ->and(translatedCaptionsPlan('free')->features)->toHaveKey('call_translate', false)
            ->and(translatedCaptionsPlan('pro')->features)->toHaveKey('call_translate', true)
            ->and(translatedCaptionsPlan('business')->features)->toHaveKey('call_translate', true);
    });

    it('is in the plan a person gets when the trial runs', function () {
        $person = Fx::user();
        $workspace = Workspace::query()->findOrFail($person->current_workspace_id);
        $workspace->forceFill(['plan_id' => translatedCaptionsPlan('free')->id])->save();
        expect(app(Entitlements::class)->allows($workspace->id, $person->id, 'call_translate'))->toBeFalse();

        $workspace->forceFill(['plan_id' => translatedCaptionsPlan((string) config('echoledger.site.trial.plan', 'pro'))->id])->save();
        app(Entitlements::class)->forget();

        expect(app(Entitlements::class)->allows($workspace->id, $person->id, 'call_translate'))->toBeTrue();
    });

    it('is a new plan feature the admin can switch, and Free\'s defaults leave it out', function () {
        expect(Plan::FEATURES)->toContain('call_translate')
            ->and(Plan::FREE_DEFAULTS['features'])->toHaveKey('call_translate', false)
            ->and(Plan::featureLabel('call_translate'))->toBe('Translated captions')
            ->and(Features::ALL['call_translate'])->toBe(['name' => 'Translated captions',
                'description' => 'Read the other person in your language while they speak.', 'cost' => Features::PAID]);
    });

    it('names no engine, model or vendor where people read it', function () {
        $words = strtolower(Features::ALL['call_translate']['name'].' '.Features::ALL['call_translate']['description'].' '.Entitlements::lockedMessage('call_translate'));

        foreach (['soniox', 'assemblyai', 'elevenlabs', 'groq', 'whisper', 'gemini', 'openai', 'azure', 'microsoft', 'google'] as $vendor) {
            expect($words)->not->toContain($vendor);
        }
    });
});

describe('locked where the plan leaves it out', function () {
    it('answers feature_not_in_plan with the lowest plan that has it, as any paid feature', function () {
        translatedCaptionsOn(translatedCaptionsPlan('free'));
        $person = test()->person;

        try {
            app(PlanLimits::class)->assertFeature((int) $person->current_workspace_id, 'call_translate', $person->id);
            $this->fail('Free has no translated captions');
        } catch (ApiError $error) {
            expect($error->getStatusCode())->toBe(403)
                ->and($error->apiCode())->toBe('feature_not_in_plan')
                ->and($error->extra()['feature'])->toBe('call_translate')
                ->and($error->extra()['lowest_plan'])->not->toBeNull()
                ->and(translatedCaptionsPlan($error->extra()['lowest_plan'])->allows('call_translate'))->toBeTrue();
        }
    });

    it('lets a person\'s own override switch it, as any paid feature', function () {
        translatedCaptionsOn(translatedCaptionsPlan('free'));
        $person = test()->person;
        $person->forceFill(['entitlement_overrides' => ['features' => ['call_translate' => true]]])->save();
        app(Entitlements::class)->forget();

        expect(app(Entitlements::class)->allows((int) $person->current_workspace_id, $person->id, 'call_translate'))->toBeTrue();
    });
});

describe('shown only while gt_captions is on', function () {
    it('is nowhere people see it while the flag is off: entitlements, plan cards, plan changes', function () {
        translatedCaptionsOn(translatedCaptionsPlan('pro'));
        $person = test()->person;
        $device = Fx::device($person);

        $answer = $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk();

        expect($answer->json('features'))->not->toHaveKey('call_translate')
            ->and(collect($answer->json('plans'))->pluck('features')->flatten()->all())->not->toContain('call_translate')
            ->and(Features::keys())->not->toContain('call_translate')
            ->and(Features::paid())->not->toContain('call_translate')
            ->and(Features::all())->not->toHaveKey('call_translate')
            ->and(Entitlements::planCard(translatedCaptionsPlan('pro'))['features'])->not->toContain('call_translate');
        // A move from Pro to Free does not tell the person they lose a feature they never saw.
        expect(app(PlanChange::class)->preview($person, (int) $person->current_workspace_id, translatedCaptionsPlan('free'))['features_lost'] ?? [])
            ->not->toContain('call_translate');
        // The server still gates it as the plan says.
        expect(app(Entitlements::class)->allows((int) $person->current_workspace_id, $person->id, 'call_translate'))->toBeTrue();
    });

    it('is in the registry for the people it is on for, and still hidden from everyone else and the website', function () {
        translatedCaptionsOn(translatedCaptionsPlan('free'));
        $chosen = test()->person;
        $other = Fx::user();
        translatedCaptionsFlag(false, [$chosen->id]);

        expect(Features::keys($chosen))->toContain('call_translate')
            ->and(Features::paid($chosen))->toContain('call_translate')
            ->and(Features::all($chosen)['call_translate']['name'])->toBe('Translated captions')
            ->and(Features::keys($other))->not->toContain('call_translate')
            ->and(Features::keys())->not->toContain('call_translate')
            ->and(Features::hidden())->toBe(['call_translate'])
            ->and(Features::hidden($chosen))->toBe([]);
        $this->get('/pricing')->assertOk()->assertDontSee('Translated captions');
    });

    it('shows on the website and the plan cards once it is on for everyone, for the plans that have it', function () {
        translatedCaptionsFlag(true);

        expect(Features::keys())->toContain('call_translate')
            ->and(Entitlements::planCard(translatedCaptionsPlan('pro'))['features'])->toContain('call_translate')
            ->and(Entitlements::planCard(translatedCaptionsPlan('business'))['features'])->toContain('call_translate')
            ->and(Entitlements::planCard(translatedCaptionsPlan('free'))['features'])->not->toContain('call_translate');
        $this->get('/pricing')->assertOk()->assertSee('Translated captions');
    });

    it('is in the apps\' entitlements once it is on for everyone, on or off as the plan says', function (string $key, bool $enabled) {
        translatedCaptionsOn(translatedCaptionsPlan($key));
        translatedCaptionsFlag(true);

        $answer = $this->api(Fx::token(Fx::device(test()->person)))->getJson('/api/me/entitlements')->assertOk();

        expect($answer->json('features.call_translate.name'))->toBe('Translated captions')
            ->and($answer->json('features.call_translate.description'))->toBe('Read the other person in your language while they speak.')
            ->and($answer->json('features.call_translate.enabled'))->toBe($enabled)
            ->and($answer->json('features.call_translate.cost'))->toBe('paid');
    })->with(['Pro' => ['pro', true], 'Free' => ['free', false]]);
});

describe('the public website while gt_captions is off', function () {
    it('compares the plans by the same features as before, in the same order', function () {
        $plans = app(Entitlements::class)->offered();
        $before = array_values(array_diff(array_keys(Features::ALL), ['call_translate']));
        $names = array_map(fn (string $f): string => Features::name($f), $before);

        $labels = array_column(SitePricing::comparison($plans), 'label');

        expect($plans)->not->toBeEmpty()
            ->and(array_slice($labels, -count($names)))->toBe($names)
            ->and($labels)->not->toContain('Translated captions')
            ->and(json_encode(SitePricing::cards($plans)))->not->toContain('Translated captions')
            ->and(json_encode(SitePricing::cards($plans)))->not->toContain('Read the other person in your language');
    });

    it('is the same page whether or not a plan names the feature', function (string $page) {
        $html = function () use ($page): string {
            app(Entitlements::class)->forget();
            $this->flushSession();

            // Less what every answer makes anew: the form token and the nonces.
            return (string) preg_replace(['/(name="_token" value|name="csrf-token" content|nonce)="[^"]*"/'], '$1=""', (string) $this->get($page)->assertOk()->getContent());
        };
        $migration = require database_path('migrations/2027_02_11_000001_plans_name_translated_captions.php');

        // Livewire adds its own styles to one page after a component was drawn, also one an earlier test drew: not to these.
        $html();
        $with = $html();
        $migration->down();
        $without = $html();

        expect($with)->toBe($without)->not->toContain('Translated captions')->not->toContain('call_translate');
    })->with(['/', '/pricing', '/pricing?currency=pkr&period=year', '/pricing?lang=ur', '/interview-coach', '/downloads', '/security', '/terms', '/sitemap.xml']);
});
