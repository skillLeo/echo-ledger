<?php

declare(strict_types=1);

/*
 * F53: iPhone Safari zooms the page in when a field whose text is under 16 px is tapped, and leaves it zoomed. The
 * console's fields are 14 (the transcript's edit box 15), so on a phone with touch, held up or on its side, every field
 * typed in is 16. With a mouse, and on a tablet, nothing changes. Measured in a browser: each of the 27 kinds of field
 * on the console's pages is 16 there and as it was on a computer.
 */

/** The theme's rule for fields on a phone: [its media query, its selector, its declarations], or null. */
function phoneFieldRule(): ?array
{
    $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/filament/admin/theme.css')));
    preg_match_all('~@media ([^{]+)\{\s*([^{}]+)\{([^{}]*)\}\s*\}~', $css, $rules, PREG_SET_ORDER);
    foreach ($rules as $rule) {
        if (str_contains($rule[2], 'textarea') && str_contains($rule[2], 'select') && preg_match('/font-size:\s*16px;/', $rule[3]) === 1) {
            return [trim($rule[1]), trim((string) preg_replace('/\s+/', ' ', $rule[2])), trim($rule[3])];
        }
    }

    return null;
}

it('makes every field typed in 16 px on a phone with touch, so iPhone Safari does not zoom in', function () {
    expect(phoneFieldRule())->not->toBeNull();
    [$media, $selector, $body] = phoneFieldRule();

    expect($body)->toBe('font-size: 16px;')
        // Every kind of field, whatever its class; the ones nobody types in keep their size.
        ->and($selector)->toContain(':is(input:not(')->toContain('textarea')->toContain('select')->toContain("[contenteditable='true']")
        ->toContain("[type='checkbox'], [type='radio'], [type='range']")
        // Heavier than any field's own size, without !important.
        ->toStartWith('html .fi-body.fi-body ');
    // Only with touch, on each side of the comma: a narrow window on a computer keeps its sizes.
    foreach (explode(',', $media) as $query) {
        expect($query)->toContain('(pointer: coarse)')->toMatch('/max-(?:width: 767\.98|height: 499\.98)px/');
    }
});

it('keeps the arrow of a time after the time on an Urdu page, where the time still runs left to right', function () {
    $view = (string) file_get_contents(resource_path('views/filament/settings/pages/notifications.blade.php'));

    expect($view)->toMatch('~type="time" class="el-select el-set-time" dir="ltr"~')->toContain("[dir='rtl'] .el-set-time { background-position: right 10px center; }");
});
