<?php

/**
 * Nastaliq's letters reach well above and below the line. Notes and hints in the caption sizes (12–13px) wrap in
 * Urdu, and with the English line heights (16–18px) the lines touch; the settings panel's note is also cut to two
 * lines with its overflow hidden. In Urdu they take the Urdu caption's line height from tokens/; the settings pages'
 * paragraphs (el-prose: the passkeys line at the most an account can have, among others) take the Urdu body's.
 */
function urduLineHeightRules(): array
{
    $css = (string) file_get_contents(resource_path('css/v2/console.css'));
    preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);

    return array_values(array_filter($rules, fn (array $rule): bool => str_contains($rule[1], "html[lang='ur']")
        && preg_match('/line-height:\s*var\(--el-text-urdu-[a-z-]+-line\)/', $rule[2]) === 1));
}

it('gives the notes that wrap the Urdu line height', function (string $class) {
    $covered = array_filter(urduLineHeightRules(), fn (array $rule): bool => preg_match('/'.preg_quote($class, '/').'(?![\w-])/', $rule[1]) === 1);

    expect($covered)->not->toBeEmpty();
})->with(['.v2-sb-note', '.el-set-sub', '.el-set-foot', '.el-meter-line', '.el-drop-hint', '.el-sugg-row', '.el-prose',
    '.el-caption', '.el-meta, .el-empty-text', '.el-card p:not([class])', '.v2-live .v2-row-value',
    '.v2-help', '.v2-improve-text', '.el-plan-lines', '.el-plan-card-price', '.el-set-head', '.el-learn', '.v2-empty-text',
    '.fi-fo-field-label-content', '.el-form-field label', '.el-usage-note', '.fi-section-content > :is(p, ol, ul):not([class])', '.fi-section-content table:not([class])', '.el-drop-title', '.v2-empty-title',
    '.fi-ta-empty-state-heading']);

it('takes the caption line from the tokens', function () {
    expect((string) file_get_contents(resource_path('css/tokens.css')))->toContain('--el-text-urdu-caption-line: 28px;');
});
