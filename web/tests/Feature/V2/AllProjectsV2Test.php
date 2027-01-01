<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Support\AllProjectsV2;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Models\ClientFile;
use App\Services\InterfaceFlags;
use App\Services\Sharing\Teammates;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * All projects in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 2; the desktop's AllProjects.tsx) on the
 * web console: the title's line, Request files and New project, the tabs Your projects, Archived and Shared with me
 * with their counts, the search through every level, Sort (Last activity, Name, Date created) and Grid or List kept
 * for the person, and each project as a card with its mark, name, counts and pin, pinned first, with the project menu.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00', 'UTC'));
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user(['name' => 'Bilal Qureshi']);
    $this->device = Fx::device($this->owner, ['name' => 'Galaxy S25']);
    $this->acme = Fx::client($this->owner, 'Acme Holdings');
    $this->beta = Fx::client($this->owner, 'Beta');
    $this->quiet = Fx::client($this->owner, 'Quiet');
    $this->old = Fx::client($this->owner, 'Old work');
    $this->folder = Fx::client($this->owner, 'Invoices');
    $this->acme->forceFill(['created_at' => now()->subDays(30)])->save();
    $this->beta->forceFill(['pinned' => true, 'created_at' => now()->subDays(20)])->save();
    $this->quiet->forceFill(['created_at' => now()->subDays(2)])->save();
    $this->old->forceFill(['archived_at' => now()->subDay()])->save();
    $this->folder->forceFill(['parent_id' => $this->acme->id])->save();
    // Acme: three calls, the newest an hour ago, and one more in its folder; Quiet: one, ten days ago.
    foreach (range(1, 3) as $n) {
        Fx::session($this->owner, $this->device, ['title' => "Acme call {$n}", 'source_app' => SourceApp::WhatsApp, 'client_id' => $this->acme->id, 'started_at' => now()->subHours($n)]);
    }
    Fx::session($this->owner, $this->device, ['title' => 'Invoice call', 'source_app' => SourceApp::PhoneCall, 'client_id' => $this->folder->id, 'started_at' => now()->subDays(3)]);
    Fx::session($this->owner, $this->device, ['title' => 'Quiet note', 'source_app' => SourceApp::VoiceNote, 'client_id' => $this->quiet->id, 'started_at' => now()->subDays(10)]);
    ClientFile::query()->create(['workspace_id' => $this->acme->workspace_id, 'user_id' => $this->owner->id, 'client_id' => $this->acme->id, 'name' => 'Scope.pdf',
        'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready']);
    Filament::setCurrentPanel('app');
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->page = function (string $url, $who = null): string {
        app('auth')->forgetGuards();
        SettingsContext::forget();

        return allProjectsRead((string) $this->actingAs(($who ?? $this->owner)->fresh(), 'web')->get($url)->assertOk()->getContent());
    };
});

/** A page as read: without Livewire's block markers and the direction marks around names, its entities decoded. */
function allProjectsRead(string $html): string
{
    return html_entity_decode((string) preg_replace(['/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/', '/[\x{2066}-\x{2069}]/u'], '', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** A card's counts line as the page draws it (BW-91): each part kept whole, a no-break space before each dot. */
function allProjectsLine(string ...$parts): string
{
    return 'data-project-line>'.implode("\u{00A0}· ", array_map(fn (string $part): string => '<span class="v2-ap-tile-part">'.$part.'</span>', $parts)).'</span>';
}

/** The names on the cards, in order. */
function allProjectsNames(string $html): array
{
    preg_match_all('~<li class="v2-ap-tile".*?<span class="v2-ap-tile-name" dir="auto">(.*?)</span>~s', $html, $m);

    return array_map(fn (string $n): string => html_entity_decode($n, ENT_QUOTES), $m[1]);
}

it('draws the line, Request files, New project and the three tabs with their counts', function () {
    $html = ($this->page)('/app/clients');

    expect($html)->toContain('data-all-projects="mine"')
        ->toContain("Keep each client's calls, voice notes and files in one place.")
        ->toContain('data-projects-request')->toContain('data-projects-new')
        ->toMatch('~data-projects-tab="mine">Your projects<span class="el-tab-count" aria-label=", 3">3</span>~')
        ->toMatch('~data-projects-tab="archived">Archived<span class="el-tab-count" aria-label=", 1">1</span>~')
        ->toMatch('~data-projects-tab="shared">Shared with me</button>~')
        // The table, its search and its empty state are not drawn with the flag.
        ->not->toContain('class="fi-ta-search-field')->not->toContain('fi-ta-content-grid')->not->toContain('data-first-project');
});

it('puts pinned first, then the latest activity, with each card\'s counts its folders\' included', function () {
    $html = ($this->page)('/app/clients');

    expect(allProjectsNames($html))->toBe(['Beta', 'Acme Holdings', 'Quiet'])
        ->and($html)->toContain(allProjectsLine('4 recordings', '1 file', 'Last call Today'))
        ->toContain(allProjectsLine('1 recording', 'Last call 14 Dec'))
        ->toContain(allProjectsLine('No recordings yet'))
        ->toMatch('~data-v2-object="project" data-v2-object-id="'.$this->beta->id.'" data-v2-object-pinned="1"~')
        ->toContain('data-project-pinned')
        ->toContain('aria-label="More for Acme Holdings"');
});

it('sorts by Name or Date created and shows a grid or a list, kept for the person; anything else is refused', function () {
    Livewire::actingAs($this->owner)->test(ListClients::class)
        ->call('sortProjectsPage', 'created')->call('showProjectsAs', 'list')
        ->call('sortProjectsPage', 'size')->call('showProjectsAs', 'cards');

    expect(Shell::preferences($this->owner->fresh()))->toMatchArray(['projects_page_sort' => 'created', 'projects_page_view' => 'list']);
    $html = ($this->page)('/app/clients');
    expect(allProjectsNames($html))->toBe(['Beta', 'Quiet', 'Acme Holdings'])
        ->and($html)->toContain('v2-ap-tiles v2-ap-tiles--list')
        ->toMatch('~aria-checked="true"\s+wire:click="sortProjectsPage\(\'created\'\)"~')
        ->toMatch('~aria-pressed="true" wire:click="showProjectsAs\(\'list\'\)"~');

    Shell::remember($this->owner->fresh(), 'projects_page_sort', 'name');
    expect(allProjectsNames(($this->page)('/app/clients')))->toBe(['Beta', 'Acme Holdings', 'Quiet']);
});

it('searches every level and says where a folder sits; Archived has its own projects', function () {
    $search = allProjectsRead(Livewire::actingAs($this->owner)->test(ListClients::class)->set('find', 'invo')->html());
    expect(allProjectsNames($search))->toBe(['Invoices'])->and($search)->toContain('data-project-context>In Acme Holdings</span>');

    $none = allProjectsRead(Livewire::actingAs($this->owner)->test(ListClients::class)->set('find', 'zebra')->html());
    expect(allProjectsNames($none))->toBe([])->and($none)->toContain('data-projects-empty="search"')->toContain('No project matches');

    $archived = ($this->page)('/app/clients?show=archived');
    expect(allProjectsNames($archived))->toBe(['Old work'])->and($archived)->toContain('data-all-projects="archived"')
        ->toMatch('~data-v2-object-archived="1"~');
});

it('shows a project\'s line on what it is under its name, and finds a project by it', function () {
    $this->acme->forceFill(['description' => 'An online shop for spare parts'])->save();
    $html = ($this->page)('/app/clients');

    // As the apps' card: under the name, its own words in their own direction; a project with none has no line.
    expect($html)->toMatch('~data-project-tile="'.$this->acme->id.'".*?<span class="v2-ap-tile-description" dir="auto" data-project-description>An online shop for spare parts</span>\s*<span class="v2-ap-tile-meta" data-project-line>~s')
        ->and(substr_count($html, 'data-project-description'))->toBe(1);

    $found = allProjectsRead(Livewire::actingAs($this->owner)->test(ListClients::class)->set('find', 'spare')->html());
    expect(allProjectsNames($found))->toBe(['Acme Holdings']);
});

it('lists the projects teammates sent in Shared with me', function () {
    $teammate = Fx::user(['name' => 'Sara Khan']);
    $sent = Fx::client($teammate, 'Harbour Freight');
    app(Teammates::class)->send($teammate, $sent, [$this->owner->email], 'For the audit');

    $html = ($this->page)('/app/clients?show=shared');

    expect(allProjectsNames($html))->toBe(['Harbour Freight'])
        ->and($html)->toContain(allProjectsLine('From Sara Khan'))
        // Its note, where the person's own projects show their line on what they are (the apps' card).
        ->toContain('data-project-description>For the audit</span>')
        // Not the person's own: no project menu on it.
        ->not->toContain('data-project-more="shared-')
        ->toMatch('~data-projects-tab="shared">Shared with me<span class="el-tab-count" aria-label=", 1">1</span>~');
});

it('runs the project menu on the person\'s own projects only', function () {
    $stranger = Fx::client(Fx::user(), 'Not mine');
    $page = Livewire::actingAs($this->owner)->test(ListClients::class);

    $page->call('objectAction', 'project', 'project.pin', (string) $this->acme->id)
        ->call('objectAction', 'project', 'project.archive', (string) $this->quiet->id)
        ->call('objectAction', 'project', 'project.pin', (string) $stranger->id)
        ->call('objectAction', 'project', 'project.explode', (string) $this->beta->id);

    expect($this->acme->fresh()->pinned)->toBeTrue()->and($this->quiet->fresh()->archived_at)->not->toBeNull()
        ->and($stranger->fresh()->pinned)->toBeFalse()
        ->and($page->html())->toContain('data-v2-object-menus');
    $page->call('objectAction', 'project', 'project.rename', (string) $this->beta->id)->assertActionMounted(TestAction::make('renameProject')->table($this->beta));
});

it('draws the page\'s dialogs in the page itself, where the table drew them before', function () {
    // The page has no table with the flag on, and Filament draws a page's dialogs with its table: without its own place
    // for them, New project, Create your first project and the project menu's dialogs never opened in the browser.
    // The page's own place (the sidebar's in the frame is its own component's). A mounted dialog comes into it as a
    // partial: the browser checks it opens, the modal tests what it says.
    expect(Livewire::actingAs($this->owner)->test(ListClients::class)->html())->toContain('wire:partial="action-modals"');
    $empty = Livewire::actingAs(Fx::user(['name' => 'Ayesha Malik']))->test(ListClients::class)->html();
    expect($empty)->toContain('data-projects-none')->toContain('wire:partial="action-modals"');
});

it('says what a project is, with Create your first project only, while there is none', function () {
    $newcomer = Fx::user(['name' => 'Ayesha Malik']);
    $html = ($this->page)('/app/clients', $newcomer);

    expect($html)->toContain('data-projects-none')->toContain('data-first-project')->toContain("Keep a client's calls, voice notes and files in one place.")
        ->not->toContain('data-projects-tab=')->not->toContain('data-projects-new')->not->toContain('data-projects-request')
        ->not->toContain("Keep each client's calls, voice notes and files in one place.");

    // On the page, not under a table's header: no table rule above it (nor above a search that finds nothing).
    expect($html)->toMatch('~<div class="fi-ta-empty-state" role="status" data-projects-none>~')
        ->and((string) file_get_contents(resource_path('css/v2/console.css')))
        ->toMatch('~\.v2-ap \.v2-ap-page \.fi-ta-empty-state\[role="status"\] \{\s*border-block-start: 0;\s*\}~');
});

it('keeps the cards as they were with the flag off', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, false, 0, [], [], 'off');

    expect(($this->page)('/app/clients'))->not->toContain('data-all-projects')->not->toContain('data-projects-tab=')->toContain('data-project-card=');
});

it('says the line, the tabs and Sort in Urdu', function () {
    Shell::remember($this->owner, 'app_language', 'ur');
    $html = ($this->page)('/app/clients');

    expect($html)->toContain('ہر کلائنٹ کی کالز، وائس نوٹس اور فائلیں ایک جگہ رکھیں۔')->toContain('آپ کے پروجیکٹس')
        ->toContain('ترتیب: آخری سرگرمی')->toContain('فائلیں منگوائیں')->toContain('پروجیکٹس میں تلاش کریں');
});

it('shows a card\'s whole counts line, wrapping between its parts rather than cut (BW-91)', function () {
    $css = (string) file_get_contents(resource_path('css/v2/console.css'));
    expect($css)->toMatch('~\.v2-ap-tile-meta\[data-project-line\] \{\s*white-space: normal;\s*\}~')
        ->toMatch('~\.v2-ap-tile-part \{\s*white-space: nowrap;\s*\}~');
});

it('makes the counts line from what a card holds', function () {
    expect(AllProjectsV2::line(0, 2, null))->toBe('No recordings yet · 2 files')
        ->and(AllProjectsV2::line(1, 0, '2026-12-24 14:00:00'))->toBe('1 recording · Last call Today')
        ->and(AllProjectsV2::matches('acmé', 'ACME Holdings'))->toBeTrue()
        ->and(AllProjectsV2::matches('zeta', 'ACME Holdings'))->toBeFalse();
});

it('says the last call Today, Yesterday or by its day, as the apps\' card', function () {
    expect(AllProjectsV2::line(2, 0, '2026-12-24 00:10:00'))->toBe('2 recordings · Last call Today')
        ->and(AllProjectsV2::line(2, 0, '2026-12-23 23:50:00'))->toBe('2 recordings · Last call Yesterday')
        ->and(AllProjectsV2::line(2, 0, '2026-12-22 12:00:00'))->toBe('2 recordings · Last call 22 Dec')
        // A year ago to the day: with its year, or it would read like this week's.
        ->and(AllProjectsV2::line(2, 0, '2025-12-24 12:00:00'))->toBe('2 recordings · Last call 24 Dec 2025');

    app()->setLocale('ur');
    expect(AllProjectsV2::line(2, 0, '2026-12-24 14:00:00'))->toContain('آج')
        ->and(AllProjectsV2::line(2, 0, '2026-12-23 14:00:00'))->toContain('کل')
        ->and(AllProjectsV2::line(2, 0, '2026-12-22 14:00:00'))->toContain('22 دسمبر')
        ->and(AllProjectsV2::line(2, 0, '2025-12-24 14:00:00'))->toContain('24 دسمبر 2025');
});

it('counts Today and Yesterday in the person\'s own day, not the site\'s', function () {
    // 15:00 UTC is 20:00 in Karachi; a call at 21:00 UTC the day before was 02:00 there, so today for them.
    $this->owner->forceFill(['timezone' => 'Asia/Karachi'])->save();
    $this->actingAs($this->owner);

    expect(AllProjectsV2::line(1, 0, '2026-12-23 21:00:00'))->toBe('1 recording · Last call Today')
        ->and(AllProjectsV2::line(1, 0, '2026-12-23 12:00:00'))->toBe('1 recording · Last call Yesterday');
});
