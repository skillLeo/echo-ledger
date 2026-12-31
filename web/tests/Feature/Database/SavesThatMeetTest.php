<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Jobs\MakeAssistReportJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Models\ClientMemoryItem;
use App\Models\ConnectedApp;
use App\Models\Device;
use App\Models\Plan;
use App\Models\PracticeSpeechGrant;
use App\Models\ProviderDeletion;
use App\Models\SttGrant;
use App\Models\Transcript;
use App\Models\UpgradeRequest;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountDeletion;
use App\Services\Assist\AssistBudget;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\PracticeSpeech;
use App\Services\Connector\ConnectedApps;
use App\Services\EngineComparison;
use App\Services\EngineWait;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\PairingService;
use App\Services\Retranscriber;
use App\Services\TranscriptStore;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\SttGrants;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\Workspaces;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/meeting_saves.php';
require_once __DIR__.'/../Assist/Support/assist_helpers.php';
require_once __DIR__.'/../Connector/Support/connector_helpers.php';

/*
 * More saves that meet (LocksReadTheNewestRowTest has the first ones and how to run them on a real server): plans,
 * devices, accounts, Practice, reports, connected apps and engines. The ones where somebody has to wait for a lock run
 * on MariaDB and MySQL only, since SQLite in memory has none.
 */

const ONLY_WITH_LOCKS = 'Only MariaDB and MySQL lock rows.';

beforeEach(function () {
    saveForEverybody($this);
    Mail::fake();
    $this->owner = Fx::user(['name' => 'Omar Owner', 'email' => 'omar@example.test']);
    $this->team = Workspace::query()->findOrFail($this->owner->current_workspace_id);
});

afterEach(function () {
    putBackWhatWasThere($this);
    Fx::cleanupDisks();
});

describe('plans and devices', function () {
    it('asks for a plan from the one the workspace is on now', function () {
        $this->team->forceFill(['plan_id' => Plan::free()->id, 'plan_expires_at' => null])->save();
        $end = now()->addMonth()->startOfSecond();
        // Our team puts the workspace on a higher plan right after the request has read the old one.
        $happened = meanwhile('/^select .* from workspaces/', fn () => Workspace::query()->whereKey($this->team->id)
            ->update(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => $end]));

        $request = app(UpgradeRequests::class)->create($this->owner, $this->team->id, 'pro', null, confirmRetention: true);

        // From Free it would be a move up that starts at once and ends the paid month.
        expect($happened())->toBe(1)->and($request->direction)->toBe(UpgradeRequest::LOWER);
    });

    it('gives a plan\'s last place for a device to one of two that sign in at the same moment', function () {
        Plan::query()->whereKey($this->team->plan_id)->update(['max_devices' => 1]);
        [$phone, $mac] = [app(PairingService::class)->createCode($this->owner), app(PairingService::class)->createCode($this->owner)];
        $signIn = fn (string $code, string $name): array => app(PairingService::class)->redeem($code, ['name' => $name, 'platform' => 'macos']);
        $waits = null;
        $happened = meanwhile('/^select count\(\*\) .* from devices/', function () use ($signIn, $mac, &$waits): void {
            $waits = hasToWait(fn () => $signIn($mac, 'Mac'));
        });
        $signIn($phone, 'Phone');

        expect($happened())->toBe(1)->and($waits)->toBeTrue()
            ->and(fn () => $signIn($mac, 'Mac'))->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('device_limit_reached'))
            ->and(Device::query()->withoutGlobalScopes()->where('user_id', $this->owner->id)->pluck('name')->all())->toBe(['Phone']);
    })->skip(fn () => ! locksRows(), ONLY_WITH_LOCKS);
});

it('takes the workspace before the person when a device signs in, as a plan request does', function () {
    $waits = null;
    $happened = meanwhile('/^select .* from users .*for update/', function () use (&$waits): void {
        $waits = hasToWait(fn () => Workspace::query()->whereKey($this->owner->current_workspace_id)->lockForUpdate()->first());
    });
    DB::transaction(fn () => app(PairingService::class)->createDevice((int) $this->owner->current_workspace_id, $this->owner->id, ['name' => 'Laptop', 'platform' => 'macos'], null));

    expect($happened())->toBe(1)->and($waits)->toBeTrue();
})->skip(fn () => ! locksRows(), ONLY_WITH_LOCKS);

it('never hands a team to a member who is just leaving when its owner\'s account goes', function () {
    $team = Workspace::query()->findOrFail($this->owner->current_workspace_id);
    $member = User::factory()->create();
    app(Workspaces::class)->addMember($team, $member);
    $leaves = fn () => app(Workspaces::class)->removeMember(Workspace::query()->findOrFail($team->id), User::query()->findOrFail($member->id));
    $waits = null;
    $happened = meanwhile('/^select .* from workspace_user .*order by/', function () use ($leaves, &$waits): void {
        $waits = hasToWait($leaves);
    });

    expect(app(Workspaces::class)->ownerAfter($team, $this->owner))->toBe($member->id)->and($happened())->toBe(1)->and($waits)->toBeTrue()
        // They are the owner now, and the last one: leaving is refused, so the team keeps one.
        ->and($leaves)->toThrow(InvalidArgumentException::class);
})->skip(fn () => ! locksRows(), ONLY_WITH_LOCKS);

it('keeps both answers of a prep that are changed at the same moment, and none under another question', function () {
    $prep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $this->owner->current_workspace_id, 'user_id' => $this->owner->id, 'meeting_type' => 'interview', 'title' => 'Interview',
        'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
    $questions = fn (string ...$asked): array => ['questions' => array_map(fn (string $q): array => ['q' => $q, 'why' => '', 'answer' => 'Made.', 'type' => 'other'], $asked)];
    $prep->forceFill(['prep_status' => 'ready', 'prep_result' => $questions('Why us?', 'Your last job?')])->save();
    $read = fn (): AssistPrep => AssistPrep::query()->withoutGlobalScopes()->findOrFail($prep->id);
    [$laptop, $phone] = [$read(), $read()];
    app(AssistPrepWork::class)->editAnswer($laptop, 0, 'The team.');
    app(AssistPrepWork::class)->editAnswer($phone, 1, 'At a bank.');

    expect(array_column($read()->prep_result['questions'], 'answer'))->toBe(['The team.', 'At a bank.'])->and($read()->prep_pack)->toContain('The team.')->toContain('At a bank.');

    $old = $read();
    $read()->forceFill(['prep_result' => $questions('Another question?')])->save();
    expect(fn () => app(AssistPrepWork::class)->editAnswer($old, 0, 'The team.'))->toThrow(NotFoundHttpException::class)
        ->and($read()->prep_result['questions'][0]['answer'])->toBe('Made.');
});

describe('"Keep my account" while accounts are erased', function () {
    beforeEach(function () {
        Fx::fakeRecordingsDisk();
        $this->leaving = function (string $name, int $minutes): User {
            $user = Fx::user(['name' => $name]);
            $user->forceFill(['deletion_requested_at' => now()->subDays(7), 'deletes_at' => now()->subMinutes($minutes)])->save();

            return $user;
        };
    });

    it('keeps the account of a person who chose it while another one was being erased', function () {
        [$first, $second] = [($this->leaving)('First', 9), ($this->leaving)('Second', 5)];
        $happened = meanwhile('/^delete from users/', fn () => app(AccountDeletion::class)->cancel(User::query()->findOrFail($second->id)));

        Artisan::call('echoledger:erase-accounts');

        expect($happened())->toBe(1)->and(User::query()->find($first->id))->toBeNull()
            ->and(User::query()->find($second->id)?->deletes_at)->toBeNull()
            ->and(User::query()->whereKey($second->id)->exists())->toBeTrue();
    });

    it('never says an account is kept that is being erased', function () {
        $person = ($this->leaving)('Late', 5);
        $answer = null;
        $keep = function () use ($person, &$answer): void {
            try {
                app(AccountDeletion::class)->cancel($person);
                $answer = 'kept';
            } catch (ApiError $e) {
                $answer = $e->apiCode();
            }
        };
        $happened = meanwhile('/^(delete|update) /', function () use ($keep, $person): void {
            hasToWait(fn () => User::query()->findOrFail($person->id) && $keep());
        });

        Artisan::call('echoledger:erase-accounts');
        expect($happened())->toBe(1)->and($answer)->toBe('deletion_scheduled')->and(User::query()->whereKey($person->id)->exists())->toBeFalse();

        // And a moment later, on a page that still shows the button.
        $answer = null;
        $keep();
        expect($answer)->toBe('deletion_scheduled');
    });
});

describe('the speech of a practice', function () {
    beforeEach(function () {
        $this->device = Fx::device($this->owner, ['workspace_id' => $this->team->id]);
        Plan::query()->whereKey($this->team->plan_id)->update(['practice_minutes' => 600, 'practice_usd' => 0.10]);
        $this->practice = AssistSession::query()->create(['workspace_id' => $this->team->id, 'user_id' => $this->owner->id, 'device_id' => $this->device->id,
            'mode' => 'fast', 'practice' => true, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()->subHour(), 'last_token_at' => now()]);
        PracticeSpeechGrant::query()->create(['user_id' => $this->owner->id, 'device_id' => $this->device->id, 'assist_session_id' => $this->practice->id,
            'provider' => 'assemblyai', 'minted_at' => now(), 'lifetime_ms' => 915_000, 'open_until' => now()->addMinutes(20)]);
        // Twelve minutes: 9 of the 10 cents.
        $this->report = fn (): array => app(PracticeSpeech::class)->report($this->device, $this->practice, ['report_id' => 'prac-1', 'use_case' => 'practice',
            'provider' => 'assemblyai', 'session_id' => $this->practice->id, 'streamed_ms' => 720_000, 'channels' => 1], app(UsageLedger::class));
    });

    it('is paid from the budget one after the other with the practice\'s questions', function () {
        grantStreaming($this->device);
        $id = $this->practice->id;
        $ask = fn (): ?AssistUsage => app(AssistBudget::class)->reserve(AssistSession::query()->withoutGlobalScopes()->findOrFail($id), 'ask', 'claude-haiku-5-5', 5, 'ask-1');
        $waits = null;
        // The report has read what is left, and has not saved yet.
        $happened = meanwhile('/^select .* from assist_usage/', function () use ($ask, &$waits): void {
            $waits = hasToWait($ask);
        });

        expect(($this->report)()['entry']->use_case)->toBe('practice')->and($happened())->toBe(1)->and($waits)->toBeTrue()
            ->and($ask())->toBeNull()
            ->and(app(AssistPlans::class)->left($this->team->id, $this->owner->id, true)['cents_left'])->toBe(1);
    })->skip(fn () => ! locksRows(), ONLY_WITH_LOCKS);

    it('never waits for the charge of an unreported token that waits for it', function () {
        grantStreaming($this->device);
        $grant = SttGrant::query()->create(['user_id' => $this->owner->id, 'workspace_id' => $this->team->id, 'device_id' => $this->device->id, 'kind' => 'practice', 'use_case' => 'practice',
            'provider' => 'assemblyai', 'channels' => 1, 'length_seconds' => 900, 'reports_all' => true, 'minted_at' => now()->subHours(2), 'open_until' => now()->subHour()]);
        $report = $this->report;
        $waits = null;
        // The charge holds the token's row. The report stops at the person's row, before it holds anything itself.
        $happened = meanwhile('/^select .* from stt_grants .* for update/', function () use ($report, &$waits): void {
            $waits = hasToWait($report);
        });
        app(SttGrants::class)->chargeExpired();

        expect($happened())->toBe(1)->and($waits)->toBeTrue()->and($grant->fresh()->charged_at)->not->toBeNull()
            ->and(($this->report)()['duplicate'])->toBeFalse();
    })->skip(fn () => ! locksRows(), ONLY_WITH_LOCKS);

    it('counts what another report of the device took from its streaming time at the same moment', function () {
        // The cache in the database, as on the server: a transaction sees it as it was when it began.
        config(['cache.default' => 'database']);
        Cache::forgetDriver('database');
        $this->freezeTime();
        grantStreaming($this->device);
        $device = $this->device;
        $happened = meanwhile('/^select \* from usage_ledger/', function () use ($device): void {
            Cache::forgetDriver('database');
            app(StreamingGrants::class)->take($device, 600_000);
            Cache::forgetDriver('database');
        });
        ($this->report)();

        // A token 47 hours ago, and five minutes more: all of it less the 12 and the 10 minutes.
        expect($happened())->toBe(1)
            ->and(app(StreamingGrants::class)->take($device, 1_000_000_000))->toBe((47 * 3600 + StreamingGrants::SLACK_SECONDS) * 1000 - 720_000 - 600_000);
    });
});

describe('the report of a call', function () {
    beforeEach(function () {
        assistRelaySetUp();
        Queue::fake();
        $this->ai = fakeAssistReportAi();
        $this->device = assistPerson('pro');
        $this->project = Fx::client($this->device->user, 'Acme');
        $prep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'client_id' => $this->project->id,
            'meeting_type' => 'existing_client', 'title' => 'Weekly call', 'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'done']);
        $call = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'device_id' => $this->device->id,
            'assist_prep_id' => $prep->id, 'mode' => 'fast', 'plan' => 'pro', 'practice' => false, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()->subMinutes(5)]);
        AssistTurn::query()->create(['assist_session_id' => $call->id, 'client_ref' => 'o-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'When can you start?', 'is_question' => true]);
        AssistTurn::query()->create(['assist_session_id' => $call->id, 'client_ref' => 'm-1', 'channel' => 'me', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'I will send the portfolio by Friday.']);
        AssistSessionController::close($call, now());
        $this->call = fn (): AssistSession => AssistSession::query()->withoutGlobalScopes()->findOrFail($call->id);
        $this->id = $call->id;
        $this->kept = fn (): int => ClientMemoryItem::query()->withoutGlobalScopes()->where('client_id', $this->project->id)->count();
    });

    it('is made and paid once when End came twice', function () {
        (new MakeAssistReportJob($this->id))->handle();
        (new MakeAssistReportJob($this->id))->handle();

        expect($this->ai->inputs)->toHaveCount(1)->and(($this->call)()->report['ai']['runs'])->toBe(1)
            ->and(($this->call)()->report['action_items'])->toHaveCount(2)->and(($this->kept)())->toBe(0);
    });

    it('leaves nothing of a call in the project\'s memory that was deleted while the report was being written', function () {
        $happened = meanwhile('/^select .* from assist_turns/', fn () => AssistRecords::eraseSession(($this->call)()));
        (new MakeAssistReportJob($this->id))->handle();

        expect($happened())->toBe(1)->and($this->ai->inputs)->toHaveCount(1)->and(($this->kept)())->toBe(0)
            ->and(($this->call)()->trashed())->toBeTrue()->and(($this->call)()->report)->toBeNull();
    });

    it('goes with the call, also when it came while the call was being deleted', function () {
        $read = ($this->call)();
        asSomebodyElse(fn () => (new MakeAssistReportJob($this->id))->handle());
        expect(($this->call)()->report)->not->toBeNull();
        AssistRecords::eraseSession($read);

        expect(($this->call)()->trashed())->toBeTrue()->and(($this->call)()->report)->toBeNull()->and(($this->call)()->report_status)->toBe('none')->and(($this->kept)())->toBe(0);
    });
});

it('leaves a disconnected app no token, also when it was just getting one', function () {
    connectorKeys();
    $client = connectorRegister($this);
    [$verifier, $challenge] = connectorPkce();
    connectorExchange($this, $client, connectorAllow($this, $this->owner, $client, $challenge), $verifier)->assertOk();
    // It asks the person again, and trades the new code for tokens while they press Disconnect.
    Passport::token()->newQuery()->update(['revoked' => true]);
    [$newVerifier, $newChallenge] = connectorPkce();
    $code = connectorAllow($this, $this->owner, $client, $newChallenge);
    $happened = meanwhile('/^update oauth_access_tokens set revoked/', fn () => connectorExchange($this, $client, $code, $newVerifier));

    expect(app(ConnectedApps::class)->disconnect($this->owner, ConnectedApp::query()->sole()->id))->toBeTrue()
        ->and($happened())->toBe(1)
        ->and(Passport::token()->newQuery()->where('revoked', false)->count())->toBe(0)
        ->and(Passport::refreshToken()->newQuery()->where('revoked', false)->count())->toBe(0);
});

describe('a run somebody else went on with', function () {
    beforeEach(function () {
        Queue::fake();
        $this->session = Fx::session($this->owner, null, ['language' => 'ur', 'status' => SessionStatus::Processing]);
        $this->id = Fx::transcript($this->session)->id;
        $this->read = fn (): Transcript => Transcript::query()->findOrFail($this->id);
        ($this->read)()->update(['language' => 'ur', 'status' => TranscriptStatus::Processing, 'segments' => null, 'text' => null, 'completed_at' => null, 'provider_job_id' => 'job-1']);
        $this->said = fn (string $words): NormalizedTranscript => new NormalizedTranscript('Me: '.$words, [new Segment(1, 'Me', 0, 1000, $words)], 'ur');
    });

    it('does not wait for its engine again once its words are here', function () {
        [$check, $result] = [($this->read)(), asSomebodyElse($this->read)];
        asSomebodyElse(fn () => app(TranscriptStore::class)->complete($result, ($this->said)('Salam')));
        app(EngineWait::class)->hold($check, EngineWait::UNAVAILABLE);

        expect(($this->read)()->status)->toBe(TranscriptStatus::Completed)->and(array_column(($this->read)()->segments, 'text'))->toBe(['Salam']);
        Queue::assertNotPushed(TranscribeFinalJob::class);
    });

    it('takes nothing from the engine it left', function () {
        [$late, $error] = [($this->read)(), ($this->read)()];
        ($this->read)()->update(['provider' => 'soniox', 'status' => TranscriptStatus::Pending, 'provider_job_id' => null, 'meta' => ['route' => ['used' => 'soniox', 'fallback' => true]]]);
        app(TranscriptStore::class)->complete($late, ($this->said)('Old words'));
        app(TranscriptStore::class)->failWith($error, TranscriptErrorCode::ProviderTimeout);

        expect(($this->read)()->only(['provider', 'status', 'provider_job_id', 'text']))->toBe(['provider' => 'soniox', 'status' => TranscriptStatus::Pending, 'provider_job_id' => null, 'text' => null])
            ->and(($this->read)()->meta['route'])->toBe(['used' => 'soniox', 'fallback' => true]);
    });

    it('leaves no copy at the engine it left, and books what that one cost, when its words come too late', function () {
        // An engine that answers in the same call and keeps a copy: the copy's number comes with the answer, no row has it.
        ($this->read)()->update(['provider' => 'elevenlabs', 'provider_job_id' => null, 'attempts' => 1]);
        $late = ($this->read)();
        ($this->read)()->update(['provider' => 'soniox', 'status' => TranscriptStatus::Pending, 'attempts' => 0, 'meta' => ['earlier_runs' => 1]]);
        app(TranscriptStore::class)->complete($late->fill(['provider_job_id' => 'el-9', 'provider_transcript_id' => 'el-9']), ($this->said)('Old words'));

        expect(($this->read)()->only(['provider', 'provider_job_id', 'text']))->toBe(['provider' => 'soniox', 'provider_job_id' => null, 'text' => null])
            ->and(ProviderDeletion::query()->get(['provider', 'provider_job_id', 'provider_transcript_id'])->toArray())->toBe([['provider' => 'elevenlabs', 'provider_job_id' => 'el-9', 'provider_transcript_id' => 'el-9']]);
        $cost = UsageLedgerEntry::query()->withoutGlobalScopes()->where('transcript_id', $this->id)->sole();
        expect($cost->only(['provider', 'billable', 'billed_ms']))->toBe(['provider' => 'elevenlabs', 'billable' => true, 'billed_ms' => 0])->and((float) $cost->cost_usd)->toBeGreaterThan(0.0);
    });

    it('is started again once when its message and the hourly check bring the same words in Hindi letters', function () {
        [$message, $check] = [($this->read)(), ($this->read)()];
        // Long enough to be judged (ScriptCheck::MIN_LETTERS).
        $words = ($this->said)(str_repeat('नमस्ते आप कैसे हैं ', 4));
        app(TranscriptStore::class)->complete($message, $words);
        app(TranscriptStore::class)->complete($check, $words);

        Queue::assertPushed(TranscribeFinalJob::class, 1);
        expect(($this->read)()->only(['status', 'provider_job_id']))->toBe(['status' => TranscriptStatus::Pending, 'provider_job_id' => null])
            ->and(($this->read)()->meta)->toMatchArray(['forced_language' => 'ur', 'forced_reason' => 'devanagari'])
            ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('transcript_id', $this->id)->count())->toBe(1);
    });

    it('still takes its words when it was only marked failed meanwhile', function () {
        $result = ($this->read)();
        ($this->read)()->update(['status' => TranscriptStatus::Failed, 'error' => 'No answer.', 'meta' => ['late' => true]]);
        app(TranscriptStore::class)->complete($result, ($this->said)('Salam'));

        expect(($this->read)()->status)->toBe(TranscriptStatus::Completed)->and(array_column(($this->read)()->segments, 'text'))->toBe(['Salam'])
            ->and(($this->read)()->meta['late'])->toBeTrue();
    });

    it('starts with the job\'s own number, whichever of the two is saved first', function () {
        ($this->read)()->update(['provider_job_id' => null]);
        $result = ($this->read)();
        ($this->read)()->update(['provider_job_id' => 'job-2']);
        app(TranscriptStore::class)->complete($result, ($this->said)('Salam'));

        expect(($this->read)()->status)->toBe(TranscriptStatus::Completed)->and(($this->read)()->provider_job_id)->toBe('job-2');
    });

    it('never throws away the version a person chooses while a comparison run becomes the transcript', function () {
        ($this->read)()->update(['status' => TranscriptStatus::Completed, 'text' => 'Old', 'segments' => []]);
        $of = fn (TranscriptKind $kind, string $text): Transcript => Transcript::query()->create(['capture_session_id' => $this->session->id, 'kind' => $kind, 'provider' => 'soniox',
            'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => $text]);
        [$improved, $run] = [$of(TranscriptKind::Alternate, 'Improved'), $of(TranscriptKind::Trial, 'Trial')];
        $chosen = fn (): bool => app(Retranscriber::class)->choose(Transcript::query()->findOrFail($improved->id));
        $waits = null;
        $happened = meanwhile('/^select .* from transcripts .*kind/', function () use ($chosen, &$waits): void {
            $waits = hasToWait($chosen);
        });
        app(EngineComparison::class)->useAsTranscript($run);

        // The choice waits, and then finds that its version made room: it is told so, and nothing it chose is lost.
        expect($happened())->toBe(1)->and($waits)->toBeTrue()
            ->and(Transcript::query()->where('capture_session_id', $this->session->id)->pluck('text', 'kind')->all())->toEqualCanonicalizing(['final' => 'Trial', 'alternate' => 'Old']);
    })->skip(fn () => ! locksRows(), ONLY_WITH_LOCKS);
});
