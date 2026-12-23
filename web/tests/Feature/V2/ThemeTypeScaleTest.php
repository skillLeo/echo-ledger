<?php

declare(strict_types=1);

/*
 * The classic theme (both panels) writes text in the one type scale (RD-0, plans/PREMIUM_REDESIGN.md): label 11,
 * caption 12, small 13, body 14, title-s 16, title-m 20, title-l 24, page-title 28, display 32, and the transcript's
 * words at 15. Weights 400, 500 and 600 only.
 */

/** @return list<array{selector: string, body: string}> */
function themeRules(): array
{
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);

    return array_map(fn (array $r): array => ['selector' => trim((string) preg_replace('/\s+/', ' ', $r[1])), 'body' => $r[2]], $rules);
}

it('sizes every text from the type scale, and the transcript\'s words at 15', function () {
    $scale = ['11px', '12px', '13px', '14px', '16px', '20px', '24px', '28px', '32px'];
    $transcript = ['.el-turn-text'];
    $off = [];
    foreach (themeRules() as $rule) {
        preg_match_all('/font-size:\s*([^;]+);/', $rule['body'], $sizes);
        foreach ($sizes[1] as $size) {
            $size = trim($size);
            // 0 hides a count where only its dot shows (the folded sidebar's badges).
            $ok = in_array($size, $scale, true) || str_starts_with($size, 'var(') || in_array($size, ['inherit', '0'], true)
                || ($size === '15px' && in_array($rule['selector'], $transcript, true));
            if (! $ok) {
                $off[] = "{$rule['selector']}: {$size}";
            }
        }
    }

    expect($off)->toBe([]);
});

it('uses the weights 400, 500 and 600 only', function () {
    $off = [];
    foreach (themeRules() as $rule) {
        preg_match_all('/font-weight:\s*([^;]+);/', $rule['body'], $weights);
        foreach ($weights[1] as $weight) {
            if (! in_array(trim($weight), ['400', '500', '600', 'inherit'], true)) {
                $off[] = "{$rule['selector']}: {$weight}";
            }
        }
    }

    expect($off)->toBe([]);
});
