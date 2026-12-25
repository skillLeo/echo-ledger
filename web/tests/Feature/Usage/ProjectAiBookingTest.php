<?php

declare(strict_types=1);

use Anthropic\Client as AnthropicClient;
use App\Exceptions\ApiError;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientAi;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\PaidCall;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
 * Project AI books each request at its worst case before it is sent (since launch, 2.3), under the workspace's lock and
 * after the budget check, and sets it to what the answer used: two requests at the same moment each count the other.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
});

/** Claude stand-in: what the ledger held when each request went out, and something to do while it is on its way. */
final class BookingFakeAi implements ClientAi
{
    /** @var list<list<array<string, mixed>>> */
    public array $seen = [];

    public ?Closure $during = null;

    public ?Throwable $fails = null;

    public int $pdfInput = 2_000;

    private function sent(): void
    {
        $this->seen[] = UsageLedgerEntry::query()->withoutGlobalScopes()->get(['report_id', 'use_case', 'input_tokens', 'output_tokens', 'cost_usd'])
            ->map(fn (UsageLedgerEntry $row): array => $row->only(['report_id', 'use_case', 'input_tokens', 'output_tokens']) + ['cost_usd' => (float) $row->cost_usd])->all();
        if ($this->during !== null) {
            ($this->during)();
        }
        if ($this->fails !== null) {
            throw $this->fails;
        }
    }

    public function callNotes(string $clientName, array $brief, array $lines, string $language): array
    {
        $this->sent();

        return ['sections' => ['asked_for' => [], 'changes' => [], 'new_items' => [], 'decisions' => [], 'to_confirm' => [], 'numbers' => [], 'my_actions' => []],
            'input_tokens' => 10_000, 'output_tokens' => 1_000, 'model' => ClaudeClientAi::MODEL];
    }

    public function brief(string $clientName, array $documents, array $callNotes): array
    {
        $this->sent();

        return ['sections' => ['goal' => 'A shop'], 'input_tokens' => 5_000, 'output_tokens' => 500, 'model' => ClaudeClientAi::MODEL];
    }

    public function pdfText(string $pdf, string $name): array
    {
        $this->sent();

        return ['text' => 'Scope', 'pages' => 1, 'input_tokens' => $this->pdfInput, 'output_tokens' => 400, 'model' => ClaudeClientAi::CHEAP_MODEL];
    }

    public function photoText(string $jpeg, string $name): array
    {
        $this->sent();

        return ['text' => 'Offer', 'input_tokens' => 2_000, 'output_tokens' => 60, 'model' => ClaudeClientAi::CHEAP_MODEL];
    }

    public function ask(string $clientName, array $brief, array $memory, array $passages, string $question, string $language, string $scope = ClientAi::ASK_PROJECT): array
    {
        $this->sent();

        return ['answer' => 'Launch is on November 15.', 'citations' => [], 'input_tokens' => 3_000, 'output_tokens' => 100, 'model' => ClaudeClientAi::MODEL];
    }

    public function suggestFixes(string $clientName, array $terms, array $lines): array
    {
        $this->sent();

        return ['fixes' => [], 'input_tokens' => 4_000, 'output_tokens' => 200, 'model' => ClaudeClientAi::MODEL];
    }
}

function bookingAi(): BookingFakeAi
{
    $ai = new BookingFakeAi;
    app()->instance(ClientAi::class, $ai);

    return $ai;
}

it('books a request at its worst case before it goes, then sets it to what it used', function () {
    Queue::fake();
    $ai = bookingAi();
    clientCall($this, $this->project);

    $this->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'When do we launch?'])->assertOk();

    expect($ai->seen[0])->toHaveCount(1)
        ->and($ai->seen[0][0]['report_id'])->toStartWith('client-ai/')
        ->and($ai->seen[0][0]['use_case'])->toBe('client_ask')
        ->and($ai->seen[0][0]['output_tokens'])->toBe(ClaudeClientAi::MAX_OUTPUT['ask'])
        ->and($ai->seen[0][0]['cost_usd'])->toBeGreaterThan(0.007);
    $row = UsageLedgerEntry::query()->withoutGlobalScopes()->sole();
    expect($row->report_id)->toBe($ai->seen[0][0]['report_id'])
        ->and([$row->input_tokens, $row->output_tokens, (float) $row->cost_usd])->toBe([3000, 100, 0.007])
        ->and($row->client_id)->toBe($this->project->id);
});

it('lets no second request start on a budget the first one\'s booking already uses', function () {
    Queue::fake();
    // The notes' worst case (about US$0.037 for this call) passes it on its own.
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.03);
    $ai = bookingAi();
    $refused = null;
    $ai->during = function () use (&$refused): void {
        $ai = app(ClientAi::class);
        $ai->during = null;
        try {
            app(ClientWorkspace::class)->ask($this->project, 'When do we launch?', 'en');
        } catch (ApiError $e) {
            $refused = $e->apiCode();
        }
    };

    $note = app(ClientWorkspace::class)->makeNotes(clientCall($this, $this->project));

    expect($refused)->toBe('ai_budget_reached')
        ->and($note->status)->toBe('ready')
        ->and($ai->seen)->toHaveCount(1)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->sole()->only(['use_case', 'input_tokens', 'output_tokens']))
        ->toBe(['use_case' => 'client_notes', 'input_tokens' => 10_000, 'output_tokens' => 1_000]);
});

it('keeps no booking when no answer came', function () {
    Queue::fake();
    $ai = bookingAi();
    $ai->fails = new RuntimeException('The AI service could not be reached.');

    $note = app(ClientWorkspace::class)->makeNotes(clientCall($this, $this->project));

    expect($note->status)->toBe('failed')
        ->and($ai->seen[0])->toHaveCount(1)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);
});

/** The real project AI, with every request to Anthropic timing out after it went ([$refused]: never connecting). */
function bookingLostAi(bool $refused = false): ClaudeClientAi
{
    $ai = new class(app(CredentialVault::class), $refused) extends ClaudeClientAi
    {
        public int $sent = 0;

        public function __construct(CredentialVault $vault, private readonly bool $refused)
        {
            parent::__construct($vault);
        }

        protected function client(string $key): AnthropicClient
        {
            return new AnthropicClient(apiKey: $key, requestOptions: ['middleware' => [function (RequestInterface $request): Response {
                $this->sent++;

                throw $this->refused ? new ConnectException('Connection refused', $request) : new NetworkTimeoutException('Operation timed out', $request);
            }]]);
        }
    };
    app()->instance(ClientAi::class, $ai);

    return $ai;
}

it('keeps an Ask lost after it was sent at its worst case, once, for the person who asked', function () {
    Queue::fake();
    $ai = bookingLostAi();
    clientCall($this, $this->project);

    $this->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'When do we launch?'])->assertStatus(502)->assertJsonPath('code', 'provider_error');

    $row = UsageLedgerEntry::query()->withoutGlobalScopes()->sole();
    expect($ai->sent)->toBe(1)
        ->and($row->report_id)->toStartWith('client-ai/')
        ->and($row->only(['use_case', 'user_id', 'workspace_id', 'client_id', 'output_tokens']))
        ->toBe(['use_case' => 'client_ask', 'user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id, 'client_id' => $this->project->id,
            'output_tokens' => ClaudeClientAi::MAX_OUTPUT['ask']])
        ->and((float) $row->cost_usd)->toBeGreaterThan(0.0);
});

it('keeps the whole worst case of a request of more than 200 000 tokens lost on its way', function () {
    Queue::fake();
    bookingLostAi();
    app(ClientWorkspace::class)->addInstructions($this->project, str_repeat('Every page of the scope. ', 36_000), 'Scope', $this->device->user_id);

    expect(app(ClientWorkspace::class)->refreshBrief($this->project, true)->status)->toBe('failed');

    $row = UsageLedgerEntry::query()->withoutGlobalScopes()->sole();
    expect($row->use_case)->toBe('client_brief')
        ->and($row->input_tokens)->toBeGreaterThan(450_000)
        ->and($row->output_tokens)->toBe(ClaudeClientAi::MAX_OUTPUT['brief']);
});

it('keeps nothing of a request that never reached the provider', function () {
    Queue::fake();
    Sleep::fake();
    $ai = bookingLostAi(refused: true);
    clientCall($this, $this->project);

    $this->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'When do we launch?'])->assertStatus(502);

    expect($ai->sent)->toBe(1 + PaidCall::RETRIES)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('tells the limit notices about a request once, with what it used, not its booking', function () {
    Queue::fake();
    bookingAi();
    clientCall($this, $this->project);
    $told = [];
    UsageLedgerEntry::created(function (UsageLedgerEntry $row) use (&$told): void {
        $told[] = [$row->use_case, $row->output_tokens];
    });

    $this->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'When do we launch?'])->assertOk();

    expect($told)->toBe([['client_ask', 100]]);
});

it('never books more than the model reads in one request', function () {
    Queue::fake();
    $ai = bookingAi();
    app(ClientWorkspace::class)->addInstructions($this->project, str_repeat('Every page of the scope. ', 90_000), 'Scope', $this->device->user_id);

    expect(app(ClientWorkspace::class)->refreshBrief($this->project, true)->status)->toBe('ready')
        ->and($ai->seen[0][0]['use_case'])->toBe('client_brief')
        ->and($ai->seen[0][0]['input_tokens'])->toBe(ClaudeClientAi::MAX_INPUT);
});

it('prices a long PDF read on Haiku at its long-prompt rate, booking and answer alike', function (int $input, float $cost) {
    Queue::fake();
    Storage::fake('recordings');
    $ai = bookingAi();
    $ai->pdfInput = $input;
    // 60 pages: the booking's worst case (183 000 tokens in) is a long prompt.
    $pdf = "%PDF-1.4\n".str_repeat("<< /Type /Page >>\n", 60).'%%EOF';
    $id = $this->post("/api/clients/{$this->project->id}/files", ['file' => UploadedFile::fake()->createWithContent('scope.pdf', $pdf)], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    app(ClientWorkspace::class)->extract(ClientFile::query()->findOrFail($id));

    expect($ai->seen[0][0]['input_tokens'])->toBe(183_000)
        ->and($ai->seen[0][0]['cost_usd'])->toBe(round((183_000 * 0.50 + 16_000 * 2.50) / 1_000_000, 6))
        ->and((float) UsageLedgerEntry::query()->withoutGlobalScopes()->sole()->cost_usd)->toBe($cost);
})->with([
    'over 100 000 tokens' => [150_000, 0.076],
    'up to 100 000 tokens' => [90_000, 0.0092],
]);
