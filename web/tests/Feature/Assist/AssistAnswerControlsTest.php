<?php

declare(strict_types=1);

use App\Models\AssistSuggestion;
use App\Models\AssistUsage;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\FirstWordsBook;
use App\Services\Assist\PromptPack;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\Support\ApiClient;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * The card's answer controls (pack 1.1.0): the natural style ("Humanize answers"), the rewrites Detailed and Humanize,
 * and the thinking level (Less, Medium, More), each switched during the call from the next answer on, in HTTP mode as
 * on the relay, and the catalog that gives the relay each model's options per level.
 */

beforeEach(function () {
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    config(['assist.http.hold_max_ms' => 300, 'assist.http.hold_poll_ms' => 10, 'assist.http.card_check_ms' => 0]);
});

const CONTROLS_QUESTION = ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'What is your notice period?', 'start_ms' => 1000, 'end_ms' => 4000];

it('knows the natural style as a hint level with its own short rules, and every style stays short', function () {
    $pack = PromptPack::shipped();

    expect($pack->hintLevels())->toBe(['keywords', 'outline', 'full', 'natural'])
        ->and(AssistRecords::HINT_LEVELS['natural'])->toBe('Humanize answers')
        ->and(__('Humanize answers', [], 'ur'))->not->toBe('Humanize answers');
    expect($pack->systemRules())->toContain('- natural: one short spoken paragraph')
        ->toContain('at most 45 words')
        ->toContain('At most 35 words in all')
        ->toContain('Never write "Great question", "Certainly", "As an AI", "In conclusion", "delve",');
    expect($pack->render('interview', ['hint_level' => 'natural', 'language_help' => 'off', 'question' => 'Why this role?']))
        ->toContain('Hint level: natural');
});

it('answers in the natural style once the card switches to it, from the next answer on', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]])
        ->on('claude-haiku-5-5', ['Hmm, so one month.', ['usage' => [300, 0, 0, 5]]]);
    [$api, $id] = httpSession($this);
    assistLive($api, $id, CONTROLS_QUESTION);
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['hint_level' => 'natural']]);
    assistLive($api, $id, [...CONTROLS_QUESTION, 'turn_id' => 'o-2', 'text' => 'When can you start?']);

    expect($models->requests[0]->prompt->text())->not->toContain('Hint level: natural')
        ->and($models->requests[1]->prompt->text())->toContain('Hint level: natural');
});

it('rewrites the answer on the card as Detailed or Humanize, as the relay words them', function (string $type, string $needle) {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One month. Flexible.', ['usage' => [300, 0, 0, 10]]])
        ->on('claude-haiku-5-5', ['Rewritten.', ['usage' => [320, 0, 0, 5]]]);
    [$api, $id] = httpSession($this);
    $first = assistLive($api, $id, CONTROLS_QUESTION)[0]['data']['suggestion_id'];

    $events = assistLive($api, $id, ['type' => $type]);

    expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
        ->and($events[0]['data'])->toMatchArray(['kind' => $type, 'replaces' => $first]);
    expect($models->requests[1]->prompt->text())->toContain($needle)->toContain('do not output SKIP');
    // The relay's own words, so both transports ask the same.
    $relay = (string) file_get_contents(base_path('../services/assist-relay/src/context.rs'));
    expect(str_replace("\\\n", '', $relay))->toContain(str_replace('"', '\\"', $needle));
})->with([
    'detailed' => ['detailed', 'then at most 4 bullets with the key words in **bold**'],
    'humanize' => ['humanize', 'The natural style: one short spoken paragraph of at most 45 words'],
]);

it('keeps a used Detailed or Humanize as the suggestion\'s action', function (string $action) {
    fakeAssistModels()->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]]);
    [$api, $id] = httpSession($this);
    $suggestion = assistLive($api, $id, CONTROLS_QUESTION)[0]['data']['suggestion_id'];

    $api->postJson("/api/assist/sessions/{$id}/suggestions/{$suggestion}/action", ['action' => $action])->assertNoContent();

    expect(AssistSuggestion::query()->where('suggestion_id', $suggestion)->value('action'))->toBe($action);
})->with(['detailed', 'humanized']);

it('asks the model at the thinking level the card chose, from the next request on, and tells each level\'s wait', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]])
        ->on('claude-haiku-5-5', ['In March.', ['usage' => [300, 0, 0, 5]]]);
    [$api, $id] = httpSession($this);
    assistLive($api, $id, CONTROLS_QUESTION);

    $told = assistLive($api, $id, ['type' => 'context_update', 'settings' => ['thinking' => 'more']]);
    assistLive($api, $id, [...CONTROLS_QUESTION, 'turn_id' => 'o-2', 'text' => 'When can you start?']);

    $thinking = collect($told)->firstWhere('event', 'thinking');
    expect($thinking['data'])->toMatchArray(['type' => 'thinking', 'level' => 'more', 'model' => 'claude-haiku-5-5',
        'first_words_ms' => ['less' => 800, 'medium' => 1500, 'more' => 3000, 'measured' => false]]);
    expect($models->requests[0]->options)->toBe(['effort' => 'low', 'thinking' => 'disabled'])
        ->and($models->requests[1]->options)->toBe(['effort' => 'high', 'thinking' => 'disabled']);
});

it('tells each level\'s live median of the first words once 5 answers were timed, the estimate before', function () {
    $book = app(FirstWordsBook::class);
    foreach ([900, 300, 500, 400] as $ms) {
        $book->record('claude-haiku-5-5', 'medium', $ms);
    }
    expect($book->median('claude-haiku-5-5', 'medium'))->toBeNull('4 answers: not yet');
    $book->record('claude-haiku-5-5', 'medium', 350);
    expect($book->median('claude-haiku-5-5', 'medium'))->toBe(400)
        ->and($book->median('claude-sonnet-5-5', 'medium'))->toBeNull('per model');
    for ($i = 0; $i < 60; $i++) {
        $book->record('claude-haiku-5-5', 'medium', 1000);
    }
    expect($book->median('claude-haiku-5-5', 'medium'))->toBe(1000, 'the latest 50 only');

    // Answers on the card are timed: request to first words, at the level in use.
    $models = fakeAssistModels();
    for ($i = 0; $i < 5; $i++) {
        $models->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]]);
    }
    [$api, $id] = httpSession($this);
    for ($i = 1; $i <= 5; $i++) {
        assistLive($api, $id, [...CONTROLS_QUESTION, 'turn_id' => "o-{$i}", 'text' => "Question number {$i}, what is your notice period?"]);
    }
    $told = collect(assistLive($api, $id, ['type' => 'context_update', 'settings' => ['thinking' => 'less']]))->firstWhere('event', 'thinking')['data'];

    expect($told['first_words_ms']['less'])->toBeLessThan(800, 'the live median, not the estimate')
        ->and($told['first_words_ms']['medium'])->toBe(1000)
        ->and($told['first_words_ms']['more'])->toBe(3000, 'not timed yet: the estimate')
        ->and($told['first_words_ms']['measured'])->toBeFalse();
});

it('gives Medium and More more output room and time to the first word, and holds the budget for it', function () {
    config(['assist.models.claude-haiku-5-5.price.output' => 50.0]); // whole cents apart
    $held = [];
    $hold = function () use (&$held) {
        $held[] = (float) AssistUsage::query()->where('outcome', 'pending')->latest('id')->value('cost_usd');
    };
    $models = fakeAssistModels()->on('claude-haiku-5-5', [['do' => $hold], 'One month.', ['usage' => [300, 0, 0, 5]]])
        ->on('claude-haiku-5-5', [['do' => $hold], 'In March.', ['usage' => [300, 0, 0, 5]]]);
    [$api, $id] = httpSession($this);
    assistLive($api, $id, CONTROLS_QUESTION);
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['thinking' => 'more']]);
    assistLive($api, $id, [...CONTROLS_QUESTION, 'turn_id' => 'o-2', 'text' => 'When can you start?']);

    expect([$models->requests[0]->maxOutputTokens, $models->requests[0]->firstTokenSeconds])->toBe([400, 2.5])
        ->and([$models->requests[1]->maxOutputTokens, $models->requests[1]->firstTokenSeconds])->toBe([400 + 4096, 2.5 + 12.0])
        ->and($held[1])->toBeGreaterThan($held[0], 'the budget held back covers the extra output');
});

it('times each answer at the level it was asked at, and counts a first word that never came at its timeout', function () {
    config(['assist.thinking.min_samples' => 1]);
    [$api, $id] = httpSession($this);
    $models = fakeAssistModels();
    // Asked at More; the card switches to Less while it is written.
    $models->on('claude-haiku-5-5', [['do' => fn () => assistLive($api, $id, ['type' => 'context_update', 'settings' => ['thinking' => 'less']])], 'One month.', ['usage' => [300, 0, 0, 5]]]);
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['thinking' => 'more']]);
    assistLive($api, $id, CONTROLS_QUESTION);
    $book = app(FirstWordsBook::class);
    expect($book->median('claude-haiku-5-5', 'more'))->not->toBeNull()
        ->and($book->median('claude-haiku-5-5', 'less'))->toBeNull();

    // Haiku times out at Less: counted at its 2.5 s; the fallback answers.
    $models->on('claude-haiku-5-5', [['fail' => 'timeout']])->on('openai/gpt-oss-120b', ['Two weeks.', ['usage' => [300, 0, 0, 5]]]);
    assistLive($api, $id, [...CONTROLS_QUESTION, 'turn_id' => 'o-2', 'text' => 'When can you start?']);
    expect($book->median('claude-haiku-5-5', 'less'))->toBe(2500);
});

it('takes one rewrite at a time, at least 1.5 s apart, and answers rate_limited otherwise', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]]);
    [$api, $id] = httpSession($this);
    assistLive($api, $id, CONTROLS_QUESTION);

    expect(assistNames(assistLive($api, $id, ['type' => 'shorter'])))->toContain('suggestion_end');
    $soon = collect(assistLive($api, $id, ['type' => 'regenerate']))->firstWhere('event', 'error');
    expect($soon['data'])->toMatchArray(['code' => 'rate_limited', 'retry' => true]);

    $this->travel(2)->seconds();
    Cache::lock('assist:rewrite:'.assistSessionOf($id)->id.':writing', 60)->get();
    $busy = collect(assistLive($api, $id, ['type' => 'detailed']))->firstWhere('event', 'error');
    expect($busy['data'])->toMatchArray(['code' => 'rate_limited', 'retry' => true], 'one is still being written');
    expect($models->requests)->toHaveCount(2, 'the refused presses never reached a model');
});

it('runs an answer at the level its budget hold was sized for, even when the card switches while the hold is made', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]]);
    [$api, $id] = httpSession($this);
    $switched = false;
    AssistUsage::creating(function () use (&$switched, $api, $id) {
        if (! $switched) {
            $switched = true;
            assistLive($api, $id, ['type' => 'context_update', 'settings' => ['thinking' => 'more']]);
        }
    });
    assistLive($api, $id, CONTROLS_QUESTION);

    expect($switched)->toBeTrue()
        ->and($models->requests[0]->maxOutputTokens)->toBe(400, 'sized at Less, so asked at Less')
        ->and($models->requests[0]->options)->not->toHaveKey('effort', 'high');
});
