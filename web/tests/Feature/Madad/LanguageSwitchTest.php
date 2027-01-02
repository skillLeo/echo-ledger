<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\CallTicket;
use App\Services\Madad\LanguageSwitch;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The switch for one language (docs/MADAD_API.md, MX-42): five kinds of talk, each opened for customers alone. Closed, a call in it
| gets no ticket and no translated streams, a running one is named to the relay, and the recording and today's captions go on. The
| owner and our test accounts keep every language. All people and calls are invented.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(ApiClient::class, InteractsWithDeviceApi::class);

/** Each kind of talk, and the language of a call that needs it. */
const KINDS_OF_TALK = ['English' => ['en', 'en'], 'Arabic' => ['ar', 'ar'], 'Urdu' => ['ur', 'ur'], 'Arabic with English' => ['ar-en', 'ar'], 'Urdu with English' => ['ur-en', 'ur']];

/** Who calls, and whether the switch counts for them. */
const WHO_CALLS = ['a customer' => ['customer', true], 'a tester' => ['tester', false], 'the owner' => ['owner', false]];

const LANGUAGE_REFUSAL = ['message' => 'The translation and the checks aren’t ready for the language of this call yet, but everything else in your call goes on.', 'code' => 'turned_off', 'feature' => 'madad', 'reason' => 'language'];

/** The same while nobody knows the language, and it can still turn out to be an open one. */
const UNKNOWN_REFUSAL = ['message' => 'There is no translation and there are no checks in this call yet, but everything else in your call goes on.', 'code' => 'turned_off', 'feature' => 'madad', 'reason' => 'language_unknown'];

beforeEach(function (): void {
    $this->freezeSecond();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    madadFlag(['gt_captions', 'md_window'], true);
    app(CredentialVault::class)->put('soniox', 'api_key', 'ACCOUNT-KEY');
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_secret');
    Http::fake([
        'api.soniox.com/v1/auth/temporary-api-key' => Http::response(['api_key' => 'STREAM-KEY'], 201),
        'streaming.eu.assemblyai.com/v3/token*' => Http::response(['token' => 'aai_tmp'], 200),
    ]);
    callTicketsSetUp();
    openForCustomers('en', 'ar', 'ur', 'ar-en', 'ur-en');
});

/** Somebody with every flag on and the Pro plan, who is signed in. */
function talkPerson(string $who, string $plan = 'pro'): Device
{
    $device = Fx::device();
    $device->forceFill(['app_version' => '2.3.0'])->save();
    callChecksFor($device, CALL_FLAGS, $plan);
    match ($who) {
        'tester' => Workspace::query()->whereKey($device->workspace_id)->update(['is_test' => true]),
        'owner' => $device->user->forceFill(['is_super_admin' => true])->save(),
        default => null,
    };
    Fx::token($device);

    return $device->refresh();
}

function talkCall(Device $device): CaptureSession
{
    return Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $device->workspace_id, 'title' => 'SECRET-TITLE']);
}

/** The app asks for the relay's ticket, for a call in which our user speaks [$me] and the other side [$them]. */
function talkTicket(Device $device, CaptureSession $call, ?string $me, ?string $them): TestResponse
{
    return test()->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ticket", ['langs' => ['me' => $me, 'them' => $them]]);
}

/** The same for the translated streams. */
function talkStreams(Device $device, CaptureSession $call, ?string $me, ?string $them): TestResponse
{
    return test()->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ear1", [
        'sides' => ['me' => ['language' => $me, 'into' => 'en'], 'client' => ['language' => $them, 'into' => 'ur']], 'reports_all' => true,
    ]);
}

/** @return list<string> the calls the relay must stop, of those it names */
function talkStops(CaptureSession ...$calls): array
{
    return callQuestion('POST', '/api/internal/madad/calls/must-stop', (string) json_encode(['calls' => array_column($calls, 'id')]))->assertOk()->json('stop');
}

it('gives a call in an open language its ticket and its streams', function (string $kind, string $language, string $who): void {
    [$device, $needed] = [talkPerson($who), ['en' => ['en'], 'ar' => ['ar', 'ar-en'], 'ur' => ['ur', 'ur-en']][$language]];
    $call = talkCall($device);
    openForCustomers(...$needed); // and nothing else

    talkTicket($device, $call, $language, $language)->assertOk()->assertJsonStructure(['token', 'rights']);
    talkStreams($device, $call, $language, $language)->assertOk()->assertJsonPath('translate', 'on');
    expect(talkStops($call))->toBe([])->and($needed)->toContain($kind);
})->with(KINDS_OF_TALK)->with(WHO_CALLS);

it('gives a customer\'s call nothing of Madad while its kind of talk is closed, and everybody else what they had', function (string $kind, string $language, string $who, bool $counts): void {
    $device = talkPerson($who);
    $call = talkCall($device);
    openForCustomers(...array_diff(['en', 'ar', 'ur', 'ar-en', 'ur-en'], [$kind]));

    foreach ([talkTicket(...), talkStreams(...)] as $ask) {
        // Whichever of the two sides speaks it.
        foreach ([[$language, $language], [$language, $language === 'en' ? 'ur' : 'en'], [$language === 'en' ? 'ur' : 'en', $language]] as [$me, $them]) {
            $answer = $ask($device, $call, $me, $them);
            $counts ? $answer->assertForbidden()->assertExactJson(LANGUAGE_REFUSAL) : $answer->assertOk();
            if (! $counts && $ask == talkStreams(...)) {
                break; // a second pair of streams for one side is refused for want of room
            }
        }
    }
    expect(MadadCall::query()->whereKey($call->id)->exists())->toBe(! $counts);
    if ($counts) {
        Http::assertNothingSent();
    }
})->with(KINDS_OF_TALK)->with(WHO_CALLS);

it('ends Madad in a customer\'s running call when its kind of talk is closed, and lets it in again when it is open', function (string $kind, string $language, string $who, bool $counts): void {
    $device = talkPerson($who);
    $call = talkCall($device);
    talkTicket($device, $call, $language, $language)->assertOk();
    talkStreams($device, $call, $language, $language)->assertOk();
    expect(talkStops($call))->toBe([]);

    openForCustomers(...array_diff(['en', 'ar', 'ur', 'ar-en', 'ur-en'], [$kind]));
    expect(talkStops($call))->toBe($counts ? [$call->id] : []);
    $next = talkTicket($device, $call, $language, $language);
    $counts ? $next->assertForbidden()->assertExactJson(LANGUAGE_REFUSAL) : $next->assertOk();
    // Nothing of the recording changed, and today's captions are there.
    expect($call->refresh()->status)->toBe(SessionStatus::Recording);
    if ($counts) {
        talkStreams($device, $call, $language, $language)->assertForbidden()->assertExactJson(LANGUAGE_REFUSAL);
        test()->api(Fx::token($device))->postJson('/api/stt/token', ['use_case' => 'live_captions', 'channels' => ['me', 'client'], 'session_id' => $call->id, 'reports_all' => true])->assertOk();
    }

    openForCustomers('en', 'ar', 'ur', 'ar-en', 'ur-en');
    expect(talkStops($call))->toBe([]);
    talkTicket($device, $call, $language, $language)->assertOk();
})->with(KINDS_OF_TALK)->with(WHO_CALLS);

it('is closed for customers at the start, and with anything else than the clear word for everyone', function (mixed $saved): void {
    $people = array_map(static fn (array $one): array => [talkPerson($one[0]), $one[1]], WHO_CALLS); // first: this opens every language
    $names = array_map(static fn (string $kind): string => "madad.open.{$kind}", ['en', 'ar', 'ur', 'ar-en', 'ur-en']);
    DB::table('settings')->whereIn('key', $names)->delete();
    app(SettingsRepository::class)->flush();
    foreach ($saved === 'never saved' ? [] : $names as $name) {
        app(SettingsRepository::class)->set($name, $saved);
    }

    foreach ($people as [$device, $counts]) {
        $call = talkCall($device);
        foreach (['en', 'ar', 'ur'] as $language) {
            $answer = talkTicket($device, $call, $language, $language);
            $counts ? $answer->assertForbidden()->assertExactJson(LANGUAGE_REFUSAL) : $answer->assertOk();
        }
        $streams = talkStreams($device, $call, 'en', 'en');
        $counts ? $streams->assertForbidden()->assertExactJson(LANGUAGE_REFUSAL) : $streams->assertOk();
    }
})->with(['never saved' => ['never saved'], 'null' => [null], 'off' => ['off'], 'the test account only' => ['test'], 'true' => [true], 'a list' => [['everyone']], 'another case' => ['Everyone'], 'a word nobody knows' => ['yes']]);

it('opens a call only when every language that can be in it is open', function (array $open, ?string $me, ?string $them, bool $isOpen, array $no = LANGUAGE_REFUSAL): void {
    openForCustomers(...$open);
    $device = talkPerson('customer');
    $call = talkCall($device);

    foreach ([talkTicket(...), talkStreams(...)] as $ask) {
        $answer = $ask($device, $call, $me, $them);
        $isOpen ? $answer->assertOk() : $answer->assertForbidden()->assertExactJson($no);
    }
})->with([
    'English alone' => [['en'], 'en', 'en', true],
    'the other side speaks a closed one' => [['en'], 'en', 'ur', false],
    'our user speaks a closed one' => [['en'], 'ar', 'en', false],
    // English words come into Arabic and Urdu at any time, and nobody knows it before.
    'Urdu without its English words' => [['en', 'ur'], 'ur', 'ur', false],
    'Urdu\'s English words without Urdu' => [['en', 'ur-en'], 'ur', 'ur', false],
    'Arabic without its English words' => [['en', 'ar'], 'ar', 'ar', false],
    'Urdu and Arabic, English closed' => [['ur', 'ur-en', 'ar', 'ar-en'], 'ur', 'ar', true],
    // Nobody has said it yet: it can be any of them.
    'one side is not known' => [['en', 'ar', 'ar-en', 'ur'], 'en', null, false, UNKNOWN_REFUSAL],
    'our user is not known' => [['en'], null, 'en', false, UNKNOWN_REFUSAL],
    'no side is known, and one language is open' => [['ur', 'ur-en'], null, null, false, UNKNOWN_REFUSAL],
    // What is known is closed already, or nothing is open that it could turn out to be: nobody waits for anything.
    'one side is not known, and the other one speaks a closed one' => [['en'], 'ur', null, false],
    'no side is known, and no language is open as a whole' => [['ur', 'ar-en'], null, null, false],
    'no side is known, and nothing is open' => [[], null, null, false],
    'no side is known' => [['en', 'ar', 'ar-en', 'ur', 'ur-en'], null, null, true],
    'with its country' => [['ar', 'ar-en'], 'ar-AE', 'ar-SA', true],
    'with its country, closed' => [['ur', 'ur-en'], 'ur', 'ar-AE', false],
    'in Latin letters' => [['ur', 'ur-en'], 'ur-Latn', 'ur', true],
    // Never: nobody counted how well Madad hears it, also with all five open.
    'French' => [['en', 'ar', 'ur', 'ar-en', 'ur-en'], 'en', 'fr', false],
    'a language the app does not offer' => [['en', 'ar', 'ur', 'ar-en', 'ur-en'], 'sw', 'en', false],
]);

it('counts what our user was heard to speak, and asks the engine as before', function (array $open, ?string $language, ?string $speaks, bool $isOpen, array $no = LANGUAGE_REFUSAL): void {
    openForCustomers(...$open);
    $device = talkPerson('customer');
    $call = talkCall($device);
    $answer = $this->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ear1", [
        'sides' => ['me' => ['language' => $language, 'into' => 'en', 'speaks' => $speaks], 'client' => ['language' => 'en', 'into' => 'ur']], 'reports_all' => true,
    ]);

    if (! $isOpen) {
        $answer->assertForbidden()->assertExactJson($no);
        Http::assertNothingSent();

        return;
    }
    expect($answer->assertOk()->json('grants.0.init_messages.0.language_hints'))->toBe(in_array($language, [null, 'auto'], true) ? ['ar', 'ur', 'en'] : ['en'])->and(json_encode($answer->json()))->not->toContain('"speaks"');
})->with([
    'nobody knows it' => [['en'], null, null, false, UNKNOWN_REFUSAL],
    'heard in an open one' => [['en'], null, 'en', true],
    'on Auto, and heard in an open one' => [['en'], 'auto', 'en', true],
    'heard in a closed one' => [['en', 'ur'], null, 'ur', false],
    'thought to speak an open one, and heard in a closed one' => [['en'], 'en', 'ur', false],
    'heard in one that nobody measured' => [['en', 'ar', 'ur', 'ar-en', 'ur-en'], null, 'fr', false],
    // What is heard opens nothing that is closed for what the call is set to.
    'thought to speak a closed one, and heard in an open one' => [['en'], 'ur', 'en', false],
    'an app that says nothing of it' => [['en'], 'en', null, true],
    // The phone: nobody listens for the language there, so what the call is set to proves nothing.
    'an app that says that nobody listens for it' => [['en'], 'en', 'auto', false, UNKNOWN_REFUSAL],
    'the same, with four of the five open' => [['en', 'ar', 'ar-en', 'ur'], 'en', 'auto', false, UNKNOWN_REFUSAL],
    'the same, with every kind open' => [['en', 'ar', 'ur', 'ar-en', 'ur-en'], 'en', 'auto', true],
]);

it('counts both sides for the streams, also the one that gets none', function (): void {
    openForCustomers('en');
    $device = talkPerson('customer');
    $call = talkCall($device);
    $english = ['language' => 'en', 'into' => 'en'];
    $ask = fn (array $sides): TestResponse => $this->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ear1", ['sides' => $sides, 'reports_all' => true]);
    app(SettingsRepository::class)->set('captions.channels', 'client_only');

    $ask(['me' => [...$english, 'speaks' => 'ur'], 'client' => $english])->assertForbidden()->assertExactJson(LANGUAGE_REFUSAL);
    $ask(['me' => [...$english, 'speaks' => 'auto'], 'client' => $english])->assertForbidden()->assertExactJson(UNKNOWN_REFUSAL);
    // Nothing is said of our user at all.
    $ask(['client' => $english])->assertForbidden()->assertExactJson(UNKNOWN_REFUSAL);
    Http::assertNothingSent();
    $ask(['me' => $english, 'client' => $english])->assertOk()->assertJsonCount(1, 'grants');
});

it('closes a call of an app that does not say its languages, until every kind is open', function (): void {
    $device = talkPerson('customer');
    $call = talkCall($device);
    $ask = fn (): TestResponse => $this->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ticket");
    $ask()->assertOk();

    openForCustomers('en', 'ar', 'ar-en', 'ur');
    $ask()->assertForbidden()->assertExactJson(UNKNOWN_REFUSAL);
    expect(talkStops($call))->toBe([$call->id]);
});

it('asks again with every ticket, and the newest languages count', function (): void {
    openForCustomers('en');
    $device = talkPerson('customer');
    $call = talkCall($device);
    talkTicket($device, $call, 'en', 'en')->assertOk();
    $this->travel(3)->hours();
    callTicketsSetUp(); // the relay has said again that it is there

    talkTicket($device, $call, 'en', 'en')->assertOk();
    expect(MadadCall::query()->findOrFail($call->id)->langs)->toBe(['me' => 'en', 'them' => 'en']);
    // The refusal gives nothing and writes nothing.
    talkTicket($device, $call, 'en', 'ur')->assertForbidden();
    expect(MadadCall::query()->findOrFail($call->id)->langs)->toBe(['me' => 'en', 'them' => 'en'])->and(MadadCall::query()->findOrFail($call->id)->tickets)->toBe(2);

    openForCustomers('ur', 'ur-en');
    talkTicket($device, $call, 'ur', 'ur')->assertOk();
    expect(MadadCall::query()->findOrFail($call->id)->langs)->toBe(['me' => 'ur', 'them' => 'ur'])->and(talkStops($call))->toBe([]);
});

it('tells the relay apart whose call must stop, in one question and with no question for each call', function (): void {
    $people = ['customer', 'tester', 'owner', 'customer'];
    $calls = array_map(function (string $who, int $n): CaptureSession {
        $device = talkPerson($who);
        $call = talkCall($device);
        talkTicket($device, $call, $n === 3 ? 'en' : 'ur', 'en')->assertOk();

        return $call;
    }, $people, array_keys($people));
    $questions = function (array $stop) use ($calls): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(talkStops(...$calls))->toBe($stop);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    openForCustomers('en', 'ar', 'ur', 'ar-en', 'ur-en');
    $open = $questions([]);
    openForCustomers('en');
    expect($questions([$calls[0]->id]))->toBeLessThanOrEqual($open, 'who a call belongs to is read with the call, and not asked for each one');
});

it('stops the running call of a customer whose row says no language', function (): void {
    $device = talkPerson('customer');
    $call = talkCall($device);
    talkTicket($device, $call, 'en', 'en')->assertOk();
    DB::table('madad_calls')->where('capture_session_id', $call->id)->update(['langs' => null]); // from before this was kept
    expect(talkStops($call))->toBe([]);

    openForCustomers('en');
    expect(talkStops($call))->toBe([$call->id]);
});

it('says nothing of a plan for a closed language, and the switch for everybody comes first', function (): void {
    openForCustomers('en');
    $device = talkPerson('customer', 'free');
    $call = talkCall($device);
    foreach ([talkTicket(...), talkStreams(...)] as $ask) {
        $ask($device, $call, 'ur', 'ur')->assertForbidden()->assertExactJson(LANGUAGE_REFUSAL);
        $ask($device, $call, 'en', 'en')->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    }

    app(CallSwitch::class)->set(false, 1);
    foreach ([talkTicket(...), talkStreams(...)] as $ask) {
        $ask($device, $call, 'ur', 'ur')->assertForbidden()->assertJsonMissingPath('reason')->assertJsonPath('message', CallSwitch::OFF);
    }
});

it('gives the web page that follows a call no ticket when its language was closed', function (): void {
    $device = talkPerson('customer');
    $call = talkCall($device);
    talkTicket($device, $call, 'ur', 'en')->assertOk();
    $view = fn (): array => app(CallTicket::class)->view($device->user, (int) $device->workspace_id, $call->id);
    expect($view())->toHaveKey('token');

    openForCustomers('en');
    expect($view)->toThrow(LANGUAGE_REFUSAL['message']);
});

it('counts a customer who works in a team as a customer, and the owner as the owner in every workspace', function (): void {
    openForCustomers('en');
    $device = talkPerson('customer');
    User::query()->whereKey($device->user_id)->update(['staff_role_id' => null]);
    talkTicket($device, talkCall($device), 'ur', 'ur')->assertForbidden();
    $device->user->forceFill(['is_super_admin' => true])->save();
    talkTicket($device->refresh(), talkCall($device), 'ur', 'ur')->assertOk();
});

it('says the refusal in Urdu too', function (string $reason, array $no): void {
    expect(LanguageSwitch::refusal($reason)->said())->toBe($no['message']);
    app()->setLocale('ur');
    $said = LanguageSwitch::refusal($reason)->said();

    expect($said)->not->toBe($no['message'])->and(preg_match('/^[\p{Arabic}\s،۔]+$/u', $said))->toBe(1);
})->with([['language', LANGUAGE_REFUSAL], ['language_unknown', UNKNOWN_REFUSAL]]);
