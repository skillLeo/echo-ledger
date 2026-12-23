<?php

declare(strict_types=1);

use App\Filament\Support\Notice;
use App\Models\AssistSession;
use App\Providers\AppServiceProvider;
use App\Services\Assist\Http\HttpBlock;
use App\Services\PairingService;
use App\Services\ShareLinks;
use App\Support\ServerNames;
use chillerlan\QRCode\QRCode;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Two names for one server: APP_URL (https://echoledger.test here) is the main one, and ECHOLEDGER_OTHER_URLS keeps an
| older name working beside it, with nothing redirected. Within a request links follow the name it came to; any other
| Host is refused and never reaches a link.
*/

uses(ApiClient::class);

beforeEach(function () {
    config(['echoledger.other_urls' => ['https://second.test']]);
});

/** Runs the real host check and boot code as production does, for a request to [$url]. */
function twoNamesRequest(string $url): void
{
    app()['env'] = 'production';
    $request = Request::create($url);
    app()->instance('request', $request);
    URL::setRequest($request);
    AppServiceProvider::useAppUrl(app());
}

it('lists the main name first, then the older ones, without a slash at the end', function () {
    config(['echoledger.other_urls' => ['https://second.test/', ' https://third.test ', '', 'https://echoledger.test']]);

    expect(ServerNames::all())->toBe(['https://echoledger.test', 'https://second.test', 'https://third.test'])
        ->and(ServerNames::hosts())->toBe(['echoledger.test', 'second.test', 'third.test']);
});

it('serves both names and still refuses any other Host, a subdomain included', function (string $host, int $status) {
    app()['env'] = 'production';

    $this->get("https://{$host}/app/password-reset/request")->assertStatus($status);
})->with([
    'the main name' => ['echoledger.test', 200],
    'the older name' => ['second.test', 200],
    'someone else\'s' => ['evil.test', 400],
    'a subdomain of the older name' => ['app.second.test', 400],
    'the older name as a prefix' => ['second.test.evil.test', 400],
]);

it('makes links on the name the request came to, and on the main name for any other Host', function (string $asked, string $root) {
    twoNamesRequest($asked);

    expect(url('/app/login'))->toBe($root.'/app/login');
})->with([
    'the older name' => ['https://second.test/app', 'https://second.test'],
    'the main name' => ['https://echoledger.test/app', 'https://echoledger.test'],
    'a made-up Host' => ['https://evil.test/app', 'https://echoledger.test'],
]);

it('gives the main name to a malformed Host and leaves the 400 to the host check', function () {
    app()['env'] = 'production';
    $request = Request::create('https://second.test/app/password-reset/request');
    $request->headers->set('HOST', 'bad host!');
    app()->instance('request', $request);
    AppServiceProvider::useAppUrl(app());

    expect(url('/app'))->toBe('https://echoledger.test/app')
        ->and(app(Kernel::class)->handle($request)->getStatusCode())->toBe(400);
});

it('tells an app the name it signed in on, so it stays there', function () {
    $this->getJson('https://second.test/api/auth/options')->assertOk()->assertJsonPath('server', 'https://second.test');
    $this->getJson('https://echoledger.test/api/auth/options')->assertOk()->assertJsonPath('server', 'https://echoledger.test');
});

it('puts the console\'s name in the pairing code and the live address', function () {
    twoNamesRequest('https://second.test/app/devices');

    expect(json_decode(app(PairingService::class)->qrPayload('ABCD-EFGH'), true)['url'])->toBe('https://second.test')
        ->and(HttpBlock::liveUrl(new AssistSession(['id' => 'x'])))->toStartWith('https://second.test/api/assist/sessions/');
});

it('shows the pairing window\'s server line with the same name as its code, on either name', function (string $name) {
    twoNamesRequest($name.'/app/devices');
    $pairing = app(PairingService::class);

    $window = $pairing->window('ABCD-EFGH');

    expect($window['url'])->toBe($name)
        ->and(json_decode($pairing->qrPayload('ABCD-EFGH'), true)['url'])->toBe($name)
        ->and($window['qr'])->toBe((new QRCode)->render($pairing->qrPayload('ABCD-EFGH')))
        ->and($window['code'])->toBe('ABCD-EFGH');
})->with(['the older name' => 'https://second.test', 'the main name' => 'https://echoledger.test']);

it('keeps activity links on either name and drops any other address', function () {
    expect(Notice::internal('https://second.test/app/sessions/abc'))->toBe('https://second.test/app/sessions/abc')
        ->and(Notice::internal('https://echoledger.test/app?tab=all'))->toBe('https://echoledger.test/app?tab=all')
        ->and(Notice::internal('https://second.test.evil.test/app'))->toBeNull()
        ->and(Notice::internal('https://evil.test/app'))->toBeNull();
});

it('opens a share link on the older name in the apps', function () {
    Fx::fakeRecordingsDisk();
    $user = Fx::user();
    $device = Fx::device($user);
    $session = Fx::session($user, $device, ['title' => 'Two names call']);
    $token = basename((string) parse_url(app(ShareLinks::class)->create($session, 86400, null, false, null)['url'], PHP_URL_PATH));

    $this->api(Fx::token($device))->getJson('/api/links/resolve?url='.rawurlencode("https://second.test/s/{$token}"))->assertOk();
    $this->api(Fx::token($device))->getJson('/api/links/resolve?url='.rawurlencode("https://evil.test/s/{$token}"))->assertNotFound();
    Fx::cleanupDisks();
});
