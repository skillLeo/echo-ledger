<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ReportedAnswers;
use App\Models\AiFeedback;
use App\Models\StaffRole;
use App\Services\Feedback\AiFeedbacks;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(AdminTestHelpers::class);

/*
| PR-H08: Admin → Reported answers. Reports only (not ratings alone), newest first, filtered by reason or status, with the
| answer's text, the person and the date; staff mark them reviewed. Closed to customers and to staff without the
| device-reports permission.
*/

beforeEach(function () {
    $this->sana = Fx::user(['name' => 'Sana', 'email' => 'sana@example.test']);
    $feedback = app(AiFeedbacks::class);
    $this->old = $feedback->record($this->sana, ['surface' => 'live_assist', 'client' => 'desktop', 'rating' => 'down', 'reason' => 'harmful',
        'note' => 'It told me to lie about my degree.', 'answer_excerpt' => 'Say you finished your degree in 2020.']);
    $this->travel(1)->hours();
    $this->new = $feedback->record($this->sana, ['surface' => 'ask', 'client' => 'android', 'reason' => 'wrong', 'answer_excerpt' => 'The meeting is on Friday.']);
    $this->rating = $feedback->record($this->sana, ['surface' => 'ask', 'client' => 'web', 'rating' => 'up']);
    Filament::setCurrentPanel('admin');
});

it('is closed to customers and to staff without the device-reports permission', function () {
    $this->actingAs(Fx::user(), 'web');
    $this->get('/admin/reported-answers')->assertForbidden();

    $billing = Fx::superAdmin();
    $billing->forceFill(['is_super_admin' => false, 'staff_role_id' => StaffRole::query()->where('key', 'billing')->value('id')])->save();
    $this->actingAs($billing->fresh(), 'web');
    $this->get('/admin/reported-answers')->assertForbidden();
    Livewire::test(ReportedAnswers::class)->assertForbidden();
});

it('lists the reports newest first with the answer, the person and the date, never ratings alone', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    $this->get('/admin/reported-answers')->assertOk()->assertSee('Reported answers')->assertSee('sana@example.test')
        ->assertSee('The meeting is on Friday.')->assertSee('Say you finished your degree in 2020.')->assertSee('It told me to lie about my degree.')
        ->assertSee('Harmful')->assertSee('Call Assistant')->assertSee('1 thumbs up, 1 thumbs down');
    Livewire::test(ReportedAnswers::class)
        ->assertCanSeeTableRecords([$this->new, $this->old], inOrder: true)
        ->assertCanNotSeeTableRecords([$this->rating]);
    expect(ReportedAnswers::getNavigationBadge())->toBe('2');
});

it('filters by reason and by status', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    Livewire::test(ReportedAnswers::class)
        ->filterTable('reason', 'harmful')->assertCanSeeTableRecords([$this->old])->assertCanNotSeeTableRecords([$this->new])
        ->resetTableFilters()
        ->filterTable('state', 'reviewed')->assertCanNotSeeTableRecords([$this->old, $this->new]);
});

it('marks a report reviewed, with who did it, and back', function () {
    $staff = Fx::superAdmin(['name' => 'Ayesha']);
    $this->actingAs($staff, 'web');

    Livewire::test(ReportedAnswers::class)->callTableAction('review', $this->old)->assertNotified('Marked reviewed')
        ->assertTableActionHidden('review', $this->old)->assertTableActionVisible('unreview', $this->old)
        ->filterTable('state', 'waiting')->assertCanSeeTableRecords([$this->new])->assertCanNotSeeTableRecords([$this->old]);

    expect($this->old->fresh()->reviewed_by)->toBe($staff->id)->and($this->old->fresh()->reviewed_at)->not->toBeNull()
        ->and(ReportedAnswers::getNavigationBadge())->toBe('1');
    $this->get('/admin/reported-answers')->assertSee('by Ayesha');

    Livewire::test(ReportedAnswers::class)->callTableAction('unreview', $this->old)->assertNotified('Marked not reviewed');
    expect($this->old->fresh()->reviewed_at)->toBeNull()->and($this->old->fresh()->reviewed_by)->toBeNull();
});

it('reads one report in full', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    $long = app(AiFeedbacks::class)->record($this->sana, ['surface' => 'practice', 'client' => 'android', 'reason' => 'offensive',
        'answer_excerpt' => str_repeat('Long answer. ', 100).'The end.']);

    $page = Livewire::test(ReportedAnswers::class)->mountTableAction('open', $long);

    expect($this->modalHtml($page))->toContain('Reported as offensive')->toContain('The end.')->toContain('No note.')
        ->toContain('Practice · Phone')->toContain('sana@example.test');
});

it('goes when it is 90 days old', function () {
    $this->travel(AiFeedback::KEEP_DAYS + 1)->days();
    $this->artisan('model:prune', ['--model' => [AiFeedback::class]])->assertSuccessful();

    expect(AiFeedback::query()->count())->toBe(0);
});

it('shows what people wrote as text, never as markup, in the table and the Read window', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    $bad = app(AiFeedbacks::class)->record($this->sana, ['surface' => 'ask', 'client' => 'web', 'reason' => 'other',
        'note' => '<script>alert("note")</script>', 'answer_excerpt' => '<img src=x onerror=alert(1)><script>alert("answer")</script>']);

    $html = (string) $this->get('/admin/reported-answers')->assertOk()->getContent();
    expect($html)->not->toContain('<script>alert("note")')->not->toContain('<script>alert("answer")')->not->toContain('<img src=x')
        ->toContain('&lt;script&gt;alert(&quot;note&quot;)&lt;/script&gt;')->toContain('&lt;img src=x onerror=alert(1)&gt;');

    $modal = $this->modalHtml(Livewire::test(ReportedAnswers::class)->mountTableAction('open', $bad));
    expect($modal)->not->toContain('<script>alert(')->not->toContain('<img src=x')
        ->toContain('&lt;script&gt;alert(&quot;note&quot;)&lt;/script&gt;')->toContain('&lt;script&gt;alert(&quot;answer&quot;)&lt;/script&gt;')
        ->toContain('&lt;img src=x onerror=alert(1)&gt;');
});

it('keeps an Urdu note and answer in their own direction inside the English row', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    app(AiFeedbacks::class)->record($this->sana, ['surface' => 'ask', 'client' => 'android', 'reason' => 'wrong',
        'note' => 'کال میں 30 دن کہا گیا تھا، 60 نہیں۔', 'answer_excerpt' => 'ادائیگی 60 دن بعد ہوگی۔']);

    $html = (string) $this->get('/admin/reported-answers')->assertOk()->getContent();
    expect($html)->toContain('Note: <bdi dir="auto">کال میں 30 دن کہا گیا تھا، 60 نہیں۔</bdi>')
        ->toContain('<bdi dir="auto">ادائیگی 60 دن بعد ہوگی۔</bdi>');
});
