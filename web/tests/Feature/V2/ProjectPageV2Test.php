<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\ProjectPageV2;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Models\ClientBrief;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\FilingRule;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A project's page in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 3; the apps' ProjectOverview and
 * ProjectSettings) on the web console: its mark and name (a button that renames it), the card's line, Request files,
 * Share and Record here; the tabs Overview, Recordings, Files, Ask, Memory & instructions, Members and Settings,
 * where the filing rules and keeping now are. The Overview lists its newest recordings with View all, an Ask
 * box, its summary while its AI is on, and three first steps while it holds nothing.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00', 'UTC'));
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user(['name' => 'Bilal Qureshi']);
    $this->device = Fx::device($this->owner, ['name' => 'Galaxy S25']);
    $this->acme = Fx::client($this->owner, 'Acme Holdings');
    $this->folder = Fx::client($this->owner, 'Invoices');
    $this->folder->forceFill(['parent_id' => $this->acme->id])->save();
    $this->empty = Fx::client($this->owner, 'Fresh start');
    foreach (range(1, 6) as $n) {
        Fx::session($this->owner, $this->device, ['title' => "Acme call {$n}", 'source_app' => SourceApp::WhatsApp, 'client_id' => $this->acme->id, 'started_at' => now()->subDays($n)]);
    }
    Fx::session($this->owner, $this->device, ['title' => 'Invoice call', 'source_app' => SourceApp::PhoneCall, 'client_id' => $this->folder->id, 'started_at' => now()->subHour()]);
    ClientFile::query()->create(['workspace_id' => $this->acme->workspace_id, 'user_id' => $this->owner->id, 'client_id' => $this->acme->id, 'name' => 'Scope.pdf',
        'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready']);
    Filament::setCurrentPanel('app');
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->page = function (string $url): string {
        app('auth')->forgetGuards();
        SettingsContext::forget();

        return projectPageRead((string) $this->actingAs($this->owner->fresh(), 'web')->get($url)->assertOk()->getContent());
    };
});

/** A page as read: without Livewire's block markers and the direction marks around names, its entities decoded. */
function projectPageRead(string $html): string
{
    return html_entity_decode((string) preg_replace(['/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/', '/[\x{2066}-\x{2069}]/u'], '', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** The tabs' names, in order. */
function projectPageTabs(string $html): array
{
    preg_match_all('~<button type="button" role="tab" id="tab-([a-z]+)"~', $html, $m);

    return $m[1];
}

it('draws the mark, the name to rename, the card\'s line and Request files, Share and Record here', function () {
    $html = ($this->page)('/app/clients/'.$this->acme->id);

    expect($html)->toContain('class="v2-pp-head"')->toMatch('~v2-project-icon v2-project-icon--lg~')
        ->toMatch('~<button type="button" class="v2-pp-name" wire:click="mountAction\(\'renameProject\'\)" title="Rename" data-project-rename><bdi dir="auto">Acme Holdings</bdi></button>~')
        // Its folder's call and its file counted, as on its card.
        ->toContain('7 recordings · 1 file · Last call Dec 24')
        ->toContain('data-project-request')->toContain('data-project-record')
        ->toContain('/app/upload?record=1&project='.$this->acme->id);
});

it('has Copy for AI in the project menu, as the desktop: the brief, memory and call notes copied, and said', function () {
    $html = ($this->page)('/app/clients/'.$this->acme->id);
    expect($html)->toContain('data-project-copy-ai')->toContain('Copy for AI')
        ->toContain('await navigator.clipboard.writeText(await $wire.bundle())');

    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])
        ->call('copiedForAi', true)->assertNotified('Copied to the clipboard')
        ->call('copiedForAi', false)->assertNotified('Copy failed');
});

it('has the apps\' seven tabs, Overview, Recordings, Files, Ask, Memory & instructions, Members and Settings; Rules opens Settings, Screens Recordings', function () {
    expect(projectPageTabs(($this->page)('/app/clients/'.$this->acme->id)))
        ->toBe(['overview', 'recordings', 'files', 'ask', 'memory', 'members', 'settings'])
        ->and(($this->page)('/app/clients/'.$this->acme->id.'?tab=rules'))->toContain('data-project-settings')->toContain('Filing rules')
        ->and(($this->page)('/app/clients/'.$this->acme->id.'?tab=screens'))->toContain('aria-selected="true"')->toContain('id="panel-recordings"')
        ->and(($this->page)('/app/clients/'.$this->acme->id.'?tab=memory'))->toContain('AI notes')->toContain('Copy for AI');
});

it('lists the five newest recordings, its folder\'s included, with View all, and the Ask box', function () {
    $html = ($this->page)('/app/clients/'.$this->acme->id);

    preg_match_all('~data-recent="[^"]+">.*?<bdi>(.*?)</bdi>~s', $html, $m);
    expect($m[1])->toBe(['Invoice call', 'Acme call 1', 'Acme call 2', 'Acme call 3', 'Acme call 4'])
        ->and($html)->toContain('View all 7')->toContain('data-project-ask')->toContain('placeholder="Ask anything about this project"')
        ->not->toContain('data-project-steps')
        // No AI set up here: no summary.
        ->not->toContain('data-project-summary');

    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])
        ->call('viewAllRecordings')->assertSet('tab', 'recordings')->assertSet('withFolders', true)
        ->set('tab', 'overview')->set('question', 'x')->call('askFromOverview')->assertSet('tab', 'ask');
});

it('shows three first steps while a project holds nothing', function () {
    $html = ($this->page)('/app/clients/'.$this->empty->id);

    expect($html)->toContain('data-project-steps')->toContain('data-step="record"')->toContain('data-step="rule"')
        ->toContain('A call or meeting you record goes straight into Fresh start.')
        ->not->toContain('data-project-recent')->not->toContain('data-project-ask');

    // A project made with Auto-file calls from has its rule already: no step to add one.
    FilingRule::query()->create(['workspace_id' => $this->empty->workspace_id, 'user_id' => $this->owner->id, 'client_id' => $this->empty->id,
        'kind' => 'contact', 'value' => '+92 300 1234567', 'match_value' => 'phone:923001234567']);
    expect(($this->page)('/app/clients/'.$this->empty->id))->toContain('data-step="record"')->not->toContain('data-step="rule"');
});

it('groups the Recordings tab under Today, Yesterday, This week and Earlier, as the apps', function () {
    Fx::session($this->owner, $this->device, ['title' => 'Acme today', 'source_app' => SourceApp::Zoom, 'client_id' => $this->acme->id, 'started_at' => now()->subHours(2)]);
    Fx::session($this->owner, $this->device, ['title' => 'Acme in November', 'source_app' => SourceApp::Zoom, 'client_id' => $this->acme->id, 'started_at' => now()->subDays(30)]);
    $html = ($this->page)('/app/clients/'.$this->acme->id.'?tab=recordings');

    preg_match_all('~data-period="([a-z]+)"\s*>\s*<h3 class="el-row-day">(.*?)</h3>~s', $html, $m);
    expect($m[1])->toBe(['today', 'yesterday', 'week', 'earlier'])->and($m[2])->toBe(['Today', 'Yesterday', 'This week', 'Earlier'])
        // Oldest first: the same groups the other way round.
        ->and(preg_match_all('~data-period="([a-z]+)"~', ($this->page)('/app/clients/'.$this->acme->id.'?tab=recordings&sort=oldest'), $o))->toBe(4)
        ->and($o[1])->toBe(['earlier', 'week', 'yesterday', 'today'])
        // By title: one list, without headings, as before.
        ->and(($this->page)('/app/clients/'.$this->acme->id.'?tab=recordings&sort=title'))->not->toContain('data-period')->not->toContain('el-row-day');

    // By calendar days in the person's time zone (Asia/Karachi: 20:00 now), as the apps' dayGroup counts them.
    $this->owner->forceFill(['timezone' => 'Asia/Karachi'])->save();
    $this->actingAs($this->owner->fresh(), 'web');
    $at = fn (string $local): Carbon => Carbon::parse($local, 'Asia/Karachi');
    expect(ProjectPageV2::period($at('2026-12-24 00:05')))->toBe('today')
        ->and(ProjectPageV2::period($at('2026-12-23 23:55')))->toBe('yesterday')
        ->and(ProjectPageV2::period($at('2026-12-22 12:00')))->toBe('week')
        ->and(ProjectPageV2::period($at('2026-12-18 00:00')))->toBe('week')
        ->and(ProjectPageV2::period($at('2026-12-17 23:59')))->toBe('earlier')
        ->and(ProjectPageV2::period($at('2026-12-25 09:00')))->toBe('today');
});

it('says the Recordings tab\'s groups in Urdu, and keeps the day headings with the flag off', function () {
    Shell::remember($this->owner, 'app_language', 'ur');
    preg_match_all('~<h3 class="el-row-day">(.*?)</h3>~s', ($this->page)('/app/clients/'.$this->acme->id.'?tab=recordings'), $m);
    expect($m[1])->toBe(['کل', 'اس ہفتے']);

    Shell::remember($this->owner, 'app_language', 'en');
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, false, 0, [], [], 'off');
    $html = ($this->page)('/app/clients/'.$this->acme->id.'?tab=recordings');
    preg_match_all('~<h3 class="el-row-day">(.*?)</h3>~s', $html, $m);
    expect($html)->not->toContain('data-period')->and($m[1])->toHaveCount(6)->and($m[1][0])->toBe('Yesterday');
});

it('makes the summary from the brief\'s goal and the memory\'s open questions and decisions', function () {
    $brief = new ClientBrief(['sections' => ['goal' => '  Launch the shop in March  '] + ClientBrief::emptySections()]);
    $memory = collect([
        new ClientMemoryItem(['kind' => 'question', 'text' => 'Who signs the contract?', 'happened_on' => '2026-12-20', 'pinned' => false]),
        new ClientMemoryItem(['kind' => 'question', 'text' => 'Which courier?', 'happened_on' => '2026-12-10', 'pinned' => true]),
        new ClientMemoryItem(['kind' => 'decision', 'text' => 'Pay in two parts', 'happened_on' => '2026-12-22', 'pinned' => false]),
        new ClientMemoryItem(['kind' => 'scope', 'text' => 'Not shown', 'happened_on' => '2026-12-22', 'pinned' => false]),
    ]);

    expect(ProjectPageV2::summary($brief, $memory))->toBe(['what' => 'Launch the shop in March', 'open' => ['Which courier?', 'Who signs the contract?'], 'decisions' => ['Pay in two parts']])
        ->and(ProjectPageV2::summary(null, collect()))->toBeNull();
});

it('keeps the recordings forever from Settings, with the filing rules there', function () {
    $html = ($this->page)('/app/clients/'.$this->acme->id.'?tab=settings');
    expect($html)->toContain('data-settings-forever')->toContain('aria-checked="false"')->toContain('Add a rule')->toContain('data-settings-delete');

    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])->call('toggleKeepForever');
    expect($this->acme->fresh()->keep_forever)->toBeTrue();
});

it('shows the project\'s line under its name, then its counts, as the desktop\'s header', function () {
    expect(($this->page)('/app/clients/'.$this->acme->id))->toContain('<span class="v2-pp-line" data-project-line>7 recordings')
        ->not->toContain('data-project-description');

    $this->acme->forceFill(['description' => 'Cotton lawn exports to Rotterdam'])->save();
    expect(($this->page)('/app/clients/'.$this->acme->id))
        ->toContain('<span class="v2-pp-desc" dir="auto" data-project-description>Cotton lawn exports to Rotterdam</span><span class="v2-pp-line" data-project-line>7 recordings');
});

it('saves the name, the line and the colour in one change from Settings; an empty name says so; a colour never chosen stays so', function () {
    $html = ($this->page)('/app/clients/'.$this->acme->id.'?tab=settings');
    expect($html)->toContain('data-settings-form')->toContain('data-project-look')->toContain('wire:model="settingsName"')
        ->toContain('What is this project?')->toContain('data-settings-save')->not->toContain('data-settings-rename');

    $page = Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])->call('setTab', 'settings')
        ->assertSet('settingsName', 'Acme Holdings')->assertSet('settingsColour', '');
    // A rename alone: its colour, never chosen, still follows the name.
    $page->set('settingsName', '  Acme Group ')->call('saveSettings')->assertHasNoErrors()->assertNotified('Saved');
    expect($this->acme->fresh())->name->toBe('Acme Group')->color_token->toBeNull()->description->toBeNull();

    $page->set('settingsDescription', "Cotton lawn\nexports")->set('settingsColour', 'green')->call('saveSettings')->assertHasNoErrors();
    expect($this->acme->fresh())->description->toBe('Cotton lawn exports')->color_token->toBe('green');

    $page->set('settingsName', '   ')->call('saveSettings')->assertHasErrors(['settingsName' => 'required']);
    $page->set('settingsName', 'Fresh start')->call('saveSettings')->assertHasErrors(['settingsName']);
    $page->set('settingsName', 'Acme Group')->set('settingsColour', 'magenta')->call('saveSettings')->assertHasErrors(['settingsColour']);
    $page->set('settingsColour', 'green')->set('settingsDescription', str_repeat('a', 141))->call('saveSettings')->assertHasErrors(['settingsDescription']);
    expect($this->acme->fresh())->name->toBe('Acme Group')->color_token->toBe('green');
});

it('changes the mark\'s colour from the menu\'s Change icon, one of the six the apps draw', function () {
    expect(($this->page)('/app/clients/'.$this->acme->id))->toContain('data-project-change-look')->toContain('Change icon');

    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])
        ->callAction('changeLook', ['color_token' => 'amber'])->assertHasNoActionErrors()->assertNotified('Saved');
    expect($this->acme->fresh()->color_token)->toBe('amber');

    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])->call('saveLook', 'not-a-colour');
    expect($this->acme->fresh()->color_token)->toBe('amber');
    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])->call('saveLook', null);
    expect($this->acme->fresh()->color_token)->toBeNull();
});

it('chooses the project on the Record page that Record here opens, only the person\'s own', function () {
    $html = ($this->page)('/app/upload?record=1&project='.$this->acme->id);
    // The uploader's settings, as @js writes them.
    expect($html)->toContain('\\u0022project\\u0022:\\u0022'.$this->acme->id.'\\u0022')->toContain("clientId: config.project || '',");

    $stranger = Fx::client(Fx::user(), 'Not mine');
    expect(($this->page)('/app/upload?record=1&project='.$stranger->id))->toContain('\\u0022project\\u0022:\\u0022\\u0022');
});

it('keeps the page as it was with the flag off', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, false, 0, [], [], 'off');
    $html = ($this->page)('/app/clients/'.$this->acme->id);

    expect(projectPageTabs($html))->toBe(['overview', 'recordings', 'screens', 'files', 'ask', 'rules', 'members'])
        ->and($html)->not->toContain('v2-pp-head')->not->toContain('data-project-record');
});

it('says the tabs and the Overview in Urdu', function () {
    Shell::remember($this->owner, 'app_language', 'ur');
    $html = ($this->page)('/app/clients/'.$this->acme->id);

    expect($html)->toContain('یادداشت اور ہدایات')->toContain('یہاں ریکارڈ کریں')->toContain('اس پروجیکٹ کے بارے میں کچھ بھی پوچھیں')->toContain('تمام 7 دیکھیں');
});
