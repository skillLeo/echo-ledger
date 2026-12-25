<?php

/**
 * The website's small texts and headings have the English line heights (20px under 14px letters). Nastaliq's letters
 * reach well above and below the line, so in Urdu two such lines touch: on the pricing cards the dots of one line lay
 * on the letters of the next. Every class of the website that sets a line height for words has an Urdu one too.
 */
function siteLineHeights(): array
{
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/v2/site.css')));
    preg_match_all('/([^{};]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $lines = ['en' => [], 'ur' => []];

    foreach ($rules as [, $selector, $body]) {
        if (preg_match('/line-height:\s*([^;]+);/', $body, $line) !== 1) {
            continue;
        }
        $urdu = str_starts_with(trim($selector), "html[lang='ur']");
        // The classes the line height is for: the last class of each part of the selector.
        preg_match_all('/\.([\w-]+)(?=[^.,()]*(?:,|\)|$))/', trim($selector), $classes);
        foreach ($classes[1] as $class) {
            $lines[$urdu ? 'ur' : 'en'][$class] = trim($line[1]);
        }
    }

    return $lines;
}

it('gives every small text and heading of the website an Urdu line height', function () {
    $lines = siteLineHeights();
    // The body has its Urdu line in the page's own style; the brand, a price and the language links are not Urdu words
    // that wrap (اردو in the footer has its own rule).
    $latin = ['s-body', 's-brand', 'pr-amount', 's-plan-price', 's-footer-languages', 's-main'];

    expect(count($lines['en']))->toBeGreaterThan(15)
        ->and(array_values(array_diff(array_keys($lines['en']), array_keys($lines['ur']), $latin)))->toBe([]);
});

it('makes an Urdu line at least 1.7 times as high as its letters', function () {
    $tokens = (string) file_get_contents(resource_path('css/tokens.css'));
    $size = function (string $kind) use ($tokens): int {
        preg_match('/--el-text-'.$kind.'-size: (\d+)px;/', $tokens, $found);

        return (int) $found[1];
    };
    $letters = ['s-display' => 'display', 'pr-title' => 'display', 's-title' => 'title-m', 'pr-h2' => 'title-m', 's-point-title' => 'title-s',
        's-plan-name' => 'title-s', 'pr-name' => 'title-s', 's-build-name' => 'title-s', 's-coach-where' => 'body-mobile'];

    foreach (siteLineHeights()['ur'] as $class => $line) {
        if (in_array($class, ['s-main', 's-footer-languages'], true)) {
            continue;
        }
        $letter = $size($letters[$class] ?? 'body');
        $height = preg_match('/^var\((--el-text-urdu-[\w-]+-line)\)$/', $line, $token) === 1
            ? (int) preg_replace('/.*'.$token[1].': (\d+)px;.*/s', '$1', $tokens)
            : (float) $line * $letter;

        expect($height / $letter)->toBeGreaterThanOrEqual(1.7, $class);
    }
});
