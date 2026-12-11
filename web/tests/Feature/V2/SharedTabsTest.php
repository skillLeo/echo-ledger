<?php

declare(strict_types=1);

use App\Filament\Pages\SentByMe;
use App\Filament\Pages\SharedWithMe;
use App\Filament\Support\Shell;
use App\Models\SentItem;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Sharing\Teammates;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Shared as one place on the web console (UX-05): one Shared in the sidebar, its pages as tabs With me · By me, and
 * under By me its kinds Links · Request links · Sent to people. Sent to people lists only what the person sent in this
 * workspace, and Stop sharing takes one back.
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
    expect($sent)->toContain('class="v2-tab is-on" aria-current="page" data-page-tab="by-me"')
        ->toContain('data-shared-kind="links"')->toContain('data-shared-kind="requests"')
        ->toContain('class="v2-tab is-on" aria-current="page" data-shared-kind="sent"');
    // By me lands on its first kind, Links.
    expect($sent)->toMatch('~href="[^"]*/app/shares" class="v2-tab is-on" aria-current="page" data-page-tab="by-me"~');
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
    expect($html)->toContain('>میرے ساتھ<')->toContain('>میری طرف سے<')->toContain('>لنکس<')->toContain('>درخواست کے لنکس<')
        ->toContain('لوگوں کو بھیجا')->toContain('شیئر کرنا بند کریں')
        ->not->toContain('>By me<')->not->toContain('>Sent to people<');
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
