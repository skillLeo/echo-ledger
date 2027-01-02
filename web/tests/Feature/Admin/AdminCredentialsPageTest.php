<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ApiCredentials;
use App\Models\Credential;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

beforeEach(function () {
    $this->provesOnSignIn = true;
    Filament::setCurrentPanel('app');
});

function adminVault(): CredentialVault
{
    return app(CredentialVault::class);
}

function adminAllCredentialFields(): array
{
    $fields = [];
    foreach (CredentialVault::FIELDS as $provider => $keys) {
        foreach (array_keys($keys) as $key) {
            $fields[] = "{$provider}__{$key}";
        }
    }

    return $fields;
}

it('renders the credentials page with a section per provider', function () {
    $this->signInAsAdmin();

    $this->get('/admin/api-credentials')->assertOk()
        ->assertSee('API Credentials')
        ->assertSee('AssemblyAI (default)')->assertSee('ElevenLabs')->assertSee('Azure Speech')
        ->assertSee('whisper.cpp server')->assertSee('OpenAI (optional)')->assertSee('Groq (Whisper large-v3, for Urdu)')
        ->assertSee('Save credentials');
});

it('lists the webhook URL to configure at the provider', function () {
    $this->signInAsAdmin();

    $this->get('/admin/api-credentials')->assertOk()
        ->assertSee(rtrim((string) config('app.url'), '/').'/api/webhooks/stt/elevenlabs');
});

it('lets the long webhook URL wrap so the page fits a phone screen (A6.W26)', function () {
    $this->signInAsAdmin();

    $html = $this->get('/admin/api-credentials')->assertOk()->getContent();
    $url = rtrim((string) config('app.url'), '/').'/api/webhooks/stt/elevenlabs';

    expect($html)->toMatch('#style="overflow-wrap: anywhere; word-break: break-all;"[^>]*>\s*(<[^>]+>\s*)*'.preg_quote($url, '#').'#');
});

it('uses a masked, revealable input without autofill for every secret', function () {
    $this->signInAsAdmin();

    $html = $this->panelComponent(ApiCredentials::class)->html();

    foreach (adminAllCredentialFields() as $field) {
        expect($html)->toMatch('/<input[^>]*autocomplete="new-password"[^>]*id="form\.'.$field.'"[^>]*type="password"/');
    }
    expect(substr_count($html, 'aria-label="Show password"'))->toBe(count(adminAllCredentialFields()));
});

it('starts with every field empty and reports "Not set"', function () {
    $this->signInAsAdmin();

    $page = $this->panelComponent(ApiCredentials::class);

    foreach (adminAllCredentialFields() as $field) {
        $page->assertSet('data.'.$field, null);
    }
    expect(substr_count($page->html(), 'Not set'))->toBe(count(adminAllCredentialFields()));
});

it('shows only the last four characters of a long stored secret', function () {
    $this->signInAsAdmin();
    adminVault()->put('assemblyai', 'api_key', 'aai-secret-key-1234567890');

    $html = $this->panelComponent(ApiCredentials::class)->html();

    expect($html)->toContain('ends …7890')->not->toContain('aai-secret-key-1234567890')->not->toContain('secret-key');
});

it('shows no part of a short secret', function () {
    $this->signInAsAdmin();
    adminVault()->put('azure', 'api_key', 'abc123xyz');

    $html = $this->panelComponent(ApiCredentials::class)->html();

    expect($html)->toContain('Stored')->not->toContain('abc123xyz')->not->toContain('3xyz');
});

it('never puts a stored secret in the page, the component state or the Livewire snapshot', function () {
    $this->signInAsAdmin();
    adminVault()->put('assemblyai', 'api_key', 'aai-secret-key-1234567890');
    adminVault()->put('elevenlabs', 'webhook_secret', 'el-hmac-secret-abcdefghijkl');

    $page = $this->get('/admin/api-credentials')->assertOk()->getContent();
    $component = $this->panelComponent(ApiCredentials::class);

    foreach ([$page, $component->html(), json_encode($component->snapshot)] as $output) {
        expect($output)->not->toContain('aai-secret-key-1234567890')->not->toContain('el-hmac-secret-abcdefghijkl');
    }
});

it('stores typed secrets encrypted and clears the form afterwards', function () {
    $admin = $this->signInAsAdmin();

    $page = $this->panelComponent(ApiCredentials::class)
        ->fillForm(['assemblyai__api_key' => 'aai-typed-secret-0001', 'elevenlabs__api_key' => 'xi-typed-secret-0002'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Saved 2 credential(s)');

    foreach (adminAllCredentialFields() as $field) {
        $page->assertSet('data.'.$field, null);
    }
    expect($page->html())->not->toContain('aai-typed-secret-0001')->not->toContain('xi-typed-secret-0002');

    $raw = DB::table('credentials')->where(['provider' => 'assemblyai', 'key' => 'api_key'])->first();
    expect($raw->value)->not->toContain('aai-typed-secret-0001')
        ->and(Crypt::decryptString($raw->value))->toBe('aai-typed-secret-0001')
        ->and((int) $raw->updated_by)->toBe($admin->id)
        ->and(adminVault()->get('elevenlabs', 'api_key'))->toBe('xi-typed-secret-0002');
});

it('leaves existing secrets alone when their fields are left blank', function () {
    $this->signInAsAdmin();
    adminVault()->put('assemblyai', 'api_key', 'original-assemblyai-key');
    adminVault()->put('azure', 'api_key', 'original-azure-key-0001');

    $this->panelComponent(ApiCredentials::class)
        ->fillForm(['elevenlabs__api_key' => 'brand-new-elevenlabs-key'])
        ->call('save')
        ->assertNotified('Saved 1 credential(s)');

    expect(adminVault()->get('assemblyai', 'api_key'))->toBe('original-assemblyai-key')
        ->and(adminVault()->get('azure', 'api_key'))->toBe('original-azure-key-0001')
        ->and(adminVault()->get('elevenlabs', 'api_key'))->toBe('brand-new-elevenlabs-key');
});

it('replaces an existing secret when a new value is typed', function () {
    $this->signInAsAdmin();
    adminVault()->put('assemblyai', 'api_key', 'old-assemblyai-key-0001');

    $this->panelComponent(ApiCredentials::class)->fillForm(['assemblyai__api_key' => 'new-assemblyai-key-0002'])->call('save');

    expect(adminVault()->get('assemblyai', 'api_key'))->toBe('new-assemblyai-key-0002')
        ->and(Credential::query()->where(['provider' => 'assemblyai', 'key' => 'api_key'])->count())->toBe(1);
});

it('says there was nothing to save when everything is blank or whitespace', function () {
    $this->signInAsAdmin();

    $this->panelComponent(ApiCredentials::class)
        ->fillForm(['assemblyai__api_key' => '   ', 'elevenlabs__api_key' => ''])
        ->call('save')
        ->assertNotified('Nothing to save');

    expect(Credential::query()->count())->toBe(0);
});

it('trims whitespace around a pasted secret', function () {
    $this->signInAsAdmin();

    $this->panelComponent(ApiCredentials::class)->fillForm(['groq__api_key' => "  gsk-pasted-secret-0003 \n"])->call('save');

    expect(adminVault()->get('groq', 'api_key'))->toBe('gsk-pasted-secret-0003');
});

it('saves a secret for each provider field under the right provider and key', function () {
    $this->signInAsAdmin();
    $input = [];
    foreach (adminAllCredentialFields() as $field) {
        $input[$field] = 'value-for-'.$field.'-xyz';
    }

    $this->panelComponent(ApiCredentials::class)->fillForm($input)->call('save')->assertNotified('Saved '.count($input).' credential(s)');

    foreach (CredentialVault::FIELDS as $provider => $keys) {
        foreach (array_keys($keys) as $key) {
            expect(adminVault()->get($provider, $key))->toBe("value-for-{$provider}__{$key}-xyz");
        }
    }
});

it('limits a secret to 4096 characters', function () {
    $this->signInAsAdmin();

    $this->panelComponent(ApiCredentials::class)
        ->fillForm(['assemblyai__api_key' => str_repeat('k', 4097)])
        ->call('save')
        ->assertHasFormErrors(['assemblyai__api_key' => 'max']);

    expect(Credential::query()->count())->toBe(0);
});

it('ignores unknown form keys instead of storing them', function () {
    $this->signInAsAdmin();

    $this->panelComponent(ApiCredentials::class)
        ->set('data.nonsense__api_key', 'should-not-be-stored')
        ->set('data.assemblyai__nonsense', 'should-not-be-stored')
        ->fillForm(['groq__api_key' => 'gsk-real-secret-0004'])
        ->call('save');

    expect(Credential::query()->count())->toBe(1)
        ->and(Credential::query()->first()->provider)->toBe('groq');
});

it('offers Generate only for secrets the server can create', function () {
    $this->signInAsAdmin();

    $html = $this->panelComponent(ApiCredentials::class)->html();

    expect($html)->toContain('generate_assemblyai_webhook_secret')
        ->not->toContain('generate_assemblyai_api_key')
        ->not->toContain('generate_elevenlabs_webhook_secret');
});

it('generates a fresh webhook secret after confirmation, stores it encrypted and never displays it', function () {
    $admin = $this->signInAsAdmin();
    adminVault()->put('assemblyai', 'webhook_secret', 'previous-webhook-secret-0000');

    $page = $this->panelComponent(ApiCredentials::class)
        ->call('mountAction', 'generate_assemblyai_webhook_secret', [], ['schemaComponent' => 'form.assemblyai__webhook_secret']);

    $modal = strip_tags($this->modalHtml($page));
    expect($modal)->toContain('Creates a new random secret.');

    $page->call('callMountedAction')->assertNotified('New secret generated and stored');

    $generated = adminVault()->get('assemblyai', 'webhook_secret');
    expect($generated)->not->toBe('previous-webhook-secret-0000')
        ->and($generated)->toMatch('/^[A-Za-z0-9_-]{43}$/');
    expect(DB::table('credentials')->where(['provider' => 'assemblyai', 'key' => 'webhook_secret'])->value('value'))->not->toContain($generated);
    expect((int) DB::table('credentials')->where(['provider' => 'assemblyai', 'key' => 'webhook_secret'])->value('updated_by'))->toBe($admin->id);
    expect($page->html())->not->toContain($generated)
        ->and($this->get('/admin/api-credentials')->assertOk()->getContent())->not->toContain($generated);
});

it('generates a different secret each time', function () {
    $this->signInAsAdmin();

    $secrets = [];
    foreach (range(1, 3) as $_) {
        $this->panelComponent(ApiCredentials::class)
            ->call('mountAction', 'generate_assemblyai_webhook_secret', [], ['schemaComponent' => 'form.assemblyai__webhook_secret'])
            ->call('callMountedAction');
        $secrets[] = Credential::query()->where(['provider' => 'assemblyai', 'key' => 'webhook_secret'])->first()->value;
    }

    expect(array_unique($secrets))->toHaveCount(3);
});

it('keeps the secret out of serialized credential models', function () {
    adminVault()->put('assemblyai', 'api_key', 'serialize-me-not-0001');

    $credential = Credential::query()->firstOrFail();

    expect(json_encode($credential))->not->toContain('serialize-me-not-0001')
        ->and($credential->toArray())->not->toHaveKey('value')
        ->and($credential->value)->toBe('serialize-me-not-0001');
});

it('refuses a non-admin account', function () {
    $this->actingAs($this->makeRegularUser());

    $this->get('/admin/api-credentials')->assertForbidden();
    expect(ApiCredentials::canAccess())->toBeFalse();
});

it('refuses the admin\'s own sign-in password filled into a key box by the browser, and saves nothing', function () {
    $admin = $this->signInAsAdmin();
    $admin->forceFill(['password' => Hash::make('Autofill9')])->save();

    $this->panelComponent(ApiCredentials::class)
        ->fillForm(['soniox__api_key' => 'Autofill9', 'gemini__api_key' => 'AIzaSyD-a-real-looking-gemini-key-000'])
        ->call('save')
        ->assertHasErrors(['data.soniox__api_key'])
        ->assertNotified('Nothing saved');

    expect(Credential::query()->count())->toBe(0);
});

it('refuses the same text in two boxes, the way a browser fills one saved password into every box', function () {
    $this->signInAsAdmin();

    $this->panelComponent(ApiCredentials::class)
        ->fillForm(['soniox__api_key' => 'same-text-in-both-boxes-01', 'elevenlabs__api_key' => 'same-text-in-both-boxes-01'])
        ->call('save')
        ->assertHasErrors(['data.soniox__api_key', 'data.elevenlabs__api_key']);

    expect(Credential::query()->count())->toBe(0);
});

it('refuses an API key too short to be one', function () {
    $this->signInAsAdmin();

    $this->panelComponent(ApiCredentials::class)
        ->fillForm(['elevenlabs__api_key' => 'abc123XYZ'])
        ->call('save')
        ->assertHasErrors(['data.elevenlabs__api_key']);

    expect(Credential::query()->count())->toBe(0);
});

it('tells password managers to leave the key boxes alone', function () {
    $this->signInAsAdmin();

    expect($this->panelComponent(ApiCredentials::class)->html())
        ->toContain('data-1p-ignore')->toContain('data-lpignore')->toContain('data-form-type="other"');
});

/** The page's Test button beside the key of [$provider], pressed. */
function pressTest(object $page, string $provider): object
{
    return $page->call('mountAction', "test_{$provider}", [], ['schemaComponent' => "form.{$provider}__api_key"]);
}

it('tests a saved key with one small request to the address the transcripts use, and says what came back', function (string $provider, array $settings, string $url, string $header, string $before) {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([])]);
    $key = "transcript-key-marker-{$provider}-0123456789";
    adminVault()->put($provider, 'api_key', $key);
    array_walk($settings, fn (string $value, string $name) => app(SettingsRepository::class)->set($name, $value));
    $this->signInAsAdmin();

    $page = pressTest($this->panelComponent(ApiCredentials::class), $provider)->assertNotified();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r): bool => $r->url() === $url && $r->header($header) === [$before.$key] && $r->body() === '');
    expect($page->html())->toContain('Works. It answered in ')->not->toContain('marker');
})->with([
    'AssemblyAI' => ['assemblyai', [], 'https://api.eu.assemblyai.com/v2/transcript?limit=1', 'Authorization', ''],
    'AssemblyAI in the United States' => ['assemblyai', ['assemblyai.region' => 'us'], 'https://api.assemblyai.com/v2/transcript?limit=1', 'Authorization', ''],
    'AssemblyAI in Europe' => ['assemblyai', ['assemblyai.region' => 'eu'], 'https://api.eu.assemblyai.com/v2/transcript?limit=1', 'Authorization', ''],
    'ElevenLabs' => ['elevenlabs', [], 'https://api.elevenlabs.io/v1/models', 'xi-api-key', ''],
    'ElevenLabs in Europe' => ['elevenlabs', ['elevenlabs.base_url' => 'https://api.eu.residency.elevenlabs.io/'], 'https://api.eu.residency.elevenlabs.io/v1/models', 'xi-api-key', ''],
    'Azure by its region' => ['azure', ['azure.region' => 'centralindia'], 'https://centralindia.api.cognitive.microsoft.com/sts/v1.0/issueToken', 'Ocp-Apim-Subscription-Key', ''],
    'Azure by its endpoint' => ['azure', ['azure.endpoint' => 'https://westeurope.api.cognitive.microsoft.com'], 'https://westeurope.api.cognitive.microsoft.com/sts/v1.0/issueToken', 'Ocp-Apim-Subscription-Key', ''],
    'Soniox' => ['soniox', [], 'https://api.soniox.com/v1/models', 'Authorization', 'Bearer '],
    'Groq' => ['groq', [], 'https://api.groq.com/openai/v1/models', 'Authorization', 'Bearer '],
    'Gemini' => ['gemini', [], 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1', 'x-goog-api-key', ''],
    'Claude' => ['anthropic', [], 'https://api.anthropic.com/v1/models?limit=1', 'x-api-key', ''],
    'OpenAI' => ['openai', [], 'https://api.openai.com/v1/models', 'Authorization', 'Bearer '],
]);

it('says of a tested key what is wrong with it, and where to look', function (string $provider, array $settings, ?int $status, string $says) {
    Http::preventStrayRequests();
    Http::fake($status === null ? [] : ['*' => Http::response('Incorrect API key provided: a-key-marker-0123456789', $status)]);
    adminVault()->put($provider, 'api_key', 'a-key-marker-0123456789');
    array_walk($settings, fn (string $value, string $name) => app(SettingsRepository::class)->set($name, $value));
    $this->signInAsAdmin();

    $page = pressTest($this->panelComponent(ApiCredentials::class), $provider)->assertNotified();

    Http::assertSentCount($status === null ? 0 : 1);
    expect(html_entity_decode($page->html(), ENT_QUOTES))->toContain($says)->not->toContain('marker');
})->with([
    'a wrong key' => ['groq', [], 401, 'The company does not know this key. Copy it again, the whole key.'],
    'a wrong key, or one of another region' => ['assemblyai', [], 401, 'The company does not know this key. Copy it again, the whole key. If it was made for another region, change that in Settings.'],
    'a key for speech that may not be tested' => ['groq', [], 403, 'The company knows this key but did not allow the test. Check there that the key may turn speech into text.'],
    'a key for texts that may not be tested' => ['anthropic', [], 403, 'The company knows this key but did not allow the test. Check there that the key may be used for this.'],
    'the same at OpenAI' => ['openai', [], 403, 'The company knows this key but did not allow the test. Check there that the key may be used for this.'],
    'no region' => ['azure', ['azure.endpoint' => 'https://our-speech.cognitiveservices.azure.com'], null, 'Set the region for this key in Settings first.'],
    'an address that is not the company\'s own' => ['elevenlabs', ['elevenlabs.base_url' => 'https://elsewhere.example'], null, 'Set the address for this key in Settings first.'],
]);

it('has a Test button for a saved key of a company only, and forgets the answer with the next key', function () {
    Http::fake(['*' => Http::response([])]);
    adminVault()->put('groq', 'api_key', 'gsk-the-first-key-0123456789');
    adminVault()->put('moonshot', 'api_key', 'a-key-nobody-uses-yet-0123');
    $this->signInAsAdmin();

    $page = $this->panelComponent(ApiCredentials::class);
    expect($page->html())->toContain('test_groq')->not->toContain('test_soniox')->not->toContain('test_moonshot')->not->toContain('Works.');

    expect(pressTest($page, 'groq')->html())->toContain('Works.');
    expect($page->fillForm(['groq__api_key' => 'gsk-the-second-key-0123456789'])->call('save')->assertHasNoErrors()->html())->not->toContain('Works.')->toContain('test_groq');
});

it('tests no key more than five times an hour, and none for somebody who lost the right', function () {
    Http::fake(['*' => Http::response([])]);
    adminVault()->put('groq', 'api_key', 'gsk-the-first-key-0123456789');
    $admin = $this->signInAsAdmin();

    $page = $this->panelComponent(ApiCredentials::class);
    foreach (range(1, 6) as $_) {
        pressTest($page, 'groq');
    }
    Http::assertSentCount(5);
    expect($page->html())->toContain('Tested 5 times in this hour');

    $this->travel(61)->minutes();
    $admin->forceFill(['is_super_admin' => false])->save();
    pressTest($page, 'groq')->assertForbidden();
    Http::assertSentCount(5);
});
