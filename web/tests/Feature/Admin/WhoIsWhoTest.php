<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\SettingsContext;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Retranscriber;
use App\Services\TranscriptImprover;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * After an Improve of a recording with one track the voices can be counted the other way round, so no name stands on them by
 * itself (tests/Feature/Api/NamesStayWithTheirVersionTest.php). The recording's page asks "Who is who?": each voice with
 * something it says, and the names of the version before, one press each. Nobody is asked twice about the same version.
 */
beforeEach(function () {
    Queue::fake();
    Filament::setCurrentPanel('app');
    $this->design = function (bool $isNew): void {
        foreach (InterfaceFlags::UI_V2 as $flag) {
            app(InterfaceFlags::class)->set($flag, $isNew, 0, [], []);
        }
    };
    ($this->design)(true);
    $this->owner = $this->signInAsAdmin(['name' => 'Sam Admin']);
    $line = fn (string $voice, int $second, string $text): array => ['channel' => 1, 'speaker' => $voice, 'start_ms' => $second * 1000, 'end_ms' => $second * 1000 + 900, 'text' => $text];
    $this->session = $this->sessionWithTranscript($this->owner, [$line('Speaker 1', 0, 'Good.'), $line('Speaker 1', 1, 'The price for the roof is 4,000.'), $line('Speaker 2', 2, 'That is too much for us.')],
        ['title' => 'Site meeting', 'speaker_names' => ['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']]);
    $this->first = $this->session->finalTranscript;
    /** An Improve whose engine counts the voices the other way round. */
    $this->improve = function () use ($line): Transcript {
        $better = Transcript::query()->create(['capture_session_id' => $this->session->id, 'kind' => TranscriptKind::Alternate, 'provider' => 'soniox', 'status' => TranscriptStatus::Completed, 'completed_at' => now(),
            'segments' => [$line('Speaker 2', 0, 'Good.'), $line('Speaker 2', 1, 'The price for the roof is 4,000.'), $line('Speaker 1', 2, 'That is too much for us.')]]);
        app(Retranscriber::class)->choose($better);
        app(TranscriptImprover::class)->keepReplaced($this->session->fresh());

        return $better->fresh();
    };
    $this->useVersion = fn (Transcript $version) => app(TranscriptImprover::class)->useVersion($this->session->fresh(), $version->id);
    $this->open = fn (): Testable => $this->panelComponent(ViewCaptureSession::class, ['record' => $this->session->id]);
    $this->shown = fn (): array => TranscriptPlayerEntry::payload($this->session->fresh());
    /** A press in the question; what the page gets back. */
    $this->says = fn (Testable $page, ?string $voice, ?string $name, Transcript $shown): array => $page->call('nameVoice', $voice, $name, $shown->id)->effects['returns'][0];
    $this->reason = 'This recording has a newer version of its text now. Nothing was changed.';
});

it('asks who is who once another version has taken the place of the one with the names, and only then', function () {
    expect(($this->shown)())->not->toHaveKey('who')->speaker_names->toBe(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
    $better = ($this->improve)();

    expect(($this->shown)())->id->toBe($better->id)->speaker_names->toBe([])
        // The first line that says something: "Good." is no help.
        ->who->toBe(['voices' => [
            ['label' => 'Speaker 2', 'text' => 'The price for the roof is 4,000.', 'at_ms' => 1000],
            ['label' => 'Speaker 1', 'text' => 'That is too much for us.', 'at_ms' => 2000],
        ], 'names' => ['Ahmed', 'Sara']]);

    ($this->useVersion)($this->first);
    expect(($this->shown)())->not->toHaveKey('who')->speaker_names->toBe(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
});

it('takes one press for a voice, and stops asking when each has its name', function () {
    $better = ($this->improve)();
    $page = ($this->open)();

    $state = ($this->says)($page, 'Speaker 2', 'Ahmed', $better);
    expect($state)->not->toHaveKey('error')->speaker_names->toBe(['Speaker 2' => 'Ahmed'])->and(array_column($state['who']['voices'], 'label'))->toBe(['Speaker 1'])->and($state['who']['names'])->toBe(['Ahmed', 'Sara']);

    $state = ($this->says)($page, 'Speaker 1', 'Sara', $better);
    expect($state)->not->toHaveKeys(['error', 'who'])->speaker_names->toEqual(['Speaker 1' => 'Sara', 'Speaker 2' => 'Ahmed']);

    // Not again for this version, whatever is looked at in between.
    ($this->useVersion)($this->first);
    ($this->useVersion)($better);
    expect(($this->shown)())->not->toHaveKey('who')->speaker_names->toEqual(['Speaker 1' => 'Sara', 'Speaker 2' => 'Ahmed']);
});

it('leaves the voices without a name for somebody who cannot say, and does not ask again about this version', function () {
    $better = ($this->improve)();
    $page = ($this->open)();
    ($this->says)($page, 'Speaker 2', 'Ahmed', $better);

    $state = ($this->says)($page, null, null, $better);
    expect($state)->not->toHaveKeys(['error', 'who'])->speaker_names->toBe(['Speaker 2' => 'Ahmed']);
    ($this->useVersion)($this->first);
    ($this->useVersion)($better);
    expect(($this->shown)())->not->toHaveKey('who')->speaker_names->toBe(['Speaker 2' => 'Ahmed']);

    // Another version is another question, with every name that was ever given.
    ($this->improve)();
    expect(($this->shown)()['who']['names'])->toBe(['Ahmed', 'Sara']);
});

it('takes no answer for a version that the page does not show any more: it says why and shows the one of now', function (?string $voice, ?string $name) {
    $better = ($this->improve)();
    $page = ($this->open)();
    ($this->useVersion)($this->first);

    $state = ($this->says)($page, $voice, $name, $better);

    expect($state)->not->toHaveKey('who')->error->toBe($this->reason)->id->toBe($this->first->id)->speaker_names->toBe(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
    ($this->useVersion)($better);
    expect(array_column(($this->shown)()['who']['voices'], 'label'))->toBe(['Speaker 2', 'Speaker 1']);
})->with(['a name' => ['Speaker 1', 'Sara'], 'Not sure' => [null, null]]);

describe('Rename speakers and Merge speakers', function () {
    it('answer the question too: a field that is left empty is an answer', function () {
        $better = ($this->improve)();
        ($this->open)()->mountAction('speakers')->setActionData(['names' => [0 => 'Ahmed Khan', 1 => '']])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Speaker names saved');

        expect(($this->shown)())->not->toHaveKey('who')->id->toBe($better->id)->speaker_names->toBe(['Speaker 2' => 'Ahmed Khan']);
    });

    it('change nothing when the page still shows the version before', function (string $dialog, array $data) {
        $page = ($this->open)()->mountAction($dialog)->setActionData($data);
        $better = ($this->improve)();

        $page->callMountedAction()->assertNotified($this->reason)->assertDispatched('el-transcript-updated', fn (string $event, array $state): bool => $state['id'] === $better->id && count($state['who']['voices']) === 2);
        expect(($this->shown)()['speaker_names'])->toBe([]);
        ($this->useVersion)($this->first);
        expect(($this->shown)()['speaker_names'])->toBe(['Speaker 1' => 'Ahmed', 'Speaker 2' => 'Sara']);
    })->with([
        'Rename speakers' => ['speakers', ['names' => [0 => 'Ahmed Khan', 1 => 'Sara Khan']]],
        'Merge speakers' => ['mergeSpeakers', ['from' => 'Speaker 2', 'into' => 'Speaker 1']],
    ]);
});

describe('the next recording of a project that remembers names', function () {
    beforeEach(function () {
        $this->project = Client::factory()->create(['user_id' => $this->owner->id, 'workspace_id' => $this->session->workspace_id, 'name' => 'Acme', 'speaker_names' => ['Me' => 'Sam', 'Client' => 'Jane', 'Speaker 1' => 'Ahmed']]);
        $this->session->update(['client_id' => $this->project->id, 'speaker_names' => null]);
        /** The same recording as a call, with the person's own microphone and the other side. */
        $this->call = fn () => $this->first->update(['segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'The price for the roof is 4,000.'], ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1000, 'end_ms' => 1900, 'text' => 'That is too much for us.']]]);
    });

    it('asks at once who is who, with the names of the project, one press each', function () {
        expect(($this->shown)())->speaker_names->toBe(['Me' => 'Sam'])->who->toBe(['voices' => [
            ['label' => 'Speaker 1', 'text' => 'The price for the roof is 4,000.', 'at_ms' => 1000],
            ['label' => 'Speaker 2', 'text' => 'That is too much for us.', 'at_ms' => 2000],
        ], 'names' => ['Jane', 'Ahmed', 'Sam'], 'first' => true]);

        $page = ($this->open)();
        ($this->says)($page, 'Speaker 1', 'Ahmed', $this->first);
        expect(($this->says)($page, null, null, $this->first))->not->toHaveKeys(['error', 'who'])->speaker_names->toBe(['Me' => 'Sam', 'Speaker 1' => 'Ahmed'])
            ->and(($this->shown)())->not->toHaveKey('who')->and($this->project->fresh()->speaker_names)->toBe(['Me' => 'Sam', 'Client' => 'Jane', 'Speaker 1' => 'Ahmed']);
    });

    it('asks about the other side of a call, and "Not sure" ends it there too', function (bool $knows) {
        ($this->call)();
        expect(($this->shown)())->speaker_names->toBe(['Me' => 'Sam'])->who->toBe(['voices' => [['label' => 'Client', 'text' => 'That is too much for us.', 'at_ms' => 1000]], 'names' => ['Jane', 'Ahmed'], 'first' => true]);

        $state = ($this->says)(($this->open)(), ...($knows ? ['Client', 'Jane'] : [null, null]), ...[$this->first]);

        expect($state)->not->toHaveKeys(['error', 'who'])->speaker_names->toEqual(['Me' => 'Sam', ...($knows ? ['Client' => 'Jane'] : [])])->and(($this->shown)())->not->toHaveKey('who');
    })->with(['Jane' => true, 'Not sure' => false]);

    it('takes a field of Rename speakers that was left empty for an answer, and keeps what the project knows', function () {
        ($this->open)()->mountAction('speakers')->setActionData(['names' => [0 => 'Omar', 1 => ''], 'remember' => true])->callMountedAction()->assertHasNoActionErrors();

        expect(($this->shown)())->not->toHaveKey('who')->speaker_names->toBe(['Me' => 'Sam', 'Speaker 1' => 'Omar'])
            ->and($this->project->fresh()->speaker_names)->toEqual(['Me' => 'Sam', 'Client' => 'Jane', 'Speaker 1' => 'Omar', 'Ahmed' => 'Ahmed']);
    });

    it('keeps the other side that the project knows when its field is left empty in a call with somebody else', function () {
        ($this->call)();
        ($this->open)()->mountAction('speakers')->setActionData(['names' => [0 => 'Sam', 1 => ''], 'remember' => true])->callMountedAction()->assertHasNoActionErrors();

        expect(($this->shown)())->not->toHaveKey('who')->speaker_names->toBe(['Me' => 'Sam'])->and($this->project->fresh()->speaker_names)->toEqual(['Me' => 'Sam', 'Client' => 'Jane', 'Speaker 1' => 'Ahmed']);
    });

    it('remembers the names that stand in the fields when only the box is ticked', function () {
        ($this->call)();
        $this->session->update(['speaker_names' => ['Me' => 'Samuel', 'Client' => 'Omar']]);
        ($this->open)()->mountAction('speakers')->setActionData(['remember' => true])->callMountedAction()->assertHasNoActionErrors();

        expect($this->project->fresh()->speaker_names)->toEqual(['Me' => 'Samuel', 'Client' => 'Omar', 'Speaker 1' => 'Ahmed', 'Jane' => 'Jane']);
    });

    it('says in the box what it does: the names are remembered, not used by themselves', function () {
        ($this->open)()->mountAction('speakers')->assertMountedActionModalSee('Remember these names for this project')->assertMountedActionModalDontSee('next recordings');
    });
});

it('asks nobody who may only read', function () {
    $better = ($this->improve)();
    $viewer = $this->makeAdmin(['name' => 'Reader'], false);
    $viewer->forceFill(['is_super_admin' => false])->save();
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($this->session->workspace_id), $viewer, WorkspaceRole::Member);
    CaptureSession::query()->whereKey($this->session->id)->update(['user_id' => $viewer->id]);
    $viewer->forceFill(['current_workspace_id' => $this->session->workspace_id])->save();
    $this->actingAs($viewer->fresh(), 'web');

    expect(ConsoleV2::library())->toBeTrue()->and(($this->shown)())->not->toHaveKey('who')->id->toBe($better->id);
    ($this->open)()->call('nameVoice', 'Speaker 1', 'Sara', $better->id)->assertForbidden();
});

it('leaves the classic page as it was, without the question', function () {
    ($this->improve)();
    ($this->design)(false);

    expect(($this->shown)())->not->toHaveKey('who')->speaker_names->toBe([])
        ->and($this->get('/app/sessions/'.$this->session->id)->assertOk()->getContent())->toContain('el-player')->not->toContain('Who is who?')->not->toContain('nameVoice');
});

it('has the question on the page, in the console\'s language', function (string $language, array $words) {
    ($this->improve)();
    $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();

    expect($this->actingAs($this->owner->fresh(), 'web')->get('/app/sessions/'.$this->session->id)->assertOk()->getContent())->toContain(...$words);
})->with([
    'English' => ['en', ['Who is who?', 'This is another version of the text, and it may count the voices in another order. Choose the name for each voice.', 'These names are remembered for this project. Choose the name for each voice.']],
    'Urdu' => ['ur', ['کون سی آواز کس کی ہے؟', 'یہ متن کا دوسرا ورژن ہے، اور اس میں آوازوں کی ترتیب بدل سکتی ہے۔ ہر آواز کے لیے نام چنیں۔', 'یہ نام اس پروجیکٹ کے لیے یاد رکھے گئے ہیں۔ ہر آواز کے لیے نام چنیں۔']],
]);

it('says why it asks: another version, or only the names that the project remembers', function () {
    ($this->improve)();
    $page = (string) $this->get('/app/sessions/'.$this->session->id)->assertOk()->getContent();

    expect($page)->toMatch('/<span x-show="! d\.who\.first">This is another version of the text,/')->toMatch('/<span x-show="d\.who\.first">These names are remembered for this project\./');
});

it('keeps the lines of the question apart in Urdu, whose letters reach into the line below', function () {
    expect((string) file_get_contents(resource_path('css/v2/console.css')))->toMatch('/^html\[lang=\'ur\'\] \.fi-body :is\([^{]*\.el-voices[,)][^{]*\{\s*line-height: var\(--el-text-urdu-caption-line\);/m');
});

it('tells the server which version is on the screen, and goes on with the next voice', function () {
    $probe = @shell_exec('node --version 2>&1');
    if (! is_string($probe) || preg_match('/^v\d+/', trim($probe)) !== 1) {
        $this->markTestSkipped('Node.js is not available to evaluate the player script.');
    }
    ($this->improve)();
    $page = storage_path('framework/testing/who-is-who-'.bin2hex(random_bytes(6)).'.html');
    @mkdir(dirname($page), 0755, true);
    file_put_contents($page, $this->get('/app/sessions/'.$this->session->id)->assertOk()->getContent());
    $result = Process::path(base_path())->env(['PLAYER_PAGE' => $page])->timeout(60)->run(['node', '--test', 'tests/js/who-is-who.test.mjs']);
    unlink($page);

    expect($result->successful())->toBeTrue($result->output().$result->errorOutput())->and($result->output())->not->toMatch('/# SKIP/');
});
