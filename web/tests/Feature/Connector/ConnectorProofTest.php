<?php

declare(strict_types=1);

use App\Mail\SecurityChangeMail;
use App\Models\ConnectedApp;
use App\Services\Accounts\WebProof;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/connector_helpers.php';

/*
 * Connecting Claude or ChatGPT gives the app a lasting token to the person's recordings, so a signed-in browser alone
 * may not: "Confirm it's you" comes first (the same proof as adding a passkey), and the account holder is emailed.
 */

beforeEach(function () {
    connectorKeys();
    Mail::fake();
    $this->person = Fx::user(['email' => 'ayesha@example.test', 'password' => 'a-long-password-1']);
});

it('asks for the password before the Allow page, and refuses Allow without it', function () {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $url = connectorAuthorizeUrl($client, $challenge);

    $page = $this->actingAs($this->person, 'web')->get($url)->assertOk();
    expect((string) $page->getContent())->toContain('Confirm it’s you')->not->toContain('name="auth_token"');

    // A forged Allow (an auth token from an earlier page) gets no code.
    $this->post('/oauth/authorize', ['auth_token' => 'anything'])->assertForbidden();

    $this->post(route('connector.confirm'), ['proof' => 'wrong-password', 'back' => $url])->assertRedirect()->assertSessionHasErrors('proof');
    expect(WebProof::fresh())->toBeFalse();

    $this->post(route('connector.confirm'), ['proof' => 'a-long-password-1', 'back' => $url])->assertRedirect($url);
    expect((string) $this->get($url)->assertOk()->getContent())->toContain('name="auth_token"');
});

it('never sends the browser anywhere but the consent page after the proof', function () {
    $this->actingAs($this->person, 'web')
        ->post(route('connector.confirm'), ['proof' => 'a-long-password-1', 'back' => 'https://evil.example/oauth/authorize'])
        ->assertRedirect(url('/app'));
});

it('emails the account holder once when an app connects, not on each refresh', function () {
    $tokens = connectorConnect($this, $this->person);
    connectorRefresh($this, ConnectedApp::query()->sole()->client_id, $tokens['refresh'])->assertOk();

    Mail::assertQueued(SecurityChangeMail::class, 1);
    Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo('ayesha@example.test')
        && $m->change === SecurityChangeMail::APP_CONNECTED && $m->device === 'Claude');
});
