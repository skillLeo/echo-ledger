<?php

declare(strict_types=1);

use App\Services\Accounts\WebProof;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/connector_helpers.php';

/*
 * BW-11: connecting Claude or ChatGPT shows the public site's frame, whose header said "Sign in" and "Get started" to a
 * person who is signed in, at the moment they are asked to trust an outside app. On "Confirm it's you" and on the Allow
 * page the header names who is signed in instead; every other page of the site keeps Sign in and Get started.
 */

beforeEach(function () {
    connectorKeys();
    Mail::fake();
    $this->person = Fx::user(['name' => 'Ayesha Khan', 'email' => 'ayesha@example.test', 'password' => 'a-long-password-1']);
});

/** The site header of [$html]. */
function siteHeader(string $html): string
{
    preg_match('~<header class="site".*?</header>~s', $html, $m);

    return $m[0] ?? '';
}

it('names the signed-in person in the header of Confirm it\'s you and of the Allow page', function (bool $proved) {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    if ($proved) {
        $this->withSession([WebProof::SESSION => ['user' => $this->person->id, 'at' => now()->getTimestamp()]]);
    }

    $html = (string) $this->actingAs($this->person, 'web')->get(connectorAuthorizeUrl($client, $challenge))->assertOk()->getContent();
    $header = siteHeader($html);

    expect($html)->toContain($proved ? 'Allow Claude to read' : 'Confirm it’s you')
        ->and($header)->toContain('Signed in as')->toContain('ayesha@example.test')
        ->not->toContain('Get started')->not->toContain('>Sign in<');
})->with(['Confirm it\'s you' => [false], 'Allow' => [true]]);

it('keeps Sign in and Get started on the rest of the site', function () {
    $header = siteHeader((string) $this->get('/')->assertOk()->getContent());

    expect($header)->toContain('>Sign in<')->toContain('Get started')->not->toContain('Signed in as');
});
