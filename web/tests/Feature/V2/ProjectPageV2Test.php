<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\ProjectPageV2;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Jobs\RefreshClientBriefJob;
use App\Models\ClientBrief;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\FilingRule;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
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
        ->toContain('7 recordings · 1 file · Last call Today')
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

    preg_match_all('~data-recent="[^"]+">.*?<span class="v2-po-rec-title" dir="auto">(.*?)</span>~s', $html, $m);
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

it('shows the server\'s summary while the project\'s AI runs: what it is, its open questions and decisions, a call\'s line linked to its moment', function () {
    Queue::fake();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $call = Fx::session($this->owner, $this->device, ['title' => 'Courier call', 'source_app' => SourceApp::WhatsApp, 'client_id' => $this->acme->id, 'started_at' => now()->subDays(8)]);
    ClientBrief::query()->create(['workspace_id' => $this->acme->workspace_id, 'client_id' => $this->acme->id, 'status' => 'ready',
        'sections' => ['goal' => 'Launch the shop in March'] + ClientBrief::emptySections()]);
    $line = fn (string $kind, string $text, string $on, array $source = ['source_type' => 'user', 'source_id' => null, 'at_ms' => null], bool $pinned = false) => ClientMemoryItem::query()->create(
        ['workspace_id' => $this->acme->workspace_id, 'client_id' => $this->acme->id, 'kind' => $kind, 'text' => $text, 'happened_on' => $on, 'pinned' => $pinned] + $source);
    $line('question', 'Who signs the contract?', '2026-12-20');
    $line('question', 'Which courier?', '2026-12-10', ['source_type' => 'call', 'source_id' => $call->id, 'at_ms' => 75000], true);
    $line('decision', 'Pay in two parts', '2026-12-22');
    $line('scope', 'Not shown', '2026-12-22');

    $html = ($this->page)('/app/clients/'.$this->acme->id);
    $at = CaptureSessionResource::getUrl('view', ['record' => $call->id]).'?t=75000';
    expect($html)->toContain('data-project-summary="ready"')->toContain('<p class="v2-po-what" dir="auto">Launch the shop in March</p>')
        // Pinned first, then the newest; a call's line opens the call at its moment.
        ->toMatch('~data-summary="open">.*?Which courier\?</span>.*?href="'.preg_quote($at, '~').'"[^>]*>From the call at '.preg_quote(ClientWorkspace::clock(75000), '~').'</a>.*?Who signs the contract\?~s')
        ->toMatch('~data-summary="decisions">.*?Pay in two parts</span>\s*<span class="v2-po-line-meta">\s*<time class="v2-po-muted">22 Dec</time>~s')
        ->not->toContain('Not shown')->not->toContain('data-summary-working');

    // The project's AI off: no summary; the recent recordings and the Ask box stay.
    $this->acme->forceFill(['ai_notes' => false])->save();
    expect(($this->page)('/app/clients/'.$this->acme->id))->not->toContain('data-project-summary')->toContain('data-project-recent')->toContain('data-project-ask');
});

it('says the summary is being written while its first brief is, once a day, and refreshes until it is', function () {
    Queue::fake();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    // Scope.pdf is read: something to write a brief from.
    $html = ($this->page)('/app/clients/'.$this->acme->id);

    expect($html)->toContain('data-project-summary="working"')->toContain('data-summary-working')->toContain('Writing the summary. This updates by itself.')
        ->toMatch('~wire:poll\.[0-9a-z]+="refreshWorkspace"~');
    Queue::assertPushed(RefreshClientBriefJob::class, 1);
    // Only one who may write starts it: never a read-only console, never an archived project.
    $this->acme->forceFill(['archived_at' => now()])->save();
    ClientBrief::query()->where('client_id', $this->acme->id)->delete();
    Cache::flush();
    ($this->page)('/app/clients/'.$this->acme->id);
    Queue::assertPushed(RefreshClientBriefJob::class, 1);
});

it('draws the server\'s summary lines with their day and their call, and nothing while it has nothing to say', function () {
    expect(ProjectPageV2::summary(null))->toBeNull()
        ->and(ProjectPageV2::summary(['status' => 'none', 'what_it_is' => null, 'open_items' => [], 'decisions' => []]))->toBeNull()
        ->and(ProjectPageV2::summary(['status' => 'working', 'what_it_is' => null, 'open_items' => [], 'decisions' => []]))
        ->toBe(['status' => 'working', 'what' => null, 'open' => [], 'decisions' => []])
        ->and(ProjectPageV2::summary(['status' => 'ready', 'what_it_is' => 'Shop', 'open_items' => [], 'decisions' => [
            ['id' => 'a', 'text' => 'Old one', 'happened_on' => '2025-11-02', 'source' => ['type' => 'file', 'id' => null, 'at_ms' => null]],
            ['id' => 'b', 'text' => 'Call one', 'happened_on' => null, 'source' => ['type' => 'call', 'id' => 'sess-1', 'at_ms' => null]],
        ]])['decisions'])->sequence(
            fn ($d) => $d->toMatchArray(['text' => 'Old one', 'day' => '2 Nov 2025', 'url' => null, 'from' => null]),
            fn ($d) => $d->toMatchArray(['text' => 'Call one', 'day' => null, 'from' => 'From the call'])->url->toEndWith('/sess-1'),
        );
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

it('saves the icon from Settings, back to the initials with No icon, and takes only one of the 30', function () {
    $this->acme->forceFill(['icon' => 'briefcase'])->save();
    expect(($this->page)('/app/clients/'.$this->acme->id.'?tab=settings'))->toContain('$entangle(\'settingsIcon\')')->toContain('data-icon-choice="briefcase"')
        // The header's mark draws it.
        ->toMatch('~class="v2-project-icon v2-project-icon--lg [^"]*v2-pp-mark[^>]*><svg class="v2-icon"[^>]*data-icon="briefcase"~');

    $page = Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])->call('setTab', 'settings')->assertSet('settingsIcon', 'briefcase');
    $page->set('settingsIcon', 'rocket')->call('saveSettings')->assertHasNoErrors()->assertNotified('Saved');
    expect($this->acme->fresh()->icon)->toBe('rocket');
    $page->set('settingsIcon', '')->call('saveSettings')->assertHasNoErrors();
    expect($this->acme->fresh()->icon)->toBeNull();
    $page->set('settingsIcon', 'cat')->call('saveSettings')->assertHasErrors(['settingsIcon']);
    expect($this->acme->fresh()->icon)->toBeNull();
});

it('changes the icon from the menu\'s Change icon, starting on the project\'s own', function () {
    $this->acme->forceFill(['icon' => 'briefcase', 'color_token' => 'green'])->save();
    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])
        ->mountAction('changeLook')->assertActionDataSet(['icon' => 'briefcase', 'color_token' => 'green'])
        ->setActionData(['icon' => 'rocket'])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Saved');
    expect($this->acme->fresh())->icon->toBe('rocket')->color_token->toBe('green');

    // No icon: its initials again; the colour stays.
    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])->callAction('changeLook', ['icon' => ''])->assertHasNoActionErrors();
    expect($this->acme->fresh())->icon->toBeNull()->color_token->toBe('green');
    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])->call('saveLook', 'green', 'not-an-icon');
    expect($this->acme->fresh()->icon)->toBeNull();
});

it('chooses the project on the Record page that Record here opens, only the person\'s own', function () {
    $html = ($this->page)('/app/upload?record=1&project='.$this->acme->id);
    // The uploader's settings, as @js writes them.
    expect($html)->toContain('\\u0022project\\u0022:\\u0022'.$this->acme->id.'\\u0022')->toContain("clientId: config.project || '',");

    $stranger = Fx::client(Fx::user(), 'Not mine');
    expect(($this->page)('/app/upload?record=1&project='.$stranger->id))->toContain('\\u0022project\\u0022:\\u0022\\u0022');
});

it('keeps Settings\' filing rules in its own cards\' look: one row to add, Add as Save is, none yet one quiet line', function () {
    $html = ($this->page)('/app/clients/'.$this->acme->id.'?tab=settings');
    expect($html)->toContain('data-rule-form')->toMatch('~<button type="submit" class="v2-ps-btn v2-ps-btn--primary" data-rule-add>Add</button>~')
        ->toContain('data-rules-none')->not->toContain('No rules yet')->not->toContain('el-pill-primary');

    Livewire::actingAs($this->owner)->test(ViewClient::class, ['record' => $this->acme->id])
        ->set('ruleKind', 'title')->set('ruleValue', 'Weekly sync')->call('addRule')->assertHasNoErrors();
    $html = ($this->page)('/app/clients/'.$this->acme->id.'?tab=settings');
    expect($html)->toContain('data-rules-list')->toContain('Weekly sync')->not->toContain('data-rules-none');

    // The classic Rules tab, with the flag off, is as it was.
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, false, 0, [], [], 'off');
    expect(($this->page)('/app/clients/'.$this->acme->id.'?tab=rules'))->toContain('el-pill el-pill-primary')->not->toContain('data-rule-form');
});

it('keeps the page as it was with the flag off', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, false, 0, [], [], 'off');
    $html = ($this->page)('/app/clients/'.$this->acme->id);

    expect(projectPageTabs($html))->toBe(['overview', 'recordings', 'screens', 'files', 'ask', 'rules', 'members'])
        ->and($html)->not->toContain('v2-pp-head')->not->toContain('data-project-record')
        // The Recordings tab counts the project's own recordings, as it did; the page has no projects_v2 class.
        ->and($html)->toMatch('~id="tab-recordings"[^>]*>[^<]*<span class="el-tab-count" aria-label=", 6">6</span>~')
        ->and($html)->toContain('<div class="el-workspace"')->not->toContain('v2-pp-page');
});

it('counts its folders\' recordings on the Recordings tab, as its header and View all do', function () {
    $html = ($this->page)('/app/clients/'.$this->acme->id);

    expect($html)->toMatch('~id="tab-recordings"[^>]*>[^<]*<span class="el-tab-count" aria-label=", 7">7</span>~')
        ->toContain('7 recordings')->toContain('View all 7')->toContain('<div class="el-workspace v2-pp-page"');
});

it('says the tabs and the Overview in Urdu', function () {
    Shell::remember($this->owner, 'app_language', 'ur');
    $html = ($this->page)('/app/clients/'.$this->acme->id);

    expect($html)->toContain('یادداشت اور ہدایات')->toContain('یہاں ریکارڈ کریں')->toContain('اس پروجیکٹ کے بارے میں کچھ بھی پوچھیں')->toContain('تمام 7 دیکھیں');
});

it('says the apps of a filing rule in the page\'s language, in Settings and in the Rules tab', function (string $language, string $call, string $note, string $other) {
    foreach ([SourceApp::PhoneCall, SourceApp::VoiceNote, SourceApp::WhatsApp] as $app) {
        FilingRule::query()->create(['workspace_id' => $this->acme->workspace_id, 'user_id' => $this->owner->id, 'client_id' => $this->acme->id, 'kind' => 'app', 'value' => $app->value, 'match_value' => $app->value]);
    }
    app()->setLocale($language);
    $read = fn (string $tab): string => projectPageRead(Livewire::actingAs($this->owner)->withQueryParams(['tab' => $tab])->test(ViewClient::class, ['record' => $this->acme->id])
        ->set('ruleKind', 'app')->html());

    $settings = $read('settings');
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, false, 0, [], [], 'off');
    foreach (['v2-ps-label' => $settings, 'el-row-title' => $read('rules')] as $name => $html) {
        // The rules that are there, then the list to pick from. A brand is called the same in every language.
        foreach ([$call, $note, 'WhatsApp'] as $app) {
            expect($html)->toMatch('~class="'.$name.'"[^>]*>\s*'.preg_quote($app, '~').'\s*<~u');
        }
        foreach ([$call, $note, $other, 'WhatsApp', 'Zoom'] as $app) {
            expect($html)->toMatch('~<option[^>]*>\s*'.preg_quote($app, '~').'\s*</option>~u');
        }
    }
})->with([
    'Urdu' => ['ur', 'فون کال', 'وائس نوٹ', 'دیگر'],
    'English' => ['en', 'Phone call', 'Voice note', 'Other'],
]);
