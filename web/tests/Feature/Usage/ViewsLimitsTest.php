<?php

declare(strict_types=1);

use Anthropic\Client;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Admin\Pages\Settings;
use App\Jobs\MakeTranscriptViewsJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\Views\ClaudeTranscriptConverter;
use App\Services\Views\SoundCheck;
use App\Services\Views\TranscriptConverter;
use App\Services\Views\TranscriptViews;
use Filament\Facades\Filament;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * The views' own limits (since launch, 2.3; Admin › Settings, beside Show as): a workspace's views budget a month, the
 * longest transcript they are made for, and a wait after an edit so that a run of edits makes them once. Every run is
 * in the usage ledger before its first request.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
});

/**
 * A converter that answers every line (its Roman Urdu letter by letter, as the checks want it) and says what the ledger
 * held for the run when it was asked.
 */
function viewsLimitsConverter(?Throwable $fails = null): object
{
    $fake = new class($fails) implements TranscriptConverter
    {
        public int $runs = 0;

        /** @var list<float> the views' cost in the ledger when each request went out */
        public array $billedBefore = [];

        public function __construct(private readonly ?Throwable $fails) {}

        public function convert(array $lines, string $language, array $views): array
        {
            $this->runs++;
            $this->billedBefore[] = (float) UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'show_as')->sum('cost_usd');
            if ($this->fails !== null) {
                throw $this->fails;
            }

            return [
                'lines' => array_map(fn (string $t): array => array_intersect_key(['roman' => implode(' ', array_map(SoundCheck::plainRoman(...), SoundCheck::words($t))),
                    'english' => 'E: '.$t, 'urdu' => 'U: '.$t], array_flip($views)), $lines),
                'input_tokens' => 1000, 'output_tokens' => 2000, 'model' => 'claude-opus-5-5',
            ];
        }
    };
    app()->instance(TranscriptConverter::class, $fake);

    return $fake;
}

/** A finished Urdu call of the signed-in device, [$lines] long. */
function viewsLimitsCall(object $test, array $lines = ['آپ کیسے ہیں', 'میں ٹھیک ہوں']): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => 'ur', 'status' => 'completed']);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'ur',
        'text' => implode("\n", $lines), 'segments' => array_map(fn (string $text, int $i): array => ['channel' => 1 + $i % 2, 'speaker' => $i % 2 === 0 ? 'Me' : 'Client',
            'start_ms' => $i * 1500, 'end_ms' => $i * 1500 + 1000, 'text' => $text], $lines, array_keys($lines))]);
}

/** What the views of [$workspaceId] cost this month already: [$usd]. */
function viewsLimitsSpent(object $test, int $workspaceId, float $usd): void
{
    UsageLedgerEntry::query()->create([
        'user_id' => $test->device->user_id, 'workspace_id' => $workspaceId, 'source' => 'server', 'report_id' => 'views/seed/'.bin2hex(random_bytes(4)),
        'use_case' => 'show_as', 'provider' => 'claude', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0,
        'cost_usd' => $usd, 'billable' => true, 'occurred_at' => now(),
    ]);
}

describe('the views budget', function () {
    it('stops a workspace\'s views for the month at its budget, says so, and lets them start again next month', function () {
        Queue::fake();
        $call = viewsLimitsCall($this);
        viewsLimitsSpent($this, $this->device->workspace_id, 15.0);

        $this->postJson("/api/transcripts/{$call->id}/views")->assertStatus(409)->assertJsonPath('code', 'views_unavailable')
            ->assertJsonPath('message', TranscriptViews::MONTH_USED_UP);
        // Kept as the views' failure, so every app shows why.
        $this->getJson("/api/transcripts/{$call->id}/views")->assertOk()->assertJsonPath('status', 'failed');
        Queue::assertNothingPushed();

        $this->travelTo(Carbon::parse('2027-01-02 10:00:00', 'UTC'));
        $this->postJson("/api/transcripts/{$call->id}/views")->assertStatus(202)->assertJsonPath('status', 'making');
    });

    it('counts the workspace\'s own views only, and follows the budget the admin set (empty: none)', function () {
        Queue::fake();
        $call = viewsLimitsCall($this);
        viewsLimitsSpent($this, Fx::user()->current_workspace_id, 50.0);
        viewsLimitsSpent($this, $this->device->workspace_id, 14.0);
        $this->postJson("/api/transcripts/{$call->id}/views")->assertStatus(202);

        $other = viewsLimitsCall($this);
        app(SettingsRepository::class)->set(TranscriptViews::MONTHLY_USD_SETTING, 10.0);
        $this->postJson("/api/transcripts/{$other->id}/views")->assertStatus(409)->assertJsonPath('message', TranscriptViews::MONTH_USED_UP);
        app(SettingsRepository::class)->set(TranscriptViews::MONTHLY_USD_SETTING, null);
        $this->postJson("/api/transcripts/{$other->id}/views")->assertStatus(202);
    });

    it('spends nothing on a run that waited past the budget', function () {
        $converter = viewsLimitsConverter();
        $call = viewsLimitsCall($this);
        Queue::fake();
        $this->postJson("/api/transcripts/{$call->id}/views")->assertStatus(202);
        viewsLimitsSpent($this, $this->device->workspace_id, 15.0);

        Queue::pushed(MakeTranscriptViewsJob::class)->each(fn (MakeTranscriptViewsJob $job) => $job->handle(app(TranscriptViews::class)));

        expect($converter->runs)->toBe(0)->and($call->fresh()->meta['views'])->toMatchArray(['status' => 'failed', 'error' => TranscriptViews::MONTH_USED_UP]);
    });
});

it('makes no views of a transcript longer than the longest the admin set', function () {
    Queue::fake();
    app(SettingsRepository::class)->set(TranscriptViews::MAX_CHARS_SETTING, 1000);
    $long = viewsLimitsCall($this, [str_repeat('بات ', 200), str_repeat('ٹھیک ', 101)]);
    expect(TranscriptViews::sourceChars($long))->toBeGreaterThan(1000);

    $this->postJson("/api/transcripts/{$long->id}/views")->assertStatus(409)->assertJsonPath('code', 'views_unavailable')
        ->assertJsonPath('message', TranscriptViews::TOO_LONG);
    $this->postJson('/api/transcripts/'.viewsLimitsCall($this)->id.'/views')->assertStatus(202);
});

describe('after an edit', function () {
    it('makes the views once a run of edits stops, from the last one', function () {
        $converter = viewsLimitsConverter();
        $call = viewsLimitsCall($this);
        Queue::fake();

        foreach (['آپ کیسے ہو', 'آپ کیسی ہیں', 'آپ کیسے ہیں جی', 'آپ کیسے ہیں بھائی', 'آپ کیسے ہیں دوست'] as $text) {
            app(TranscriptEditor::class)->edit($call->fresh(), [0 => $text]);
        }

        $jobs = Queue::pushed(MakeTranscriptViewsJob::class);
        expect($jobs)->toHaveCount(5)
            // Each waits two minutes after its edit, and each edit starts the wait again.
            ->and($jobs->every(fn (MakeTranscriptViewsJob $job): bool => $job->delay instanceof DateTimeInterface && Carbon::instance($job->delay)->equalTo(now()->addSeconds(120))))->toBeTrue()
            ->and($jobs->pluck('run')->unique())->toHaveCount(5);
        $this->getJson("/api/transcripts/{$call->id}/views")->assertOk()->assertJsonPath('status', 'making');

        $this->travel(2)->minutes();
        $jobs->each(fn (MakeTranscriptViewsJob $job) => $job->handle(app(TranscriptViews::class)));

        expect($converter->runs)->toBe(1)
            ->and(UsageLedgerEntry::query()->where('use_case', 'show_as')->count())->toBe(1);
        $this->getJson("/api/transcripts/{$call->id}/views")->assertOk()->assertJsonPath('status', 'ready')->assertJsonPath('english.0', 'E: آپ کیسے ہیں دوست');
    });

    it('makes them at once when someone asks for them during the wait', function () {
        $call = viewsLimitsCall($this);
        Queue::fake();
        app(TranscriptEditor::class)->edit($call->fresh(), [1 => 'میں بالکل ٹھیک ہوں']);
        expect(Queue::pushed(MakeTranscriptViewsJob::class)->sole()->delay)->not->toBeNull();

        $this->postJson("/api/transcripts/{$call->id}/views")->assertStatus(202)->assertJsonPath('status', 'making');

        $jobs = Queue::pushed(MakeTranscriptViewsJob::class);
        expect($jobs)->toHaveCount(2)->and($jobs->last()->delay)->toBeNull()->and($jobs->last()->run)->not->toBe($jobs->first()->run);
    });

    it('makes them after every edit when the wait is set to 0', function () {
        $call = viewsLimitsCall($this);
        Queue::fake();
        app(SettingsRepository::class)->set(TranscriptViews::EDIT_WAIT_SETTING, 0);

        app(TranscriptEditor::class)->edit($call->fresh(), [1 => 'میں بالکل ٹھیک ہوں']);

        expect(Queue::pushed(MakeTranscriptViewsJob::class)->sole()->delay)->toBeNull();
    });
});

describe('the usage row of a run', function () {
    it('is written before the first request, at its worst case, and set right once the answer is in', function () {
        $converter = viewsLimitsConverter();
        $call = viewsLimitsCall($this);

        app(TranscriptViews::class)->make($call);

        // A run stopped at its time limit is billed too: the row was there while the request was out.
        expect($converter->billedBefore[0])->toBeGreaterThan(0.0);
        $row = UsageLedgerEntry::query()->where('use_case', 'show_as')->sole();
        expect($row->input_tokens)->toBe(1000)->and($row->output_tokens)->toBe(2000)
            ->and($row->cost_usd)->toEqualWithDelta((1000 * 4 + 2000 * 20) / 1_000_000, 1e-9);
    });

    it('stays in the month its run began in, when the run goes past midnight at the end of a month', function () {
        $this->travelTo(Carbon::parse('2026-12-31 23:59:00', 'UTC'));
        $inner = viewsLimitsConverter();
        app()->instance(TranscriptConverter::class, new class($inner) implements TranscriptConverter
        {
            public function __construct(private readonly TranscriptConverter $inner) {}

            public function convert(array $lines, string $language, array $views): array
            {
                Carbon::setTestNow(Carbon::parse('2027-01-01 00:03:00', 'UTC'));

                return $this->inner->convert($lines, $language, $views);
            }
        });
        $call = viewsLimitsCall($this);

        app(TranscriptViews::class)->make($call);

        $row = UsageLedgerEntry::query()->where('use_case', 'show_as')->sole();
        expect($row->output_tokens)->toBe(2000)
            ->and($row->occurred_at->utc()->toDateTimeString())->toBe('2026-12-31 23:59:00');
    });

    it('goes when the first request used nothing', function () {
        viewsLimitsConverter(new RuntimeException('The AI service could not be reached.'));
        $call = viewsLimitsCall($this);

        app(TranscriptViews::class)->make($call);

        expect(UsageLedgerEntry::query()->where('use_case', 'show_as')->count())->toBe(0)
            ->and($call->fresh()->meta['views']['status'])->toBe('failed');
    });

    it('counts a request that timed out once, as the job\'s lost try, and keeps nothing of its own worst case', function () {
        // The real converter, with Anthropic timing out after the request went out: it may be billed (PaidCall).
        $converter = new class(app(CredentialVault::class), app(SettingsRepository::class)) extends ClaudeTranscriptConverter
        {
            public int $sent = 0;

            protected function client(string $key): Client
            {
                return new Client(apiKey: $key, requestOptions: ['middleware' => [function (RequestInterface $request): Response {
                    $this->sent++;

                    throw new NetworkTimeoutException('Operation timed out', $request);
                }]]);
            }
        };
        app()->instance(TranscriptConverter::class, $converter);
        $call = viewsLimitsCall($this);
        $session = CaptureSession::query()->withoutGlobalScopes()->findOrFail($call->capture_session_id);

        (new MakeTranscriptViewsJob($call->id))->handle(app(TranscriptViews::class));

        $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'show_as')->sole();
        expect($converter->sent)->toBe(1)
            ->and($row->report_id)->toStartWith('lost/')
            ->and($row->only(['user_id', 'workspace_id', 'capture_session_id']))->toBe(['user_id' => $session->user_id, 'workspace_id' => $session->workspace_id, 'capture_session_id' => $session->id])
            ->and((float) $row->cost_usd)->toBeGreaterThan(0.0)
            // It counts against the workspace's views budget as a run does.
            ->and(TranscriptViews::spentThisMonth((int) $session->workspace_id))->toEqualWithDelta((float) $row->cost_usd, 1e-9)
            ->and($call->fresh()->meta['views']['status'])->toBe('failed');
    });
});

it('lets the admin set the views budget, the longest transcript and the wait after an edit', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember(); // spend limits ask Confirm it's you (Security/AdminSpendProofTest)
    Filament::setCurrentPanel('app');

    Livewire::test(Settings::class)->assertFormSet(['views_monthly_usd' => 15.0, 'views_max_chars' => 120_000, 'views_edit_wait_seconds' => 120]);
    Livewire::test(Settings::class)->fillForm(['views_max_chars' => 999])->call('save')->assertHasFormErrors(['views_max_chars']);
    Livewire::test(Settings::class)->fillForm(['views_edit_wait_seconds' => 601])->call('save')->assertHasFormErrors(['views_edit_wait_seconds']);
    Livewire::test(Settings::class)->fillForm(['views_monthly_usd' => 40, 'views_max_chars' => 200_000, 'views_edit_wait_seconds' => 30])->call('save')->assertHasNoFormErrors();

    expect(TranscriptViews::monthlyUsd())->toBe(40.0)->and(TranscriptViews::maxChars())->toBe(200_000)->and(TranscriptViews::editWaitSeconds())->toBe(30);

    // Emptied: no views budget at all.
    Livewire::test(Settings::class)->fillForm(['views_monthly_usd' => null])->call('save')->assertHasNoFormErrors();
    expect(TranscriptViews::monthlyUsd())->toBeNull();
    Livewire::test(Settings::class)->assertFormSet(['views_monthly_usd' => null]);
});
