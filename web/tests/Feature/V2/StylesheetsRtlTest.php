<?php

declare(strict_types=1);

/*
 * The console in Urdu reads right to left (BW-49): the lines between settings rows start under the text, not at the
 * icon's edge, and the search icon, clear button, switch knobs, badges, a list's row checkbox, a timeline's line, the
 * select arrows, the paddings that differ by side and the things that slide in follow the reading direction. So the
 * console's stylesheets set no side by left or right outside a rule for one direction: they say start and end, and what
 * CSS can only place or move by a side (a select's arrow, a knob's move, a slide) has a right-to-left rule of its own.
 */

dataset('console stylesheets', [
    'settings' => ['css/filament/admin/settings.css'],
    'theme' => ['css/filament/admin/theme.css'],
    'console' => ['css/v2/console.css'],
]);

/** [$file] without its comments. */
function rtlCss(string $file): string
{
    return (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path($file)));
}

/** The selectors of a selector list: split at its own commas, not those inside :is(…) or :not(…). */
function rtlSelectors(string $list): array
{
    $selectors = [''];
    $depth = 0;
    foreach (str_split(trim($list)) as $char) {
        $depth += match ($char) {
            '(' => 1,
            ')' => -1,
            default => 0,
        };
        if ($char === ',' && $depth === 0) {
            $selectors[] = '';
        } else {
            $selectors[array_key_last($selectors)] .= $char;
        }
    }

    return array_map('trim', $selectors);
}

/** [$file]'s innermost rule blocks, as [selectors, body]; a keyframe's steps (from, to, 50%) are left out. */
function rtlCssBlocks(string $file): array
{
    preg_match_all('~([^{}]+)\{([^{}]*)\}~', rtlCss($file), $blocks, PREG_SET_ORDER);
    $rules = array_map(fn (array $b): array => [rtlSelectors($b[1]), $b[2]], $blocks);

    return array_values(array_filter($rules, fn (array $r): bool => preg_match('~^(from|to|[\d.]+%)$~', $r[0][0]) !== 1));
}

/** Whether [$selector] is for one direction only. */
function rtlForOneDirection(string $selector): bool
{
    return preg_match("~\[dir='(rtl|ltr)'\]~", $selector) === 1;
}

/** Whether [$body] moves something sideways. */
function rtlMovesSideways(string $body): bool
{
    return preg_match('~translateX\(|\btranslate\s*:(?!\s*(?:none\b|0\s))~', $body) === 1;
}

it('sets no side by left or right outside a rule for one direction', function (string $file) {
    $physical = [];
    foreach (rtlCssBlocks($file) as [$selectors, $body]) {
        if (array_filter($selectors, fn (string $s): bool => ! rtlForOneDirection($s)) === []) {
            continue;
        }
        foreach (explode(';', $body) as $declaration) {
            $declaration = trim($declaration);
            if (preg_match('~^(left|right|margin-left|margin-right|padding-left|padding-right|border-left|border-right|float)\s*:~', $declaration) === 1
                || preg_match('~^text-align\s*:\s*(left|right)~', $declaration) === 1) {
                $physical[] = implode(', ', $selectors).' { '.$declaration.' }';
            }
            // A four-value padding or margin whose right and left differ is a side too.
            if (preg_match('~^(padding|margin)\s*:\s*(\S+)\s+(\S+)\s+(\S+)\s+(\S+)$~', $declaration, $m) === 1 && $m[3] !== $m[5]) {
                $physical[] = implode(', ', $selectors).' { '.$declaration.' }';
            }
        }
    }

    expect($physical)->toBe([]);
})->with('console stylesheets');

it('turns what only a side can place or move, right to left', function (string $file) {
    $blocks = rtlCssBlocks($file);
    $sided = [];
    $rtl = [];
    foreach ($blocks as [$selectors, $body]) {
        foreach ($selectors as $selector) {
            if (str_starts_with($selector, "[dir='rtl'] ")) {
                $rtl[substr($selector, strlen("[dir='rtl'] "))] = $body;
            } elseif (! rtlForOneDirection($selector) && (preg_match('~background-position\s*:\s*(left|right)\b~', $body) === 1 || rtlMovesSideways($body))) {
                $sided[] = $selector;
            }
        }
    }

    expect(array_values(array_diff($sided, array_keys($rtl))))->toBe([]);
})->with('console stylesheets');

it('slides in from the other side right to left', function (string $file) {
    preg_match_all('~@keyframes\s+([\w-]+)\s*\{((?:[^{}]|\{[^{}]*\})*)\}~', rtlCss($file), $frames, PREG_SET_ORDER);
    $sideways = array_values(array_filter(array_map(fn (array $f): ?string => rtlMovesSideways($f[2]) && ! str_ends_with($f[1], '-rtl') ? $f[1] : null, $frames)));
    $names = array_column($frames, 1);
    $css = rtlCss($file);
    expect($sideways)->not->toBeEmpty();

    foreach ($sideways as $name) {
        expect($names)->toContain("{$name}-rtl")
            ->and($css)->toMatch("~\[dir='rtl'\][^{}]*\{[^}]*animation-name:\s*{$name}-rtl;~");
    }
})->with([
    // The two that slide: the steps bar and the drawer, the side panel.
    'theme' => ['css/filament/admin/theme.css'],
    'console' => ['css/v2/console.css'],
]);

it('starts the settings row lines under the text, and moves the knobs and select arrows the right way', function () {
    $settings = collect(rtlCssBlocks('css/filament/admin/settings.css'));
    $theme = collect(rtlCssBlocks('css/filament/admin/theme.css'));
    $body = fn ($blocks, string $selector): string => (string) ($blocks->first(fn (array $b): bool => in_array($selector, $b[0], true))[1] ?? '');

    expect($body($settings, '.el-set-row + .el-set-row::before'))->toContain('inset-inline-start: 16px')->toContain('inset-inline-end: 0')
        ->and($body($settings, '.el-set-box > .el-set-row.has-icon + .el-set-row.has-icon::before'))->toContain('inset-inline-start: 48px')
        ->and($body($settings, "[dir='rtl'] .el-toggle[aria-checked='true']::after"))->toContain('translateX(-16px)')
        ->and($body($settings, "[dir='rtl'] .el-select"))->toContain('background-position: left 10px center')
        ->and($body($theme, "[dir='rtl'] .el-switch[aria-checked='true']::after"))->toContain('translateX(-18px)')
        ->and($body($theme, "[dir='rtl'] select.el-field-input"))->toContain('background-position: left var(--space-2) center');
});
