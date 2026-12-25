<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Livewire\ActivityBell;
use App\Livewire\Shell\Sidebar;
use App\Livewire\Shell\Topbar;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Filament's own texts in Urdu. Its packages have no Urdu for many of them, or keep it under a path the pages do not
 * read, and then the console says them in English ("Save changes", "Cancel"). lang/vendor/<package>/ur has those lines;
 * the framework merges them over the package's. The admin panel is in English only.
 *
 * A new version of Filament that adds a text fails the first test: give it Urdu, or add it to the list below with the
 * reason why a customer never sees it.
 */

/**
 * The texts without Urdu on purpose: pattern => [why the customer's panel never shows them, the code that would bring
 * them in]. The list holds nothing that is not needed, and nothing whose code the panel uses.
 */
const PANEL_WORDS_WITHOUT_URDU = [
    // Not words.
    'filament-panels::layout.direction' => ['The direction of the page ("rtl"), not a word.', []],
    'filament-forms::components.file_upload.editor.fields.*.unit' => ['"px" is the same in Urdu.', []],

    // Actions.
    'filament-actions::import.*.file_name' => ['Nothing is imported from a CSV file.', ['ImportAction']],
    'filament-actions::export.*' => ['Exports are files the app makes itself.', ['ExportAction', 'ExportBulkAction']],
    'filament-actions::dissociate.*' => ['No list takes a record out of its relation.', ['DissociateAction', 'DissociateBulkAction']],

    // Signing in, and the frame around the pages.
    'filament-panels::auth/multi-factor/email/*' => ['Two-step sign-in is with an authenticator app only.', ['EmailAuthentication']],
    'filament-panels::auth/multi-factor/pages/*' => ['Two-step sign-in is offered, never forced.', []],
    'filament-panels::auth/multi-factor/app/provider.management_schema.*' => ['Settings draws its own row for two-step sign-in.', ['getManagementSchemaComponents', 'getMultiFactorAuthenticationContentComponent']],
    'filament-panels::layout.tenant_menu.*' => ['Workspaces are the app\'s own, not Filament\'s tenants.', ['->tenant(']],
    'filament-panels::layout.navigation.*' => ['The app draws its own sidebar.', []],
    'filament-panels::layout.topbar.*' => ['The app draws its own top bar.', []],
    'filament-panels::layout.actions.open_database_notifications.label_with_unread_count' => ['The app draws its own bell.', []],
    'filament-panels::pages/dashboard.actions.filter.*' => ['No page has the dashboard\'s filter button.', ['HasFiltersAction', 'Dashboard\Actions\FilterAction']],
    'filament-panels::resources/pages/manage-related-records.*' => ['Relations are lists on the record\'s page.', ['ManageRelatedRecords']],

    // Form fields.
    'filament-forms::components.builder.*' => ['No form has a block builder.', ['Components\Builder', 'Builder\Block']],
    'filament-forms::components.key_value.*' => ['No form has a key and value table.', ['KeyValue::make']],
    'filament-forms::components.markdown_editor.*' => ['No form has a Markdown editor.', ['MarkdownEditor::make']],
    'filament-forms::components.rich_editor.*' => ['No form has a rich text editor.', ['RichEditor::make']],
    'filament-forms::components.toggle_buttons.*' => ['No form has toggle buttons.', ['ToggleButtons::make']],
    'filament-forms::components.repeater.columns.*' => ['The repeater is not drawn as a table.', ['Repeater\TableColumn']],
    'filament-schemas::components.callout.*' => ['Notices are the app\'s own.', ['Callout::make']],
    'filament-schemas::components.wizard.header.*' => ['The one wizard, the authenticator app\'s set-up, hides its header.', ['Wizard::make', 'HasWizard', 'Wizard\Step']],
    'filament-infolists::components.entries.icon.*' => ['No record page has an icon entry.', ['IconEntry::make']],
    'filament::components/badge.actions.delete.*' => ['The only badges with a remove button, a list\'s filters, name it themselves.', ['deleteButton']],

    // Lists and charts.
    'filament-query-builder::query-builder.*' => ['No list has the query builder.', ['QueryBuilder']],
    'filament-tables::table.column_manager.position*' => ['Columns are shown and hidden, never moved.', ['reorderableColumns']],
    'filament-tables::table.column_manager.reordered*' => ['Columns are shown and hidden, never moved.', ['reorderableColumns']],
    'filament-tables::table.column_manager.actions.move_*' => ['Columns are shown and hidden, never moved.', ['reorderableColumns']],
    'filament-tables::table.column_manager.actions.reorder.*' => ['Columns are shown and hidden, never moved.', ['reorderableColumns']],
    'filament-tables::table.columns.editable.*' => ['No value is changed in its list.', ['CheckboxColumn', 'SelectColumn', 'TextInputColumn', 'ToggleColumn']],
    'filament-tables::table.columns.select.*' => ['No value is changed in its list.', ['SelectColumn']],
    'filament-tables::table.actions.reorder_record.*' => ['No list is put in order by hand.', ['->reorderable(']],
    'filament-tables::table.actions.move_record_*' => ['No list is put in order by hand.', ['->reorderable(']],
    'filament-tables::table.reordering.*' => ['No list is put in order by hand.', ['->reorderable(']],
    'filament-tables::table.actions.toggle_record_content.*' => ['No row has a part that folds.', ['Layout\Panel']],
    'filament-widgets::chart.filter.*' => ['No chart has a filter.', ['getFilters(']],
    'filament-widgets::chart.filters.*' => ['No chart has a filter form.', ['HasFiltersForm']],
];

afterEach(fn () => app()->setLocale('en'));

/**
 * Every text of the Filament packages as the console reads it, lang/vendor included.
 *
 * @return array<string, array{en: string, ur: string|null}> "package::group.key" => its English and its Urdu
 */
function panelWords(): array
{
    $loader = app('translator')->getLoader();
    $words = [];
    foreach ($loader->namespaces() as $package => $path) {
        if (! str_starts_with($package, 'filament')) {
            continue;
        }
        foreach (Finder::create()->files()->in("{$path}/en")->name('*.php') as $file) {
            $group = Str::beforeLast(str_replace('\\', '/', $file->getRelativePathname()), '.php');
            $urdu = Arr::dot($loader->load('ur', $group, $package));
            foreach (Arr::dot($loader->load('en', $group, $package)) as $key => $line) {
                if (is_string($line) && $line !== '') {
                    $words["{$package}::{$group}.{$key}"] = ['en' => $line, 'ur' => is_string($urdu[$key] ?? null) ? $urdu[$key] : null];
                }
            }
        }
    }

    return $words;
}

/**
 * The texts with no Urdu: no line at all, or a line without one Urdu letter (the English again).
 *
 * @return list<string>
 */
function panelWordsWithoutUrdu(): array
{
    return array_keys(array_filter(panelWords(), fn (array $line): bool => preg_match('/\p{Arabic}/u', (string) $line['ur']) !== 1));
}

/** The code of the customer's panel: its pages, lists, forms and views, without the admin panel's. */
function panelCode(): string
{
    $files = Finder::create()->files()->name('*.php')->exclude(['Admin', 'admin'])
        ->in([app_path('Filament'), app_path('Livewire'), resource_path('views/filament'), resource_path('views/livewire')]);
    $code = (string) file_get_contents(app_path('Providers/Filament/AppPanelProvider.php'));
    foreach ($files as $file) {
        $code .= "\n".$file->getContents();
    }

    return $code;
}

it('has Urdu for every Filament text the customer\'s panel can show', function () {
    expect(count(panelWords()))->toBeGreaterThan(900);

    $missing = array_filter(panelWordsWithoutUrdu(), fn (string $key): bool => ! Str::is(array_keys(PANEL_WORDS_WITHOUT_URDU), $key));

    expect(array_values($missing))->toBe([], 'no Urdu in lang/vendor/<package>/ur, and no reason in the list');
});

it('lists no text that has its Urdu or is gone', function () {
    $without = panelWordsWithoutUrdu();
    $idle = array_filter(array_keys(PANEL_WORDS_WITHOUT_URDU), fn (string $pattern): bool => array_filter($without, fn (string $key): bool => Str::is($pattern, $key)) === []);

    expect(array_values($idle))->toBe([], 'take it off the list');
});

it('lists no text of a part the customer\'s panel uses', function () {
    $code = panelCode();
    $used = [];
    foreach (PANEL_WORDS_WITHOUT_URDU as $pattern => [$reason, $signs]) {
        expect($reason)->not->toBe('', $pattern);
        foreach ($signs as $sign) {
            if (str_contains($code, $sign)) {
                $used[] = "{$pattern}: {$sign}";
            }
        }
    }
    expect($used)->toBe([], 'the panel uses it now: write its Urdu');

    // The reasons that no single word of the code shows.
    $panel = Filament::getPanel('app');
    expect($panel->isMultiFactorAuthenticationRequired())->toBeFalse()
        ->and($panel->hasTenancy())->toBeFalse()
        ->and($panel->getSidebarLivewireComponent())->toBe(Sidebar::class)
        ->and($panel->getTopbarLivewireComponent())->toBe(Topbar::class)
        ->and($panel->getDatabaseNotificationsLivewireComponent())->toBe(ActivityBell::class);
});

it('keeps every placeholder, plural part and tag of the English in the Urdu', function () {
    $parts = function (string $line): array {
        preg_match_all('/<[^>]+>/', $line, $tags);
        preg_match_all('/:[a-zA-Z_]+/', (string) preg_replace('/<[^>]+>/', '', $line), $names);
        preg_match_all('/(?:^|\|)\s*(\{[^}]*\}|\[[^\]]*\])/', $line, $counts);
        $names = array_unique($names[0]);
        sort($names);

        return ['placeholders' => $names, 'plural parts' => substr_count($line, '|') + 1, 'counts' => $counts[1], 'tags' => $tags[0]];
    };
    $wrong = [];
    foreach (panelWords() as $key => $line) {
        if ($line['ur'] !== null && $parts($line['ur']) !== $parts($line['en'])) {
            $wrong[$key] = $line['ur'];
        }
    }

    expect($wrong)->toBe([]);
});

it('says a project\'s edit page in Urdu', function () {
    foreach (InterfaceFlags::UI_V2 as $flag) { // the console reads Urdu in its new frame
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    Filament::setCurrentPanel('app');
    $owner = Fx::user(['name' => 'Bilal Qureshi']);
    $owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $project = Fx::client($owner, 'Acme Holdings');

    $html = (string) $this->actingAs($owner->fresh(), 'web')->get(ClientResource::getUrl('edit', ['record' => $project]))->assertOk()->getContent();
    // What a person reads or hears: the text and the attributes, not the page's own code.
    $html = (string) preg_replace('~<(script|style)\b.*?</\1>|<!--.*?-->~s', '', $html);

    expect($html)->toContain('lang="ur"')
        ->toContain('تبدیلیاں محفوظ کریں')
        ->toContain('منسوخ کریں')
        ->toContain('Acme Holdings')
        ->toContain(' میں ترمیم کریں')
        ->not->toContain('Save changes')
        ->not->toContain('Edit ')
        ->not->toMatch('/>\s*(Cancel|Edit|Loading\.\.\.)\s*</');
});

it('gives every list of the customer\'s panel a name in Urdu for a screen reader', function () {
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::LIVE_ASSIST, InterfaceFlags::CA_NAMES] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    Filament::setCurrentPanel('app');
    $owner = Fx::user(['name' => 'Bilal Qureshi']);
    $owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $this->actingAs($owner->fresh(), 'web');
    app()->setLocale('ur');
    $lists = array_filter([...Filament::getPanel('app')->getPages(), ListDevices::class, ListCaptureSessions::class], fn (string $page): bool => is_subclass_of($page, HasTable::class));
    expect(count($lists))->toBeGreaterThanOrEqual(11);

    $names = [];
    foreach ($lists as $page) {
        $table = Livewire::test($page)->instance()->getTable();
        // As Filament writes it on the table: its heading, else what its rows are called.
        $names[class_basename($page)] = trim(strip_tags((string) $table->getHeading())) ?: $table->getPluralModelLabel();
    }
    expect(array_filter($names, fn (string $name): bool => preg_match('/\p{Latin}/u', $name) === 1 || preg_match('/\p{Arabic}/u', $name) !== 1))->toBe([]);
});
