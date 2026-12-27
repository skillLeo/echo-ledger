<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Support\SitePlans;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * MX-70: a plan sells "premium engines" only while at least one of them works here: ElevenLabs with its key and its switch
 * on, Gemini with its key. While none does, no page and no app names them: not the feature, not its line on a plan's card,
 * not the words in the plan's own sentence (Admin › Plans), in English and in Urdu.
 */

beforeEach(function (): void {
    $this->shipped = 'Everything in Pro, and a team with roles, premium engines, Live Translate and AI notes.';
    Plan::query()->where('key', 'business')->update(['description' => $this->shipped, 'monthly_minutes' => 3000, 'price_pkr' => 12499]);
    $this->business = fn (string $query = ''): string => preg_match('/<section class="pr-card[^"]*" data-plan="business".*?<\/section>/s',
        (string) $this->get('/pricing'.$query)->assertOk()->getContent(), $m) === 1 ? html_entity_decode($m[0]) : '';
    $this->sentence = fn (string $description): ?string => SitePlans::description(Plan::query()->where('key', 'business')->firstOrFail()->forceFill(['description' => $description]));
    $this->gemini = function (): void {
        app(CredentialVault::class)->put('gemini', 'api_key', 'gemini-test-key-1234567890');
        app(Entitlements::class)->forget();
    };
});

it('leaves premium engines out of the pricing page while none is on', function () {
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el-test-key-1234567890'); // its key alone is not "on"
    $page = html_entity_decode((string) $this->get('/pricing')->assertOk()->getContent());
    $urdu = html_entity_decode((string) $this->get('/pricing?lang=ur')->assertOk()->getContent());

    expect($page)->not->toMatch('/premium engines/i')->not->toContain('More accurate transcription for difficult audio')
        ->and($urdu)->not->toContain('پریمیم انجن')->not->toMatch('/premium engines/i')
        // The rest of the sentence stands, in the page's language.
        ->and(($this->business)())->toContain('Everything in Pro, and a team with roles, Live Translate and AI notes.')
        ->and(($this->business)('?lang=ur'))->toContain('رولز کے ساتھ ٹیم، لائیو ترجمہ اور اے آئی نوٹس');
});

it('shows them again once one is on, in both languages', function (string $which) {
    if ($which === 'gemini') {
        ($this->gemini)();
    } else {
        app(CredentialVault::class)->put('elevenlabs', 'api_key', 'el-test-key-1234567890');
        app(SettingsRepository::class)->set('elevenlabs.hears_customers', true);
    }

    expect(($this->business)())->toContain($this->shipped)
        ->and(html_entity_decode((string) $this->get('/pricing')->getContent()))->toContain('Premium engines')
        ->and(($this->business)('?lang=ur'))->toContain('پریمیم انجن');
})->with(['gemini', 'elevenlabs']);

it('keeps the new design\'s pricing page the same', function () {
    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);

    expect(html_entity_decode((string) $this->get('/pricing')->assertOk()->getContent()))->not->toMatch('/premium engines/i');
    ($this->gemini)();
    expect(html_entity_decode((string) $this->get('/pricing')->getContent()))->toMatch('/premium engines/i');
});

it('tells the apps nothing of them while none is on', function () {
    $user = Fx::user();
    $read = function () use ($user): array {
        app(Entitlements::class)->forget();

        return app(Entitlements::class)->payload($user, (int) $user->current_workspace_id);
    };
    $payload = $read();
    $business = collect($payload['plans'])->firstWhere('key', 'business');
    expect($payload['features'])->not->toHaveKey('premium_engines')->toHaveKey('team')
        ->and($business['features'])->not->toContain('premium_engines')->toContain('team')
        ->and($business['description'])->toBe('Everything in Pro, and a team with roles, Live Translate and AI notes.')
        ->and($payload['engines'])->not->toContain('elevenlabs')->not->toContain('gemini');

    ($this->gemini)();
    $payload = $read();
    $business = collect($payload['plans'])->firstWhere('key', 'business');
    expect($payload['features'])->toHaveKey('premium_engines')
        ->and($business['features'])->toContain('premium_engines')
        ->and($business['description'])->toBe($this->shipped)
        ->and($payload['engines'])->toContain('gemini')->not->toContain('elevenlabs');
});

it('takes the words out of a sentence so that what is left can be read', function (string $written, ?string $shown) {
    expect(($this->sentence)($written))->toBe($shown);
})->with([
    'in the middle' => ['A team with roles, premium engines, Live Translate and AI notes.', 'A team with roles, Live Translate and AI notes.'],
    'before the last' => ['A team with roles, premium engines and AI notes.', 'A team with roles and AI notes.'],
    'at the end' => ['A team with roles, AI notes and premium engines.', 'A team with roles, AI notes.'],
    'at the end after a comma' => ['A team with roles, and premium engines', 'A team with roles'],
    'at the start' => ['Premium engines, a team with roles and AI notes.', 'A team with roles and AI notes.'],
    'with their names' => ['A team with roles, premium engines (ElevenLabs, Gemini), Live Translate and AI notes.', 'A team with roles, Live Translate and AI notes.'],
    'something else about them' => ['Our premium engines hear every accent.', null],
    'in Urdu' => ['رولز کے ساتھ ٹیم اور پریمیم انجن۔', null],
    'nothing about them' => ['For a team.', 'For a team.'],
]);

it('keeps in a bracket only the names that are on', function () {
    $words = 'A team, premium engines (ElevenLabs, Gemini) and AI notes.';
    ($this->gemini)();
    expect(Features::sentence($words))->toBe('A team, premium engines (Gemini) and AI notes.')
        // A name of an engine that is off anywhere else: the whole sentence stays away.
        ->and(Features::sentence('ElevenLabs hears your Arabic calls.'))->toBeNull()
        ->and(Features::sentence('Gemini hears your Arabic calls.'))->toBe('Gemini hears your Arabic calls.')
        // The website names no company at all, whichever is on.
        ->and(($this->sentence)('A team, premium engines (Gemini) and AI notes.'))->toBeNull();
});

it('names an engine that is off to no plan holder in the privacy page either', function () {
    $privacy = fn (): string => html_entity_decode(strip_tags((string) $this->get('/privacy')->assertOk()->getContent()));

    // Live sound never went to ElevenLabs since live captions left it: the page does not say it can.
    expect($privacy())->not->toContain('live captions can go to ElevenLabs');
});
