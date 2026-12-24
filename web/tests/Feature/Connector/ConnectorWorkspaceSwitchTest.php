<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\WorkspaceSettings;
use App\Models\AuditEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\WebProof;
use App\Services\Sharing\Teammates;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/connector_helpers.php';

/*
 * docs/API.md "Claude and ChatGPT connector": a workspace's owner can turn AI apps off for the others in it
 * (Workspace › AI apps). Then the consent page gives the reason instead of Allow, and every tool answers it, also for a
 * connection made before. The owner's own connections keep working.
 */

beforeEach(function () {
    connectorKeys();
    Mail::fake();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->owner = Fx::user(['name' => 'Imran Qureshi']);
    $this->team = Workspace::query()->findOrFail($this->owner->current_workspace_id);
    $this->mate = Fx::user(['name' => 'Sana Malik']);
    app(Workspaces::class)->addMember($this->team, $this->mate);
    app(Workspaces::class)->switchTo($this->mate, $this->team);
});

const WORKSPACE_SWITCH_OFF = 'Your workspace owner turned off AI apps.';

function workspaceSwitchSet(object $test, User $by, bool $on): void
{
    $test->actingAs($by->fresh(), 'web');
    Livewire::test(WorkspaceSettings::class)->callAction('aiApps', ['ai_apps' => $on])->assertHasNoActionErrors();
}

it('lets the owner turn AI apps off for the others, and on again, in the audit log each time', function () {
    expect($this->team->fresh()->ai_apps)->toBeTrue();

    workspaceSwitchSet($this, $this->owner, false);
    expect($this->team->fresh()->ai_apps)->toBeFalse();
    workspaceSwitchSet($this, $this->owner, true);
    expect($this->team->fresh()->ai_apps)->toBeTrue()
        ->and(AuditEvent::query()->where('event', 'workspace_ai_apps')->where(['subject_type' => 'workspace', 'subject_id' => (string) $this->team->id])->orderBy('id')->pluck('summary')->all())
        ->toBe(['AI apps turned off for the members of '.$this->team->name, 'AI apps turned on for the members of '.$this->team->name]);
});

it('shows the switch to the owner only', function (WorkspaceRole $role) {
    app(Workspaces::class)->setRole($this->team, $this->mate, $role);
    $this->actingAs($this->mate->fresh(), 'web');

    Livewire::test(WorkspaceSettings::class)->assertActionHidden('aiApps');
    expect($this->team->fresh()->ai_apps)->toBeTrue();
})->with([WorkspaceRole::Admin, WorkspaceRole::Member, WorkspaceRole::Viewer]);

it('stops a member\'s connection made before, and starts it again when the owner turns AI apps back on', function () {
    $connected = connectorConnect($this, $this->mate);
    expect(connectorTool($this, $connected['access'], 'list_recent'))->toMatchArray(['error' => false]);

    $this->team->forceFill(['ai_apps' => false])->save();
    expect(connectorTool($this, $connected['access'], 'list_recent'))->toBe(['text' => WORKSPACE_SWITCH_OFF, 'error' => true]);

    $this->team->forceFill(['ai_apps' => true])->save();
    expect(connectorTool($this, $connected['access'], 'list_recent'))->toMatchArray(['error' => false]);
});

it('keeps the owner\'s own connections working', function () {
    $this->team->forceFill(['ai_apps' => false])->save();
    $connected = connectorConnect($this, $this->owner);

    expect(connectorTool($this, $connected['access'], 'list_recent'))->toMatchArray(['error' => false]);
});

it('gives a member the reason instead of Allow, and refuses Allow sent anyway', function () {
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $this->actingAs($this->mate->fresh(), 'web')->withSession([WebProof::SESSION => ['user' => $this->mate->id, 'at' => now()->getTimestamp()]]);
    $page = $this->get(connectorAuthorizeUrl($client, $challenge))->assertOk();
    preg_match('/name="auth_token" value="([^"]+)"/', (string) $page->getContent(), $token);

    $this->team->forceFill(['ai_apps' => false])->save();

    // The page was open before the switch: its Allow gets no code.
    $this->post('/oauth/authorize', ['auth_token' => $token[1]])->assertForbidden();
    $this->get(connectorAuthorizeUrl($client, $challenge))->assertForbidden()->assertSee(WORKSPACE_SWITCH_OFF)->assertDontSee('auth_token');
});

it('words the switch in Urdu', function () {
    app()->setLocale('ur');
    $this->actingAs($this->owner->fresh(), 'web');

    Livewire::test(WorkspaceSettings::class)
        ->assertActionExists('aiApps', fn (Action $action): bool => $action->getLabel() === 'اے آئی ایپس')
        ->callAction('aiApps', ['ai_apps' => false])
        ->assertNotified('اے آئی ایپس یہاں آپ کے سوا سب کے لیے بند ہیں');
});

it('refuses a member in their own language, and the switch\'s dialog saves with Save', function () {
    $this->team->forceFill(['ai_apps' => false])->save();
    $this->mate->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $client = connectorRegister($this);
    [, $challenge] = connectorPkce();
    $this->actingAs($this->mate->fresh(), 'web')->withSession([WebProof::SESSION => ['user' => $this->mate->id, 'at' => now()->getTimestamp()]]);

    $this->get(connectorAuthorizeUrl($client, $challenge))->assertForbidden()
        ->assertSee('یہ اکاؤنٹ کوئی ایپ منسلک نہیں کر سکتا')->assertSee('آپ کے ورک اسپیس کے مالک نے اے آئی ایپس بند کر دی ہیں۔')
        ->assertSee('کنسول کھولیں')->assertDontSee(WORKSPACE_SWITCH_OFF)->assertDontSee('auth_token');

    app()->setLocale('en');
    $this->actingAs($this->owner->fresh(), 'web');
    Livewire::test(WorkspaceSettings::class)
        ->assertActionExists('aiApps', fn (Action $action): bool => $action->getModalSubmitActionLabel() === 'Save');
});

it('tells a member on Settings › Devices that the owner turned AI apps off, and not the owner', function () {
    $foot = 'AI assistants you allowed to read your recordings. They can only read.';
    $this->actingAs($this->mate->fresh(), 'web');
    $this->get('/app/settings/devices')->assertOk()->assertSee($foot)->assertDontSee(WORKSPACE_SWITCH_OFF);

    $this->team->forceFill(['ai_apps' => false])->save();
    $this->get('/app/settings/devices')->assertOk()->assertSee(WORKSPACE_SWITCH_OFF)->assertDontSee($foot);

    // The owner's own AI apps keep working, so their page says nothing of it.
    $this->actingAs($this->owner->fresh(), 'web');
    $this->get('/app/settings/devices')->assertOk()->assertSee($foot)->assertDontSee(WORKSPACE_SWITCH_OFF);
});

it('keeps out what was sent from that workspace while the member works in another', function () {
    $sent = Fx::session($this->owner, Fx::device($this->owner), ['title' => 'Team pricing call', 'workspace_id' => $this->team->id]);
    Fx::transcript($sent, 'The walrus discount stays at ten percent');
    app(Teammates::class)->send($this->owner, $sent, [$this->mate->email], null);
    $own = Workspace::query()->whereKey(DB::table('workspace_user')->where('user_id', $this->mate->id)->where('role', 'owner')->value('workspace_id'))->firstOrFail();
    app(Workspaces::class)->switchTo($this->mate, $own);
    $token = connectorConnect($this, $this->mate->fresh())['access'];
    expect(connectorTool($this, $token, 'list_recent')['text'])->toContain('Team pricing call');

    $this->team->forceFill(['ai_apps' => false])->save();

    expect(connectorTool($this, $token, 'list_recent')['text'])->not->toContain('Team pricing call')
        ->and(connectorTool($this, $token, 'search', ['query' => 'walrus'])['text'])->not->toContain('walrus')
        ->and(connectorTool($this, $token, 'get_recording', ['id' => $sent->id]))->toBe(['text' => 'No recording with that id.', 'error' => true]);

    $this->team->forceFill(['ai_apps' => true])->save();
    expect(connectorTool($this, $token, 'get_recording', ['id' => $sent->id])['error'])->toBeFalse();
});
