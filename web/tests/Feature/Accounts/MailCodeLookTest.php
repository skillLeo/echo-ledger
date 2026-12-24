<?php

declare(strict_types=1);

use App\Mail\EmailCodeMail;
use Illuminate\Support\Str;

/*
 * The sign-in and sign-up code is what the email is for: it stands out from the words around it, large and spaced in
 * fixed-width figures, left to right in Urdu too, light in a dark mail app, and the plain-text part keeps it bare.
 */

it('shows the code large and spaced, left to right in both languages', function (string $language) {
    $html = (string) (new EmailCodeMail('123456', 'sign_in', 10))->locale($language)->render();

    expect(preg_match('/<span class="code" dir="ltr" style="([^"]*)">123456<\/span>/', $html, $m))->toBe(1)
        ->and($m[1])->toContain('font-size: 28px')
        ->and($m[1])->toContain('letter-spacing: 6px')
        ->and($m[1])->toContain('monospace')
        ->and($m[1])->toContain('color: #1A1A1A');
})->with(['English' => ['en'], 'Urdu' => ['ur']]);

it('turns the code light in a dark mail app', function () {
    $html = (string) (new EmailCodeMail('123456', 'sign_up', 10))->locale('en')->render();

    $dark = Str::between($html, '@media (prefers-color-scheme: dark) {', '[data-ogsb]');

    expect($dark)->toMatch('/\.code[^{]*\{\s*color: #EDEDED !important;/')
        ->and($html)->toMatch('/\[data-ogsc\] \.code[^{]*\{\s*color: #EDEDED !important;/');
});

it('keeps the code bare in the plain-text part', function () {
    $mail = new EmailCodeMail('123456', 'sign_in', 10);
    $mail->locale('en')->render();
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);
    $text = (string) $views['text']($mail->buildViewData());

    expect($text)->toContain('123456')->and($text)->not->toContain('class="code"');
});
