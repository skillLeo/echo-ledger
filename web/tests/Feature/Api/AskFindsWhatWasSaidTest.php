<?php

declare(strict_types=1);

use Anthropic\Client;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Pages\Ask;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\CaptureSession;
use App\Models\ClientMemoryItem;
use App\Models\Transcript;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientAi;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Views\TranscriptViews;
use App\Support\NotRead;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Js;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;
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

    it('finds the place across all recordings of a person too', function (string $spoken, array $views, string $question) {
        foreach (range(1, 12) as $days) {
            saidCall($this, 'en', 0, [], ['The weather is good', 'Yes it is', 'The office moved', 'To the second floor'], ['started_at' => now()->subDays($days)]);
        }
        saidCall($this, $spoken, 60, $views, null, ['started_at' => now()->subDays(20)]);

        $this->api($this->token)->postJson('/api/ask', ['question' => $question])->assertOk();
        $given = implode("\n", saidGiven($this->ai));
        expect($given)->toContain(saidMiddle($spoken))->not->toContain(saidMiddle(array_values($views)[0]));
    })->with([
        'English about Urdu' => ['ur', ['english' => 'en'], 'How many dollars for the whole job?'],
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

it('does not read or count the recordings of a project that are in the Bin, and does again when they come back', function () {
    saidCall($this, 'en', 0, [], ['The shop opens in spring', 'Good', 'Yes', 'Bye'], ['started_at' => now()->subDay()]);
    $price = saidCall($this, 'en', 0, [], ['The shop costs 8,400 dollars', 'Good', 'Yes', 'Bye'], ['started_at' => now()->subDays(2)]);
    $given = function (string $question): string {
        $this->api($this->token)->postJson("/api/clients/{$this->project->id}/ask", ['question' => $question])->assertOk();

        return implode(' ', saidGiven($this->ai));
    };
    expect($given('What does the shop cost?'))->toContain('8,400')->toContain('The shop opens in spring');

    $price->delete();
    expect($given('What does the shop cost now?'))->not->toContain('8,400')->toContain('The shop opens in spring');

    $price->restore();
    expect($given('And what does the shop cost today?'))->toContain('8,400');
});

it('counts no recording in the Bin among the older ones that were not searched', function () {
    foreach (range(1, 62) as $days) {
        $last = saidCall($this, 'en', 0, [], ['We launch in spring', 'Good', 'Yes', 'Bye'], ['started_at' => now()->subDays($days)]);
    }
    $last->delete();

    $data = $this->api($this->token)->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'When do we launch?'])->assertOk()->json('data');

    expect($data['not_read'])->toMatchArray(['recordings' => 60, 'older_recordings' => 1]);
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

    // Two more of today: the newest of all, in the order they were written; the two oldest make room for them.
    $line(0, 'First of today.');
    $line(0, 'Second of today.');
    $this->api($this->token)->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'What is the deadline, please?'])->assertOk();
    $memory = end($this->ai->calls)[1]['memory'];
    expect($memory[1])->toContain('First of today.')->and($memory[2])->toContain('Second of today.')->and($memory[199])->toContain('Decision of 197 days ago.');
});

describe('what the AI was not given', function () {
    it('adds nothing when all of it was given', function () {
        $call = saidCall($this, 'en', 0, [], ['Hi', 'When do we launch?', 'In spring', 'Good']);

        foreach (["/api/clients/{$this->project->id}/ask", "/api/sessions/{$call->id}/ask", '/api/ask'] as $uri) {
            $data = $this->api($this->token)->postJson($uri, ['question' => 'When do we launch?'])->assertOk()->json('data');
            expect(array_keys($data))->toBe(['answer', 'citations'])->and($data['answer'])->toBe('Launch is on November 15.');
        }
    });

    it('counts the lines that were given, not the time they cover: a long line of one side hides none of the other', function (string $uri) {
        // I go on talking over the last lines, and one of them is the "no": the piece with the price ends with my long line.
        $lines = array_map(fn (int $i): string => "word {$i}", range(0, 13));
        [$lines[2], $lines[11]] = ['The price is 500 dollars then', 'No, that is too much, we said 300'];
        $call = saidCall($this, 'en', 0, [], $lines);
        $transcript = Transcript::query()->where('capture_session_id', $call->id)->sole();
        $segments = $transcript->segments;
        $segments[7]['end_ms'] = 80_000;
        $transcript->forceFill(['segments' => $segments])->save();
        $uri = str_replace(['{project}', '{call}'], [$this->project->id, $call->id], $uri);

        $data = $this->api($this->token)->postJson($uri, ['question' => 'What is the price in dollars?'])->assertOk()->json('data');

        $given = saidGiven($this->ai);
        if (str_contains($uri, '/sessions/')) {
            // Not all lines were among the pieces, so all of it is read.
            expect($given)->toHaveCount(14)->and(implode("\n", $given))->toContain('we said 300')->and($data)->not->toHaveKey('not_read');
        } else {
            expect($given)->toHaveCount(8)->and($data['not_read']['parts'])->toBe([['from_ms' => 8 * 4800, 'to_ms' => 13 * 4800 + 4600]])
                ->and($data['answer'])->toEndWith('Minutes 0 to 1 were not read.');
        }
    })->with(['one recording' => '/api/sessions/{call}/ask', 'a project' => '/api/clients/{project}/ask', 'all recordings' => '/api/ask']);

    it('counts them so in several recordings too', function () {
        saidCall($this, 'en', 0, [], ['We launch in spring', 'Good', 'Yes', 'Bye']);
        $long = saidCall($this, 'en', 60);
        $transcript = Transcript::query()->where('capture_session_id', $long->id)->sole();
        $segments = $transcript->segments;
        $segments[5]['text'] = 'We launch it slowly';
        $segments[5]['end_ms'] = 3_600_000; // the microphone was never quiet
        $transcript->forceFill(['segments' => $segments])->save();

        $data = $this->api($this->token)->postJson("/api/clients/{$this->project->id}/ask", ['question' => 'When do we launch?'])->assertOk()->json('data');
        // Lines 0 to 7 of the long one were given: the 742 after them were not.
        expect($data['not_read'])->toMatchArray(['ms' => 749 * 4800 + 4600 - 8 * 4800, 'recordings' => 2, 'recordings_read' => 2])
            ->and($data['answer'])->toEndWith('This answer is made from 2 of 2 recordings, about 1 of 61 minutes.');
    });

    it('says for a project how much of its recordings the answer is made from, what was not searched, and which memory is missing', function () {
        saidCall($this, 'en', 60, [], null, ['started_at' => now()->subDays(2)]);
        saidCall($this, 'en', 0, [], ['We launch in spring', 'Good', 'Yes', 'Bye'], ['started_at' => now()->subDay()]);
        $uri = "/api/clients/{$this->project->id}/ask";
        $data = $this->api($this->token)->postJson($uri, ['question' => 'When do we launch?'])->assertOk()->json('data');
        expect($data['not_read'])->toBe(['ms' => 749 * 4800 + 4600, 'of_ms' => 749 * 4800 + 4600 + 3 * 4800 + 4600, 'parts' => [], 'recordings' => 2, 'recordings_read' => 1])
            ->and($data['answer'])->toEndWith("\n\nThis answer is made from 1 of 2 recordings.");

        // 61 more recordings: the search goes back 60; and 205 memory lines, 200 of which are given.
        foreach (range(3, 63) as $days) {
            saidCall($this, 'en', 0, [], ['Hello', 'Hello', 'Fine', 'Bye'], ['started_at' => now()->subDays($days)]);
        }
        Fx::session($this->me, $this->device, ['client_id' => $this->project->id, 'started_at' => now()->subDays(90)]); // never transcribed: nothing to search
        foreach (range(1, 205) as $n) {
            ClientMemoryItem::query()->withoutGlobalScopes()->create(['workspace_id' => $this->project->workspace_id, 'client_id' => $this->project->id, 'kind' => 'scope', 'text' => "Line {$n}",
                'happened_on' => now()->subDays($n), 'source_type' => 'user']);
        }
        $data = $this->api($this->token)->postJson($uri, ['question' => 'When do we launch, please?'])->assertOk()->json('data');
        expect($data['not_read'])->toMatchArray(['recordings' => 60, 'recordings_read' => 1, 'older_recordings' => 3, 'memory_lines' => 5])
            ->and($data['answer'])->toEndWith('Older recordings that were not searched: 3. Oldest memory lines that were not read: 5.');
    });

    it('says the same for all recordings of a person, and counts nobody else\'s', function () {
        saidCall($this, 'en', 30, [], null, ['started_at' => now()->subDays(2)]);
        saidCall($this, 'en', 0, [], ['We launch in spring', 'Good', 'Yes', 'Bye'], ['started_at' => now()->subDay()]);
        $stranger = Fx::user();
        Fx::session($stranger, Fx::device($stranger), ['status' => 'completed']);

        $data = $this->api($this->token)->postJson('/api/ask', ['question' => 'When do we launch?', 'language' => 'roman_urdu'])->assertOk()->json('data');
        expect($data['not_read'])->toMatchArray(['recordings' => 2, 'recordings_read' => 1])->not->toHaveKey('older_recordings')
            ->and($data['answer'])->toEndWith("\n\nYe jawab 2 mein se 1 recordings se bana hai.");
    });

    it('stands on both Ask pages once, in the reader\'s language, and goes along when the answer is copied', function (string $page, string $language, string $says) {
        saidCall($this, 'en', 60);
        saidCall($this, 'en', 0, [], ['We launch in spring', 'Good', 'Yes', 'Bye']);
        app(InterfaceFlags::class)->set('ui_v2.shell', true, 0, [], [], 'everyone');
        Filament::setCurrentPanel('app');
        $this->me->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
        $this->actingAs($this->me->fresh(), 'web');
        app()->setLocale($language);

        $asked = $page === Ask::class
            ? Livewire::test(Ask::class)->set('project', $this->project->id)
            : Livewire::test(ViewClient::class, ['record' => $this->project->id])->call('setTab', 'ask');
        $html = str_replace(["\u{2068}", "\u{2069}"], '', $asked->set('question', 'When do we launch?')->call('ask')->assertHasNoErrors()->html());

        expect($html)->toContain('Launch is on November 15.')->toContain('data-not-read')
            ->and(substr_count(strip_tags($html), $says))->toBe(1)
            // Copy answer copies it too.
            ->and($html)->toContain(str_replace(["\u{2068}", "\u{2069}"], '', Js::from(NotRead::said($asked->get('answer'))['answer'])->toHtml()));
    })->with(['the Ask page' => [Ask::class], 'the project\'s Ask tab' => [ViewClient::class]])
        ->with(['in English' => ['en', 'This answer is made from 1 of 2 recordings.'], 'in Urdu' => ['ur', 'یہ جواب 2 میں سے 1 ریکارڈنگز سے بنا ہے۔']]);
});

it('asks the AI never to take what it was not given for something that was not said, and only then', function () {
    $ai = new class(app(CredentialVault::class)) extends ClaudeClientAi
    {
        /** @var list<array<string, mixed>> */
        public array $sent = [];

        protected function client(string $key): Client
        {
            return new Client(apiKey: $key, requestOptions: ['middleware' => [function (RequestInterface $request): Response {
                $this->sent[] = json_decode((string) $request->getBody(), true);

                return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                    'stop_reason' => 'end_turn', 'stop_sequence' => null, 'content' => [['type' => 'text', 'text' => 'It is not in the parts I was given.']],
                    'usage' => ['input_tokens' => 900, 'output_tokens' => 40, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]));
            }]]);
        }
    };
    app()->instance(ClientAi::class, $ai);
    saidCall($this, 'en', 0, [], ['Hi', 'We talked about the price', 'Yes', 'Bye']);
    $ask = fn (string $question) => $this->api($this->token)->postJson("/api/clients/{$this->project->id}/ask", ['question' => $question])->assertOk();
    $ask('Did we agree on a price?');
    saidCall($this, 'en', 0, [], [...array_fill(0, 40, 'We looked at the pictures'), 'And the price', ...array_fill(0, 40, 'We looked at the pictures')]);
    $ask('What price did we agree on?');

    [$all, $parts] = array_map(fn (array $sent): string => end($sent['messages'][0]['content'])['text'], $ai->sent);
    expect($all)->toBe('Did we agree on a price?')
        ->and($parts)->toStartWith("What price did we agree on?\n\n(You were given parts only. This answer is made from 2 of 2 recordings, about 1 of 7 minutes. ")
        ->toContain('Never say that something was not said or not agreed because you do not find it.')
        // The prompt is the same for both.
        ->and($ai->sent[0]['system'])->toBe($ai->sent[1]['system']);
});
