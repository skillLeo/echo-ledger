<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * A field's error in Urdu keeps Nastaliq's room above and below, as the classic pages' other text sizes do. Filament draws
 * it as fi-fo-field-wrp-error-message in the 14 px size with its own 20 px line, which the .text-sm rule does not reach, so a
 * two-line error's letters touched the line above (BW-71: the suspended account's message on the sign-in page).
 */
function urduFieldLinesCss(string $sheet = 'css/v2/console.css'): string
{
    return (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path($sheet))));
}

it('gives a field error, its helper text and its hint the Urdu caption line in the classic theme (sign-in and classic pages)', function () {
    expect(urduFieldLinesCss('css/filament/admin/theme.css'))
        ->toContain("html[lang='ur'] :is(.fi-fo-field-wrp-error-message, .fi-fo-field-wrp-helper-text, .fi-fo-field-wrp-hint) { line-height: 28px; }");
});

it('gives them the Urdu body line in the v2 console, as its other 14 px text', function () {
    preg_match("~html\[lang='ur'\] \.fi-body :is\(([^)]*)\) \{ line-height: var\(--el-text-urdu-body-line\); \}~", urduFieldLinesCss(), $rule);

    expect($rule[1] ?? '')->toContain('.text-sm')
        ->toContain('.fi-fo-field-wrp-error-message')
        ->toContain('.fi-fo-field-wrp-helper-text')
        ->toContain('.fi-fo-field-wrp-hint');
});

it('finds the Urdu sign-in page\'s field error under the class the rule names', function () {
    Filament::setCurrentPanel('app');
    app()->setLocale('ur');

    Livewire::test(Login::class)
        ->fillForm(['email' => 'not an address'])
        ->call('authenticate')
        ->assertHasFormErrors(['email'])
        ->assertSeeHtml('class="fi-fo-field-wrp-error-message"');
});
