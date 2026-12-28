<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\EngineKeysPage;
use App\Models\AuditEvent;
use App\Services\CredentialVault;
use App\Services\Madad\EngineKeys;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * Admin › Keys for calls: a box for each company, write-only, from a project or account of its own. The key of the
 * transcripts is refused.
 */

beforeEach(function () {
    config(['madad.open' => true, 'madad.MA-04d.engines_not_allowed' => ['munsit']]);
    elevenLabsHearsCustomers(lists: false);
    $this->provesOnSignIn = true;
    geminiHearsCustomers();
    Http::preventStrayRequests();
});

/** The page's button [$name] in [$company]'s box, pressed. */
function pressKeyButton(object $page, string $name, string $company): object
{
    return $page->call('mountAction', "{$name}_{$company}", [], ['schemaComponent' => "form.{$company}__api_key"]);
}

it('opens for super admins only, and only while the door is open', function () {
    $this->actingAs($this->makeRegularUser(), 'web');
    expect(EngineKeysPage::canAccess())->toBeFalse();

    $this->signInAsAdmin();
    expect(EngineKeysPage::canAccess())->toBeTrue();
    config(['madad.open' => false]);
    expect(EngineKeysPage::canAccess())->toBeFalse();
    $this->panelComponent(EngineKeysPage::class)->assertForbidden();
});

it('shows a box for each company, with its place where a key has one', function () {
    $this->signInAsAdmin();
    Filament::setCurrentPanel('admin');

    $html = $this->panelComponent(EngineKeysPage::class)->assertOk()->html();

    foreach (array_keys(EngineKeys::COMPANIES) as $company) {
        expect($html)->toMatch('/<input[^>]*autocomplete="new-password"[^>]*id="form\.'.$company.'__api_key"[^>]*type="password"/')
            ->and(str_contains($html, "form.{$company}__region"))->toBe(EngineKeys::places($company) !== [], $company);
    }
    expect(substr_count($html, 'Each company needs a key of its own for calls, from another project or account than the keys in API Credentials.'))->toBe(1)
        ->and(substr_count($html, 'Not set'))->toBe(10)
        ->and(substr_count($html, 'Not used yet: this company'))->toBe(1);
});

it('saves the typed keys encrypted, empties the boxes and shows the last four letters only', function () {
    $admin = $this->signInAsAdmin();

    $page = $this->panelComponent(EngineKeysPage::class)
        ->fillForm(['groq__api_key' => "  groq-call-marker-0001 \n", 'azure_mai__api_key' => 'azure-call-marker-0002', 'azure_mai__region' => 'southeastasia'])
        ->call('save')->assertHasNoFormErrors()->assertNotified('Saved for 2 companies')
        ->assertSet('data.groq__api_key', null)->assertSet('data.azure_mai__region', 'southeastasia');

    expect(app(CredentialVault::class)->get('madad_groq', 'api_key'))->toBe('groq-call-marker-0001')
        ->and(app(EngineKeys::class)->place('azure_mai'))->toBe('southeastasia')
        ->and(DB::table('credentials')->pluck('value')->implode(' '))->not->toContain('marker')
        ->and((int) DB::table('credentials')->where('provider', 'madad_groq')->value('updated_by'))->toBe($admin->id);
    foreach ([$page->html(), json_encode($page->snapshot), $this->panelComponent(EngineKeysPage::class)->html(), json_encode(AuditEvent::query()->get())] as $shown) {
        expect($shown)->not->toContain('call-marker');
    }
    expect($page->html())->toContain('ends …0001')
        ->and(AuditEvent::query()->where('event', 'settings_changed')->count())->toBe(1);
});

it('refuses the key the server uses for something else and stores nothing', function (string $company, string $theirs, string $whose) {
    $this->signInAsAdmin();
    app(CredentialVault::class)->put($theirs, 'api_key', 'the-key-of-the-transcripts-0001');
    $places = EngineKeys::places($company);

    $this->panelComponent(EngineKeysPage::class)
        ->fillForm(["{$company}__api_key" => ' the-key-of-the-transcripts-0001 ', 'echonova__api_key' => 'echonova-call-marker-0003', ...($places === [] ? [] : ["{$company}__region" => $places[0]])])
        ->call('save')
        ->assertHasErrors(["data.{$company}__api_key" => "This is the key of {$whose}. Use one from a project or account of its own."])
        ->assertNotified('Nothing saved');

    expect(DB::table('credentials')->where('provider', 'like', 'madad_%')->count())->toBe(0);
})->with([
    'Soniox' => ['soniox', 'soniox', 'the transcripts'], 'Groq' => ['groq', 'groq', 'the transcripts'], 'ElevenLabs' => ['elevenlabs', 'elevenlabs', 'the transcripts'],
    'AssemblyAI' => ['assemblyai', 'assemblyai', 'the transcripts'], 'Gemini' => ['gemini', 'gemini', 'the transcripts'], 'Microsoft' => ['azure_mai', 'azure', 'the transcripts'],
    'OpenAI' => ['openai', 'openai', 'the Call Assistant'], 'Anthropic' => ['anthropic', 'anthropic', 'the Call Assistant and AI notes'],
]);

it('sends no typed key back to the browser when it saves nothing', function (bool $proven, array $more) {
    $this->provesOnSignIn = $proven;
    $this->signInAsAdmin();

    $page = $this->panelComponent(EngineKeysPage::class)
        ->fillForm(['groq__api_key' => 'groq-call-marker-0010', 'openai__api_key' => 'openai-call-marker-0011', ...$more])
        ->call('save')->assertHasErrors()->assertNotified('Nothing saved')
        ->assertSet('data.groq__api_key', null)->assertSet('data.openai__api_key', null);

    expect($page->html())->not->toContain('call-marker')->and(json_encode($page->snapshot))->not->toContain('call-marker')
        ->and(DB::table('credentials')->count())->toBe(0);
})->with([
    'a fault in one box' => [true, ['munsit__api_key' => 'short']],
    'a box with too much in it' => [true, ['munsit__api_key' => str_repeat('m', 5000)]],
    'a wrong code' => [false, ['proof' => 'not-a-code']],
]);

it('says once, at the top, that keys wait while every company is closed', function () {
    $this->signInAsAdmin();
    config(['madad.MA-04d.engines_not_allowed' => array_keys(EngineKeys::COMPANIES)]);

    expect($html = $this->panelComponent(EngineKeysPage::class)->html())->toContain('Not used yet: for now no company may check a call.')
        ->and(substr_count($html, 'Not used yet'))->toBe(1);
});

it('says at the top that nobody gets a key while the list of closed companies names one nobody knows', function () {
    $this->signInAsAdmin();
    expect($this->panelComponent(EngineKeysPage::class)->html())->not->toContain('No key is used now');

    config(['madad.MA-04d.engines_not_allowed' => ['munsit', 'elevenlab']]);
    expect(html_entity_decode($this->panelComponent(EngineKeysPage::class)->html()))->toContain('No key is used now: the list of companies that may not be used names "elevenlab"');
});

it('refuses what is no key', function (array $typed, string $field, string $says) {
    $this->signInAsAdmin(['password' => Hash::make('my-own-password-0001')]);

    $page = $this->panelComponent(EngineKeysPage::class)->fillForm($typed)->call('save')->assertHasErrors("data.{$field}");

    expect($page->errors()->first("data.{$field}"))->toContain($says)
        ->and(DB::table('credentials')->count())->toBe(0);
})->with([
    'my password' => [['groq__api_key' => 'my-own-password-0001'], 'groq__api_key', 'your sign-in password'],
    'one text in two boxes' => [['groq__api_key' => 'the-same-text-in-both', 'openai__api_key' => 'the-same-text-in-both'], 'openai__api_key', 'Two boxes got the same text'],
    'too short' => [['groq__api_key' => 'short'], 'groq__api_key', 'Too short'],
    'two lines' => [['groq__api_key' => "one-half-of-a-key\nand-the-other-half"], 'groq__api_key', 'no spaces'],
    'a key without its place' => [['munsit__api_key' => 'munsit-call-marker-0004'], 'munsit__region', 'Choose the region'],
    'a place without a key' => [['munsit__region' => 'ae'], 'munsit__api_key', 'Paste the key too'],
]);

it('changes the place alone, and nothing when nothing was typed', function () {
    $this->signInAsAdmin();
    app(EngineKeys::class)->saveKey('soniox', 'soniox-call-marker-0005', null);
    app(EngineKeys::class)->savePlace('soniox', 'us', null);

    $this->panelComponent(EngineKeysPage::class)->assertSet('data.soniox__region', 'us')->call('save')->assertNotified('Nothing to save')
        ->fillForm(['soniox__region' => 'eu'])->call('save')->assertHasNoFormErrors()->assertNotified('Saved for Soniox');

    expect(app()->make(EngineKeys::class)->place('soniox'))->toBe('eu')->and(app(EngineKeys::class)->key('soniox'))->toBe('soniox-call-marker-0005');
});

it('tests a saved key and says what came of it', function () {
    $this->signInAsAdmin();
    Http::fake(['api.groq.com/*' => Http::sequence()->push(['data' => []])->push('Invalid API Key: groq-call-marker-0006', 401)]);
    app(EngineKeys::class)->saveKey('groq', 'groq-call-marker-0006', null);
    $page = $this->panelComponent(EngineKeysPage::class);

    pressKeyButton($page, 'test', 'groq')->assertNotified('Groq');
    expect($page->html())->toContain('Works. It answered in');

    pressKeyButton($page, 'test', 'groq');
    expect($page->html())->toContain('does not know this key')->not->toContain('call-marker')
        ->and(json_encode($page->snapshot))->not->toContain('call-marker');
});

it('takes a key away', function () {
    $this->signInAsAdmin();
    app(EngineKeys::class)->saveKey('groq', 'groq-call-marker-0007', null);
    $page = $this->panelComponent(EngineKeysPage::class);

    pressKeyButton($page, 'take_away', 'groq')->call('callMountedAction')->assertNotified('The key of Groq is gone');

    expect(DB::table('credentials')->where('provider', 'madad_groq')->count())->toBe(0)
        ->and($page->html())->not->toContain('take_away_groq');
});

it('asks for the proof again before a key changes', function () {
    $this->provesOnSignIn = false;
    $this->signInAsAdmin();

    $this->panelComponent(EngineKeysPage::class)->fillForm(['groq__api_key' => 'groq-call-marker-0008'])->call('save')->assertHasErrors();

    expect(DB::table('credentials')->count())->toBe(0);
});

it('says when the transcripts have the same key now', function () {
    $this->signInAsAdmin();
    app(EngineKeys::class)->saveKey('groq', 'groq-call-marker-0009', null);
    app(CredentialVault::class)->put('groq', 'api_key', 'groq-call-marker-0009');

    expect($this->panelComponent(EngineKeysPage::class)->html())->toContain('Not used: the transcripts got this same key later.');
});
