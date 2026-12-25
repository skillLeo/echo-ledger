<?php

declare(strict_types=1);

// BW-108: `font-family: "Noto Naskh Arabic", inherit` is not CSS: inherit, initial, unset and revert stand alone or not
// at all, and the browser drops the whole rule, so an Arabic call was drawn in the page's own font.

/**
 * The font lists of [$css] (font-family, the font shorthand and the --…font… values) that name a CSS-wide word beside
 * a font.
 *
 * @return list<string>
 */
function brokenFontLists(string $css): array
{
    preg_match_all('/(?<![\w-])(?:font-family|font|--[\w-]*font[\w-]*)\s*:\s*([^;{}]+)/i', $css, $m);

    return array_values(array_filter(array_map(trim(...), $m[1]), function (string $list): bool {
        $names = array_map(fn (string $name): string => trim($name, " \n\t\"'!"), explode(',', $list));

        return count($names) > 1 && preg_grep('/^(inherit|initial|unset|revert|revert-layer)$/i', $names) !== [];
    }));
}

it('names a real font at the end of every font list', function () {
    $root = dirname(__DIR__, 2);
    $broken = [];
    foreach (['resources/views', 'resources/css', 'app'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$folder}", FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! in_array($file->getExtension(), ['php', 'css'], true)) {
                continue;
            }
            foreach (brokenFontLists((string) file_get_contents($file->getPathname())) as $list) {
                $broken[] = substr($file->getPathname(), strlen($root) + 1).': '.$list;
            }
        }
    }

    expect($broken)->toBe([]);
});

it('finds the word beside a font, and leaves it alone where it stands by itself', function () {
    expect(brokenFontLists('a { font-family: "Noto Naskh Arabic", inherit; line-height: 1.8; }'))->toBe(['"Noto Naskh Arabic", inherit'])
        ->and(brokenFontLists('a { font: 15px/1.6 Inter, unset }'))->toBe(['15px/1.6 Inter, unset'])
        ->and(brokenFontLists(':root { --el-font-family-sans: Inter, initial; }'))->toBe(['Inter, initial'])
        ->and(brokenFontLists('a { font-family: inherit; font: inherit; color: inherit } b { font-family: "Noto Naskh Arabic", var(--font-sans-stack); }'))->toBe([]);
});
