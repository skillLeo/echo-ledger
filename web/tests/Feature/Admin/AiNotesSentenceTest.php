<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\MakeAutoTitleJob;
use App\Jobs\MakeCallNotesJob;
use App\Jobs\MakeSuggestedFixesJob;
use App\Jobs\MakeTranscriptViewsJob;
use App\Models\AssistPrep;
use App\Models\CaptureSession;
use App\Models\ClientMemoryItem;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\TranscriptStore;
use App\Services\Views\SoundCheck;
use App\Services\Views\TranscriptConverter;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

require_once dirname(__DIR__).'/Api/Support/client_workspace_helpers.php';
require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';

/*
 * The sentence under "AI notes" of a project. It said "Off: nothing from this project is sent to the AI", and titles, translations,
 * live help and questions went all the same. Here each of its words is tried with the switch off, and the places that look at the
 * switch are counted: whoever changes one of them has to read the sentence again.
 */
const AI_NOTES_SAYS = 'Notes after every call, and the memory. Off: neither is made by itself in this project. Other things still use the AI, for example titles, translations, some suggested fixes, live help and your questions.';
const AI_NOTES_SAYS_UR = 'ہر کال کے بعد نوٹس، اور یادداشت۔ بند ہو تو اس پروجیکٹ میں ان میں سے کچھ بھی خود بخود نہیں بنتا۔ دوسرے کام پھر بھی اے آئی سے ہوتے ہیں، جیسے عنوان، ترجمے، کچھ تجویز کردہ درستیاں، لائیو مدد اور آپ کے سوالات۔';
const AI_NOTES_NOT_IN_PLAN = 'AI notes are not in your plan. Other things still use the AI, for example titles.';
const AI_NOTES_NOT_IN_PLAN_UR = 'اے آئی نوٹس آپ کے پلان میں شامل نہیں۔ دوسرے کام پھر بھی اے آئی سے ہوتے ہیں، جیسے عنوان۔';
const AI_NOTES_IN_THE_GUIDE = '**AI notes** can be switched off per project: then no call notes and no memory lines are made there by themselves. **Write notes** (in the apps **Write call notes**) still makes them for one call, and other things still use the AI, for example titles, translations, some suggested fixes, live help and your questions.';

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    assistRelaySetUp();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->device = assistPerson('business');
    $this->project = Fx::client($this->device->user, 'Acme');
    $this->project->update(['ai_notes' => false]);
    $this->project->keyterms()->create(['term' => 'Login']);
    $this->app_ = $this->api(Fx::token($this->device));
    /** An Urdu call of the project whose text an engine has just finished, with everything that follows by itself. */
    $this->finished = function (): string {
        $call = Fx::session($this->device->user, $this->device, ['client_id' => $this->project->id, 'title' => null, 'source_app' => 'voice_note']);
        $text = $call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Processing, 'language' => 'ur']);
        app(TranscriptStore::class)->complete($text, new NormalizedTranscript("Me: میٹنگ کا ٹائم کیا ہے\nMe: ٹیکس فارم ٹھیک کرنا ہے\nMe: لوگو نیلا ہوگا\nMe: پیر کو شروع کریں گے", [
            new Segment(1, 'Me', 0, 1000, 'میٹنگ کا ٹائم کیا ہے'), new Segment(1, 'Me', 1500, 3000, 'ٹیکس فارم ٹھیک کرنا ہے'),
            new Segment(1, 'Me', 3500, 4500, 'لوگو نیلا ہوگا'), new Segment(1, 'Me', 5000, 6000, 'پیر کو شروع کریں گے'),
        ], 'ur'));

        return $call->id;
    };
    $this->plan = fn (string $key) => Workspace::query()->whereKey($this->device->workspace_id)->update(['plan_id' => Plan::query()->where('key', $key)->value('id')]);
    $this->page = fn (): string => html_entity_decode((string) $this->actingAs($this->device->user->fresh(), 'web')->get('/app/clients/'.$this->project->id)->assertOk()->getContent());
});

afterEach(fn () => Fx::cleanupDisks());

it('stands under the switch of a project, on or off', function (bool $isOn) {
    $this->project->update(['ai_notes' => $isOn]);

    expect(($this->page)())->toContain(AI_NOTES_SAYS)->not->toContain(AI_NOTES_NOT_IN_PLAN)->not->toContain('nothing from this project');
})->with(['on' => true, 'off' => false]);

it('says in a plan without AI notes what goes on all the same: the switch is drawn off there, and nobody can press it', function () {
    ($this->plan)('free');
    $this->project->update(['ai_notes' => true]);
    Queue::fake();

    ($this->finished)();

    Queue::assertPushed(MakeAutoTitleJob::class);
    Queue::assertPushed(MakeSuggestedFixesJob::class);
    Queue::assertNotPushed(MakeCallNotesJob::class);
    expect(($this->page)())->toContain(AI_NOTES_NOT_IN_PLAN)->not->toContain(AI_NOTES_SAYS);
});

it('is the same in the apps, in both languages, and the guide and Help say it too', function () {
    $read = fn (string $file): string => (string) file_get_contents(base_path($file));
    $urdu = fn (string $file): array => (array) json_decode($read($file), true);

    expect($urdu('lang/ur.json'))->toMatchArray([AI_NOTES_SAYS => AI_NOTES_SAYS_UR, AI_NOTES_NOT_IN_PLAN => AI_NOTES_NOT_IN_PLAN_UR])
        ->and($urdu('../desktop/src/i18n/ur.json'))->toMatchArray([AI_NOTES_SAYS => AI_NOTES_SAYS_UR])
        ->and($read('../desktop/src/v2/workspace/WorkspaceV2.tsx'))->toContain('hint={t("'.AI_NOTES_SAYS.'")}')
        ->and($read('../desktop/src/views/main/ClientWorkspace.tsx'))->toContain('>'.AI_NOTES_SAYS.'<')
        ->and($read('../mobile/app/src/main/res/values/strings_v2_workspace.xml'))->toContain('<string name="v2_ws_ai_notes_help">'.AI_NOTES_SAYS.'</string>')
        ->and($read('../mobile/app/src/main/res/values-ur/strings_v2_workspace.xml'))->toContain('<string name="v2_ws_ai_notes_help">'.AI_NOTES_SAYS_UR.'</string>')
        ->and($read('../mobile/app/src/main/java/com/echoledger/mobile/ui/ClientWorkspace.kt'))->toContain('"'.AI_NOTES_SAYS.'"');
    foreach (['../docs/USER_GUIDE.md', 'resources/help/user-guide.md'] as $guide) {
        expect((string) preg_replace('/\s+/', ' ', $read($guide)))->toContain(AI_NOTES_IN_THE_GUIDE);
    }
});

describe('with the switch off', function () {
    it('no notes and no memory are made by themselves, and titles and translations are', function () {
        Queue::fake();

        ($this->finished)();

        Queue::assertNotPushed(MakeCallNotesJob::class);
        Queue::assertNotPushed(MakeSuggestedFixesJob::class);
        Queue::assertPushed(MakeAutoTitleJob::class);
        Queue::assertPushed(MakeTranscriptViewsJob::class);
    });

    it('"Write notes" makes notes and memory for one call, and the fixes too, so they stop only by themselves', function () {
        Queue::fake();
        $call = ($this->finished)();
        $ai = fakeClientAi();

        $this->app_->postJson("/api/sessions/{$call}/notes")->assertStatus(202);
        Queue::assertPushed(MakeCallNotesJob::class, function (MakeCallNotesJob $job): bool {
            app()->call([$job, 'handle']);

            return true;
        });

        expect(array_column($ai->calls, 0))->toContain('notes', 'fixes')
            ->and(ClientMemoryItem::query()->withoutGlobalScopes()->where('client_id', $this->project->id)->exists())->toBeTrue();
    });

    it('a word that was misheard is suggested with the translation of a call: some fixes come all the same', function () {
        Queue::fake();
        $call = ($this->finished)();
        app()->instance(TranscriptConverter::class, new class implements TranscriptConverter
        {
            public function convert(array $lines, string $language, array $views): array
            {
                $roman = static fn (string $line): string => implode(' ', array_map(SoundCheck::plainRoman(...), SoundCheck::words($line)));

                return ['lines' => array_map(static fn (string $line): array => array_intersect_key(['roman' => $roman($line), 'english' => 'E: '.$line, 'urdu' => $line], array_flip($views)), $lines),
                    'misheard' => [0 => [['from' => 'ٹائم', 'to' => 'وقت']]], 'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
            }
        });
        Queue::assertPushed(MakeTranscriptViewsJob::class, function (MakeTranscriptViewsJob $job): bool {
            app()->call([$job, 'handle']);

            return true;
        });

        $fixes = CaptureSession::query()->withoutGlobalScopes()->findOrFail($call)->finalTranscript->meta['suggestions'] ?? [];
        expect(array_map(static fn (array $fix): array => [$fix['from'], $fix['to'], $fix['status']], $fixes))->toBe([['ٹائم', 'وقت', 'open']])
            // So they stand among what goes on, and not among what stops.
            ->and(Str::after(AI_NOTES_SAYS, 'Other things'))->toContain('some suggested fixes')->and(Str::before(AI_NOTES_SAYS, 'Other things'))->not->toContain('fixes');
    });

    it('a question is answered', function () {
        Queue::fake();
        ($this->finished)();
        $ai = fakeClientAi();

        $this->app_->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'ٹیکس فارم'])->assertOk();

        expect(array_column($ai->calls, 0))->toBe(['ask']);
    });

    it('live help starts in a call of the project', function () {
        $prep = AssistPrep::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'client_id' => $this->project->id,
            'meeting_type' => 'existing_client', 'title' => 'Acme check-in', 'hint_level' => 'outline', 'mode' => 'fast', 'language_help' => 'off']);
        $call = Fx::session($this->device->user, $this->device, ['status' => SessionStatus::Recording, 'client_id' => $this->project->id]);

        $this->app_->postJson('/api/assist/sessions', ['platform' => 'desktop', 'prep_id' => $prep->id, 'recording_session_id' => $call->id])->assertCreated();
    });
});

it('is read again when a way to the AI begins or ends to look at the switch', function () {
    $looks = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_contains((string) file_get_contents($file->getPathname()), 'ai_notes')) {
            $times = preg_match_all('/->ai_notes\b/', php_strip_whitespace($file->getPathname()));
            $times === 0 ?: $looks[str_replace(app_path().'/', '', $file->getPathname())] = $times;
        }
    }
    ksort($looks);

    expect($looks)->toBe([
        // They show it or save it.
        'Filament/Resources/Clients/Pages/ViewClient.php' => 2,
        'Http/Controllers/Api/ClientWorkspaceController.php' => 1,
        'Http/Controllers/Api/ConfigController.php' => 1,
        // Notes and memory by themselves, and the suggested fixes that come with them.
        'Services/ClientAi/ClientWorkspace.php' => 1,
        // Names and sentences before a call, and what calls and papers say (with the pages after a call): where these are open.
        'Services/Madad/Pack/NameForms.php' => 1,
        'Services/Madad/Pack/Sentences.php' => 1,
        'Services/Madad/Reading/ReadForFacts.php' => 1,
        'Services/Madad/Reading/ReadingCredits.php' => 1,
        // The brief that a project's first page writes by itself.
        'Services/Projects/ProjectOverview.php' => 1,
    ], 'The switch "AI notes" of a project is looked at in another place now. Is the sentence under it still true? "'.AI_NOTES_SAYS.'" It stands on the project\'s page, in both apps, in the guide and in Help (see the constants in this file).');
});
