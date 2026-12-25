<?php

declare(strict_types=1);

/*
 * Text that has to be read reaches 4.5 to 1 against what is behind it (WCAG 1.4.3), in light and dark: the headings
 * of the hand-made tables are not faded on top of their muted colour, a project's initials are its colour made darker
 * (light) or lighter (dark), a coloured callout's text is the muted colour, the "verify" tag and a Show as view that
 * is not made yet keep their full colour, and the storage report's red follows the theme. The hand-made views fade no
 * text (it takes the muted colour, which holds 4.5 to 1 in both themes), and draw their lines and meter tracks from the
 * theme's tokens, so they stay quiet in dark.
 */

/** Every Blade view of the console and the admin panel, by path. */
function contrastViews(): array
{
    $views = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views/filament')));
    foreach ($files as $file) {
        if (str_ends_with((string) $file, '.blade.php')) {
            $views[str_replace(resource_path('views/'), '', (string) $file)] = (string) file_get_contents((string) $file);
        }
    }

    return $views;
}

it('draws no table heading at reduced opacity over its muted colour', function () {
    $faded = [];
    foreach (contrastViews() as $path => $html) {
        // A heading cell faded anywhere inside it, or a heading row faded as a whole (classic's rows that the new
        // design marks v2-plain-thead are drawn whole there).
        $cells = preg_match_all('/<th\b(?:(?!<\/th>).)*?opacity/s', $html);
        $rows = preg_match_all('/<thead>\s*<tr style="[^"]*opacity[^"]*"(?![^\n]*v2-plain-thead)/', $html);
        if ($cells + $rows > 0) {
            $faded[] = $path;
        }
    }

    expect($faded)->toBe([]);
});

it('fades no text in the hand-made views: it takes the muted colour', function () {
    $faded = [];
    foreach (contrastViews() as $path => $html) {
        // Inline styles, and the style strings the views build in PHP (a customer page's table headings among them).
        if (preg_match('/opacity:\.[0-9]/', $html) === 1) {
            $faded[] = $path;
        }
    }

    expect($faded)->toBe([]);
});

it('draws the hand-made tables\' lines and meter tracks from the theme\'s tokens, so they stay quiet in dark', function () {
    $grey = array_keys(array_filter(contrastViews(), fn (string $html): bool => str_contains($html, 'var(--gray-200)')));

    expect($grey)->toBe([])
        ->and((string) file_get_contents(resource_path('views/filament/admin/customer.blade.php')))
        ->toContain("\$head = 'padding:.5rem .75rem;text-align:left;color:var(--text-muted);font-weight:500';")
        ->toContain("\$cell = 'padding:.5rem .75rem;border-top:1px solid var(--border);';");
});

it('draws a project\'s initials in its own colour, darker on light and lighter on dark', function () {
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));

    expect($css)->toContain("    color: color-mix(in oklab, var(--tile, var(--accent)) 55%, black);\n"
        ."    background-color: color-mix(in srgb, var(--tile, var(--accent)) 14%, transparent);\n}")
        ->toContain(".dark .el-avatar {\n    color: color-mix(in oklab, var(--tile, var(--accent)) 40%, white);\n}")
        ->not->toContain('color: var(--tile, var(--accent-text));');
});

it('gives a coloured callout\'s text the muted colour in place of Filament\'s faded grey', function () {
    expect((string) file_get_contents(resource_path('css/filament/admin/theme.css')))
        ->toContain(".fi-callout.fi-color .fi-callout-description {\n    color: var(--text-muted);\n}");
});

it('keeps the verify tag and a Show as view that is not made yet at full colour in the new console', function () {
    expect((string) file_get_contents(resource_path('css/v2/console.css')))
        ->toContain(".fi-body .el-player .el-views button[data-unmade] {\n    opacity: 1;\n}")
        ->toContain(".fi-body .el-verify {\n    border: var(--el-border-hairline) solid color-mix(in srgb, var(--el-role-warning-default) 35%, transparent);\n"
            ."    background-color: var(--el-role-warning-soft);\n")
        ->toContain("    color: var(--el-role-warning-default);\n}");
});

it('colours a full disk in the storage report with the theme\'s red', function () {
    $html = (string) file_get_contents(resource_path('views/filament/admin/storage-report.blade.php'));

    expect(preg_match_all('/#dc2626/', $html))->toBe(3)
        ->and(substr_count($html, 'var(--el-role-danger-default,#dc2626)'))->toBe(3);
});

/** The contrast of two colours, each [red, green, blue] from 0 to 255 (WCAG 2). */
function contrastOf(array $a, array $b): float
{
    $light = function (array $rgb): float {
        [$r, $g, $b] = array_map(fn ($v): float => $v / 255 <= 0.04045 ? $v / 255 / 12.92 : (($v / 255 + 0.055) / 1.055) ** 2.4, $rgb);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    };
    $two = [$light($a), $light($b)];

    return (max($two) + 0.05) / (min($two) + 0.05);
}

it('keeps the storage line of Settings readable on a sidebar drawn the other way round, also on its open row', function (string $theme, string $style) {
    $tokens = (string) file_get_contents(resource_path('css/tokens.css'));
    $console = (string) file_get_contents(resource_path('css/v2/console.css'));
    $from = strpos($tokens, $theme === 'dark' ? ':root[data-theme="dark"] {' : ':root {');
    $block = substr($tokens, $from, strpos($tokens, '}', $from) - $from);
    $role = function (string $name) use ($block): array {
        expect(preg_match('/--el-role-'.$name.':\s*#([0-9a-f]{6})\b/i', $block, $hex))->toBe(1, $name);

        return array_map(hexdec(...), str_split($hex[1], 2));
    };
    $mix = fn (array $a, array $b, float $part): array => array_map(fn ($x, $y): float => $x * $part + $y * (1 - $part), $a, $b);
    // The colour the last rule for this exact selector gives.
    $color = function (string $selector) use ($console, $theme, $style): string {
        $rule = preg_quote(":root[data-theme='{$theme}'] .v2-frame[data-style='{$style}'] {$selector}", '/');
        expect(preg_match_all('/(?:^|,\n)'.$rule.'(?:,\n[^{]*)?\s*\{[^}]*?\bcolor: ([^;]+);/m', $console, $found))->toBeGreaterThan(0, $selector);

        return end($found[1]);
    };
    [$panel, $row] = [$role('text-primary'), $role('text-secondary')];

    expect($color('.v2-sb-note'))->toBe('color-mix(in srgb, var(--el-role-bg-subtle) 75%, var(--el-role-text-primary))')
        ->and(contrastOf($mix($role('bg-subtle'), $panel, 0.75), $panel))->toBeGreaterThan(4.5);
    foreach (['warning', 'danger'] as $tone) {
        expect($color(".v2-sb-note.is-{$tone}"))->toBe("color-mix(in srgb, var(--el-role-{$tone}-default) 40%, var(--el-role-{$tone}-soft))")
            ->and(contrastOf($mix($role("{$tone}-default"), $role("{$tone}-soft"), 0.4), $panel))->toBeGreaterThan(4.5);
    }
    // Open or pointed at, the row has the muted colour behind it: the line takes the row's own words' colour.
    expect($color('.v2-sb-subitem:is(:hover, .is-on) .v2-sb-note'))->toBe('inherit')
        ->and(contrastOf($role('bg-surface'), $row))->toBeGreaterThan(4.5);
})->with([['light', 'dark'], ['dark', 'light']]);
