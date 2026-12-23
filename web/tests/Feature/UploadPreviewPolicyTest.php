<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The console's file uploads draw a picture's preview in a Web Worker that Filament starts from a blob: address. The
| console's policy lets that worker run (worker-src), so Profile › Add photo shows the picture, not a blank box. Only
| workers: the page's own scripts still never come from blob:.
*/

it('lets the console start the upload\'s preview worker from a blob: address', function (string $path, bool $signedIn) {
    if ($signedIn) {
        $this->actingAs(Fx::user(), 'web');
    }
    $policy = (string) $this->get($path)->assertOk()->headers->get('Content-Security-Policy');

    expect($policy)->toContain("worker-src 'self' blob:;")
        ->and(Str::betweenFirst($policy, 'script-src ', ';'))->not->toContain('blob:');
})->with([
    'sign-in page' => ['/app/login', false],
    'Settings › Profile' => ['/app/settings/profile', true],
]);
