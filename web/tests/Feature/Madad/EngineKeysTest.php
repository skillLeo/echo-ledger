<?php

declare(strict_types=1);

use App\Providers\MadadServiceProvider;
use App\Services\CredentialVault;
use App\Services\Madad\EngineKeyCheck;
use App\Services\Madad\EngineKeys;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

require_once __DIR__.'/../Assist/Support/assist_helpers.php';

/*
 * The keys calls are heard with (App\Services\Madad\EngineKeys) and the small request that tests one (EngineKeyCheck).
 * Every company here is a pretend one: no request leaves the test and no key is real.
 */

const CALL_COMPANIES = ['soniox', 'groq', 'elevenlabs', 'assemblyai', 'gemini', 'azure_mai', 'openai', 'echonova', 'munsit', 'anthropic'];

beforeEach(function () {
    config(['madad.MA-04d.engines_not_allowed' => []]);
    elevenLabsHearsCustomers(lists: false);
    geminiHearsCustomers();
    Http::preventStrayRequests();
});

/** A key that shows where it went. */
function callKey(string $company): string
{
    return "call-key-marker-{$company}-0123456789";
}

function saveCallKey(string $company, ?string $key = null): void
{
    app(EngineKeys::class)->saveKey($company, $key ?? callKey($company), null);
    if (EngineKeys::places($company) !== []) {
        app(EngineKeys::class)->savePlace($company, EngineKeys::places($company)[0], null);
    }
}

it('gives the relay no key, one, or all of them, each with its place', function () {
    $give = fn (): array => app(EngineKeys::class)->give();
    expect($give())->toBe([]);

    saveCallKey('groq');
    expect($give())->toBe(['groq' => ['key' => callKey('groq')]]);

    array_map(saveCallKey(...), CALL_COMPANIES);
    expect(array_keys($give()))->toBe(CALL_COMPANIES)
        ->and($give()['soniox'])->toBe(['key' => callKey('soniox'), 'region' => 'us'])
        ->and($give()['azure_mai'])->toBe(['key' => callKey('azure_mai'), 'region' => 'southeastasia'])
        ->and($give()['openai'])->toBe(['key' => callKey('openai')]);
});

it('keeps the key of a company that may not be used', function (string $company) {
    array_map(saveCallKey(...), CALL_COMPANIES);
    config(['madad.MA-04d.engines_not_allowed' => [$company]]);

    $given = app(EngineKeys::class)->give();

    expect($given)->not->toHaveKey($company)->toHaveCount(count(CALL_COMPANIES) - 1)
        ->and(json_encode($given))->not->toContain(callKey($company));
})->with(CALL_COMPANIES);

it('gives nothing while nobody has said which companies may be used', function (mixed $list) {
    array_map(saveCallKey(...), CALL_COMPANIES);
    config(['madad.MA-04d.engines_not_allowed' => $list]);

    expect(app(EngineKeys::class)->give())->toBe([]);
})->with(['no list' => [null], 'a list that is none' => ['soniox'], 'a name nobody has' => [['munsit', 'elevenlab']], 'no name at all' => [['munsit', null]]]);

it('knows every company that the settings name', function () {
    $shipped = (require config_path('madad.php'))['MA-04d'] ?? [];
    $named = [...$shipped['engines_not_allowed'] ?? [], ...collect($shipped['rights'] ?? [])->pluck('engines')->flatten()];

    // A slip such as `azure` for `azure_mai` in the closed list would open that company.
    expect(array_values(array_diff($named, array_keys(EngineKeys::COMPANIES))))->toBe([]);
});

it('leaves a key out once the transcripts have the same one, and one whose place is not known', function () {
    array_map(saveCallKey(...), CALL_COMPANIES);
    app(CredentialVault::class)->put('groq', 'api_key', callKey('groq'));
    app(CredentialVault::class)->put('azure', 'api_key', callKey('azure_mai'));
    app(EngineKeys::class)->savePlace('munsit', 'the-moon', null);

    expect(array_keys(app(EngineKeys::class)->give()))->toBe(array_values(array_diff(CALL_COMPANIES, ['groq', 'azure_mai', 'munsit'])));
});

it('answers the relay, keeps no copy on the way, and gives an empty object while there is no key', function () {
    assistRelaySetUp();
    config(['madad.open' => true]);
    MadadServiceProvider::load(base_path('routes/madad'));
    app('router')->getRoutes()->refreshNameLookups();
    $ask = fn () => $this->call('GET', '/api/internal/madad/engine-keys', [], [], [], $this->transformHeadersToServerVars(relayHeaders('GET', '/api/internal/madad/engine-keys')));

    expect($ask()->assertOk()->getContent())->toBe('{"keys":{}}');
    saveCallKey('soniox');
    $ask()->assertOk()->assertExactJson(['keys' => ['soniox' => ['key' => callKey('soniox'), 'region' => 'us']]])->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson('/api/internal/madad/engine-keys')->assertUnauthorized();
});

it('stores a key encrypted and takes it away with its place', function () {
    saveCallKey('munsit');
    $stored = DB::table('credentials')->where('provider', 'madad_munsit')->pluck('value');
    // Each is a sealed text of its own (a plain one cannot be opened), and what it holds is the key and its place.
    expect($stored->implode(' '))->not->toContain('marker')
        ->and($stored->map(fn (string $value): string => Crypt::decryptString($value))->all())->toEqualCanonicalizing([callKey('munsit'), 'ae']);

    app(EngineKeys::class)->takeAway('munsit');
    expect(DB::table('credentials')->where('provider', 'madad_munsit')->count())->toBe(0)->and(app(EngineKeys::class)->key('munsit'))->toBeNull();
});

describe('the test of a key', function () {
    it('asks each company at its own address, with the key in its header and nothing of anybody', function (string $company, string $method, string $url, string $header, string $before) {
        Http::fake(['*' => Http::response(['models' => []])]);
        saveCallKey($company);

        expect(app(EngineKeyCheck::class)->check($company))->toMatchArray(['state' => 'works']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r): bool => $r->method() === $method && $r->url() === $url && $r->header($header) === [$before.callKey($company)]
            && $r->body() === '' && ! str_contains($r->url(), 'marker'));
    })->with([
        ['soniox', 'GET', 'https://api.soniox.com/v1/models', 'Authorization', 'Bearer '],
        ['groq', 'GET', 'https://api.groq.com/openai/v1/models', 'Authorization', 'Bearer '],
        ['elevenlabs', 'GET', 'https://api.elevenlabs.io/v1/models', 'xi-api-key', ''],
        ['assemblyai', 'GET', 'https://api.eu.assemblyai.com/v2/transcript?limit=1', 'Authorization', ''],
        ['gemini', 'GET', 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1', 'x-goog-api-key', ''],
        ['azure_mai', 'POST', 'https://southeastasia.api.cognitive.microsoft.com/sts/v1.0/issueToken', 'Ocp-Apim-Subscription-Key', ''],
        ['openai', 'GET', 'https://api.openai.com/v1/models', 'Authorization', 'Bearer '],
        ['echonova', 'GET', 'https://api.echonova.ai/v1/text-to-speech/voices', 'Authorization', 'Bearer '],
        ['munsit', 'GET', 'https://ae.api.munsit.com/api/v1/models', 'x-api-key', ''],
        ['anthropic', 'GET', 'https://api.anthropic.com/v1/models?limit=1', 'x-api-key', ''],
    ]);

    it('asks at the place the key was made for', function (string $company) {
        $hosts = [];
        Http::fake(function (Request $r) use (&$hosts) {
            $hosts[] = parse_url($r->url(), PHP_URL_HOST);

            return Http::response([]);
        });
        saveCallKey($company);
        foreach (EngineKeys::places($company) as $place) {
            RateLimiter::clear('madad-key-check:'.$company);
            app(EngineKeys::class)->savePlace($company, $place, null);
            expect(app(EngineKeyCheck::class)->check($company)['state'])->toBe('works');
        }

        expect(array_unique($hosts))->toHaveCount(count(EngineKeys::places($company)))->each->toMatch('/\.(soniox\.com|elevenlabs\.io|microsoft\.com|munsit\.com)$/');
    })->with(['soniox', 'elevenlabs', 'azure_mai', 'munsit']);

    it('says in plain words what is wrong', function (string $company, int $status, array $body, string $state, string $says) {
        Http::fake(['*' => Http::response($body, $status)]);
        saveCallKey($company);

        expect(app(EngineKeyCheck::class)->check($company))->toMatchArray(['state' => $state])->text->toContain($says);
    })->with([
        'a wrong key' => ['groq', 401, ['error' => ['message' => 'Invalid API Key']], 'no', 'does not know this key. Copy it again'],
        'a wrong key or place' => ['soniox', 401, [], 'no', 'does not know this key at this place'],
        'Google\'s own number for a wrong key' => ['gemini', 400, ['error' => ['status' => 'INVALID_ARGUMENT']], 'no', 'does not know this key'],
        'a bad request elsewhere' => ['groq', 400, [], 'no', 'could not answer (400)'],
        'a key that may only hear' => ['echonova', 403, ['errorMessage' => 'This API key does not have access to Text-to-Speech services'], 'limited', 'knows this key but did not allow the test'],
        'a key that may only hear, as 401' => ['elevenlabs', 401, ['detail' => ['status' => 'missing_permissions']], 'limited', 'knows this key'],
        'the same in words' => ['openai', 401, ['error' => ['message' => 'You have insufficient permissions for this operation.']], 'limited', 'knows this key'],
        'a key for texts' => ['anthropic', 403, ['error' => ['type' => 'permission_error']], 'limited', 'Check there that the key may be used for this.'],
        'a key of OpenAI hears in a call' => ['openai', 403, [], 'limited', 'Check there that the key may turn speech into text.'],
        'no money' => ['munsit', 402, [], 'no', 'no money left'],
        'its spend limit' => ['anthropic', 400, ['error' => ['type' => 'invalid_request_error']], 'no', 'Look at its spend limit'],
        'at its limit' => ['assemblyai', 429, [], 'no', 'at its limit'],
        'broken' => ['openai', 503, [], 'no', 'could not answer (503)'],
        'sent elsewhere' => ['openai', 302, [], 'no', 'could not answer (302)'],
    ]);

    it('says so when no answer comes', function () {
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for '.callKey('groq')));
        saveCallKey('groq');

        expect(app(EngineKeyCheck::class)->check('groq'))->toBe(['state' => 'no', 'text' => 'No answer within 10 seconds. Try again later.']);
    });

    it('sends the key to nobody the company points at', function (string $company) {
        saveCallKey($company);
        $hosts = [];
        Http::fake(function (Request $r) use (&$hosts) {
            $hosts[] = parse_url($r->url(), PHP_URL_HOST);

            return Http::response('', 302, ['Location' => 'https://elsewhere.example/keys']);
        });

        expect(app(EngineKeyCheck::class)->check($company)['state'])->toBe('no')
            ->and($hosts)->toHaveCount(1)->not->toContain('elsewhere.example');
    })->with(CALL_COMPANIES);

    it('keeps an error of its own request to itself', function () {
        Exceptions::fake();
        Http::fake(fn () => throw new RuntimeException('"'.callKey('groq').'" is not valid header value.'));
        saveCallKey('groq');

        expect(app(EngineKeyCheck::class)->check('groq'))->toBe(['state' => 'no', 'text' => 'The test could not be sent. Save the key again, then test it once more.']);
        Exceptions::assertNothingReported();
    });

    it('asks nobody without a key or a place, nor more than five times an hour for each company', function () {
        Http::fake(['*' => Http::response([])]);
        $check = fn (string $company): string => app(EngineKeyCheck::class)->check($company)['text'];

        expect($check('groq'))->toBe('Save a key first.');
        app(EngineKeys::class)->saveKey('soniox', callKey('soniox'), null);
        expect($check('soniox'))->toContain('Choose the place');
        Http::assertNothingSent();

        saveCallKey('groq');
        saveCallKey('openai');
        foreach (range(1, 5) as $_) {
            expect($check('groq'))->toContain('Works.');
        }
        expect($check('groq'))->toContain('Tested 5 times in this hour')->and($check('openai'))->toContain('Works.');
        Http::assertSentCount(6);
        $this->travel(61)->minutes();
        expect($check('groq'))->toContain('Works.');
    });

    it('lets the key into no answer and no log, also when the company repeats it', function (string $company, int $status) {
        $written = [];
        Log::listen(function ($line) use (&$written): void {
            $written[] = $line->message.json_encode($line->context);
        });
        Http::fake(['*' => Http::response('Incorrect API key provided: '.callKey($company), $status)]);
        saveCallKey($company);

        $answer = app(EngineKeyCheck::class)->check($company);

        expect(implode(' ', $answer))->not->toContain('marker')->and(implode(' ', $written))->not->toContain('marker');
    })->with(CALL_COMPANIES)->with([200, 400, 401, 403, 500]);
});
