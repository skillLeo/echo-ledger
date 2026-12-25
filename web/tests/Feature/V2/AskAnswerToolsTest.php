<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Pages\Ask;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\AiFeedback;
use App\Models\Client;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(AdminTestHelpers::class);

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
 * The apps' Ask (AskV2.tsx, AnswerFeedback.tsx) on every Ask of the console: under each answer Copy answer and Clear the
 * answer, then the thumbs and "Report this answer", on the Ask page and on a project's Ask tab alike. The classic
 * project page is left as it was.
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

function askedOnAskPage(): mixed
{
    return test()->panelComponent(Ask::class)->set('question', 'When do we launch?')->call('ask')->assertHasNoErrors();
}

function askedOnProjectTab(): mixed
{
    return test()->panelComponent(ViewClient::class, ['record' => test()->project->id])->set('tab', 'ask')
        ->set('question', 'When do we launch?')->call('ask')->assertHasNoErrors();
}

it('has Copy answer and Clear the answer under an answer on the Ask page, and not before', function () {
    expect(test()->panelComponent(Ask::class)->html())->not->toContain('data-copy-answer')->not->toContain('Clear the answer');

    $html = askedOnAskPage()->html();
    expect($html)->toContain('data-copy-answer')->toContain('Copy answer')->toContain("writeText('Launch is on November 15.')")
        ->toContain('aria-label="Clear the answer"')->toContain('wire:click="clearAnswer"');
});

it('clears the answer, keeps the question, and keeps what was said about it', function () {
    $page = askedOnAskPage()->call('rate', 'up')->assertSet('rating', 'up')
        ->call('clearAnswer')
        ->assertSet('answer', null)->assertSet('askError', null)->assertSet('rating', null)->assertSet('feedbackId', null)
        ->assertSet('question', 'When do we launch?');

    expect($page->html())->toContain('Ask your recordings')->not->toContain('data-copy-answer');
    expect(AiFeedback::query()->sole()->rating)->toBe('up');
});

it('rates, reports, copies and clears on a project\'s Ask tab, as on the Ask page', function () {
    $page = askedOnProjectTab();
    expect($page->html())->toContain('aria-label="Good answer"')->toContain('aria-label="Bad answer"')->toContain('Report this answer')
        ->toContain('data-copy-answer')->toContain('aria-label="Clear the answer"');

    $page->call('rate', 'down')->assertSet('rating', 'down')
        ->callAction('reportAnswer', ['reason' => 'wrong', 'note' => 'The date is November 25.'])
        ->assertHasNoActionErrors()->assertSet('reported', true)->assertNotified('Thanks. We\'ll review this answer.');

    $row = AiFeedback::query()->sole();
    expect([$row->user_id, $row->surface, $row->client, $row->rating, $row->reason, $row->note, $row->answer_excerpt])
        ->toBe([$this->person->id, 'ask', 'web', 'down', 'wrong', 'The date is November 25.', 'Launch is on November 15.']);
    expect($page->html())->toContain('Reported. Thanks for telling us.');

    $page->call('clearAnswer')->assertSet('answer', null)->assertSet('reported', false);
    expect($page->html())->not->toContain('data-copy-answer')->not->toContain('Report this answer');
});

it('keeps the project tab\'s answer as given, and starts each new answer afresh', function () {
    $page = askedOnProjectTab();
    expect(fn () => $page->set('answer', ['answer' => 'Something the model never said.', 'citations' => []]))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    $page->call('rate', 'up')->assertSet('rating', 'up')
        ->set('question', 'Who signs off on the launch?')->call('ask')->assertHasNoErrors()
        ->assertSet('rating', null)->assertSet('feedbackId', null)->assertSet('reported', false);
});

it('leaves the classic project page\'s Ask tab as it was', function () {
    app(InterfaceFlags::class)->set('ui_v2.shell', false, 0, [], []);

    $html = askedOnProjectTab()->html();
    expect($html)->toContain('Launch is on November 15.')->not->toContain('data-copy-answer')->not->toContain('Report this answer');
});
