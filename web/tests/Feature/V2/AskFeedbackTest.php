<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Pages\Ask;
use App\Models\AiFeedback;
use App\Models\Client;
use App\Models\Device;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(AdminTestHelpers::class);

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
 * PR-H08 on the console's Ask page: a thumbs up or down under each answer, and "Report this answer" with a reason and
 * an optional note. One row per answer, the person's own; the answer's text only with a thumbs down or a report.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->person = $this->signInAsAdmin(['name' => 'Bilal Qureshi']);
    $this->isolatedStorage();
    app(InterfaceFlags::class)->set('ui_v2.shell', false, 0, [], [$this->person->id]);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    fakeClientAi();
    $this->project = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Acme']);
    // The call the answer is about: an answer with a date that nobody said would carry "(verify)".
    $call = Fx::session($this->person, null, ['title' => 'Kick-off', 'status' => 'completed', 'client_id' => $this->project->id]);
    $call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'We launch on November 15',
        'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'We launch on November 15']], 'completed_at' => now()]);
});

function answered(): mixed
{
    return test()->panelComponent(Ask::class)->set('question', 'When do we launch?')->call('ask')->assertHasNoErrors();
}

it('shows the thumbs and Report this answer under an answer, and not before', function () {
    $page = test()->panelComponent(Ask::class);
    expect($page->html())->not->toContain('Report this answer');

    $html = answered()->html();
    expect($html)->toContain('Report this answer')->toContain('aria-label="Good answer"')->toContain('aria-label="Bad answer"')
        ->toContain('aria-pressed="false"');
});

it('keeps a thumbs up without the answer\'s text, switches it, and takes it back', function () {
    $page = answered()->call('rate', 'up')->assertSet('rating', 'up');
    $row = AiFeedback::query()->sole();
    expect([$row->user_id, $row->surface, $row->client, $row->rating, $row->reason, $row->answer_excerpt])
        ->toBe([$this->person->id, 'ask', 'web', 'up', null, null]);
    expect($page->html())->toContain('aria-pressed="true"');

    $page->call('rate', 'down')->assertSet('rating', 'down');
    expect(AiFeedback::query()->count())->toBe(1)
        ->and(AiFeedback::query()->sole()->rating)->toBe('down')
        ->and(AiFeedback::query()->sole()->answer_excerpt)->toBe('Launch is on November 15.');

    $page->call('rate', 'down')->assertSet('rating', null);
    expect(AiFeedback::query()->count())->toBe(0);
});

it('reports the answer with a reason and a note, with the answer\'s text, once', function () {
    $page = answered()->call('rate', 'down')
        ->callAction('reportAnswer', ['reason' => 'wrong', 'note' => 'The date is November 25.'])
        ->assertHasNoActionErrors()->assertSet('reported', true)->assertNotified('Thanks. We\'ll review this answer.');

    $row = AiFeedback::query()->sole();
    expect([$row->rating, $row->reason, $row->note, $row->answer_excerpt])->toBe(['down', 'wrong', 'The date is November 25.', 'Launch is on November 15.']);
    expect($page->html())->toContain('Reported. Thanks for telling us.')->not->toContain('>Report this answer');
    $page->assertActionHidden('reportAnswer');
});

it('needs a reason, and keeps the note to 500 characters', function () {
    answered()->callAction('reportAnswer', ['reason' => null])->assertHasActionErrors(['reason' => 'required']);
    answered()->callAction('reportAnswer', ['reason' => 'other', 'note' => str_repeat('a', 501)])->assertHasActionErrors(['note']);
    expect(AiFeedback::query()->count())->toBe(0);
});

it('starts again for the next answer', function () {
    $page = answered()->call('rate', 'up')->callAction('reportAnswer', ['reason' => 'offensive']);
    $page->set('question', 'And the price?')->call('ask')->assertSet('rating', null)->assertSet('reported', false)->assertSet('feedbackId', null);
    $page->call('rate', 'up');

    expect(AiFeedback::query()->count())->toBe(2);
});

it('never touches another person\'s row', function () {
    $other = User::factory()->create();
    $theirs = AiFeedback::query()->create(['user_id' => $other->id, 'surface' => 'ask', 'client' => 'android', 'rating' => 'up']);

    // The id is locked against the browser; and even set on the server, only the person's own rows are found.
    expect(fn () => answered()->set('feedbackId', $theirs->id))->toThrow(CannotUpdateLockedPropertyException::class);
    $page = answered();
    $page->instance()->feedbackId = $theirs->id;
    $page->instance()->rating = 'up';
    $page->instance()->rate('up');

    expect($theirs->fresh()?->rating)->toBe('up')->and(AiFeedback::query()->where('user_id', $this->person->id)->count())->toBe(0);
});

it('counts in the API\'s per-person limit of 30 a minute, both ways', function () {
    // The wait is said in whole seconds: a frozen clock keeps it at 60 on a slow machine.
    $this->freezeTime();
    $key = md5('ai-feedback'.'ai-feedback:u'.$this->person->id);
    $page = answered()->call('rate', 'up');
    expect(RateLimiter::attempts($key))->toBe(1);

    foreach (range(2, 30) as $i) {
        RateLimiter::hit($key, 60);
    }
    $page->call('rate', 'down')->assertSet('rating', 'up')->assertNotified('Too many for now. Try again in 60 seconds.');

    $device = Device::factory()->create(['user_id' => $this->person->id]);
    $this->withToken($device->createToken('device', Device::ABILITIES)->plainTextToken)
        ->postJson('/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'up', 'client' => 'android'])->assertStatus(429);
});

it('reads in Urdu', function () {
    $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    app()->setLocale('ur');

    $page = answered();
    expect($page->html())->toContain('اس جواب کی شکایت کریں')->toContain('aria-label="اچھا جواب"')->toContain('aria-label="اچھا جواب نہیں"');
    foreach (['Report this answer', 'What is wrong with it?', 'It is wrong or made up', 'It is harmful or unsafe', 'It is offensive', 'Something else',
        'Anything to add? (optional)', 'Send report', 'Thanks. We\'ll review this answer.', 'Reported. Thanks for telling us.', 'Rate this answer',
        'Tell us what went wrong. The answer is sent with your report, and we keep it for 90 days to review it.'] as $words) {
        expect(__($words))->not->toBe($words, "no Urdu for: {$words}");
    }
    app()->setLocale('en');
});

it('keeps the answer on the server: the browser cannot change what a report sends', function () {
    $page = answered();

    expect(fn () => $page->set('answer', ['answer' => 'Something the model never said.', 'citations' => []]))->toThrow(CannotUpdateLockedPropertyException::class);
    $page->callAction('reportAnswer', ['reason' => 'wrong']);
    expect(AiFeedback::query()->sole()->answer_excerpt)->toBe('Launch is on November 15.');
});
