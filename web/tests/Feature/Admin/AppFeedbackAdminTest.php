<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Feedback;
use App\Models\AppFeedback;
use App\Models\StaffRole;
use App\Services\Feedback\AppFeedbacks;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(AdminTestHelpers::class);

/*
| PR-H09: Admin › Feedback, next to Reported answers. What people sent with Send feedback from the apps and the console,
| newest first: the person, the platform, the app version, the kind and the words. Staff mark it read (and unread) or
| delete it; the menu's badge counts the unread. Closed to customers and to staff without the device-reports permission.
*/

beforeEach(function () {
    $this->sana = Fx::user(['name' => 'Sana', 'email' => 'sana@example.test']);
    $feedback = app(AppFeedbacks::class);
    $this->old = $feedback->record($this->sana, null, ['message' => 'Dark mode on the website please.', 'kind' => 'idea']);
    $this->travel(1)->hours();
    $device = Fx::device($this->sana, ['platform' => 'windows', 'app_version' => '2.2.0']);
    $this->new = $feedback->record($this->sana, $device, ['message' => 'یہ ایپ بہت اچھی ہے', 'kind' => 'problem']);
    Filament::setCurrentPanel('admin');
});

it('is closed to customers and to staff without the device-reports permission', function () {
    $this->actingAs(Fx::user(), 'web');
    $this->get('/admin/feedback')->assertForbidden();

    $billing = Fx::superAdmin();
    $billing->forceFill(['is_super_admin' => false, 'staff_role_id' => StaffRole::query()->where('key', 'billing')->value('id')])->save();
    $this->actingAs($billing->fresh(), 'web');
    $this->get('/admin/feedback')->assertForbidden();
    Livewire::test(Feedback::class)->assertForbidden();
});

it('lists feedback newest first with the person, platform, app version, kind and words, and counts the unread', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    $this->get('/admin/feedback')->assertOk()->assertSee('Feedback')->assertSee('sana@example.test')
        ->assertSee('Dark mode on the website please.')->assertSee('یہ ایپ بہت اچھی ہے')
        ->assertSee('Windows')->assertSee('2.2.0')->assertSee('Web')->assertSee('Idea')->assertSee('Problem')
        // The words in their own direction inside the row.
        ->assertSee('<bdi dir="auto">یہ ایپ بہت اچھی ہے</bdi>', false);
    Livewire::test(Feedback::class)->assertCanSeeTableRecords([$this->new, $this->old], inOrder: true);
    expect(Feedback::getNavigationBadge())->toBe('2');
});

it('marks feedback read and unread, and the badge follows', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    Livewire::test(Feedback::class)->callTableAction('read', $this->old)->assertNotified('Marked read')
        ->assertTableActionHidden('read', $this->old)->assertTableActionVisible('unread', $this->old)
        ->filterTable('state', 'unread')->assertCanSeeTableRecords([$this->new])->assertCanNotSeeTableRecords([$this->old]);
    expect($this->old->fresh()->read_at)->not->toBeNull()->and(Feedback::getNavigationBadge())->toBe('1');

    Livewire::test(Feedback::class)->callTableAction('unread', $this->old)->assertNotified('Marked unread');
    expect($this->old->fresh()->read_at)->toBeNull()->and(Feedback::getNavigationBadge())->toBe('2');
});

it('deletes feedback', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    Livewire::test(Feedback::class)->callTableAction('delete', $this->old)->assertNotified('Deleted');
    expect(AppFeedback::query()->whereKey($this->old->id)->exists())->toBeFalse()
        ->and(AppFeedback::query()->whereKey($this->new->id)->exists())->toBeTrue();
});

it('says so when nothing came yet', function () {
    AppFeedback::query()->delete();
    $this->actingAs(Fx::superAdmin(), 'web');

    $this->get('/admin/feedback')->assertOk()->assertSee('No feedback yet');
    expect(Feedback::getNavigationBadge())->toBeNull();
});

it('shows a message with markup as words, never as markup', function () {
    $person = Fx::user();
    AppFeedback::query()->create(['user_id' => $person->id, 'kind' => 'problem', 'message' => '<script>alert("x")</script><img src=x onerror=alert(1)>', 'platform' => 'web']);
    $this->actingAs(Fx::superAdmin(), 'web');

    $html = (string) $this->get('/admin/feedback')->assertOk()->getContent();

    expect($html)->not->toContain('<script>alert("x")</script>')->not->toContain('<img src=x onerror=alert(1)>')
        ->toContain('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;');
});
