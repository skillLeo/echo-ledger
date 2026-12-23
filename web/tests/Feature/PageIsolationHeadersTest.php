<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

/*
| Pages keep their window to themselves (Cross-Origin-Opener-Policy) and turn off the browser features no page here
| uses (Permissions-Policy), so a script that got in could not reach the camera, the microphone, the screen or the
| location. Windows the site opens itself keep working, and passkeys and the clipboard stay at the browser's default.
*/

it('sends both on the console, the sign-in page and the website', function (string $path) {
    $response = $this->get($path);

    expect($response->headers->get('Cross-Origin-Opener-Policy'))->toBe('same-origin-allow-popups')
        ->and($response->headers->get('Permissions-Policy'))->toBe(SecurityHeaders::PERMISSIONS_POLICY);
})->with(['/app/login', '/', '/pricing']);

it('turns off the camera, the microphone, the screen and the location, but leaves passkeys, the clipboard and payment alone', function () {
    $policy = (string) $this->get('/app/login')->headers->get('Permissions-Policy');

    foreach (['camera', 'microphone', 'display-capture', 'geolocation', 'usb', 'serial', 'hid', 'bluetooth', 'midi'] as $feature) {
        expect($policy)->toContain($feature.'=()');
    }
    expect($policy)->not->toContain('publickey-credentials')->not->toContain('clipboard')->not->toContain('payment')
        // Never every origin, and never another site.
        ->not->toContain('*')->not->toContain('http');
});

it('keeps windows the site opens itself working: never same-origin alone, which would cut them off', function () {
    expect($this->get('/app/login')->headers->get('Cross-Origin-Opener-Policy'))->not->toBe('same-origin');
});

it('leaves API answers without them, and keeps a value a page set itself', function () {
    Route::get('/test-own-permissions', fn () => response('ok')->header('Permissions-Policy', 'camera=(self)'));

    expect($this->api(Fx::token(Fx::device()))->getJson('/api/config')->headers->get('Permissions-Policy'))->toBeNull()
        ->and($this->get('/test-own-permissions')->headers->get('Permissions-Policy'))->toBe('camera=(self)');
});
