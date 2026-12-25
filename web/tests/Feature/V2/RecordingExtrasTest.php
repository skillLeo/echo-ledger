<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Support\SettingsContext;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Screen;
use App\Models\User;
use App\Models\Workspace;
use App\Services\TranscriptEditor;
use App\Services\Workspaces\Workspaces;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The recording page's web parity rows from the apps (bugs/PARITY.md section 2): the vocabulary offer after an edit,
 * Merge speakers… in More, and Delete screen on a moment, in the parity world (tests/Feature/V2/Support/parity_world.php).
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner] = webParityWorld();
    // "Payment terms for the March shipment": filed under the person's own Qureshi Textiles, with a finished transcript.
    $this->rec = CaptureSession::query()->where('user_id', $this->owner->id)->orderByDesc('started_at')->firstOrFail();
    $this->line = 'Assalam o alaikum Bilal sahib, the proforma is ready. Forty percent advance this time.';
});

function extrasPage(object $test, ?CaptureSession $rec = null, bool $v2 = true): Testable
{
    webParityDesign($v2);
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $test->actingAs($test->owner->fresh(), 'web');

    return Livewire::test(ViewCaptureSession::class, ['record' => ($rec ?? $test->rec)->id]);
}

/** A teammate in the person's workspace (a read-only console) with a recording of their own. */
function extrasViewer(object $test): array
{
    $workspace = Workspace::query()->findOrFail($test->owner->current_workspace_id);
    $viewer = Fx::user(['name' => 'Omar Viewer']);
    app(Workspaces::class)->addMember($workspace, $viewer, WorkspaceRole::Member);
    $viewer->forceFill(['current_workspace_id' => $workspace->id])->save();
    $theirs = Fx::session($viewer, null, ['title' => 'Omar call', 'workspace_id' => $workspace->id]);
    Fx::readyRecording($theirs, 'audio of Omar call');
    Fx::transcript($theirs, 'Their words.');

    return [$viewer->fresh(), $theirs];
}

/** The page as this person gets it in the new design. */
function extrasHtml(object $test, User $user, CaptureSession $rec, string $query = ''): string
{
    webParityDesign(true);
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($user->fresh(), 'web')->get('/app/sessions/'.$rec->id.$query)->assertOk()->getContent();
}

function extrasScreens(CaptureSession $rec): array
{
    return array_map(fn (int $at): Screen => Screen::query()->create(['workspace_id' => $rec->workspace_id, 'capture_session_id' => $rec->id,
        'at_ms' => $at, 'width' => 1, 'height' => 1, 'trigger' => 'manual', 'sha256' => hash('sha256', (string) $at), 'mime' => 'image/png',
        'bytes' => 1, 'image_path' => "screens/{$at}.png", 'thumb_path' => "screens/{$at}-thumb.png"]), [1000, 2000]);
}

it('picks the new names and numbers an edit brought in, as the apps do, at most 3', function () {
    expect(TranscriptEditor::newTerms('the proforma is ready', 'the proforma for Faisalabad Mills PO-4471 is ready'))->toBe(['Faisalabad', 'Mills', 'PO-4471'])
        ->and(TranscriptEditor::newTerms('see you', 'see you, Ali, Sana, Omar and 12 more'))->toBe(['Ali', 'Sana', 'Omar'])
        // Words already there (in any case), short ones and plain lower-case words are not offered.
        ->and(TranscriptEditor::newTerms('Bilal sent it', 'bilal sent it to me'))->toBe([])
        ->and(TranscriptEditor::newTerms('call', 'call A'))->toBe([])
        // A bare number, date or time never: the engine would hear it where another one was said.
        ->and(TranscriptEditor::newTerms('he paid 4,000 in May at 3pm', 'he paid 5,000 in March at 4pm for Q3'))->toBe(['Q3']);
});

it('offers the words an edit brought in for the project\'s vocabulary, and one click adds each once', function () {
    $page = extrasPage($this);
    $state = $page->call('saveSegment', 0, str_replace('proforma is', 'proforma for Faisalabad Mills PO-4471 is', $this->line))->effects['returns'][0] ?? [];
    expect($state['learn'] ?? null)->toBe([])
        ->and($state['vocab'] ?? null)->toBe(['Faisalabad', 'Mills', 'PO-4471'])
        ->and($state['vocab_project'] ?? null)->toBe('Qureshi Textiles');

    $page->call('addToVocabulary', 'Faisalabad')->assertReturned(['ok' => true])->assertNotified('Added “Faisalabad” to the vocabulary');
    $page->call('addToVocabulary', 'faisalabad')->assertReturned(['ok' => true]);
    expect(Client::query()->findOrFail($this->rec->client_id)->keytermList())->toBe(['Faisalabad']);
});

it('picks the new names an edit brought in, as the apps do, at most 3, and never a number while numbers are kept from the engines', function () {
    checkNumbers();
    expect(TranscriptEditor::newTerms('the proforma is ready', 'the proforma for Faisalabad Mills PO-4471 is ready'))->toBe(['Faisalabad', 'Mills'])
        ->and(TranscriptEditor::newTerms('see you', 'see you, Ali, Sana, Omar and 12 more'))->toBe(['Ali', 'Sana', 'Omar'])
        // Words already there (in any case), short ones and plain lower-case words are not offered.
        ->and(TranscriptEditor::newTerms('Bilal sent it', 'bilal sent it to me'))->toBe([])
        ->and(TranscriptEditor::newTerms('call', 'call A'))->toBe([])
        // A number, a date or a time never, not in a word either: no engine is given one, so the offer would promise too much.
        ->and(TranscriptEditor::newTerms('he paid 4,000 in May at 3pm', 'he paid 5,000 in March at 4pm for Q3'))->toBe([]);
});

it('offers the words an edit brought in for the project\'s vocabulary without its numbers while those are kept from the engines', function () {
    checkNumbers();
    $page = extrasPage($this);
    $state = $page->call('saveSegment', 0, str_replace('proforma is', 'proforma for Faisalabad Mills PO-4471 is', $this->line))->effects['returns'][0] ?? [];
    expect($state['learn'] ?? null)->toBe([])
        ->and($state['vocab'] ?? null)->toBe(['Faisalabad', 'Mills'])
        ->and($state['vocab_project'] ?? null)->toBe('Qureshi Textiles');
});

it('draws the offer in the new player only, and keeps classic\'s player as it was', function () {
    $v2 = extrasHtml($this, $this->owner, $this->rec);
    expect($v2)->toContain('data-vocab-offer')->toContain('async addTerm(term)')->toContain('vocab: [], vocabProject: null,')
        ->toContain('vocabulary so the engine gets it right next time:')->toContain('x-on:click="addTerm(term)"');

    webParityDesign(false);
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $classic = (string) $this->actingAs($this->owner->fresh(), 'web')->get('/app/sessions/'.$this->rec->id)->assertOk()->getContent();
    expect($classic)->not->toContain('data-vocab-offer')->not->toContain('addTerm(')->not->toContain('vocabProject');
});

it('offers no vocabulary when the edit is a word the project can learn as a rule, or there is nowhere to add it', function () {
    // One word swapped: the "Always write X as Y" question comes instead.
    $state = extrasPage($this)->call('saveSegment', 0, str_replace('proforma', 'Proforma', $this->line))->effects['returns'][0] ?? [];
    expect($state['learn'] ?? [])->not->toBe([])->and($state['vocab'] ?? null)->toBe([]);

    // A recording in no project: only the server admin may change the shared vocabulary.
    $loose = CaptureSession::query()->where('user_id', $this->owner->id)->where('title', 'Rate for 12 mm rebar')->firstOrFail();
    Fx::transcript($loose, 'Rate for rebar.');
    $page = extrasPage($this, $loose);
    $state = $page->call('saveSegment', 0, 'Rate for 12 mm rebar from Ittefaq.')->effects['returns'][0] ?? [];
    expect($state['vocab'] ?? null)->toBe([]);
    $page->call('addToVocabulary', 'Ittefaq')->assertReturned(['error' => 'File this recording under a project first.']);
});

it('keeps each vocabulary at 200 words, and a read-only console adds none', function () {
    $client = Client::query()->findOrFail($this->rec->client_id);
    foreach (range(1, 200) as $n) {
        $client->keyterms()->create(['term' => 'Term'.$n]);
    }
    extrasPage($this)->call('addToVocabulary', 'Faisalabad')->assertReturned(['error' => 'This project already has 200 keyterms. Remove one first.']);
    expect($client->keyterms()->count())->toBe(200);

    [$viewer, $theirs] = extrasViewer($this);
    webParityDesign(true);
    $this->actingAs($viewer, 'web');
    Livewire::test(ViewCaptureSession::class, ['record' => $theirs->id])->call('addToVocabulary', 'Faisalabad')->assertForbidden();
});

it('merges one speaker into another from More › Merge speakers…, the transcript\'s labels kept', function () {
    $final = $this->rec->finalTranscript()->firstOrFail();
    $final->forceFill(['segments' => [
        ['channel' => 1, 'speaker' => 'A', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Assalam o alaikum.', 'words' => []],
        ['channel' => 1, 'speaker' => 'B', 'start_ms' => 900, 'end_ms' => 1800, 'text' => 'Walaikum assalam.', 'words' => []],
        ['channel' => 1, 'speaker' => 'C', 'start_ms' => 1800, 'end_ms' => 2700, 'text' => 'Ji.', 'words' => []],
    ]])->save();
    app(TranscriptEditor::class)->renameSpeakers($this->rec, ['A' => 'Bilal']);

    expect(webParityControls(extrasHtml($this, $this->owner, $this->rec)))->toHaveKey('menuitem|more › merge speakers…');
    extrasPage($this)->assertActionVisible('mergeSpeakers')
        ->mountAction('mergeSpeakers')->assertMountedActionModalSee(['Merge speakers', 'Merge', 'Into'])->assertMountedActionModalDontSee('Merge speakers…')
        ->setActionData(['from' => 'C', 'into' => 'A'])->callMountedAction()
        ->assertHasNoActionErrors()->assertNotified('Merged into Bilal');
    expect($this->rec->fresh()->speaker_names)->toBe(['A' => 'Bilal', 'C' => 'Bilal'])
        ->and(array_column($final->fresh()->segments, 'speaker'))->toBe(['A', 'B', 'C']);
});

it('shows no Merge speakers… with one speaker, or in a read-only console', function () {
    extrasPage($this)->assertActionHidden('mergeSpeakers');

    // A read-only console has no transcript editing in More at all.
    [$viewer, $theirs] = extrasViewer($this);
    $theirs->finalTranscript()->firstOrFail()->forceFill(['segments' => [
        ['channel' => 1, 'speaker' => 'A', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'One.', 'words' => []],
        ['channel' => 1, 'speaker' => 'B', 'start_ms' => 900, 'end_ms' => 1800, 'text' => 'Two.', 'words' => []],
    ]])->save();
    expect(webParityControls(extrasHtml($this, $viewer, $theirs)))->not->toHaveKey('menuitem|more › merge speakers…');
});

it('deletes a screen from its moment after asking, the recording and its transcript kept', function () {
    [$first, $second] = extrasScreens($this->rec);
    $html = extrasHtml($this, $this->owner, $this->rec, '?tab=moments');
    expect($html)->toContain('data-delete-screen="'.$second->id.'"')
        ->toContain('wire:click="mountAction(\'deleteScreen\', ');

    extrasPage($this)->mountAction('deleteScreen', ['id' => $second->id])
        ->assertMountedActionModalSee(['Delete screen 2?', 'The recording and its transcript stay.'])
        ->callMountedAction()->assertNotified('Screen 2 deleted');
    expect(Screen::query()->withoutGlobalScopes()->whereKey($second->id)->exists())->toBeFalse()
        ->and(Screen::query()->withoutGlobalScopes()->whereKey($first->id)->exists())->toBeTrue()
        ->and($this->rec->fresh()->trashed())->toBeFalse()
        ->and($this->rec->finalTranscript()->exists())->toBeTrue();
});

it('deletes only this recording\'s screens, and a read-only console gets no Delete screen', function () {
    [$viewer, $theirs] = extrasViewer($this);
    [$mine] = extrasScreens($this->rec);
    [$other] = extrasScreens($theirs);

    // A screen of another recording is not found through this one.
    extrasPage($this)->mountAction('deleteScreen', ['id' => $other->id])->callMountedAction();
    expect(Screen::query()->withoutGlobalScopes()->whereKey($other->id)->exists())->toBeTrue();

    $html = extrasHtml($this, $viewer, $theirs, '?tab=moments');
    expect($html)->toContain('data-screen="'.$other->id.'"')->not->toContain('data-delete-screen');
    Livewire::test(ViewCaptureSession::class, ['record' => $theirs->id])->assertActionHidden('deleteScreen');
    expect(Screen::query()->withoutGlobalScopes()->whereKey($mine->id)->exists())->toBeTrue();
});

it('says the offer, Merge speakers… and Delete screen in Urdu', function () {
    foreach (['Add to the vocabulary', "Add to :project's vocabulary so the engine gets it right next time:", 'Add to the vocabulary so the engine gets it right next time:',
        'Add :term to the vocabulary', 'Added “:term” to the vocabulary', 'Not now', 'The word could not be added. Try again.',
        'This project already has 200 keyterms. Remove one first.', 'The vocabulary already has 200 keyterms. Remove one first.',
        'Merge speakers…', 'Merge speakers', 'Merge', 'Into', 'Merged into :name', 'Delete screen', 'Delete screen :index?', 'The recording and its transcript stay.', 'Screen :index deleted'] as $key) {
        expect(__($key, [], 'ur'))->not->toBe($key, $key);
    }
});
