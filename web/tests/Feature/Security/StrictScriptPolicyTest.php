<?php

declare(strict_types=1);

use App\Services\Accounts\DeviceSignIn;
use App\Services\Accounts\WebProof;
use App\Services\Sharing\RequestLinks;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Connector/Support/connector_helpers.php';
require_once dirname(__DIR__).'/Workspaces/Support/isolation_cases.php';

/*
| Pages outside the console do not run Filament's Alpine expressions, so they need neither inline scripts by default
| nor eval: their policy allows scripts by a per-answer nonce only, and every inline script carries it. An escaping
| slip on one of these pages then stays text. (The console keeps 'unsafe-eval' until Filament can do without it.)
*/

beforeEach(function () {
    Mail::fake();
    Fx::fakeRecordingsDisk();
});
afterEach(fn () => Fx::cleanupDisks());

/** What is wrong with [$response]'s script policy; empty when it is strict and every inline script has its nonce. */
function secScriptPolicyProblems(TestResponse $response): array
{
    $csp = (string) $response->headers->get('Content-Security-Policy');
    preg_match('/(?:^|;)\s*script-src([^;]*)/', $csp, $directive);
    $scriptSrc = $directive[1] ?? null;
    if ($scriptSrc === null) {
        preg_match('/(?:^|;)\s*default-src([^;]*)/', $csp, $directive);
        $scriptSrc = $directive[1] ?? '';
    }
    $problems = [];
    foreach (["'unsafe-inline'", "'unsafe-eval'"] as $word) {
        if (str_contains($scriptSrc, $word)) {
            $problems[] = "script-src allows {$word}";
        }
    }
    $nonce = preg_match("/'nonce-([A-Za-z0-9+\/=_-]+)'/", $scriptSrc, $n) === 1 ? $n[1] : null;
    preg_match_all('/<script\b[^>]*>/i', (string) $response->getContent(), $tags);
    foreach ($tags[0] as $tag) {
        if (! str_contains($tag, ' src=') && ($nonce === null || ! str_contains($tag, 'nonce="'.$nonce.'"'))) {
            $problems[] = 'an inline script without the nonce: '.mb_substr($tag, 0, 60);
        }
    }

    return $problems;
}

it('sends a nonce-only script policy on the pages outside the console', function () {
    $b = isoWorld(false);
    $request = app(RequestLinks::class)->create((int) $b['client']->workspace_id, $b['bob']->id, $b['client'], 'A request', null, 5, 50)['url'];
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $deviceQuery = ['code_challenge' => DeviceSignIn::challengeOf($verifier), 'code_challenge_method' => 'S256', 'state' => 'st-1', 'redirect_uri' => 'echoledger://signed-in', 'name' => 'Work laptop', 'platform' => 'windows'];

    $pages = [
        'home' => fn () => $this->get('/'),
        'downloads' => fn () => $this->get('/downloads'),
        'shared recording' => fn () => $this->get((string) $b['shareUrl']),
        'request link' => fn () => $this->get((string) $request),
        'not found' => fn () => $this->get('/no-such-page-'.bin2hex(random_bytes(4))),
        'app sign-in approval' => fn () => $this->actingAs($b['alice'], 'web')->get('/device/sign-in?'.http_build_query($deviceQuery)),
        'connector consent' => function () use ($b) {
            connectorKeys();
            [, $challenge] = connectorPkce();
            $this->actingAs($b['alice'], 'web')->withSession([WebProof::SESSION => ['user' => $b['alice']->id, 'at' => now()->getTimestamp()]]);

            return $this->get(connectorAuthorizeUrl(connectorRegister($this), $challenge));
        },
    ];

    $found = [];
    foreach ($pages as $page => $open) {
        app('auth')->forgetGuards();
        $response = $open();
        foreach (secScriptPolicyProblems($response) as $problem) {
            $found[] = "{$page} ({$response->getStatusCode()}): {$problem}";
        }
    }

    expect($found)->toBe([]);
});
