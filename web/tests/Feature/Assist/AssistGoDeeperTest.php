<?php

declare(strict_types=1);

use App\Models\AssistSuggestion;
use App\Models\AssistUsage;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\SmallTalk;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * HTTP mode as the relay since V23-06 (contract 1.10.0): routes, not modes. Go deeper (`go_deeper`, the `deeper`
 * rewrite) on the plan's heavier model, streamed, with its tier, its hints and its limits; `me_speaking` and what it
 * changes (`new_question`, `replaces: null`, `better_ready`); the tech checks answered at once; and what each call
 * costs (the input side of a cancelled one, every attempt of a server-side fallback).
 */

beforeEach(function () {
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    config(['assist.http.hold_max_ms' => 300, 'assist.http.hold_poll_ms' => 10, 'assist.http.card_check_ms' => 0]);
});

const DEEPER_Q = ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'How would you design the payments queue?', 'start_ms' => 1000, 'end_ms' => 4000];

/** A session on [$plan] whose question o-1 was answered on the answer route; its API client, id, answer id and models. */
function deeperAnswered(object $test, string $plan = 'pro', array $deeper = []): array
{
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One queue per merchant.', ['usage' => [300, 0, 0, 10]]]);
    [$api, $id] = httpSession($test, $plan);
    if ($deeper !== []) {
        assistLive($api, $id, ['type' => 'context_update', 'settings' => $deeper]);
    }
    $answer = assistLive($api, $id, DEEPER_Q)[0]['data']['suggestion_id'];

    return [$api, $id, $answer, $models];
}

describe('Go deeper', function () {
    it('streams the card\'s answer made fuller on Standard\'s model with the route\'s settings, replacing it, and bills it as deeper', function () {
        [$api, $id, $answer, $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['One queue per merchant, ', 'with retries kept apart.', ['usage' => [900, 4000, 0, 60]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper', 'turn_id' => 'o-1']);

        expect(assistNames($events))->toBe(['suggestion_start', 'token', 'token', 'suggestion_end', 'end'])
            ->and($events[0]['data'])->toMatchArray(['kind' => 'deeper', 'turn_id' => 'o-1', 'replaces' => $answer, 'model' => 'claude-sonnet-5-5', 'draft' => false])
            ->and($events[3]['data'])->toMatchArray(['status' => 'done', 'model' => 'claude-sonnet-5-5']);
        $request = $models->requests[1];
        // Its cap within the route's, with room for the adaptive thinking on top; streamed, never held.
        expect($request->model)->toBe('claude-sonnet-5-5')
            ->and($request->maxOutputTokens)->toBe(900 + 2048)
            ->and($request->options)->toMatchArray(['effort' => 'medium', 'thinking' => 'adaptive', 'fallbacks' => 'default', 'cache_ttl' => '1h'])
            ->and($request->betas)->toBe(['server-side-fallback-2026-07-01'])
            ->and($request->firstTokenSeconds)->toBe(6.0)
            ->and($request->prompt->text())->toContain('One queue per merchant.');
        $usage = AssistUsage::query()->where('assist_session_id', $id)->orderBy('id')->get()->last();
        expect($usage->only(['kind', 'route', 'model', 'outcome', 'deeper_units', 'refusal']))
            ->toBe(['kind' => 'deeper', 'route' => 'go_deeper', 'model' => 'claude-sonnet-5-5', 'outcome' => 'done', 'deeper_units' => 1.0, 'refusal' => null]);
        expect(AssistSuggestion::query()->where('suggestion_id', $events[0]['data']['suggestion_id'])->firstOrFail()->only(['kind', 'replaces', 'text']))
            ->toBe(['kind' => 'deeper', 'replaces' => $answer, 'text' => 'One queue per merchant, with retries kept apart.']);
    });

    it('takes the suggestion named by the deeper rewrite, also when it is not the latest', function () {
        [$api, $id, $answer, $models] = deeperAnswered($this);
        $models->on('claude-haiku-5-5', ['Two weeks.', ['usage' => [300, 0, 0, 5]]])
            ->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2', 'text' => 'And the notice period?']);

        $events = assistLive($api, $id, ['type' => 'deeper', 'suggestion_id' => $answer]);

        expect($events[0]['data'])->toMatchArray(['kind' => 'deeper', 'turn_id' => 'o-1', 'replaces' => $answer])
            ->and($models->requests[2]->prompt->text())->toContain('One queue per merchant.')->not->toContain('Two weeks.');
    });

    it('runs Best on Opus for a plan that has it, and gives Pro Standard with a hint when it asks for Best', function () {
        [$api, $id, , $models] = deeperAnswered($this, 'personal', ['deeper' => 'best']);
        $models->on('claude-opus-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        $best = assistLive($api, $id, ['type' => 'go_deeper']);
        expect(assistNames($best))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])->and($best[0]['data']['model'])->toBe('claude-opus-5-5')
            ->and(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->value('deeper_units'))->toBe(2.5);

        // Another person on Pro, in the same models' script.
        $models->on('claude-haiku-5-5', ['One queue per merchant.', ['usage' => [300, 0, 0, 10]]])->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        [$api, $id] = httpSession($this, 'pro');
        assistLive($api, $id, ['type' => 'context_update', 'settings' => ['deeper' => 'best']]);
        assistLive($api, $id, DEEPER_Q);
        $pro = assistLive($api, $id, ['type' => 'go_deeper']);
        expect(assistNames($pro))->toBe(['upgrade_hint', 'suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($pro[0]['data'])->toMatchArray(['code' => 'tier_locked', 'tier' => 'best'])
            ->and($pro[1]['data']['model'])->toBe('claude-sonnet-5-5');
    });

    it('answers Free on the fast model with the Go deeper task and tells the app Standard is a plan away', function () {
        [$api, $id, , $models] = deeperAnswered($this, 'free');
        $models->on('claude-haiku-5-5', ['A fuller answer.', ['usage' => [300, 0, 0, 20]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($events))->toBe(['upgrade_hint', 'suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($events[0]['data'])->toMatchArray(['code' => 'tier_locked', 'tier' => 'standard'])
            ->and($events[1]['data'])->toMatchArray(['kind' => 'deeper', 'model' => 'claude-haiku-5-5']);
        // The fast model's own settings: no thinking, no server-side fallback; the answer route's fallback stands by.
        $request = $models->requests[1];
        expect($request->maxOutputTokens)->toBe(900)->and($request->betas)->toBe([])->and($request->options)->not->toHaveKey('fallbacks')
            ->and(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->value('deeper_units'))->toBe(0.0);
    });

    it('lowers the tier quietly when the budget stepped the mode down', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        // Two cents left: the budget takes Pro's Balanced down to Fast, and Go deeper to the fast model with it.
        assistSpend($id, 14.98);
        $models->on('claude-haiku-5-5', ['A fuller answer.', ['usage' => [300, 0, 0, 20]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($events))->toBe(['mode_changed', 'suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($events[0]['data'])->toMatchArray(['from' => 'balanced', 'to' => 'fast', 'reason' => 'budget'])
            ->and($events[1]['data'])->toMatchArray(['kind' => 'deeper', 'model' => 'claude-haiku-5-5'])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-haiku-5-5']);
    });

    it('stops a session\'s heavier Go deepers at the plan\'s count, once each was shown, and the fast answers go on', function () {
        config(['assist.deeper.per_session.pro' => 1]);
        [$api, $id, , $models] = deeperAnswered($this);
        // Refused before its first word: not counted.
        $models->on('claude-sonnet-5-5', [['fail' => 'declined']])->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        assistLive($api, $id, ['type' => 'go_deeper']);
        $this->travel(6)->seconds();
        expect(assistNames(assistLive($api, $id, ['type' => 'go_deeper'])))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
        $this->travel(6)->seconds();

        $used = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($used))->toBe(['upgrade_hint', 'end'])->and($used[0]['data'])->toMatchArray(['code' => 'deeper_used_up', 'tier' => 'standard'])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-sonnet-5-5']);
        $models->on('claude-haiku-5-5', ['Next answer.', ['usage' => [300, 0, 0, 5]]]);
        expect(assistNames(assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2'])))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
    });

    it('runs one at a time and at least 5 s from the last start; a refused tap does not count', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $inner = [];
        $models->on('claude-sonnet-5-5', ['Fuller ', ['do' => function () use (&$inner, &$api, &$id) {
            $inner = assistLive($api, $id, ['type' => 'go_deeper']);
        }], 'answer.', ['usage' => [900, 0, 0, 5]]]);

        assistLive($api, $id, ['type' => 'go_deeper']);
        $soon = assistLive($api, $id, ['type' => 'go_deeper']);

        $busy = ['code' => 'rate_limited', 'retry' => true, 'message' => 'One Go deeper at a time: try again in a moment.'];
        expect(assistNames($inner))->toBe(['error', 'end'])->and($inner[0]['data'])->toMatchArray($busy)
            ->and(assistNames($soon))->toBe(['error', 'end'])->and($soon[0]['data'])->toMatchArray($busy);
        $this->travel(5)->seconds();
        expect(assistNames(assistLive($api, $id, ['type' => 'go_deeper'])))->toContain('suggestion_start');
    });

    it('says there is nothing to go deeper on before an answer finished, and asks for a moment while the next is written', function () {
        $models = fakeAssistModels();
        [$api, $id] = httpSession($this);

        $none = assistLive($api, $id, ['type' => 'go_deeper']);
        expect(assistNames($none))->toBe(['error', 'end'])
            ->and($none[0]['data'])->toMatchArray(['code' => 'nothing_to_rewrite', 'retry' => false, 'message' => 'There is no finished suggestion to go deeper on yet.']);

        $inner = [];
        $models->on('claude-haiku-5-5', ['One queue per merchant.', ['usage' => [300, 0, 0, 10]]])
            ->on('claude-haiku-5-5', ['Two ', ['do' => function () use (&$inner, &$api, &$id) {
                $inner = assistLive($api, $id, ['type' => 'go_deeper']);
            }], 'weeks.', ['usage' => [300, 0, 0, 5]]]);
        assistLive($api, $id, DEEPER_Q);
        assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2', 'text' => 'And the notice period?']);

        // Never the answer before it, also when the turn names an older question.
        expect(assistNames($inner))->toBe(['error', 'end'])
            ->and($inner[0]['data'])->toMatchArray(['code' => 'nothing_to_rewrite', 'retry' => true, 'message' => 'The answer is still being written: try again in a moment.'])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-haiku-5-5']);
    });

    it('never takes an answer only offered as better_ready, nor another session\'s suggestion', function () {
        config(['assist.upgrade.automatic' => true]);
        $models = fakeAssistModels()->on('claude-haiku-5-5', ['Draft answer.', ['usage' => [300, 0, 0, 10]]])
            ->on('claude-sonnet-5-5', ['The better answer.', ['usage' => [900, 0, 0, 10]]]);
        [$api, $id] = httpSession($this);
        $events = assistLive($api, $id, [...DEEPER_Q, 'text' => 'Why did you leave your last job, and what would you do differently now?']);
        [$draft, $better] = [$events[0]['data']['suggestion_id'], collect($events)->firstWhere('event', 'better_ready')['data']['suggestion_id']];

        $named = assistLive($api, $id, ['type' => 'deeper', 'suggestion_id' => $better]);
        expect($named[0]['data'])->toMatchArray(['code' => 'nothing_to_rewrite']);

        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        expect(assistLive($api, $id, ['type' => 'go_deeper'])[0]['data'])->toMatchArray(['kind' => 'deeper', 'replaces' => $draft]);

        // Someone else's suggestion id names nothing in this session.
        [$otherApi, $otherId] = httpSession($this);
        $this->travel(6)->seconds();
        $theirs = assistLive($otherApi, $otherId, ['type' => 'deeper', 'suggestion_id' => $draft]);
        expect(assistNames($theirs))->toBe(['error', 'end'])->and($theirs[0]['data'])->toMatchArray(['code' => 'nothing_to_rewrite']);
    });

    it('keeps a used deeper answer as its action', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        $deeper = assistLive($api, $id, ['type' => 'go_deeper'])[0]['data']['suggestion_id'];

        $api->postJson("/api/assist/sessions/{$id}/suggestions/{$deeper}/action", ['action' => 'deepened'])->assertNoContent();

        expect(AssistSuggestion::query()->where('suggestion_id', $deeper)->value('action'))->toBe('deepened');
        $this->api(Fx::token(assistPerson('pro')))->postJson("/api/assist/sessions/{$id}/suggestions/{$deeper}/action", ['action' => 'deepened'])->assertNotFound();
    });

    it('notes a refusal the provider\'s fallback answered, and bills every attempt at its own model\'s price', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['Fuller ', ['refusal' => 'cyber'], 'answer.', ['usage' => [110, 10000, 0, 420],
            'attempts' => [[null, [50, 5000, 0, 400]], ['claude-haiku-5-5', [60, 5000, 0, 20]]]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper']);

        // Nothing shown is taken back: the words go on in the same suggestion.
        expect(assistNames($events))->toBe(['suggestion_start', 'token', 'token', 'suggestion_end', 'end']);
        $usage = AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->firstOrFail();
        // Sonnet 50 x $2 + 5,000 x $0.10 + 400 x $10, then Haiku 60 x $0.10 + 5,000 x $0.01 + 20 x $0.50, per million.
        expect($usage->refusal)->toBe('cyber')->and($usage->outcome)->toBe('done')->and((float) $usage->cost_usd)->toBe(0.004666)
            ->and($usage->only(['input_tokens', 'cached_tokens', 'output_tokens']))->toBe(['input_tokens' => 110, 'cached_tokens' => 10000, 'output_tokens' => 420]);
    });

    it('prices an attempt on a model the catalog does not know at the dearest price it knows', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [110, 10000, 0, 420],
            'attempts' => [[null, [50, 5000, 0, 400]], ['claude-unknown-9', [60, 5000, 0, 20]]]]]);

        assistLive($api, $id, ['type' => 'go_deeper']);

        // Opus's price for the second: 60 x $4 + 5,000 x $0.20 + 20 x $20 per million.
        expect((float) AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->value('cost_usd'))->toBe(0.00624);
    });
});

describe('me_speaking', function () {
    it('starts Go deeper and the rewrites with no replaces while Me speaks, and lapses 4 s after the last refresh', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]])->on('claude-haiku-5-5', ['Shorter.', ['usage' => [300, 0, 0, 5]]])
            ->on('claude-haiku-5-5', ['Formal.', ['usage' => [300, 0, 0, 5]]]);
        expect(assistNames(assistLive($api, $id, ['type' => 'me_speaking', 'on' => true])))->toBe(['end']);

        expect(assistLive($api, $id, ['type' => 'go_deeper'])[0]['data'])->toMatchArray(['kind' => 'deeper', 'replaces' => null]);
        $this->travel(2)->seconds();
        expect(assistLive($api, $id, ['type' => 'shorter'])[0]['data'])->toMatchArray(['kind' => 'shorter', 'replaces' => null]);

        // No refresh for 4 s: taken to have stopped.
        $key = 'assist.live.speaking.'.$id;
        Cache::put($key, (float) Cache::get($key) - 4.0, 600);
        $this->travel(2)->seconds();
        expect(assistLive($api, $id, ['type' => 'formal'])[0]['data']['replaces'])->not->toBeNull();
    });

    it('turns off at once with on false: a new question is the next answer again', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        assistLive($api, $id, ['type' => 'me_speaking', 'on' => true]);
        assistLive($api, $id, ['type' => 'me_speaking', 'on' => false]);
        $models->on('claude-haiku-5-5', ['Two weeks.', ['usage' => [300, 0, 0, 5]]]);

        // Me stopped: a new question is just the next answer (no new_question).
        expect(assistNames(assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2', 'text' => 'And the notice period?'])))
            ->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
    });
});

describe('tech checks', function () {
    it('answers a tech check at once with no model call, in the answer language, and nothing at all for small talk', function (string $said, string $language, ?string $reply) {
        $models = fakeAssistModels();
        [$api, $id] = httpSession($this);
        assistLive($api, $id, ['type' => 'context_update', 'settings' => ['answer_language' => $language]]);

        $events = assistLive($api, $id, [...DEEPER_Q, 'text' => $said]);

        expect($models->asked())->toBe([])->and(AssistUsage::query()->where('assist_session_id', $id)->count())->toBe(0);
        if ($reply === null) {
            expect(assistNames($events))->toBe(['end']);

            return;
        }
        expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($events[0]['data'])->toMatchArray(['kind' => 'answer', 'model' => SmallTalk::INSTANT, 'replaces' => null])
            ->and($events[1]['data']['text'])->toBe($reply)
            ->and($events[2]['data'])->toMatchArray(['status' => 'done', 'model' => SmallTalk::INSTANT])
            ->and($events[2]['data']['usage'])->toMatchArray(['input_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0]);
    })->with([
        'hear me' => ['Hello, can you hear me?', 'english', 'Yes, I can hear you clearly.'],
        'see my screen, Roman Urdu' => ['Meri screen nazar aa rahi hai?', 'roman_urdu', 'Ji haan, screen nazar aa rahi hai.'],
        'one second' => ['Okay, one second.', 'english', null],
        'a greeting' => ['Hello everyone!', 'english', null],
    ]);

    it('takes a longer question that starts like a tech check as a question', function () {
        $models = fakeAssistModels()->on('claude-haiku-5-5', ['Yes: one queue per merchant.', ['usage' => [300, 0, 0, 10]]]);
        [$api, $id] = httpSession($this);

        assistLive($api, $id, [...DEEPER_Q, 'text' => 'Can you hear me explain the design of the queue?']);

        expect($models->asked())->toBe(['claude-haiku-5-5']);
    });
});

describe('what a call costs', function () {
    it('charges a cancelled answer the input side the provider counted when it opened, and the words written so far', function () {
        $inner = [];
        $models = fakeAssistModels()->on('claude-haiku-5-5', [['opened' => [1200, 3000, 0]], 'One queue ', ['do' => function () use (&$inner, &$api, &$id) {
            $inner = assistLive($api, $id, ['type' => 'cancel']);
        }], 'per merchant.', ['usage' => [1200, 3000, 0, 10]]]);
        [$api, $id] = httpSession($this);

        assistLive($api, $id, DEEPER_Q);

        $usage = AssistUsage::query()->where('assist_session_id', $id)->firstOrFail();
        expect($usage->outcome)->toBe('cancelled')->and($usage->estimated)->toBeTrue()
            ->and($usage->only(['input_tokens', 'cached_tokens', 'written_tokens']))->toBe(['input_tokens' => 1200, 'cached_tokens' => 3000, 'written_tokens' => 0])
            ->and($usage->output_tokens)->toBeGreaterThan(0)->toBeLessThan(10);
    });
});
