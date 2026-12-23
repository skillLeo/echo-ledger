<?php

declare(strict_types=1);

/*
 * Settings in Urdu read right to left (BW-49): the lines between rows start under the text, not at the icon's edge; the
 * search icon, the clear button, a toggle's knob, a timeline's line, the select arrows and the paddings that differ by
 * side follow the reading direction. So settings.css sets no side by left or right: it says start and end, and the few
 * things CSS can only place by a side (a select's arrow, the knob's move) have a right-to-left rule of their own.
 */

/** settings.css as rule blocks: [selectors, body]. */
function settingsRtlBlocks(): array
{
    $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/filament/admin/settings.css')));
    preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $blocks, PREG_SET_ORDER);

    return array_map(fn (array $b): array => [array_map('trim', explode(',', trim($b[1]))), $b[2]], $blocks);
}

it('sets no side by left or right in settings.css', function () {
    $physical = [];
    foreach (settingsRtlBlocks() as [$selectors, $body]) {
        foreach (preg_split('~;~', $body) as $declaration) {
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
});

it('turns what only a side can place, right to left', function () {
    $blocks = settingsRtlBlocks();
    $sided = [];
    foreach ($blocks as [$selectors, $body]) {
        if (preg_match('~background-position\s*:\s*(left|right)\b|translateX\(~', $body) === 1) {
            foreach ($selectors as $selector) {
                if (! str_starts_with($selector, "[dir='rtl']")) {
                    $sided[] = $selector;
                }
            }
        }
    }
    $rtl = [];
    foreach ($blocks as [$selectors, $body]) {
        foreach ($selectors as $selector) {
            if (str_starts_with($selector, "[dir='rtl'] ")) {
                $rtl[substr($selector, strlen("[dir='rtl'] "))] = $body;
            }
        }
    }

    expect($sided)->toContain('.el-select', '.el-call-rule-form select', '.el-toggle[aria-checked=\'true\']::after')
        ->and(array_values(array_diff($sided, array_keys($rtl))))->toBe([])
        ->and($rtl['.el-select'])->toContain('background-position: left 10px center')
        ->and($rtl['.el-toggle[aria-checked=\'true\']::after'])->toContain('translateX(-16px)');
});

it('starts the row lines under the text, by the reading direction', function () {
    $lines = collect(settingsRtlBlocks())->first(fn (array $b): bool => in_array('.el-set-row + .el-set-row::before', $b[0], true));
    $icons = collect(settingsRtlBlocks())->first(fn (array $b): bool => in_array('.el-set-box > .el-set-row.has-icon + .el-set-row.has-icon::before', $b[0], true));

    expect($lines[1])->toContain('inset-inline-start: 16px')->toContain('inset-inline-end: 0')
        ->and($icons[1])->toContain('inset-inline-start: 48px');
});
