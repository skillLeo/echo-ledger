<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\ClientMemoryItem;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\Views\TranscriptViews;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

require_once __DIR__.'/Support/client_workspace_helpers.php';
require_once __DIR__.'/../Assist/Support/long_call_helpers.php';

/*
 * Ask about a project and about a recording: a question in one language finds what was said in another through the stored
 * translations of the call, the newest lines of the memory come first, and what the AI was not given is said.
 */

beforeEach(function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->ai = fakeClientAi();
    $this->me = Fx::user();
    $this->device = Fx::device($this->me);
    $this->project = Fx::client($this->me, 'Acme');
    $this->token = Fx::token($this->device);
});

/**
 * A finished recording in a project: a made-up call of [$minutes] (long_call_helpers), or [$lines] as they are. [$views]:
 * the language each stored translation is written in, by its name (`english` => `en`).
 *
 * @param  array<string, string>  $views
 * @param  list<string>|null  $lines
 * @param  array<string, mixed>  $attributes
 */
function saidCall(object $test, string $language, int $minutes, array $views = [], ?array $lines = null, array $attributes = []): CaptureSession
{
    $session = Fx::session($test->me, $test->device, ['title' => 'Call', 'status' => 'completed', 'client_id' => $test->project->id, ...$attributes]);
    $said = $lines === null ? longCallLines($language, $minutes) : array_map(fn (string $text, int $i): array => ['channel' => $i % 2 === 0 ? 'other' : 'me', 'start_ms' => $i * 4800, 'end_ms' => $i * 4800 + 4600, 'text' => $text], $lines, array_keys($lines));
    $transcript = Transcript::query()->create(['capture_session_id' => $session->id, 'kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed,
        'language' => $language, 'text' => 'x', 'completed_at' => now(), 'segments' => array_map(fn (array $line): array => ['channel' => $line['channel'] === 'me' ? 1 : 2,
            'speaker' => $line['channel'] === 'me' ? 'Me' : 'Client', 'start_ms' => $line['start_ms'], 'end_ms' => $line['end_ms'], 'text' => $line['text']], $said)]);
    if ($views !== []) {
        $transcript->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($transcript), 'made_at' => now()->toAtomString(), 'model' => 'x',
            ...array_map(fn (string $in): array => array_map(strval(...), array_column(longCallLines($in, $minutes), 'text')), $views)]]])->save();
    }

    return $session;
}

/** @return list<string> every line of a call that the AI was given in its last answer */
function saidGiven(object $ai): array
{
    return array_merge([], ...array_map(fn (array $p): array => $p['blocks'], end($ai->calls)[1]['passages']));
}

/** The middle of a made-up call, as the AI is given it. */
function saidMiddle(string $language): string
{
    return LONG_CALL_MIDDLE[$language][0];
}

describe('a question in one language about a call in another', function () {
    it('finds the place in a project and in a recording, and gives the AI the words that were said', function (string $spoken, array $views, string $question) {
        $call = saidCall($this, $spoken, 120, $views);
        $other = saidCall($this, 'en', 0, [], ['The weather is good', 'Yes it is', 'The office moved', 'To the second floor'], ['started_at' => now()->subDay()]);

        foreach (["/api/clients/{$this->project->id}/ask", "/api/sessions/{$call->id}/ask"] as $uri) {
            $this->api($this->token)->postJson($uri, ['question' => $question])->assertOk();

            $given = implode("\n", saidGiven($this->ai));
            expect($given)->toContain(saidMiddle($spoken));
            // The call's own words alone: no line of a translation is given as if it had been said.
            foreach ($views as $in) {
                expect($given)->not->toContain(saidMiddle($in));
            }
        }
        expect($other->id)->not->toBe($call->id);
    })->with([
        'English about Urdu' => ['ur', ['english' => 'en'], 'How many dollars for the whole job?'],
        'English about Arabic' => ['ar', ['english' => 'en'], 'How many dollars for the whole job?'],
        'Urdu about English' => ['en', ['urdu' => 'ur'], 'پورے کام کے کتنے ڈالر؟'],
        'Urdu about Arabic' => ['ar', ['urdu' => 'ur'], 'پورے کام کے کتنے ڈالر؟'],
    ]);

    it('does not go by a translation that no longer fits its call', function () {
        $call = saidCall($this, 'ur', 120, ['english' => 'en']);
        $transcript = Transcript::query()->where('capture_session_id', $call->id)->sole();
        $segments = $transcript->segments;
        // Somebody corrected a line: the translations are made again, and these are of the words before.
        $segments[750]['text'] = 'یہ سطر درست کی گئی ہے۔';
        $transcript->forceFill(['segments' => $segments])->save();

        $this->api($this->token)->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'How many dollars for the whole job?'])->assertOk();
        expect(implode("\n", saidGiven($this->ai)))->not->toContain('یہ سطر درست کی گئی ہے۔');
    });
});

it('gives the newest lines of a long memory, the pinned ones first', function () {
    saidCall($this, 'en', 0, [], ['We talked about the deadline', 'Yes', 'Fine', 'Good']);
    $line = fn (int $daysAgo, string $text, bool $pinned = false) => ClientMemoryItem::query()->withoutGlobalScopes()->create(['workspace_id' => $this->project->workspace_id, 'client_id' => $this->project->id,
        'kind' => 'decision', 'text' => $text, 'happened_on' => now()->subDays($daysAgo), 'source_type' => 'user', 'pinned' => $pinned]);
    foreach (range(1, 230) as $days) {
        $line($days, "Decision of {$days} days ago.");
    }
    $line(400, 'The oldest decision, pinned.', true);

    $this->api($this->token)->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'What is the deadline?'])->assertOk();

    $memory = end($this->ai->calls)[1]['memory'];
    expect($memory)->toHaveCount(200)
        ->and($memory[0])->toContain('The oldest decision, pinned.')
        ->and($memory[1])->toContain('Decision of 1 days ago.')
        ->and($memory[199])->toContain('Decision of 199 days ago.');
});
