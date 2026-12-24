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

/**
 * The sizes the console's views set themselves: in their own <style> blocks, inline, and in the style strings they
 * build in PHP. Answers [view, selector ('inline' outside a style block), size] for each.
 *
 * @return list<array{0: string, 1: string, 2: string}>
 */
function viewFontSizes(): array
{
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views/filament')));
    foreach ($files as $file) {
        if (! str_ends_with((string) $file, '.blade.php')) {
            continue;
        }
        $view = str_replace(resource_path('views/filament/'), '', (string) $file);
        $html = (string) file_get_contents((string) $file);
        preg_match_all('~<style[^>]*>(.*?)</style>~s', $html, $blocks);
        foreach ($blocks[1] as $css) {
            preg_match_all('~([^{}]+)\{([^{}]*)\}~', (string) preg_replace('~/\*.*?\*/~s', '', $css), $rules, PREG_SET_ORDER);
            foreach ($rules as $rule) {
                preg_match_all('/font-size:\s*([^;}]+)/', $rule[2], $sizes);
                foreach ($sizes[1] as $size) {
                    $found[] = [$view, trim((string) preg_replace('/\s+/', ' ', $rule[1])), trim($size)];
                }
            }
        }
        preg_match_all('/font-size:\s*([^;"\'}]+)/', (string) preg_replace('~<style[^>]*>.*?</style>~s', '', $html), $inline);
        foreach ($inline[1] as $size) {
            $found[] = [$view, 'inline', trim($size)];
        }
    }

    return $found;
}

it('sizes the text the console\'s views set themselves from the type scale too', function () {
    $scale = ['11px', '12px', '13px', '14px', '16px', '20px', '24px', '28px', '32px',
        '.6875rem', '.75rem', '.8125rem', '.875rem', '1rem', '1.25rem', '1.5rem', '1.75rem', '2rem'];
    // The transcript's words: 15 (tokens' transcript), Urdu's 19 and Arabic's 18 (their transcript tokens).
    $transcript = fn (string $view, string $selector, string $size): bool => $view === 'infolists/transcript-player.blade.php'
        && (bool) preg_match('/\.el-(line|edit)\b/', $selector)
        && match ($size) {
            '15px' => ! str_contains($selector, '[lang='),
            '19px' => str_contains($selector, '[lang="ur"]'),
            '18px' => str_contains($selector, '[lang="ar"]'),
            default => false,
        };
    // The wordmark is the logo, drawn as it is everywhere, not text in the scale.
    $wordmarks = ['brand.blade.php', 'admin/brand.blade.php'];

    $off = [];
    foreach (viewFontSizes() as [$view, $selector, $size]) {
        $ok = in_array($size, $scale, true) || str_starts_with($size, 'var(') || $size === 'inherit'
            || $transcript($view, $selector, $size) || in_array($view, $wordmarks, true);
        if (! $ok) {
            $off[] = "{$view} {$selector}: {$size}";
        }
    }

    expect($off)->toBe([]);
});

it('reads the recording page\'s transcript at the drawer\'s size, 15 on 24, with the speaker at 14', function () {
    $player = (string) file_get_contents(resource_path('views/filament/infolists/transcript-player.blade.php'));

    expect($player)->toContain('font-size: 15px; line-height: 24px; padding: 2px 8px;')
        ->toContain('.el-player .el-spk { font-weight: 600; font-size: 14px; }')
        ->not->toContain('.el-player .el-line { font-size: 16px; line-height: 26px; }');
});

it('uses the weights 400, 500 and 600 only in the console\'s views too, the wordmark aside', function () {
    $off = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views/filament')));
    foreach ($files as $file) {
        $view = str_replace(resource_path('views/filament/'), '', (string) $file);
        if (! str_ends_with($view, '.blade.php') || in_array($view, ['brand.blade.php', 'admin/brand.blade.php'], true)) {
            continue;
        }
        preg_match_all('/font-weight:\s*([^;"\'}]+)/', (string) file_get_contents((string) $file), $weights);
        foreach ($weights[1] as $weight) {
            // A token's weight, or the range an @font-face covers ("400 700"), is not a weight set on text.
            $weight = trim($weight);
            if (! in_array($weight, ['400', '500', '600', 'inherit', 'normal'], true) && ! str_starts_with($weight, 'var(')
                && preg_match('/^\d+ \d+$/', $weight) !== 1) {
                $off[] = "{$view}: {$weight}";
            }
        }
    }

    expect($off)->toBe([]);
});
