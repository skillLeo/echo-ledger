<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Filament\Pages\RequestLinksPage;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Livewire\Shell\Sidebar;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\SessionOpen;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The sidebar's menus as the apps have them (bugs/PARITY.md, web rows): Unread's Mark all as read and Audio only's
 * Transcribe all… on the Library's places, and a project's Instructions & memory…, Request files… and Members….
 */

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user();
    $this->device = Fx::device($this->owner);
    $this->project = Fx::client($this->owner, 'Acme Holdings');
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

/** A recording with its audio and no transcript: one Audio only lists. */
function sidebarMenusAudioOnly(object $test, string $title): CaptureSession
{
    $session = Fx::session($test->owner, $test->device, ['title' => $title, 'status' => SessionStatus::Completed, 'duration_ms' => 60_000]);
    Fx::readyRecording($session, 'audio of '.$title);

    return $session;
}

it('gives Unread and Audio only their menus while they list something, and the other places Open alone', function () {
    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
    expect($html)->toContain('data-v2-object="place" data-v2-object-id="unread" data-v2-object-not="view.markAllRead view.transcribeAll"');

    $done = Fx::session($this->owner, $this->device, ['title' => 'Kick-off', 'status' => SessionStatus::Completed]);
    Fx::transcript($done);
    sidebarMenusAudioOnly($this, 'Supplier call');

    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
    expect($html)->toContain('data-v2-object="place" data-v2-object-id="unread" data-v2-object-not="view.transcribeAll"')
        ->toContain('data-v2-object="place" data-v2-object-id="audio_only" data-v2-object-not="view.markAllRead"')
        ->toContain('data-v2-object="place" data-v2-object-id="important" data-v2-object-not="view.markAllRead view.transcribeAll"');
    preg_match('~<script type="application/json" data-v2-object-menus>(.*?)</script>~s', $html, $m);
    expect(json_decode($m[1], true)['runnable']['place'])->toBe(['place.open', 'view.markAllRead', 'view.transcribeAll']);
});

it('marks every recording Unread lists as read from its menu, and only the person\'s own', function () {
    $one = Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed]);
    $two = Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed]);
    $read = Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed]);
    SessionOpen::mark($read->id, $this->owner->id);
    $theirs = Fx::session(Fx::user(), null, ['status' => SessionStatus::Completed]);

    Livewire::test(Sidebar::class)->call('objectAction', 'place', 'view.markAllRead', 'important');
    expect(SessionOpen::query()->where('user_id', $this->owner->id)->count())->toBe(1);

    Livewire::test(Sidebar::class)->call('objectAction', 'place', 'view.markAllRead', 'unread')
        ->assertNotified('Marked 2 recordings as read')->assertDispatched('el-library-changed');
    expect(SessionOpen::query()->where('user_id', $this->owner->id)->pluck('capture_session_id')->sort()->values()->all())
        ->toBe(collect([$one->id, $two->id, $read->id])->sort()->values()->all())
        ->and(SessionOpen::query()->where('capture_session_id', $theirs->id)->exists())->toBeFalse();
});

it('opens Transcribe all… from Audio only\'s menu, asking first with the count and minutes, then starts them', function () {
    Plan::query()->where('key', 'pro')->update(['monthly_minutes' => 120]);
    Workspace::query()->whereKey($this->owner->current_workspace_id)->update(['plan_id' => Plan::query()->where('key', 'pro')->value('id'), 'plan_expires_at' => now()->addDays(30)]);
    app(Entitlements::class)->forget();
    Queue::fake();
    $first = sidebarMenusAudioOnly($this, 'Supplier call');
    $second = sidebarMenusAudioOnly($this, 'Freight quote');

    Livewire::test(Sidebar::class)->call('objectAction', 'place', 'view.transcribeAll', 'audio_only')
        ->assertRedirect(CaptureSessionResource::getUrl('index', ['tab' => 'audio_only', 'action' => 'transcribeAll']));

    // The address it opens mounts the action (Filament's ?action=, as the page's first update does it).
    Livewire::withQueryParams(['tab' => 'audio_only', 'action' => 'transcribeAll'])->test(ListCaptureSessions::class)->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', 'transcribeAll')
        ->assertMountedActionModalSee(['Transcribe 2 recordings?', 'About 4 minutes of the 120 minutes left this month.'])
        ->callMountedAction()->assertNotified('Transcribing 2 recordings');
    expect(Queue::pushed(CallQueuedClosure::class)->count())->toBe(2);
});

it('runs no place menu and offers no Transcribe all… in a read-only console', function () {
    $team = Workspace::query()->findOrFail($this->owner->current_workspace_id);
    $member = Fx::user();
    app(Workspaces::class)->addMember($team, $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $team->id, 'consent_seen_at' => now()])->save();
    Fx::session($member, null, ['workspace_id' => $team->id, 'status' => SessionStatus::Completed]);
    $this->actingAs($member->fresh(), 'web');

    Livewire::test(Sidebar::class)->call('objectAction', 'place', 'view.markAllRead', 'unread')
        ->call('objectAction', 'place', 'view.transcribeAll', 'audio_only')->assertNoRedirect();
    expect(SessionOpen::query()->where('user_id', $member->id)->exists())->toBeFalse();
    Livewire::test(ListCaptureSessions::class)->assertActionHidden('transcribeAll');
});

it('opens a project\'s Instructions & memory, Request files… with the project chosen, and Members…', function () {
    $sidebar = fn (string $action) => Livewire::test(Sidebar::class)->call('objectAction', 'project', $action, (string) $this->project->id);

    $sidebar('project.instructions')->assertRedirect(ClientResource::getUrl('view', ['record' => $this->project->id, 'tab' => 'overview']));
    $sidebar('project.requestFiles')->assertRedirect(RequestLinksPage::getUrl(['action' => 'create', 'actionArguments' => ['project' => $this->project->id]]));
    $sidebar('project.members')->assertRedirect(ClientResource::getUrl('view', ['record' => $this->project->id, 'tab' => 'members']));

    // The addresses they open mount their actions (Filament's ?action=, as each page's first update does it).
    Livewire::withQueryParams(['action' => 'create', 'actionArguments' => ['project' => (string) $this->project->id]])->test(RequestLinksPage::class)->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', 'create')->assertSchemaStateSet(['client_id' => (string) $this->project->id]);
    Livewire::withQueryParams(['tab' => 'members'])->test(ViewClient::class, ['record' => $this->project->id])->assertSet('tab', 'members');

    // Without the new look the page has no Members tab: Members… opens the Sent to sheet, as before.
    app(InterfaceFlags::class)->set('ui_v2.library', false, 0, [], [], 'off');
    $sidebar('project.members')->assertRedirect(ClientResource::getUrl('view', ['record' => $this->project->id, 'action' => 'sentTo']));
    Livewire::withQueryParams(['action' => 'sentTo'])->test(ViewClient::class, ['record' => $this->project->id])->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', 'sentTo');

    // Another person's project: nothing opens, and its id chooses nothing.
    $theirs = Fx::client(Fx::user(), 'Theirs');
    Livewire::test(Sidebar::class)->call('objectAction', 'project', 'project.requestFiles', (string) $theirs->id)->assertNoRedirect();
    Livewire::withQueryParams(['action' => 'create', 'actionArguments' => ['project' => (string) $theirs->id]])->test(RequestLinksPage::class)->call('mountDefaultActions')
        ->assertSchemaStateSet(['client_id' => null]);
});

it('lets Members… (the Sent to sheet) send to a teammate from its own footer, as its empty line says (BW-39)', function () {
    $page = Livewire::withQueryParams(['action' => 'sentTo'])->test(ViewClient::class, ['record' => $this->project->id])->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', 'sentTo')
        ->assertActionVisible('sendTeammate');
    expect($page->instance()->getAction([['name' => 'sentTo'], ['name' => 'sendTeammate']])?->getLabel())->toBe('Send to a teammate');

    // It opens the page's own Send to a teammate in the sheet's place.
    $page->callAction('sendTeammate')->assertActionMounted('send')->assertCount('mountedActions', 1);

    // The same sheet on a recording's page.
    $session = Fx::session($this->owner, $this->device, ['title' => 'Kick-off', 'status' => SessionStatus::Completed]);
    Livewire::test(ViewCaptureSession::class, ['record' => $session->id])->mountAction('sentTo')->assertActionVisible('sendTeammate')
        ->callAction('sendTeammate')->assertActionMounted('send')->assertCount('mountedActions', 1);
});

it('builds the place menu as the apps do (the Node test of the menu)', function () {
    $result = Process::path(base_path())->timeout(60)->run(['node', '--test', 'tests/js/context-menu-core.test.mjs']);
    expect($result->successful())->toBeTrue($result->output().$result->errorOutput());
})->skip(fn (): bool => trim((string) shell_exec('command -v node')) === '', 'Node is not installed here');
