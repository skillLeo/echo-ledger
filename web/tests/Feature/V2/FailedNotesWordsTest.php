<?php

declare(strict_types=1);

use Anthropic\Client as AnthropicClient;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Models\CallNote;
use App\Models\ClientBrief;
use App\Models\ClientFile;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientAi;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Support\ProviderText;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Response;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Why notes, a brief or a project file failed: always a plain sentence, in the language of the page. An answer of the AI
 * that was cut on the way is "could not do this right now", never PHP's "Syntax error".
 */

/** The reasons kept with a call note, a brief or a project file, as they are stored. */
const REASONS_KEPT = [
    ClaudeClientAi::UNAVAILABLE,
    ClientWorkspace::NOT_SET_UP,
    ClientWorkspace::UNREADABLE,
    ClientWorkspace::WORD_TOO_LARGE,
    'The AI did not return the notes in the expected form.',
    'The AI did not return the brief in the expected form.',
    'The AI declined this request.',
    'This file is too long to read in one go. Split it into smaller files.',
    'Could not read the Word file.',
    'This Word file could not be opened.',
    'The transcript is not ready yet.',
    "This month's AI credits (\$5.00) are used up. They come back next month, or with a bigger plan.",
];

it('keeps a plain reason when the AI\'s answer was cut on the way or empty, and writes the notes on the next try', function (string $body) {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $answers = [$body, (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'content' => [['type' => 'text', 'text' => json_encode(['asked_for' => [['text' => 'An invoice', 'lines' => [0], 'verify' => false]], 'changes' => [], 'new_items' => [], 'decisions' => [], 'to_confirm' => [], 'numbers' => [], 'my_actions' => []])]],
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]])];
    $middleware = function () use (&$answers): Response {
        return new Response(200, ['Content-Type' => 'application/json'], (string) array_shift($answers));
    };
    app()->instance(ClientAi::class, new class(app(CredentialVault::class), $middleware) extends ClaudeClientAi
    {
        public function __construct(CredentialVault $vault, private readonly Closure $middleware)
        {
            parent::__construct($vault);
        }

        protected function client(string $key): AnthropicClient
        {
            return new AnthropicClient(apiKey: $key, requestOptions: ['middleware' => [$this->middleware]]);
        }
    });
    $owner = Fx::user(['name' => 'Sam Rivera']);
    $session = Fx::session($owner, null, ['client_id' => Fx::client($owner)->id]);
    Fx::transcript($session, 'Send the invoice.');

    $note = app(ClientWorkspace::class)->makeNotes($session);

    expect($note->status)->toBe('failed')->and($note->error)->toBe(ClaudeClientAi::UNAVAILABLE);
    expect(app(ClientWorkspace::class)->makeNotes($session->fresh())->status)->toBe('ready');
})->with(['cut' => '{"id":"msg_1","type":"message","content":[{"type":"te', 'empty' => '']);

it('says an old "Syntax error" in plain words', function () {
    expect(ProviderText::forPeople('Syntax error'))->toBe(ClaudeClientAi::UNAVAILABLE)
        ->and(ProviderText::forPeople('Malformed UTF-8 characters, possibly incorrectly encoded'))->toBe(ClaudeClientAi::UNAVAILABLE)
        ->and(ProviderText::said(null))->toBeNull();
});

it('has every reason in Urdu, with its amount', function (string $reason) {
    app()->setLocale('ur');

    $said = (string) ProviderText::said($reason);

    expect($said)->not->toBe($reason)->toMatch('/\p{Arabic}/u')->not->toContain(':amount');
    if (str_contains($reason, '$5.00')) {
        expect($said)->toContain('$5.00');
    }
})->with(REASONS_KEPT);

it('shows the reason in the language of the page', function (string $language) {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    // Urdu is part of the redesigned console.
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $owner = Fx::user(['name' => 'Sam Rivera', 'console_preferences' => ['shell' => ['app_language' => $language]]]);
    $project = Fx::client($owner, 'Acme');
    $session = Fx::session($owner, null, ['client_id' => $project->id]);
    Fx::transcript($session, 'Send the invoice.');
    CallNote::query()->create(['workspace_id' => $session->workspace_id, 'client_id' => $project->id, 'capture_session_id' => $session->id, 'status' => 'failed', 'error' => 'Syntax error']);
    ClientBrief::query()->create(['workspace_id' => $session->workspace_id, 'client_id' => $project->id, 'sections' => ClientBrief::emptySections(), 'status' => 'failed', 'error' => 'The AI declined this request.']);
    ClientFile::query()->create(['workspace_id' => $session->workspace_id, 'user_id' => $owner->id, 'client_id' => $project->id, 'name' => 'Scope.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10,
        'status' => 'failed', 'error' => ClientWorkspace::UNREADABLE]);
    $this->actingAs($owner, 'web');

    $recording = (string) $this->get(CaptureSessionResource::getUrl('view', ['record' => $session]))->assertOk()->getContent();
    $overview = (string) $this->get('/app/clients/'.$project->id)->assertOk()->getContent();
    $files = (string) $this->get('/app/clients/'.$project->id.'?tab=files')->assertOk()->getContent();

    $in = fn (string $sentence): string => e(__($sentence, [], $language));
    expect($recording)->toContain($in(ClaudeClientAi::UNAVAILABLE))->not->toContain('Syntax error')
        ->and($overview)->toContain($in('The AI declined this request.'))->toContain($in(ClaudeClientAi::UNAVAILABLE))
        ->and($files)->toContain($in(ClientWorkspace::UNREADABLE));
    Fx::cleanupDisks();
})->with(['en', 'ur']);
