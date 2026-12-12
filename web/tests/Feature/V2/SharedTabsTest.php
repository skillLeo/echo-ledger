<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\SentByMe;
use App\Filament\Pages\SharedWithMe;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\Shell;
use App\Models\Client;
use App\Models\SentItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Sharing\Teammates;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Shared as one place on the web console (UX-05): one Shared in the sidebar, its pages as tabs With me · By me, and
 * under By me its kinds My links · Request links · Sent to people. Sent to people lists only what the person sent in
 * this workspace, its title opens only what is still there and theirs to open, and Stop sharing takes one back.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->me = Fx::user(['name' => 'Saif Hassam', 'email' => 'saif@example.com']);
    $this->farah = Fx::user(['name' => 'Farah Khan', 'email' => 'farah@example.com']);
    $this->call = Fx::session($this->me, Fx::device($this->me), ['title' => 'Invoice questions']);
    app(Teammates::class)->send($this->me, $this->call, ['farah@example.com'], 'Have a listen');
    $this->sent = SentItem::query()->where('from_user_id', $this->me->id)->firstOrFail();
});

/** [$url]'s page with its spaces made single, so an attribute list reads as written. */
function sharedTabsPage(object $test, string $url): string
{
    return (string) preg_replace('/\s+/', ' ', (string) $test->get($url)->assertOk()->getContent());
}

function sharedTabsAs(User $user, string $language = 'en'): void
{
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    app('auth')->forgetGuards();
    test()->actingAs($user->fresh(), 'web');
}

/** A member (the small console) of a team [$owner] owns. */
function sharedTabsMember(User $owner): User
{
    $member = withoutWorkspace(Fx::user(['name' => 'Sana Malik', 'email' => 'sana@example.com']));
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), $member, WorkspaceRole::Member);

    return $member->fresh();
}

/** The path of a page's URL, as an href on the page ends. */
function sharedTabsPath(string $url): string
{
    return (string) parse_url($url, PHP_URL_PATH);
}

/** @return list<string> the names of a table's row actions, a ⋮ menu as `menu[its actions]` */
function sharedTabsRowActions(object $page): array
{
    return array_map(fn (Action|ActionGroup $action): string => $action instanceof ActionGroup
        ? 'menu['.implode(',', array_map(fn (Action $inner): string => $inner->getName().':'.$inner->getColor(), $action->getActions())).']'
        : $action->getName(), array_values($page->getTable()->getRecordActions()));
}

it('shows one Shared in the sidebar, open on each of its pages, instead of three places', function () {
    sharedTabsAs($this->me);
    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
    expect($html)->toContain('data-place="shared"')
        ->not->toContain('data-place="links"')->not->toContain('data-place="requests"')->not->toContain('data-place="shared-group"');

    foreach (['/app/shared-with-me', '/app/shares', '/app/request-links', '/app/shared-by-me'] as $url) {
        expect(sharedTabsPage($this, $url))->toContain('class="v2-sb-subitem is-on" aria-current="page" data-place="shared"');
    }
});

it('has the tabs With me · By me, and under By me its kinds, the open one marked', function () {
    sharedTabsAs($this->me);
    $withMe = sharedTabsPage($this, '/app/shared-with-me');
    expect($withMe)->toContain('data-shared-tabs')
        ->toContain('class="v2-tab is-on" aria-current="page" data-page-tab="with-me"')
        ->toContain('class="v2-tab" data-page-tab="by-me"')
        // The kinds show only on By me.
        ->not->toContain('data-shared-kinds');

    $sent = sharedTabsPage($this, '/app/shared-by-me');
    // The open kind is the page; By me is the tab it is under.
    expect($sent)->toContain('class="v2-tab is-on" aria-current="true" data-page-tab="by-me"')
        ->toContain('>My links</a>')->toContain('data-shared-kind="links"')->toContain('data-shared-kind="requests"')
        ->toContain('class="v2-tab is-on" aria-current="page" data-shared-kind="sent"')
        ->not->toContain('>Links</a>');
    // By me lands on its first kind, My links.
    expect($sent)->toMatch('~href="[^"]*/app/shares" class="v2-tab is-on" aria-current="true" data-page-tab="by-me"~');
});

it('gives a member By me as Sent to people alone: no My links or Request links to choose', function () {
    $member = sharedTabsMember($this->me);
    sharedTabsAs($member);

    expect(sharedTabsPage($this, '/app/shared-with-me'))->toMatch('~href="[^"]*/app/shared-by-me" class="v2-tab" data-page-tab="by-me"~');
    $html = sharedTabsPage($this, '/app/shared-by-me');
    // By me is the page itself here, with no kinds under it.
    expect($html)->toContain('class="v2-tab is-on" aria-current="page" data-page-tab="by-me"')
        ->not->toContain('data-shared-kinds')->not->toContain('data-shared-kind="links"')->not->toContain('data-shared-kind="requests"')
        ->toContain('Nothing sent yet');
    $this->get('/app/shares')->assertForbidden();
});

it('says so when nothing is shared with you and nothing is sent by you', function () {
    sharedTabsAs(Fx::user(['name' => 'Nadia Ali', 'email' => 'nadia@example.com']));

    expect(sharedTabsPage($this, '/app/shared-with-me'))->toContain('Nothing shared with you yet')
        ->toContain('When a teammate sends you a recording or a project, it appears here.');
    expect(sharedTabsPage($this, '/app/shared-by-me'))->toContain('Nothing sent yet')
        ->toContain('When you send a recording or a project to someone in this workspace, it appears here.');
});

it('offers no Sent to people in classic: no tabs, not in search, and the page does not open', function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], [], 'off');
    }
    sharedTabsAs($this->me);

    expect(sharedTabsPage($this, '/app/shared-with-me'))->not->toContain('data-shared-tabs')->not->toContain('/app/shared-by-me');
    expect(collect(Shell::pages())->firstWhere('id', 'sent-by-me'))->toBeNull()
        ->and(SentByMe::canAccess())->toBeFalse();
    $this->get('/app/shared-by-me')->assertForbidden();
});

it('lists what the person sent in this workspace only, and Stop sharing takes it back', function () {
    // Farah's own sending, and one of mine in another workspace, are not on my list.
    $hers = Fx::session($this->farah, Fx::device($this->farah), ['title' => 'Farah call']);
    app(Teammates::class)->send($this->farah, $hers, ['saif@example.com'], null);
    $elsewhere = SentItem::query()->create(['workspace_id' => (int) $this->farah->current_workspace_id, 'from_user_id' => $this->me->id,
        'to_user_id' => $this->farah->id, 'kind' => 'session', 'capture_session_id' => $hers->id, 'title' => 'Other workspace call', 'sent_at' => now()]);

    sharedTabsAs($this->me);
    Livewire::test(SentByMe::class)
        ->assertCanSeeTableRecords([$this->sent])
        ->assertCanNotSeeTableRecords([$elsewhere, SentItem::query()->where('from_user_id', $this->farah->id)->firstOrFail()])
        ->assertSee('Invoice questions')->assertSee('Farah Khan')->assertSee('Have a listen')
        ->callAction(TestAction::make('stopSharing')->table($this->sent))
        ->assertNotified('Stopped sharing');

    expect(SentItem::query()->find($this->sent->id))->toBeNull()
        ->and(SentItem::query()->find($elsewhere->id))->not->toBeNull();
});

it('speaks Urdu in Urdu: the tabs, the kinds and Sent to people', function () {
    sharedTabsAs($this->me, 'ur');
    $html = (string) $this->get('/app/shared-by-me')->assertOk()->getContent();
    expect($html)->toContain('>میرے ساتھ<')->toContain('>میری طرف سے<')->toContain('>میرے لنکس<')->toContain('>درخواست کے لنکس<')
        ->toContain('لوگوں کو بھیجا')->toContain('شیئر کرنا بند کریں')
        ->not->toContain('>By me<')->not->toContain('>Sent to people<')->not->toContain('>My links<');
});

it('keeps Sent to people in Library, as the other Shared pages are: the rail, the panel and the trail', function () {
    sharedTabsAs($this->me);
    foreach (['/app/shared-with-me', '/app/shared-by-me'] as $url) {
        expect(sharedTabsPage($this, $url))
            ->toMatch('~class="v2-rail-item is-on" aria-current="page"[^>]*data-module="library"~')
            ->toContain('<section class="v2-panel" data-panel="library"');
    }
    expect(Shell::crumbs(SentByMe::class, 'Sent to people'))->toBe([SharedWithMe::getUrl(panel: 'app') => 'Shared', 'Sent to people'])
        ->and(collect(Shell::pages())->firstWhere('id', 'sent-by-me')['url'] ?? null)->toBe(SentByMe::getUrl(panel: 'app'));
});

it('With me: the title opens it, Save is the one action on the row, Remove is in its menu, the note two lines', function () {
    $item = SentItem::query()->create(['workspace_id' => (int) $this->me->current_workspace_id, 'from_user_id' => $this->farah->id,
        'to_user_id' => $this->me->id, 'kind' => 'session', 'capture_session_id' => $this->call->id, 'title' => 'Pricing call',
        'note' => trim(str_repeat('A long note about the discounts. ', 8)), 'sent_at' => now()]);
    sharedTabsAs($this->me);
    $html = sharedTabsPage($this, '/app/shared-with-me');
    expect($html)->toContain('title="'.e($item->note).'"')
        ->not->toMatch('~<button[^>]*>\s*<svg[^>]*>.*?</svg>\s*<span[^>]*>\s*Open\s*</span>~s');

    Livewire::test(SharedWithMe::class)->mountAction(TestAction::make('open')->table($item))->assertMountedActionModalSee('Pricing call');
    Livewire::test(SharedWithMe::class)->assertActionVisible(TestAction::make('save')->table($item));
    Livewire::test(SharedWithMe::class)->mountAction(TestAction::make('remove')->table($item))->callMountedAction()->assertNotified('Removed from Shared with me');
    expect(SentItem::query()->find($item->id))->toBeNull();
});

it('Sent to people: the note cell is With me\'s, two lines with the whole note as its title, its own direction in Urdu', function () {
    $note = trim(str_repeat('Everything for the Bilal account. ', 6));
    $this->sent->forceFill(['note' => $note])->save();
    sharedTabsAs($this->me, 'ur');
    $html = sharedTabsPage($this, '/app/shared-by-me');

    // Two lines at most (Filament's line clamp, no cut at 80 letters) and the whole note on hover.
    expect($html)->toContain('title="'.e($note).'"')
        ->toMatch('~title="'.preg_quote(e($note), '~').'"[^>]*>.*?<li[^>]*--line-clamp: 2[^>]*>\s*'.preg_quote(e($note), '~').'\s*</li>~s');
    // A line-clamped cell is a list item, which takes its own direction from its first letter in Urdu: an English note
    // keeps its full stop at its end.
    expect((string) file_get_contents(resource_path('css/v2/console.css')))
        ->toMatch("~html\\[dir='rtl'\\] \\.fi-body :is\\(p, h1, h2, h3, h4, li,[^{]*\\{\\s*unicode-bidi: plaintext;~");
});

it('links a sent title only to what is still there and the person may open: not a deleted recording, not a member\'s project', function () {
    $kept = Fx::session($this->me, Fx::device($this->me), ['title' => 'Supplier call']);
    app(Teammates::class)->send($this->me, $kept, ['farah@example.com'], null);
    $project = Fx::client($this->me, 'Bilal Traders');
    app(Teammates::class)->send($this->me, $project, ['farah@example.com'], null);
    // Invoice questions goes to Recently deleted after it was sent.
    $this->call->delete();

    sharedTabsAs($this->me);
    $html = sharedTabsPage($this, '/app/shared-by-me');
    expect($html)->toContain('Invoice questions')
        ->not->toContain(sharedTabsPath(CaptureSessionResource::getUrl('view', ['record' => $this->call->id], panel: 'app')).'"')
        ->toContain(sharedTabsPath(CaptureSessionResource::getUrl('view', ['record' => $kept->id], panel: 'app')).'"')
        ->toContain(sharedTabsPath(ClientResource::getUrl('view', ['record' => $project->id], panel: 'app')).'"');

    // A member's own project: the small console has no project page to open, so its title is plain text.
    $member = sharedTabsMember($this->me);
    $theirs = Client::acrossPeople()->create(['workspace_id' => $member->current_workspace_id, 'user_id' => $member->id, 'name' => 'Sana project']);
    app(Teammates::class)->send($member, $theirs, ['saif@example.com'], null);
    $recording = Fx::session($member, null, ['title' => 'Sana call', 'workspace_id' => $member->current_workspace_id]);
    app(Teammates::class)->send($member, $recording, ['saif@example.com'], null);
    sharedTabsAs($member);
    $html = sharedTabsPage($this, '/app/shared-by-me');
    expect($html)->toContain('Sana project')
        ->not->toContain(sharedTabsPath(ClientResource::getUrl('view', ['record' => $theirs->id], panel: 'app')).'"')
        // Their own recording still opens.
        ->toContain(sharedTabsPath(CaptureSessionResource::getUrl('view', ['record' => $recording->id], panel: 'app')).'"');
});

it('reads Sent to people in the same queries for two rows or eight', function () {
    // A recording (sent before each test) and a project: each kind's relation is read once.
    app(Teammates::class)->send($this->me, Fx::client($this->me, 'First project'), ['farah@example.com'], null);
    sharedTabsAs($this->me);
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(SentByMe::class)->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $queries(); // the first also reads what is kept for the rest of the run
    $two = $queries();
    foreach (range(1, 5) as $i) {
        $target = $i % 2 === 0 ? Fx::client($this->me, "Project {$i}") : Fx::session($this->me, null, ['title' => "Call {$i}"]);
        app(Teammates::class)->send($this->me, $target, ['farah@example.com'], null);
    }
    $deleted = Fx::session($this->me, null, ['title' => 'Deleted call']);
    app(Teammates::class)->send($this->me, $deleted, ['farah@example.com'], null);
    $deleted->delete();

    expect(SentItem::query()->where('from_user_id', $this->me->id)->count())->toBe(8)
        ->and($queries())->toBe($two);
});

it('puts each row\'s actions in the one ⋮ menu: Stop sharing in red, last; With me keeps Save beside it', function () {
    SentItem::query()->create(['workspace_id' => (int) $this->me->current_workspace_id, 'from_user_id' => $this->farah->id,
        'to_user_id' => $this->me->id, 'kind' => 'session', 'capture_session_id' => $this->call->id, 'title' => 'Pricing call', 'sent_at' => now()]);
    sharedTabsAs($this->me);

    expect(sharedTabsRowActions(Livewire::test(SentByMe::class)->instance()))->toBe(['menu[stopSharing:danger]'])
        ->and(sharedTabsRowActions(Livewire::test(SharedWithMe::class)->instance()))->toBe(['save', 'menu[remove:danger]']);
    // The menu is Filament's own ⋮, as on My links and Request links, not a More of its own.
    $html = sharedTabsPage($this, '/app/shared-with-me');
    expect($html)->not->toContain('>More<');
});
