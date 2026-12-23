<?php

declare(strict_types=1);

use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Connecting Claude or ChatGPT reads in the person's console language (Settings › Profile › Language), as the console
 * does: "Confirm it's you" and the Allow page in Urdu for an Urdu customer.
 */

require_once __DIR__.'/Support/connector_helpers.php';

beforeEach(function () {
    connectorKeys();
});

it('asks an Urdu customer to confirm it is them in Urdu, and an English one in English', function () {
    $urdu = Fx::user(['console_preferences' => ['shell' => ['app_language' => 'ur']]]);
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $url = connectorAuthorizeUrl($client, $challenge);

    expect((string) $this->actingAs($urdu, 'web')->get($url)->assertOk()->getContent())->toContain('تصدیق کریں کہ یہ آپ ہیں');

    app()->setLocale('en');
    expect((string) $this->actingAs(Fx::user(), 'web')->get($url)->assertOk()->getContent())->toContain('Confirm it’s you')
        ->not->toContain('تصدیق کریں کہ یہ آپ ہیں');
});

it('answers a wrong proof in the person\'s language', function () {
    $urdu = Fx::user(['password' => 'a-long-password-1', 'console_preferences' => ['shell' => ['app_language' => 'ur']]]);
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $url = connectorAuthorizeUrl($client, $challenge);
    $this->actingAs($urdu, 'web')->get($url)->assertOk();

    $this->post(route('connector.confirm'), ['proof' => 'wrong-password', 'back' => $url])->assertSessionHasErrors('proof');
    expect(session('errors')->first('proof'))->toBe(__('That password is wrong.', [], 'ur'));
});
