<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\Ask;
use App\Filament\Support\CommandPalette;
use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * PARITY 98 on the console: Ctrl / Cmd + K runs the commands of the page itself, as the computer's command list does
 * (System, Light, Dark, the sidebar, the keyboard shortcuts, Sign out), and offers Ask about "…" for what was typed,
 * which opens Ask with the question filled in and asks nothing by itself.
 */
beforeEach(function () {
    Filament::setCurrentPanel('app');
    // The page commands belong to the new shell; the classic console stays as it was.
    app(InterfaceFlags::class)->set('ui_v2.shell', true, 0, [], [], 'everyone');
    app(InterfaceFlags::class)->forget();
});

/** The titles of one category of the palette's answer, as text, with their links. */
function paletteCmdRows(string $query, string $category): array
{
    $rows = app(CommandPalette::class)->getResults($query)->getCategories()[$category] ?? [];

    return array_map(fn (GlobalSearchResult $r): array => [
        html_entity_decode(strip_tags(is_string($r->title) ? $r->title : $r->title->toHtml()), ENT_QUOTES), $r->url,
    ], array_values(is_array($rows) ? $rows : $rows->all()));
}

/** A person with the new shell on, and one project to ask about. */
function paletteCmdAsker(): User
{
    $user = Fx::user();
    app(InterfaceFlags::class)->set('ui_v2.shell', false, 0, [], [$user->id]);
    app(InterfaceFlags::class)->forget();
    Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $user->current_workspace_id, 'name' => 'Bilal Traders']);

    return $user;
}

it('runs the appearance, the sidebar, the keyboard shortcuts and Sign out from the palette, each a link the page runs', function () {
    test()->actingAs(Fx::user(), 'web');

    expect(paletteCmdRows('dark', 'Commands'))->toContain(['Dark · Appearance', '#el-run=theme-dark'])
        ->and(paletteCmdRows('theme', 'Commands'))->toBe([
            ['System · Appearance', '#el-run=theme-system'], ['Light · Appearance', '#el-run=theme-light'], ['Dark · Appearance', '#el-run=theme-dark'],
        ])
        ->and(paletteCmdRows('sidebar', 'Commands'))->toBe([['Hide or show the sidebar · [', '#el-run=sidebar']])
        ->and(paletteCmdRows('shortcuts', 'Commands'))->toBe([['Keyboard shortcuts · ?', '#el-run=shortcuts']])
        ->and(paletteCmdRows('sign out', 'Commands'))->toBe([['Sign out', '#el-run=sign-out']])
        ->and(paletteCmdRows('log out', 'Commands'))->toBe([['Sign out', '#el-run=sign-out']]);
});

it('gives a viewer the page commands too, but still no command that changes anything', function () {
    $owner = Fx::user();
    $viewer = Fx::user();
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), $viewer, WorkspaceRole::Viewer);
    $viewer->forceFill(['current_workspace_id' => $owner->current_workspace_id])->save();
    test()->actingAs($viewer->fresh(), 'web');

    expect(CommandPalette::actions())->toBe([])
        ->and(array_column(paletteCmdRows('o', 'Commands'), 1))->toContain('#el-run=theme-dark', '#el-run=sidebar', '#el-run=shortcuts', '#el-run=sign-out')
        ->and(array_column(paletteCmdRows('new project', 'Commands'), 1))->toBe([]);
});

it('finds the page commands by their Urdu words and by their English', function () {
    test()->actingAs(Fx::user(), 'web');
    App::setLocale('ur');

    expect(array_column(paletteCmdRows('ڈارک', 'Commands'), 1))->toBe(['#el-run=theme-dark'])
        ->and(array_column(paletteCmdRows('dark', 'Commands'), 1))->toBe(['#el-run=theme-dark'])
        ->and(array_column(paletteCmdRows('سائیڈ بار', 'Commands'), 1))->toBe(['#el-run=sidebar']);
});

it('offers Ask about what was typed, which opens Ask with the question filled in', function () {
    test()->actingAs(paletteCmdAsker(), 'web');

    $ask = paletteCmdRows('what did Bilal say about the price?', 'Ask');
    expect($ask)->toHaveCount(1)
        ->and($ask[0][0])->toBe('Ask about “what did Bilal say about the price?”')
        ->and($ask[0][1])->toBe(Ask::getUrl(['q' => 'what did Bilal say about the price?'], panel: 'app'));
    // One letter is not a question yet.
    expect(paletteCmdRows('w', 'Ask'))->toBe([]);
    // In Urdu what was typed stays apart from the sentence around it, whichever way it reads.
    App::setLocale('ur');
    expect(paletteCmdRows('price?', 'Ask')[0][0])->toBe("“\u{2068}price?\u{2069}” کے بارے میں پوچھیں");
});

it('offers no Ask about where there is no Ask page', function () {
    // The classic console: Ask is on a project's own page.
    app(InterfaceFlags::class)->set('ui_v2.shell', false, 0, [], [], 'off');
    app(InterfaceFlags::class)->forget();
    test()->actingAs(Fx::user(), 'web');

    expect(Ask::canAccess())->toBeFalse()
        ->and(paletteCmdRows('what did Bilal say?', 'Ask'))->toBe([]);
});

it('fills in the question from the link but asks nothing until the person presses Ask', function () {
    test()->actingAs(paletteCmdAsker(), 'web');

    Livewire::withQueryParams(['q' => '  what did Bilal say about the price?  '])->test(Ask::class)
        ->assertSet('question', 'what did Bilal say about the price?')
        ->assertSet('answer', null);
    Livewire::withQueryParams(['q' => str_repeat('a', 600)])->test(Ask::class)->assertSet('question', str_repeat('a', 500));
    Livewire::withQueryParams(['q' => ['not', 'a', 'question']])->test(Ask::class)->assertSet('question', '');
    Livewire::test(Ask::class)->assertSet('question', '');
});

it('runs the page commands in the shell\'s script, the sidebar\'s the same as [', function () {
    test()->actingAs(Fx::user(), 'web');

    $html = (string) test()->get('/app')->assertOk()->getContent();
    expect($html)->toContain('.fi-global-search-ctn a[href^="#el-run="]')->toContain('window.elToggleSidebar = () =>')
        ->toContain("new CustomEvent('theme-changed'")->toContain("new CustomEvent('el-help')")->toContain('form.requestSubmit()');
});

it('leaves the classic console as it was: no page commands, and no script for them', function () {
    app(InterfaceFlags::class)->set('ui_v2.shell', false, 0, [], [], 'off');
    app(InterfaceFlags::class)->forget();
    test()->actingAs(Fx::user(), 'web');

    expect(CommandPalette::pageCommands())->toBe([])
        ->and(paletteCmdRows('dark', 'Commands'))->not->toContain(['Dark · Appearance', '#el-run=theme-dark'])
        ->and((string) test()->get('/app')->assertOk()->getContent())->not->toContain('#el-run=')->not->toContain('elToggleSidebar');
});
