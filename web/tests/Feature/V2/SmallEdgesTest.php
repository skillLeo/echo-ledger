<?php

declare(strict_types=1);

use App\Filament\Support\PhoneText;

/*
 * Small edges of the console and the admin panel: the outline of the first tab is whole, a line that needs you stays in
 * the phone's column, the words on an uploaded file can be read, and a phone number in a hint is never parted.
 */

/** The declarations of the rule that begins with [$selector] in the shared theme. */
function edgeRule(string $selector): string
{
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    expect($css)->toContain($selector);

    return substr($css, (int) strpos($css, $selector), (int) strpos($css, '}', (int) strpos($css, $selector)) - (int) strpos($css, $selector));
}

/** How far white stands out from [$hex], as WCAG counts it. */
function whiteOn(string $hex): float
{
    $light = fn (int $v): float => $v / 255 <= 0.04045 ? $v / 255 / 12.92 : (($v / 255 + 0.055) / 1.055) ** 2.4;
    [$r, $g, $b] = array_map('hexdec', str_split(ltrim($hex, '#'), 2));

    return 1.05 / (0.2126 * $light((int) $r) + 0.7152 * $light((int) $g) + 0.0722 * $light((int) $b) + 0.05);
}

it('gives the row of tabs the corner of its tabs, so the first outline is not cut', function () {
    expect(edgeRule('.fi-tabs:not(.fi-contained) {'))->toContain('border-radius: var(--radius-sm)')
        ->and(edgeRule('.fi-tabs:not(.fi-contained) .fi-tabs-item {'))->toContain('border-radius: var(--radius-sm)');
});

it('keeps a line that needs you inside the column on a phone', function () {
    expect(edgeRule('.fi-sc:has(> .fi-wi-widget > .el-waiting-chip) > .fi-wi-widget,'))->toContain('flex: 0 1 auto')->toContain('max-width: 100%')->not->toContain('flex: none')
        ->and(edgeRule('.fi-sc:has(.el-waiting-chip) .el-waiting-chip {'))->toContain('white-space: normal')
        ->and((string) file_get_contents(resource_path('css/v2/console.css')))->toMatch('/\.fi-sc \.el-waiting-chip-label \{\s*line-height: var\(--el-text-urdu-caption-line\)/');
});

it('shows the words on an uploaded file at 4.5 to 1 or more, the small ones not faded', function () {
    preg_match('/background-color: (#[0-9a-f]{6})/', edgeRule(".fi-body .filepond--item[data-filepond-item-state='processing-complete'] .filepond--item-panel {"), $green);

    expect(whiteOn($green[1]))->toBeGreaterThan(4.5)->and(whiteOn('#369763'))->toBeLessThan(4.5)
        ->and(edgeRule(".fi-body [data-filepond-item-state='processing-complete'] .filepond--action-revert-item-processing ~ .filepond--file-info .filepond--file-info-sub,"))->toContain('opacity: 1');
});

it('never parts a phone number in a hint at the end of a line', function () {
    expect(PhoneText::unbroken('Any format: +92 300 1234567 and 0300-1234567 match.'))
        ->toBe("Any format: +92\u{00A0}300\u{00A0}1234567 and 0300-\u{2060}1234567 match.")
        ->and(PhoneText::unbroken('On 12 May, 3 calls - 5 minutes'))->toBe('On 12 May, 3 calls - 5 minutes');
});

it('writes the hint of a contact\'s phone that way, in English and in Urdu', function () {
    foreach (['en', 'ur'] as $lang) {
        app()->setLocale($lang);
        expect(PhoneText::unbroken(__('Any format: +92 300 1234567 and 0300-1234567 match.')))->toContain("0300-\u{2060}1234567")->toContain("+92\u{00A0}300\u{00A0}1234567");
    }
    expect((string) file_get_contents(app_path('Filament/Resources/Clients/RelationManagers/ContactsRelationManager.php')))->toContain('helperText(PhoneText::unbroken(');
});
