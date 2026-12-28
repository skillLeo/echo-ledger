<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Support\HintLine;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientMemoryItem;
use App\Models\Transcript;
use App\Services\Assist\AssistAsk;
use App\Services\Assist\AssistReport;
use App\Services\Assist\PrepKeyTerms;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientAi;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\NumberChecks;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\Views\SoundCheck;
use App\Services\Views\TranscriptConverter;
use App\Services\Views\TranscriptViews;
use App\Stt\Data\StreamingRequest;
use App\Stt\KeytermPolicy;
use App\Stt\SttManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';
require_once __DIR__.'/../Assist/Support/assist_helpers.php';

uses(InteractsWithDeviceApi::class);

/*
| Madad's care for numbers is one switch for the whole server (flag gt_numbers, App\Services\NumberChecks), off until the
| admin turns it on. Off, the engines, the AI and the people get exactly what they got before Madad. What each part does
| while it is on stands in its own tests, which turn it on (checkNumbers()).
*/

/** What people saved, with numbers in it, and what an engine is sent of it while the switch is on. */
const NUMBER_TERMS = ['Farah Khan', '10Pearls', 'Studio 54', 'Q3', 'SAR 4,000'];

const NUMBER_TERMS_SENT = ['Farah Khan', 'Studio'];

describe('the switch', function (): void {
    it('is off at the start, and only "everyone" turns it on', function (): void {
        $flags = app(InterfaceFlags::class);
        expect(NumberChecks::on())->toBeFalse();

        // An engine's request and a job have no person to ask for: a list of people changes nothing for anybody.
        $person = Fx::user();
        $flags->set(InterfaceFlags::GT_NUMBERS, false, 0, [(int) $person->current_workspace_id], [$person->id], 'off');
        expect(NumberChecks::on())->toBeFalse();

        checkNumbers();
        expect(NumberChecks::on())->toBeTrue();
        $flags->set(InterfaceFlags::GT_NUMBERS, false, 0, [], [], 'off');
        expect(NumberChecks::on())->toBeFalse();
    });

    it('is told to no app', function (): void {
        checkNumbers();
        expect(InterfaceFlags::SERVER_ONLY)->toContain(InterfaceFlags::GT_NUMBERS)->and(InterfaceFlags::names())->not->toContain(InterfaceFlags::GT_NUMBERS)
            ->and(InterfaceFlags::LABELS[InterfaceFlags::GT_NUMBERS])->toStartWith('Madad: ')->toContain('(verify)');
    });

    it('is asked for only where there is a number to take out', function (): void {
        // A change of a switch reads all of them again and keeps them (CallSoundOnSite::remember): here nothing is known yet.
        app(InterfaceFlags::class)->forget();
        $asked = 0;
        DB::listen(function ($query) use (&$asked): void {
            $asked += (int) str_contains($query->sql, 'interface_flags');
        });
        expect(KeytermPolicy::toSend(['Farah Khan', 'Al Noor']))->toBe(['Farah Khan', 'Al Noor'])->and($asked)->toBe(0)
            ->and(KeytermPolicy::toSend(['Studio 54']))->toBe(['Studio 54'])->and($asked)->toBeGreaterThan(0);
    });

    it('is known with its new value right after a change, and nothing older is kept', function (): void {
        foreach ([true, false, true] as $on) {
            app(InterfaceFlags::class)->set(InterfaceFlags::GT_NUMBERS, $on, 0, [], []);
            expect(app(InterfaceFlags::class)->forEveryone(InterfaceFlags::GT_NUMBERS))->toBe($on)
                ->and(KeytermPolicy::toSend(['Studio 54']))->toBe($on ? ['Studio'] : ['Studio 54']);
        }
    });
});

describe('the words a speech engine is given', function (): void {
    beforeEach(function (): void {
        [$this->device, $this->token] = $this->enroll(platform: 'windows');
        $this->project = Client::factory()->create(['user_id' => $this->device->user_id]);
        foreach (NUMBER_TERMS as $term) {
            $this->project->keyterms()->create(['term' => $term]);
        }
    });

    it('go as people wrote them while it is off, and nothing is logged about them', function (): void {
        ClientContact::query()->create(['client_id' => $this->project->id, 'name' => 'Omar 0500000000']);
        app(SettingsRepository::class)->set('vocabulary.keyterms', ['Zong 4G']);
        Log::spy();

        expect(app(SttManager::class)->keytermsFor($this->project->fresh()))->toBe([...NUMBER_TERMS, 'Omar 0500000000', 'Zong 4G']);
        Log::shouldNotHaveReceived('info');

        checkNumbers();
        expect(app(SttManager::class)->keytermsFor($this->project->fresh()))->toBe([...NUMBER_TERMS_SENT, 'Omar', 'Zong']);
    });

    it('reach each live stream the same way', function (SttProviderKey $engine): void {
        foreach (['assemblyai', 'azure', 'soniox'] as $provider) {
            app(CredentialVault::class)->put($provider, 'api_key', "{$provider}_test_key_abcdef");
        }
        app(SettingsRepository::class)->set('azure.region', 'centralindia');
        Http::fake(['*' => Http::response(['token' => 'tmp', 'api_key' => 'tmp', 'expires_at' => now()->addMinutes(15)->toAtomString()])]);
        $sent = fn (): array => app(SttManager::class)->driver($engine)
            ->streamingGrant(new StreamingRequest(SttUseCase::LiveCaptions, ['me'], 16000, 'en', app(SttManager::class)->keytermsFor($this->project)))->keyterms;

        expect($sent())->toBe(NUMBER_TERMS);
        checkNumbers();
        expect($sent())->toBe(NUMBER_TERMS_SENT);
    })->with([SttProviderKey::AssemblyAi, SttProviderKey::AzureMai, SttProviderKey::Soniox]);

    it('never hold a number in a call of Madad, whatever the switch says', function (bool $on): void {
        if ($on) {
            checkNumbers();
        }

        expect(app(SttManager::class)->keytermsFor($this->project, neverNumbers: true))->toBe(NUMBER_TERMS_SENT);
    })->with([false, true]);

    it('keep what somebody typed for a call of the Call Assistant', function (): void {
        $prep = AssistPrep::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'meeting_type' => 'interview',
            'title' => 'Interview', 'company' => '10Pearls', 'counterpart' => 'Sara Khan', 'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);

        expect(app(PrepKeyTerms::class)->merged($prep, null))->toContain('10Pearls', 'Sara Khan');
        checkNumbers();
        expect(app(PrepKeyTerms::class)->merged($prep->fresh(), null))->toContain('Sara Khan')->not->toContain('10Pearls');
    });

    it('are offered after an edit, and named in the forms, as before', function (): void {
        $offered = fn (): array => TranscriptEditor::newTerms('see you there', 'see you there, Farah, for the i7 and PO-4471');
        expect($offered())->toBe(['Farah', 'i7', 'PO-4471'])->and(HintLine::for('Studio 54'))->toBeNull()->and(HintLine::forMany(NUMBER_TERMS))->toBeNull();

        checkNumbers();
        expect($offered())->toBe(['Farah'])->and(HintLine::for('Studio 54'))->not->toBeNull()->and(HintLine::forMany(NUMBER_TERMS))->not->toBeNull();
    });
});

describe('what the AI is asked and what it writes', function (): void {
    it('is asked for the brief and by Ask in the same words as before', function (): void {
        // The texts of 25 December 2026, before Madad.
        $before = [ClientAi::ASK_PROJECT => '59f116c8f0483ef1b78dd21bc2bd3f5e7cda3f64', ClientAi::ASK_RECORDING => 'f0044147b0699989f0e07e186e0c4b0798eed976',
            ClientAi::ASK_RECORDINGS => '2774233f124e1adc24fa0508e4d62eb905df00ad'];
        foreach ($before as $scope => $text) {
            expect(sha1(ClaudeClientAi::askRequest('Acme', [], [], [], 'When?', 'en', $scope)['system']))->toBe($text, $scope);
        }
        expect(ClaudeClientAi::askRequest('Acme', [], [], [], 'When?', 'en', verify: true)['system'])->toContain('exactly as written, and "(verify)" behind each that has it there. ')
            ->and(ClaudeClientAi::askRequest('Acme', [], [], [], 'When?', 'en', ClientAi::ASK_RECORDINGS, true)['system'])->not->toContain('(verify)');
    });

    it('stands in an answer and in a brief as it came', function (): void {
        Queue::fake();
        [$this->device, $this->token] = $this->enroll(platform: 'android');
        $this->asToken($this->token);
        app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
        fakeClientAi();
        $project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
        $session = clientCall($this, $project);
        $lines = Transcript::query()->where('capture_session_id', $session->id)->sole();
        // Nobody says the 15th, which the stand-in writes in its answer and in its brief.
        $lines->forceFill(['segments' => array_replace_recursive($lines->segments, [3 => ['text' => 'We launch in November 5']])])->save();
        app(ClientWorkspace::class)->makeNotes($session);
        $answer = fn (string $question): string => $this->postJson("/api/clients/{$project->id}/ask", ['question' => $question])->assertOk()->json('data.answer');
        $deadlines = fn (): array => app(ClientWorkspace::class)->refreshBrief($project->fresh())->sections['deadlines'];

        expect($answer('When do we launch?'))->toBe('Launch is on November 15.')->and($deadlines())->toBe(['Nov 15']);
        checkNumbers();
        // The brief first: Ask reads it, and the one written before the switch says the 15th as if it were sure. And another
        // question: the same one gets its first answer again for a while (AskOnce).
        expect($deadlines())->toBe(['Nov 15 (verify)'])->and($answer('When is the launch?'))->toBe('Launch is on November 15 (verify).');
    });

    it('stands in the report after a call, in its email and in the project\'s memory as it came', function (bool $on): void {
        assistRelaySetUp();
        if ($on) {
            checkNumbers();
        }
        $device = assistPerson('pro');
        $project = Fx::client($device->user, 'Acme');
        $prep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'client_id' => $project->id,
            'meeting_type' => 'general', 'title' => 'Acme', 'hint_level' => 'outline', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        $session = AssistSession::query()->withoutGlobalScopes()->create(['assist_prep_id' => $prep->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
            'mode' => 'fast', 'plan' => 'pro', 'practice' => false, 'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(5), 'ended_at' => now()]);
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 't0', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 5_000, 'text' => 'It is 4,500 dollars.', 'language' => 'en']);
        $session->forceFill(['summary' => 'It costs 5,400 dollars.', 'facts' => ['It costs 5,400 dollars']])->save();
        $email = ['subject' => 'The shop for $4,500', 'body' => "Hi Ali,\n\nIt costs \$4,500. You pay 60% first.\n\nBest,\nSara"];
        fakeAssistReportAi(['summary' => 'They pay 60% first.', 'summary_translation' => '', 'qa' => [], 'mistakes' => [], 'promises' => ['Send the plan on 15 March'],
            'grammar' => [], 'action_items' => ['Send an invoice for 2,700 dollars'], 'follow_up_email' => $email]);
        $report = app(AssistReport::class)->make($session->fresh(), null);
        fakeAssistAskAi(['answer' => 'They pay 60% first.', 'lines' => []]);
        $answer = app(AssistAsk::class)->ask($session->fresh(), 'What do they pay?')['answer'];

        $sign = $on ? ' (verify)' : '';
        expect($report['summary'])->toBe("They pay 60% first{$sign}.")
            ->and($report['running_summary'])->toBe("It costs 5,400 dollars{$sign}.")
            ->and($report['facts'])->toBe(["It costs 5,400 dollars{$sign}"])
            ->and($report['promises'])->toBe(["Send the plan on 15 March{$sign}"])
            ->and($report['action_items'])->toBe(["Send an invoice for 2,700 dollars{$sign}"])
            ->and($report)->not->toHaveKey('email_left_out')
            ->and($answer)->toBe("They pay 60% first{$sign}.")
            ->and(ClientMemoryItem::query()->withoutGlobalScopes()->sole()->text)->toBe("My action: Send an invoice for 2,700 dollars{$sign}");
        $on ? expect($report['follow_up_email']['left_out'])->toBe(['You pay 60% first.']) : expect($report['follow_up_email'])->toBe($email);
    })->with([false, true]);
});

describe('a translated line whose number differs', function (): void {
    beforeEach(function (): void {
        [$this->device, $this->token] = $this->enroll(platform: 'android');
        $this->asToken($this->token);
        app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
        // 50,000 for 15,000, in every request but the first line's; [$breaks]: the second request fails.
        $this->converter = fn (string $second, bool $breaks = false): object => tap(new class($second, $breaks) implements TranscriptConverter
        {
            /** @var list<list<int>> the lines of each request */
            public array $asked = [];

            public function __construct(private readonly string $second, private readonly bool $breaks) {}

            public function convert(array $lines, string $language, array $views): array
            {
                $this->asked[] = array_keys($lines);
                if ($this->breaks && count($this->asked) > 1) {
                    throw new RuntimeException('did not answer in time');
                }

                return ['lines' => array_map(fn (string $text): array => ['roman' => implode(' ', array_map(SoundCheck::plainRoman(...), SoundCheck::words($text))), 'urdu' => $text,
                    'english' => str_contains($text, 'قیمت') ? 'The price is 50,000 rupees' : $this->second], $lines),
                    'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5'];
            }
        }, fn (object $fake) => app()->instance(TranscriptConverter::class, $fake));
        $this->views = function (): array {
            $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);
            $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'x', 'segments' => [
                ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'قیمت پندرہ ہزار روپے ہے'],
                ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 1000, 'end_ms' => 1900, 'text' => 'آپ کیسے ہیں'],
            ]]);
            app(TranscriptViews::class)->make($transcript);

            return $this->getJson("/api/transcripts/{$transcript->id}/views")->assertOk()->json();
        };
        $this->check = ['english' => [0 => [['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => '50,000 rupees', 'at' => [13, 26]]]]];
    });

    it('is not asked for once more, and is marked all the same', function (): void {
        $fake = ($this->converter)('How are you');
        $state = ($this->views)();

        expect($fake->asked)->toBe([[0, 1]])
            ->and($state['english'])->toBe(['The price is 50,000 rupees', 'How are you'])
            ->and($state['kept'])->toBe([])
            ->and($state['check'])->toBe($this->check);
    });

    it('is asked for once more while the switch is on', function (): void {
        checkNumbers();
        $fake = ($this->converter)('How are you');
        $state = ($this->views)();

        expect($fake->asked)->toBe([[0, 1], [0]])->and($state['check'])->toBe($this->check);
    });

    it('goes with the lines that are asked for again because they are no translation at all', function (): void {
        // Hindi letters: such a line was asked for again before Madad too, alone, and keeps its own words then.
        $fake = ($this->converter)('आप कैसे हैं');
        $state = ($this->views)();

        expect($fake->asked)->toBe([[0, 1], [1]])
            ->and($state['kept'])->toBe(['english' => [1]])
            ->and($state['check'])->toBe($this->check);
    });

    it('ends as before when that second request fails', function (): void {
        ($this->converter)('आप कैसे हैं', breaks: true);
        expect(($this->views)()['status'])->toBe('failed');

        checkNumbers();
        ($this->converter)('आप कैसे हैं', breaks: true);
        expect(($this->views)()['status'])->toBe('ready');
    });
});
