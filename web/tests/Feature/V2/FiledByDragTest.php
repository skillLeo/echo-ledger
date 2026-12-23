<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\WorkspaceRole;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Livewire\Shell\Sidebar;
use App\Models\CaptureSession;
use App\Models\FilingRule;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Projects\FilingRules;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The new Library and recording page as the apps have them (bugs/PARITY.md, web rows): the recording page says which
 * contact or rule filed the recording in its project, and the new Library's rows drag onto a project in the sidebar.
 */

beforeEach(function () {
    $this->owner = Fx::user();
    $this->device = Fx::device($this->owner);
    $this->project = Fx::client($this->owner, 'Acme Holdings');
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

/** The recording page's HTML for [$session]. */
function filedByPage(CaptureSession $session): string
{
    return (string) test()->get(CaptureSessionResource::getUrl('view', ['record' => $session->id], panel: 'app'))->assertOk()->getContent();
}

/** A recording without a project, filed by the owner's rules as when it ended. */
function filedByRule(array $attributes): CaptureSession
{
    $session = Fx::session(test()->owner, test()->device, $attributes + ['status' => SessionStatus::Completed]);
    expect(app(FilingRules::class)->apply($session))->toBeTrue();

    return $session->fresh();
}

it('says which title rule or app rule filed a recording, as the apps do', function () {
    app(FilingRules::class)->add($this->project, 'app', SourceApp::WhatsApp->value);
    app(FilingRules::class)->add($this->project, 'title', 'Freight');

    $byTitle = filedByRule(['title' => 'Freight quote for March', 'source_app' => SourceApp::WhatsApp]);
    expect(filedByPage($byTitle))->toContain('data-filed-by')->toContain('Filed by rule: title contains Freight');

    $byApp = filedByRule(['title' => 'Supplier call', 'source_app' => SourceApp::WhatsApp]);
    expect(filedByPage($byApp))->toContain('Filed by rule: from WhatsApp')->not->toContain('title contains');

    // The rule was removed since: the line still says a rule filed it.
    FilingRule::query()->where('client_id', $this->project->id)->get()->each(fn (FilingRule $r) => app(FilingRules::class)->remove($r));
    expect(filedByPage($byApp->fresh()))->toContain('Filed by a rule');
});

it('says a contact filed it when the caller is one of the project\'s contacts', function () {
    $session = Fx::session($this->owner, $this->device, ['client_id' => $this->project->id, 'filed_by' => CaptureSession::FILED_BY_CONTACT, 'status' => SessionStatus::Completed]);

    expect(filedByPage($session))->toContain('Filed by contact: the caller is one of '.e("Acme Holdings's").' contacts');
});

it('shows no Filed by line for a recording moved by hand, one in no project, or on the classic page', function () {
    $byHand = Fx::session($this->owner, $this->device, ['client_id' => $this->project->id, 'filed_by' => CaptureSession::FILED_BY_USER, 'status' => SessionStatus::Completed]);
    $loose = Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed]);
    expect(filedByPage($byHand))->not->toContain('data-filed-by')->not->toContain('Filed by')
        ->and(filedByPage($loose))->not->toContain('data-filed-by');

    app(FilingRules::class)->add($this->project, 'title', 'Freight');
    $byRule = filedByRule(['title' => 'Freight quote']);
    app(InterfaceFlags::class)->set('ui_v2.library', false, 0, [], [], 'off');
    expect(filedByPage($byRule))->not->toContain('data-filed-by')->not->toContain('Filed by rule');
});

it('says the Filed by line in Urdu', function () {
    app(FilingRules::class)->add($this->project, 'title', 'Freight');
    $byRule = filedByRule(['title' => 'Freight quote']);
    $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $this->actingAs($this->owner->fresh(), 'web');

    $html = preg_replace('/[\x{2066}-\x{2069}]/u', '', filedByPage($byRule));
    expect($html)->toContain('قاعدے سے رکھی گئی: عنوان میں Freight ہو')->not->toContain('Filed by rule');
});

it('lets the new Library\'s rows be dragged onto a project in the sidebar, which moves them there', function () {
    $session = Fx::session($this->owner, $this->device, ['title' => 'Supplier call', 'status' => SessionStatus::Completed]);

    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
    expect($html)->toMatch('/<div class="v2-lib-row" data-recording="'.$session->id.'"[^>]*draggable="true"/')
        ->toContain('data-el-drop="project:'.$this->project->id.'"')->toContain('x-on:dragenter="dragPeek(\'projects\')"');

    Livewire::test(Sidebar::class)->call('dropRecordings', 'project:'.$this->project->id, [$session->id])->assertOk()
        ->assertNotified('Moved 1 recording to Acme Holdings');
    expect($session->fresh()->client_id)->toBe($this->project->id);
});

/** [$text] with each of [$values] isolated, as Urdu lines put their :replacements (IsolatingTranslator). */
function filedByIsolated(string $text, string ...$values): string
{
    return str_replace($values, array_map(fn (string $v): string => "\u{2068}{$v}\u{2069}", $values), $text);
}

it('says where dropped recordings went in Urdu', function () {
    $one = Fx::session($this->owner, $this->device);
    $two = Fx::session($this->owner, $this->device);
    app()->setLocale('ur');

    Livewire::test(Sidebar::class)->call('dropRecordings', 'project:'.$this->project->id, [$one->id, $two->id])
        ->assertNotified(filedByIsolated('2 ریکارڈنگز Acme Holdings میں منتقل ہو گئیں', '2', 'Acme Holdings'));
    Livewire::test(Sidebar::class)->call('dropRecordings', 'pinned', [$one->id])->assertNotified(filedByIsolated('1 ریکارڈنگ پن ہو گئی', '1'));
    Livewire::test(Sidebar::class)->call('dropRecordings', 'inbox', [$one->id])->assertNotified(filedByIsolated('1 ریکارڈنگ ان باکس میں منتقل ہو گئی', '1'));
});

it('keeps the small console\'s rows and projects from dragging and dropping', function () {
    $owner = Fx::user();
    $team = Workspace::query()->findOrFail($owner->current_workspace_id);
    $member = Fx::user();
    app(Workspaces::class)->addMember($team, $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $team->id, 'consent_seen_at' => now()])->save();
    $project = Fx::client($member, 'Member project');
    $project->forceFill(['workspace_id' => $team->id])->save();
    $session = Fx::session($member, null, ['workspace_id' => $team->id, 'title' => 'Member call', 'status' => SessionStatus::Completed]);
    $this->actingAs($member->fresh(), 'web');

    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
    expect($html)->toContain('data-recording="'.$session->id.'"')->not->toContain('draggable="true"')->not->toContain('data-el-drop=');
});

it('lets rows be dropped on a project in the new sidebar without the new frame too', function () {
    app(InterfaceFlags::class)->set('ui_v2.library', false, 0, [], [], 'off');

    $html = (string) $this->get('/app')->assertOk()->getContent();
    expect($html)->toContain('data-el-drop="project:'.$this->project->id.'"');
});
