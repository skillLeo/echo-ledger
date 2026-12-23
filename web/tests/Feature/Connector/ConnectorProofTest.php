<?php

declare(strict_types=1);

use App\Mail\EmailCodeMail;
use App\Mail\SecurityChangeMail;
use App\Models\ConnectedApp;
use App\Services\Accounts\WebProof;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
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
    expect((string) $page->getContent())->toContain('Confirm it’s you')->not->toContain('>Allow</button>');

    // Allow with the real auth token Passport keeps in the session, but no proof: back to "Confirm it's you", no code.
    $this->post('/oauth/authorize', ['auth_token' => (string) session('authToken')])->assertRedirect(url($url));
    expect(Passport::authCode()->newQuery()->count())->toBe(0);

    $this->post(route('connector.confirm'), ['proof' => 'wrong-password', 'back' => $url])->assertRedirect()->assertSessionHasErrors('proof');
    expect(WebProof::fresh())->toBeFalse();

    $this->post(route('connector.confirm'), ['proof' => 'a-long-password-1', 'back' => $url])->assertRedirect($url);
    expect((string) $this->get($url)->assertOk()->getContent())->toContain('>Allow</button>');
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

it('sends Allow pressed after the proof ran out back to "Confirm it\'s you", and allows after it', function () {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $url = connectorAuthorizeUrl($client, $challenge);
    $this->actingAs($this->person, 'web')->withSession([WebProof::SESSION => ['user' => $this->person->id, 'at' => now()->getTimestamp()]]);
    $page = $this->get($url)->assertOk()->assertSee('Allow');
    preg_match('/name="auth_token" value="([^"]+)"/', (string) $page->getContent(), $token);

    $this->travel(11)->minutes();
    $this->post('/oauth/authorize', ['auth_token' => $token[1]])->assertRedirect(url($url));
    expect(Passport::authCode()->newQuery()->count())->toBe(0);

    expect((string) $this->get($url)->assertOk()->getContent())->toContain('Confirm it’s you')->not->toContain('>Allow</button>');
    $this->post(route('connector.confirm'), ['proof' => 'a-long-password-1', 'back' => $url])->assertRedirect($url);
    $allow = $this->get($url)->assertOk();
    preg_match('/name="auth_token" value="([^"]+)"/', (string) $allow->getContent(), $fresh);
    expect((string) $this->post('/oauth/authorize', ['auth_token' => $fresh[1]])->assertRedirect()->headers->get('Location'))->toStartWith(CONNECTOR_REDIRECT.'?');
    expect(Passport::authCode()->newQuery()->count())->toBe(1);
});

it('still refuses an Allow from a session that never opened the consent page', function () {
    $this->actingAs($this->person, 'web')->post('/oauth/authorize', ['auth_token' => 'anything'])->assertForbidden();
});

it('sends an email code only when asked, never on opening the page', function () {
    $codeOnly = Fx::user(['email' => 'code.only@example.test']);
    $codeOnly->forceFill(['has_password' => false])->save();
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $url = connectorAuthorizeUrl($client, $challenge);

    $page = $this->actingAs($codeOnly->fresh(), 'web')->get($url)->assertOk()->assertSee('Email me a code');
    Mail::assertNotQueued(EmailCodeMail::class);

    $this->post(route('connector.code'), ['back' => $url])->assertRedirect($url);
    Mail::assertQueued(EmailCodeMail::class, fn (EmailCodeMail $m): bool => $m->hasTo('code.only@example.test'));
});

it('cancels with Deny, which tells the app no', function () {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $html = (string) $this->actingAs($this->person, 'web')->get(connectorAuthorizeUrl($client, $challenge))->assertOk()->getContent();

    expect($html)->toContain('name="_method" value="DELETE"')->toContain('value="'.session('authToken').'"');
    $location = (string) $this->delete('/oauth/authorize', ['auth_token' => (string) session('authToken')])->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith(CONNECTOR_REDIRECT.'?')->toContain('error=access_denied');
});

it('lets Cancel on the "Confirm it\'s you" page reach the app: its address is in the page\'s form-action', function () {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $csp = (string) $this->actingAs($this->person, 'web')->get(connectorAuthorizeUrl($client, $challenge))->assertOk()
        ->assertSee('Confirm it’s you')->headers->get('Content-Security-Policy');

    expect($csp)->toMatch("~form-action 'self'[^;]*https://claude\\.ai~");
});

it('sends no 6th code in an hour, and says so', function () {
    $codeOnly = Fx::user(['email' => 'many.codes@example.test']);
    $codeOnly->forceFill(['has_password' => false])->save();
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $url = connectorAuthorizeUrl($client, $challenge);
    $this->actingAs($codeOnly->fresh(), 'web');
    foreach (range(1, 5) as $_) {
        $this->post(route('connector.code'), ['back' => $url])->assertRedirect($url)->assertSessionHasNoErrors();
    }

    $this->post(route('connector.code'), ['back' => $url])->assertRedirect($url)->assertSessionHasErrors(['proof' => 'Use the last code we sent, or try again in an hour.']);
    Mail::assertQueued(EmailCodeMail::class, 5);
});

it('emails no code to an account that proves itself with its password', function () {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $url = connectorAuthorizeUrl($client, $challenge);

    $this->actingAs($this->person, 'web')->post(route('connector.code'), ['back' => $url])->assertRedirect($url);
    Mail::assertNotQueued(EmailCodeMail::class);
});
