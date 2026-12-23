<?php

declare(strict_types=1);

/*
 * Settings › Appearance › Sidebar style draws each of its three choices differently in both themes, for the v2 sidebar
 * (.v2-sb) and for the rail and its panels (.v2-frame): Soft grey keeps the frame's own grey; the style of the theme's
 * own side goes a step further (white in the light theme, the darkest grey in the dark one); the other style is drawn
 * the other way round, in the theme's text colour. Under the dark theme Dark and Soft grey used to look the same, and
 * Light was the dark theme's surface grey. The colours and their contrast are measured in a browser as well.
 */

/** @return array<string, array<string, string>> every selector of console.css with its declarations */
function sidebarStyleRules(): array
{
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/v2/console.css')));
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
    $rules = [];
    foreach ($blocks as [, $selectors, $body]) {
        $declarations = [];
        foreach (array_filter(array_map('trim', explode(';', $body))) as $line) {
            [$property, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            $declarations[$property] = $value;
        }
        foreach (array_map(fn (string $s): string => (string) preg_replace('/\s+/', ' ', trim($s)), explode(',', $selectors)) as $selector) {
            $rules[$selector] = ($rules[$selector] ?? []) + $declarations;
        }
    }

    return $rules;
}

dataset('sidebar parts', ['the sidebar' => ['.v2-sb'], 'the rail and its panels' => ['.v2-frame']]);

it('gives Light and Dark their own colour in either theme', function (string $part) {
    $rules = sidebarStyleRules();
    $background = fn (string $theme, string $style): ?string => $rules[":root[data-theme='{$theme}'] {$part}[data-style='{$style}']"]['background-color'] ?? null;

    expect($background('light', 'light'))->toBe('var(--el-role-bg-surface)')
        ->and($background('light', 'dark'))->toBe('var(--el-role-text-primary)')
        ->and($background('dark', 'dark'))->toBe('var(--el-role-bg-canvas)')
        ->and($background('dark', 'light'))->toBe('var(--el-role-text-primary)');
})->with('sidebar parts');

it('keeps Soft grey on the frame\'s own grey and ties every other style to a theme', function (string $part) {
    $styled = array_filter(array_keys(sidebarStyleRules()), fn (string $selector): bool => str_contains($selector, "{$part}[data-style="));

    expect($styled)->not->toBeEmpty();
    foreach ($styled as $selector) {
        expect($selector)->toMatch("/^:root\[data-theme='(light|dark)'\] /")
            ->not->toContain("[data-style='soft']");
    }
})->with('sidebar parts');

it('draws the inverse sidebar\'s words in light colours in both themes', function () {
    $rules = sidebarStyleRules();
    foreach (['light' => 'dark', 'dark' => 'light'] as $theme => $style) {
        foreach (['.v2-frame' => ['.v2-rail-item', '.v2-panel-title', '.v2-rail-label', '.v2-sb-empty'], '.v2-sb' => ['.v2-sb-item', '.v2-sb-logo', '.v2-sb-empty']] as $part => $children) {
            foreach ($children as $child) {
                expect($rules[":root[data-theme='{$theme}'] {$part}[data-style='{$style}'] {$child}"]['color'] ?? null)
                    ->not->toBeNull("{$child} in a {$style} {$part} under the {$theme} theme");
            }
        }
    }
});
