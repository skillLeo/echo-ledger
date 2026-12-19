<?php

declare(strict_types=1);

use App\Models\AssistSuggestion;
use App\Models\AssistUsage;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\FirstWordsBook;
use App\Services\Assist\Http\Prompt\PromptBuilder;
use App\Services\Assist\Http\Text;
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
        ->toContain('Start with the point.')
        ->toContain('Never write "Great question", "Certainly", "As an AI", "delve", "leverage", "Furthermore" or "In conclusion".')
        ->toContain('Plain sentences in one paragraph')
        ->toContain('The language line, when it is on, goes on its own last line.')
        ->not->toContain('Hmm, yeah, so');
    expect($pack->render('interview', ['hint_level' => 'natural', 'language_help' => 'off', 'question' => 'Why this role?']))
        ->toContain('Hint level: natural');
});

it('answers in the natural style once the card switches to it, from the next answer on', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]])
        ->on('claude-haiku-5-5', ['Hmm, so one month.', ['usage' => [300, 0, 0, 5]]]);
    [$api, $id] = httpSession($this);
    // Natural is every meeting type's default since pack 1.2.0: the card picked another style first.
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['hint_level' => 'full']]);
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
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['hint_level' => 'full']]);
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
    'humanize' => ['humanize', 'Rewrite it in the natural style. Start with the point: 2 to 4 short spoken sentences, at most 45 words'],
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

const PLAIN_MARKDOWN = ['## Notice period', "\n- **One month**,", ' as I said', "\n- I could start on **1 March**", "\nSay next: when would you like me to start?"];
const PLAIN_MADE = 'Notice period. One month, as I said. I could start on 1 March. When would you like me to start?';

/** The text the card shows for the first suggestion among $events. */
function cardText(array $events): string
{
    $id = collect($events)->firstWhere('event', 'suggestion_start')['data']['suggestion_id'];

    return implode('', array_map(fn (array $e): string => $e['data']['text'], array_filter($events, fn (array $e): bool => $e['event'] === 'token' && $e['data']['suggestion_id'] === $id)));
}

it('shows a natural answer as plain sentences on every tier, even when the model wrote markdown', function (string $mode, string $model) {
    $models = fakeAssistModels()->on($model, [...PLAIN_MARKDOWN, ['usage' => [300, 0, 0, 30]]]);
    [$api, $id] = httpSession($this, 'personal', ['mode' => $mode]);
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['hint_level' => 'natural']]);

    $events = assistLive($api, $id, CONTROLS_QUESTION);

    expect($models->asked())->toBe([$model])
        ->and(cardText($events))->toBe(PLAIN_MADE)
        ->and(AssistSuggestion::query()->withoutGlobalScopes()->latest('id')->firstOrFail()->text)->toBe(PLAIN_MADE);
    expect($models->requests[0]->prompt->text())->toContain('Hint level: natural (one spoken paragraph of plain sentences');
})->with([
    'fast' => ['fast', 'claude-haiku-5-5'],
    'balanced' => ['balanced', 'claude-haiku-5-5'],
    'deep' => ['deep', 'claude-sonnet-5-5'],
    'max' => ['max', 'claude-opus-5-5'],
]);

it('shows a natural answer that followed the instruction as it is, and keeps the other levels\' bullets', function (string $hint, array $chunks, string $shown) {
    fakeAssistModels()->on('claude-haiku-5-5', [...$chunks, ['usage' => [300, 0, 0, 30]]]);
    [$api, $id] = httpSession($this, 'personal', ['mode' => 'fast']);
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['hint_level' => $hint]]);

    expect(cardText(assistLive($api, $id, CONTROLS_QUESTION)))->toBe($shown);
})->with([
    'natural, plain' => ['natural', ['Right, so it\'s one month,', ' as I said.'], 'Right, so it\'s one month, as I said.'],
    'full' => ['full', PLAIN_MARKDOWN, implode('', PLAIN_MARKDOWN)],
    'outline' => ['outline', PLAIN_MARKDOWN, implode('', PLAIN_MARKDOWN)],
]);

it('makes the Humanize rewrite plain and leaves Detailed its bullets at a classic level', function (string $type, string $shown) {
    fakeAssistModels()->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]])
        ->on('claude-haiku-5-5', [...PLAIN_MARKDOWN, ['usage' => [320, 0, 0, 30]]]);
    [$api, $id] = httpSession($this);
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['hint_level' => 'full']]);
    assistLive($api, $id, CONTROLS_QUESTION);

    expect(cardText(assistLive($api, $id, ['type' => $type])))->toBe($shown);
})->with([
    'humanize' => ['humanize', PLAIN_MADE],
    'detailed' => ['detailed', implode('', PLAIN_MARKDOWN)],
]);

it('asks for the natural style first, in every meeting type, with the relay\'s words', function (string $meeting) {
    $pack = PromptPack::shipped();
    $rules = $pack->systemRules();
    expect(strpos($rules, 'At hint level natural this shape does not apply'))->toBeLessThan(strpos($rules, '1. The first line'));
    $now = $pack->render($meeting, ['hint_level' => 'natural', 'language_help' => 'off', 'question' => 'Why this role?']);
    $now = substr($now, (int) strrpos($now, '## Now'));
    expect(strpos($now, 'At hint level natural, answer the question below in the natural style'))->toBeLessThan((int) strpos($now, 'at most 2 bullets'));
    // The pack is the relay's, file for file.
    foreach (glob(base_path('../services/assist-relay/pack/*')) ?: [] as $file) {
        expect(file_get_contents(resource_path('prompts/assist/'.basename($file))))->toBe(file_get_contents($file));
    }
    $relay = str_replace("\\\n", '', (string) file_get_contents(base_path('../services/assist-relay/src/context.rs')));
    expect($relay)->toContain('" (one spoken paragraph of plain sentences with 2 to 4 key words in ⟦ ⟧: no bullets, no bold, no headings, no lists)"')
        ->toContain('Write a different answer in the natural style: start with the point, 2 to 4 short spoken sentences, at most 45 words, first person, with contractions, 2 to 4 key words in ⟦ ⟧, and no question back. No bullets, no bold, no headings, no lists.');
})->with(['interview', 'boss', 'existing_client', 'new_client', 'general']);

it('rewrites as the relay words it, constant for constant (contract 1.9.0-t)', function () {
    $relay = str_replace("\\\n", '', (string) file_get_contents(base_path('../services/assist-relay/src/context.rs')));
    $constants = (new ReflectionClass(PromptBuilder::class))->getConstants();
    foreach (['REWRITE_REGENERATE', 'REWRITE_REGENERATE_NATURAL', 'NATURAL_NOW', 'REWRITE_SHORTER', 'REWRITE_SHORTER_NATURAL', 'REWRITE_FORMAL',
        'REWRITE_FORMAL_NATURAL', 'REWRITE_DETAILED', 'REWRITE_DETAILED_NATURAL', 'REWRITE_HUMANIZE', 'REWRITE_TRANSLATE', 'REWRITE_NOW',
        'SHORTER', 'SHORTER_NATURAL', 'FORMAL', 'DETAILED', 'HUMANIZE', 'TRANSLATE', 'REGENERATE', 'HELP_NOW', 'HELP_NOW_OPENING'] as $name) {
        $escaped = str_replace(["\n", '"'], ['\\n', '\\"'], (string) $constants[$name]);
        expect(str_contains($relay, 'pub const '.$name.': &str =') && str_contains($relay, '"'.$escaped.'"'))->toBeTrue($name);
    }
});

it('asks for the natural More detail, fills the answer language, and keeps the paragraph plain', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One month.', ['usage' => [300, 0, 0, 5]]])
        ->on('claude-haiku-5-5', [...PLAIN_MARKDOWN, ['usage' => [320, 0, 0, 30]]]);
    [$api, $id] = httpSession($this);
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['answer_language' => 'roman_urdu']]);
    assistLive($api, $id, CONTROLS_QUESTION);

    $events = assistLive($api, $id, ['type' => 'detailed']);

    expect(cardText($events))->toBe(PLAIN_MADE);
    expect($models->requests[0]->prompt->text())->toContain("Language help: off\nAnswer language: Roman Urdu");
    expect($models->requests[1]->prompt->text())->toContain('Language: Roman Urdu. More detail in the natural style: 4 to 6 spoken sentences')
        ->not->toContain('{language}');
});

it('shows the apps and keeps in the report the words without the key-word marks', function () {
    expect(Text::unmarked('I use the ⟦scheduler⟧ and ⟦queued jobs⟧.'))->toBe('I use the scheduler and queued jobs.');
    fakeAssistModels()->on('claude-haiku-5-5', ['I use the ⟦sched', 'uler⟧ for timed jobs.', ['usage' => [300, 0, 0, 8]]]);
    [$api, $id] = httpSession($this);

    $events = assistLive($api, $id, CONTROLS_QUESTION);

    expect(cardText($events))->toBe('I use the scheduler for timed jobs.')
        ->and(AssistSuggestion::query()->withoutGlobalScopes()->latest('id')->firstOrFail()->text)->toBe('I use the scheduler for timed jobs.');
});
