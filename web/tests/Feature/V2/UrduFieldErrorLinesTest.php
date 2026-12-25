<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;

/*
 * A field's error in Urdu keeps Nastaliq's room above and below, as the classic pages' other text sizes do. Filament draws
 * it as fi-fo-field-wrp-error-message in the 14 px size with its own 20 px line, which the .text-sm rule does not reach, so a
 * two-line error's letters touched the line above (BW-71: the suspended account's message on the sign-in page).
 */
function urduFieldLinesCss(string $sheet = 'css/v2/console.css'): string
{
    return (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path($sheet))));
}

/** Filament's own 14 px texts that wrap: a field's, and what a window, a page's header, a table or a choice says about itself. */
function urduWrappingTexts(): array
{
    return ['.fi-fo-field-wrp-error-message', '.fi-fo-field-wrp-helper-text', '.fi-fo-field-wrp-hint', '.fi-modal-description', '.fi-sc-text',
        '.fi-header-subheading', '.fi-ta-header-description', '.fi-ta-text-description', '.fi-ta-empty-state-description',
        '.fi-empty-state-description', '.fi-callout-description', '.fi-fo-radio-label-description', '.fi-fo-checkbox-list-option-description'];
}

it('gives a field error and Filament\'s other wrapping texts the Urdu caption line in the classic theme (sign-in and classic pages)', function () {
    preg_match("~html\[lang='ur'\] :is\(([^)]*)\) \{ line-height: 28px; \}~", urduFieldLinesCss('css/filament/admin/theme.css'), $rule);

    // A confirm window's second line touched its first (BW-139), as the field error's did (BW-71).
    expect(array_diff([...urduWrappingTexts(), '.el-row-meta-wraps', '.el-empty', '.el-notice-text'], explode(', ', $rule[1] ?? '')))->toBe([]);
});

it('gives them the Urdu body line in the v2 console, as its other 14 px text', function () {
    preg_match("~html\[lang='ur'\] \.fi-body :is\(([^)]*)\) \{ line-height: var\(--el-text-urdu-body-line\); \}~", urduFieldLinesCss(), $rule);

    expect(array_diff(['.text-sm', ...urduWrappingTexts()], explode(', ', $rule[1] ?? '')))->toBe([]);
});

it('gives the console\'s own lines that wrap in a caption size the Urdu caption line (BW-139)', function () {
    preg_match("~html\[lang='ur'\] \.fi-body :is\(\.v2-sb-note, ([^)]*)\) \{ line-height: var\(--el-text-urdu-caption-line\); \}~", urduFieldLinesCss(), $rule);

    // Activity's reason, an empty list, the browser's notification permission, the Assistant's choices.
    expect(array_diff(['.el-row-meta-wraps', '.el-empty', '.el-browser-perm', '.v2-hub-choice-line'], explode(', ', $rule[1] ?? '')))->toBe([]);
});

it('gives Settings\' titles, values and plan table, Activity\'s titles, Help and the pay pages the Urdu line, and a row with one line its old height (BW-139)', function () {
    $settings = urduFieldLinesCss('css/filament/admin/settings.css');

    // 28 px instead of 20: the margin takes the 8 px back above and below, the table's cells take them from their padding.
    expect($settings)->toContain("html[lang='ur'] :is(.el-set-title, .el-set-value) { margin-block: -4px; line-height: var(--el-text-urdu-caption-line, 28px); }")
        ->toContain("html[lang='ur'] .el-matrix { line-height: var(--el-text-urdu-caption-line, 28px); }")
        ->toContain("html[lang='ur'] .el-matrix :is(th, td) { padding-block: 6px; }")
        ->and(urduFieldLinesCss('css/filament/admin/theme.css'))
        ->toContain("html[lang='ur'] .el-activity .el-row-title { margin-block: -4px; line-height: 30px; }");

    // Text that carries its line in the page (Help's answers, the pay pages) asks for the Urdu one there too.
    $found = [];
    foreach (Finder::create()->files()->in(resource_path('views/filament'))->name('*.blade.php') as $file) {
        if (str_contains($file->getContents(), 'font-size:14px;line-height:20px')) {
            $found[] = $file->getRelativePathname();
        }
    }
    expect($found)->toBe([]);
});

it('gives every text field the Urdu line, so typed Urdu keeps its top strokes, and takes it from the padding (BW-147)', function () {
    // A field cuts its text at its own line: at 20 or 24 px "سرگرمی" (Activity) read "سرلرمی".
    $theme = urduFieldLinesCss('css/filament/admin/theme.css');
    expect($theme)->toContain("html[lang='ur'] :is(.fi-input, .fi-select-input, .fi-select-input-btn, .fi-fo-textarea textarea) { padding-block: 3px; line-height: 30px; }")
        ->toContain("html[lang='ur'] .el-field-input { padding-block: 6px; line-height: 30px; }")
        ->and(urduFieldLinesCss('css/filament/admin/settings.css'))
        ->toContain("html[lang='ur'] .el-form-field :is(input, textarea, select) { padding-block: 7px; line-height: 30px; }")
        ->and(urduFieldLinesCss())
        ->toContain("html[lang='ur'] :is(.v2-ap-search-input, .v2-po-ask-input, .el-player .el-find input) { line-height: var(--el-text-urdu-body-line); }");
});

it('finds the Urdu sign-in page\'s field error under the class the rule names', function () {
    Filament::setCurrentPanel('app');
    app()->setLocale('ur');

    Livewire::test(Login::class)
        ->fillForm(['email' => 'not an address'])
        ->call('authenticate')
        ->assertHasFormErrors(['email'])
        ->assertSeeHtml('class="fi-fo-field-wrp-error-message"');
});
