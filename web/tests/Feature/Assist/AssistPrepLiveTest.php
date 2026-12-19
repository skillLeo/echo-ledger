<?php

declare(strict_types=1);

use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\LiveContext;
use App\Services\Assist\Http\Prepared;
use App\Services\Assist\Http\Prompt\PromptBuilder;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\Support\ApiClient;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * HTTP mode uses what Me prepared, as the relay does (contract 1.9.0-t, pack 2.1; services/assist-relay/tests/prep.rs):
 * Me's prepared answer the moment the other side asks one of the prepared questions, then the answer fitted to their
 * words (it replaces the prepared one only within 1.5 s and while Me is silent, otherwise it comes as better_ready);
 * the client opening with the first context; the interview introduction on help now; practice from the prepared
 * questions with gentle feedback. The prepared-question vectors are the relay's own file.
 */

beforeEach(function () {
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    config(['assist.http.hold_max_ms' => 300, 'assist.http.hold_poll_ms' => 10, 'assist.http.card_check_ms' => 0]);
    // No facts call or summary in the middle of the sequences.
    config(['assist.background.facts_every_finals' => 1000, 'assist.background.summary_every_secs' => 100000]);
});

const PREP_INTRO_ANSWER = "I'm Ayesha. For two years I've sold textiles to about 40 shops in Faisalabad.";

/** @return array<string, mixed> an interview's context_update with a preparation */
function interviewPrep(): array
{
    return ['type' => 'context_update', 'brief' => ['meeting_type' => 'interview', 'title' => 'Sales Executive at Mehran Foods'],
        'documents' => [['id' => 'cv', 'title' => 'CV', 'text' => 'Ayesha Khan. Sales executive, 2 years at Qureshi Textiles.']],
        'prep' => ['pack' => "## Your preparation\nMeeting: job interview for Sales Executive at Mehran Foods",
            'questions' => [
                ['q' => 'Tell me about yourself.', 'answer' => PREP_INTRO_ANSWER, 'type' => 'intro'],
                ['q' => 'How big was your route?', 'answer' => 'About 40 shops on one route, visited every week.', 'type' => 'duty'],
                ['q' => 'Have you used SAP?', 'answer' => "That's a bit outside this role, but here's how I'd approach it.", 'type' => 'out_of_scope'],
                ['q' => 'Why do you want this role?', 'answer' => 'To sell food brands I believe in.', 'type' => 'motive'],
            ],
            'intro' => "I'm Ayesha, a sales executive with two years of route sales."]];
}

/** @return array<string, mixed> a client meeting's context_update with an opening */
function clientPrep(string $opening): array
{
    return ['type' => 'context_update', 'brief' => ['meeting_type' => 'existing_client', 'title' => 'Order portal weekly'],
        'prep' => ['pack' => "## Your preparation\nMeeting: a call about the order portal", 'questions' => [], 'opening' => $opening]];
}

/** @return array<string, mixed> */
function prepTurn(string $id, string $text, string $channel = 'other'): array
{
    return ['type' => 'turn_final', 'turn_id' => $id, 'channel' => $channel, 'text' => $text, 'start_ms' => 1000, 'end_ms' => 4000];
}

it('matches the relay\'s shared prepared-question vectors, near misses included', function () {
    $file = dirname(__DIR__, 4).'/services/assist-relay/eval/prep/match.json';
    $vectors = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    expect((float) config('assist.prepared.match_score'))->toBe((float) $vectors['match_score'])
        ->and((int) config('assist.prepared.swap_ms'))->toBe(1500);
    $checked = 0;
    foreach ($vectors['sets'] as $set) {
        foreach ($set['asked'] as [$asked, $expected]) {
            expect(Prepared::best($asked, $set['prepared'])[0] ?? null)->toBe($expected, $asked);
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThanOrEqual(25)
        ->and(Prepared::fillers('Um, I mean, I basically did sales, you know, matlab field sales'))->toBe(5);
});

it('shows the prepared answer before any model word, then the fitted answer replaces it within 1.5 s', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['I did route sales ', 'for two years.', ['usage' => [300, 0, 0, 10]]]);
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    assistLive($api, $id, interviewPrep());

    $events = assistLive($api, $id, prepTurn('o-1', 'So, could you introduce yourself?'));

    expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'suggestion_start', 'token', 'token', 'suggestion_end', 'end']);
    $draft = $events[0]['data'];
    expect($draft)->toMatchArray(['kind' => 'prepared', 'model' => 'prepared', 'draft' => true, 'turn_id' => 'o-1', 'replaces' => null])
        ->and($events[1]['data']['text'])->toBe(PREP_INTRO_ANSWER)
        ->and($events[2]['data'])->toMatchArray(['status' => 'done'])->and($events[2]['data']['usage']['cost_usd'])->toBe(0)
        ->and($events[3]['data'])->toMatchArray(['kind' => 'answer', 'replaces' => $draft['suggestion_id']]);
    // Kept for the report and the rewrites like any suggestion; the prepared one cost nothing.
    expect(AssistSuggestion::query()->where('assist_session_id', $id)->orderBy('id')->pluck('kind')->all())->toBe(['prepared', 'answer'])
        ->and(AssistUsage::query()->where('assist_session_id', $id)->pluck('kind')->all())->toBe(['answer'])
        ->and($models->requests)->toHaveCount(1);
});

it('follows a draft on the card longer than 1.5 s with better_ready, never replaces', function () {
    config(['assist.prepared.swap_ms' => 50]);
    fakeAssistModels()->on('claude-haiku-5-5', [['wait' => 0.15], 'About forty shops, ', 'every week.', ['usage' => [300, 0, 0, 10]]]);
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    assistLive($api, $id, interviewPrep());

    $events = assistLive($api, $id, prepTurn('o-1', 'And how big was your route?'));

    expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'better_ready', 'end'])
        ->and($events[3]['data'])->toMatchArray(['for_suggestion' => $events[0]['data']['suggestion_id'], 'text' => 'About forty shops, every week.'])
        ->and(collect($events)->every(fn (array $e): bool => ($e['data']['replaces'] ?? null) === null))->toBeTrue();
    expect(AssistSuggestion::query()->where('assist_session_id', $id)->orderBy('id')->pluck('kind')->all())->toBe(['prepared', 'upgrade']);
});

it('follows the prepared answer with better_ready when Me started speaking, even within 1.5 s', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    assistLive($api, $id, interviewPrep());
    $models->on('claude-haiku-5-5', [['do' => fn () => assistLive($api, $id, ['type' => 'turn_partial', 'turn_id' => 'm-1', 'channel' => 'me', 'text' => 'So I'])],
        'I sold to forty shops.', ['usage' => [300, 0, 0, 10]]]);

    $events = assistLive($api, $id, prepTurn('o-1', 'Tell me about yourself.'));

    expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'better_ready', 'end']);
});

it('answers a question that matches nothing prepared as before, and near misses show no prepared answer', function () {
    fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    assistLive($api, $id, interviewPrep());

    foreach (['What is your notice period?', 'Describe yourself in one word?', 'Is the salary negotiable?'] as $i => $asked) {
        $events = assistLive($api, $id, prepTurn("o-{$i}", $asked));
        expect($events[0]['data']['kind'])->toBe('answer', $asked)->and($events[0]['data']['draft'])->toBeFalse();
        $this->travel(2)->seconds();
    }
});

it('keeps the prepared answer and drops the fitted one when Me presses cancel', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    assistLive($api, $id, interviewPrep());
    $models->on('claude-haiku-5-5', [['do' => fn () => assistLive($api, $id, ['type' => 'cancel'])], 'Fitted words.', ['usage' => [300, 0, 0, 10]]]);

    $events = assistLive($api, $id, prepTurn('o-1', 'Tell me about yourself.'));

    expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
});

it('sends the client opening with the first context that has one, once, with no model call', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    $opening = 'Hi everyone, quick update on the order portal: login, the product list and payments are done.';

    $events = assistLive($api, $id, clientPrep($opening));

    expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
        ->and($events[0]['data'])->toMatchArray(['kind' => 'opening', 'turn_id' => null, 'model' => 'prepared', 'draft' => false, 'replaces' => null])
        ->and($events[1]['data']['text'])->toBe($opening)
        ->and($models->requests)->toBe([]);
    expect(assistNames(assistLive($api, $id, clientPrep($opening))))->toBe(['end']);
    // Shorter works on it like on any suggestion.
    $this->travel(2)->seconds();
    $shorter = assistLive($api, $id, ['type' => 'shorter']);
    expect($shorter[0]['data'])->toMatchArray(['kind' => 'shorter', 'replaces' => $events[0]['data']['suggestion_id']]);
});

it('sends no opening in an interview, after the other side spoke, or to an older app that sends the brief as prep', function () {
    fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    $prep = clientPrep('Hi everyone.');
    $prep['brief']['meeting_type'] = 'interview';
    expect(assistNames(assistLive($api, $id, $prep)))->toBe(['end']);

    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    assistLive($api, $id, prepTurn('o-1', 'Okay, shall we start?'));
    expect(assistNames(assistLive($api, $id, clientPrep('Hi everyone.'))))->toBe(['end']);

    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    expect(assistNames(assistLive($api, $id, ['type' => 'context_update', 'prep' => ['meeting_type' => 'existing_client', 'title' => 'Weekly']])))->toBe(['end']);
    $events = assistLive($api, $id, prepTurn('o-1', 'Can we demo payments today?'));
    expect($events[0]['data']['kind'])->toBe('answer');
    expect(app(LiveContext::class)->get(assistSessionOf($id))['brief'])->toMatchArray(['meeting_type' => 'existing_client', 'title' => 'Weekly']);
});

it('shows the prepared introduction on help now before anyone spoke in an interview', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    assistLive($api, $id, interviewPrep());

    $events = assistLive($api, $id, ['type' => 'help_now']);
    expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
        ->and($events[0]['data'])->toMatchArray(['kind' => 'prepared', 'model' => 'prepared', 'draft' => false])
        ->and($events[1]['data']['text'])->toBe("I'm Ayesha, a sales executive with two years of route sales.")
        ->and($models->requests)->toBe([]);

    assistLive($api, $id, prepTurn('o-1', 'Okay, let us begin.'));
    $this->travel(2)->seconds();
    expect(assistLive($api, $id, ['type' => 'help_now'])[0]['data']['kind'])->toBe('help_now');
});

it('lets quick answers read the preparation instead of the documents', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    assistLive($api, $id, interviewPrep());
    assistLive($api, $id, prepTurn('o-1', 'What is your notice period?'));

    $text = $models->requests[0]->prompt->text();
    expect($text)->toContain('Meeting: job interview for Sales Executive at Mehran Foods')->toContain(PromptBuilder::DOCUMENTS_IN_PREP)
        ->not->toContain('2 years at Qureshi Textiles')
        // Pack 2.2: the preparation sits in its own tagged block, its own heading dropped.
        ->and($text)->toMatch('/<prep id="[0-9a-f]{8}">\nMeeting: job interview for Sales Executive at Mehran Foods/')->not->toContain('## Your preparation');
});

it('refuses a preparation too large, with too many questions or misshapen', function () {
    fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    $big = interviewPrep();
    $big['prep']['pack'] = str_repeat('x', 20001);
    expect(assistLive($api, $id, $big)[0]['data']['code'])->toBe('bad_message');
    $many = interviewPrep();
    $many['prep']['questions'] = array_fill(0, 21, ['q' => 'Why?', 'answer' => 'Because.']);
    expect(assistLive($api, $id, $many)[0]['data']['code'])->toBe('bad_message');
    $odd = interviewPrep();
    $odd['prep']['questions'] = 'nope';
    expect(assistLive($api, $id, $odd)[0]['data']['code'])->toBe('bad_message');
});

it('answers screen help over HTTP with a code only', function () {
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);

    $events = assistLive($api, $id, ['type' => 'screen_help', 'question' => 'What is this?']);

    expect($events[0])->toMatchArray(['event' => 'error'])->and($events[0]['data']['code'])->toBe('screen_http_unavailable')
        ->and($events[0]['data']['message'])->toBe('');
});

// Practice from the preparation
// ---------------------------------------------------------------------------------------------------------------------

/** @return array<string, mixed> */
function practicePrep(string $level): array
{
    $prep = interviewPrep();
    $prep['settings'] = ['practice_level' => $level, 'ui_language' => 'ur'];

    return $prep;
}

it('asks the prepared questions in Gentle\'s order with no model call and no hint, then practice_done', function () {
    config(['assist.practice.questions' => 3]);
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'free', ['practice' => true, 'mode' => 'fast']);
    assistLive($api, $id, practicePrep('gentle'));

    $asked = [];
    for ($i = 0; $i < 3; $i++) {
        $events = assistLive($api, $id, ['type' => 'practice_next']);
        expect(assistNames($events))->toBe(['practice_question', 'end'])
            ->and($events[0]['data'])->toMatchArray(['prepared' => true, 'follow_up' => false, 'attempt' => 1, 'index' => $i + 1, 'total' => 3]);
        $asked[] = $events[0]['data']['text'];
        assistLive($api, $id, prepTurn("m-{$i}", 'I covered forty shops on one route.', 'me'));
        $this->travel(2)->seconds();
    }
    expect($asked)->toBe(['Tell me about yourself.', 'How big was your route?', 'Why do you want this role?'])
        ->and($models->requests)->toBe([]);
    expect(assistLive($api, $id, ['type' => 'practice_next'])[0])->toMatchArray(['event' => 'practice_done']);
});

it('follows up on an answer after two prepared questions on Real', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['How did you grow that route?', ['usage' => [400, 0, 0, 15]]]);
    [$api, $id] = httpSession($this, 'free', ['practice' => true, 'mode' => 'fast']);
    assistLive($api, $id, practicePrep('real'));

    $kinds = [];
    for ($i = 0; $i < 3; $i++) {
        $events = assistLive($api, $id, ['type' => 'practice_next']);
        $kinds[] = [$events[0]['data']['prepared'], $events[0]['data']['follow_up']];
        assistLive($api, $id, prepTurn("m-{$i}", 'We grew the route by visiting every shop each week.', 'me'));
        $this->travel(2)->seconds();
    }
    expect($kinds)->toBe([[true, false], [true, false], [false, true]])
        ->and($models->requests[0]->prompt->text())->toContain('Ask one follow-up question on Me\'s last answer')->toContain('## Your preparation');
});

it('gives feedback with counted numbers, no score and the prepared answer, billed to Practice', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', [json_encode(['good' => 'آپ نے سیدھا جواب دیا۔', 'tip' => 'اپنے کام کا ایک نتیجہ بتائیں۔',
        'better_answer' => "I'm Ayesha. I sold textiles for two years.", 'english_fix' => null]), ['usage' => [500, 0, 0, 60]]]);
    [$api, $id] = httpSession($this, 'free', ['practice' => true, 'mode' => 'fast']);
    assistLive($api, $id, practicePrep('gentle'));
    $question = assistLive($api, $id, ['type' => 'practice_next'])[0]['data'];
    expect(assistLive($api, $id, ['type' => 'practice_answered'])[0]['data']['code'])->toBe('no_answer');

    // 21 words over ten seconds of audio, two of them fillers: 126 words a minute.
    assistLive($api, $id, ['type' => 'turn_final', 'turn_id' => 'm-1', 'channel' => 'me', 'start_ms' => 10_000, 'end_ms' => 20_000,
        'text' => 'Um I am Ayesha and I sold textiles for two years matlab I visited forty shops on one route every week']);
    $events = assistLive($api, $id, ['type' => 'practice_answered', 'question_id' => $question['question_id']]);

    expect($events[0]['event'])->toBe('practice_feedback')
        ->and($events[0]['data'])->toMatchArray(['question_id' => $question['question_id'], 'attempt' => 1, 'words' => 21, 'wpm' => 126, 'fillers' => 2,
            'english_fix' => null, 'prepared_answer' => PREP_INTRO_ANSWER, 'good' => 'آپ نے سیدھا جواب دیا۔'])
        ->and($events[0]['data'])->not->toHaveKey('score');
    $asked = $models->requests[0]->prompt->text();
    expect($asked)->toContain('Write good and tip in Urdu (Urdu script)')->toContain('Never give a score')->not->toContain('126')
        ->and(AssistUsage::query()->where('assist_session_id', $id)->pluck('kind')->all())->toBe(['practice_feedback']);
});

it('asks the same question again on Try again with no model call, and the next feedback sees both attempts', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'free', ['practice' => true, 'mode' => 'fast']);
    assistLive($api, $id, practicePrep('gentle'));
    $first = assistLive($api, $id, ['type' => 'practice_next'])[0]['data'];
    assistLive($api, $id, prepTurn('m-1', 'I am Ayesha.', 'me'));

    $again = assistLive($api, $id, ['type' => 'practice_retry'])[0]['data'];
    expect($again)->toMatchArray(['question_id' => $first['question_id'], 'text' => $first['text'], 'attempt' => 2, 'turn_id' => 'q-1-2'])
        ->and($models->requests)->toBe([]);
    $this->travel(2)->seconds();
    assistLive($api, $id, prepTurn('m-2', 'I am Ayesha, and I grew my route to forty shops.', 'me'));
    $models->on('claude-haiku-5-5', [json_encode(['good' => 'Clear.', 'tip' => 'Good result.', 'better_answer' => 'I grew my route.', 'english_fix' => null])]);
    $feedback = assistLive($api, $id, ['type' => 'practice_answered'])[0]['data'];
    expect($feedback['attempt'])->toBe(2)
        ->and($models->requests[0]->prompt->text())->toContain("## Me's earlier attempt\nI am Ayesha.")->toContain("## Me's answer\nI am Ayesha, and I grew my route");
});

it('turns an Urdu answer into simple English from Me\'s words', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['I did textile sales for two years.', ['usage' => [300, 0, 0, 20]]]);
    [$api, $id] = httpSession($this, 'free', ['practice' => true, 'mode' => 'fast']);
    assistLive($api, $id, practicePrep('gentle'));
    $question = assistLive($api, $id, ['type' => 'practice_next'])[0]['data'];
    assistLive($api, $id, prepTurn('m-1', 'میں نے دو سال کپڑے کی سیلز کی', 'me'));

    $events = assistLive($api, $id, ['type' => 'practice_in_english', 'question_id' => $question['question_id']]);

    expect($events[0])->toMatchArray(['event' => 'practice_english'])
        ->and($events[0]['data'])->toMatchArray(['question_id' => $question['question_id'], 'text' => 'I did textile sales for two years.'])
        ->and($models->requests[0]->prompt->text())->toContain('Use only what Me said and Your preparation')->toContain('میں نے دو سال')
        ->and(AssistUsage::query()->where('assist_session_id', $id)->pluck('kind')->all())->toBe(['practice_english']);
});

it('keeps no words of the practice in the cache: only refs and numbers, the words read back from the encrypted turns', function () {
    fakeAssistModels()->on('claude-haiku-5-5', [json_encode(['good' => 'Clear.', 'tip' => 'Add a result.', 'better_answer' => 'I sold to forty shops.', 'english_fix' => null])]);
    [$api, $id] = httpSession($this, 'free', ['practice' => true, 'mode' => 'fast']);
    assistLive($api, $id, practicePrep('gentle'));
    assistLive($api, $id, ['type' => 'practice_next']);
    assistLive($api, $id, prepTurn('m-1', 'SECRET-ANSWER about forty shops', 'me'));
    assistLive($api, $id, ['type' => 'practice_retry']);
    assistLive($api, $id, prepTurn('m-2', 'SECRET-SECOND answer', 'me'));
    assistLive($api, $id, ['type' => 'practice_answered']);

    $raw = serialize(Cache::get('assist.live.practice.'.$id));
    expect($raw)->not->toContain('SECRET')->not->toContain('Tell me about yourself')->toContain('question_id');
    $stored = AssistTurn::query()->where('assist_session_id', $id)->where('channel', 'me')->value('text');
    expect($stored)->toContain('SECRET-ANSWER')
        ->and((string) DB::table('assist_turns')->where('assist_session_id', $id)->where('channel', 'me')->value('text'))->not->toContain('SECRET');
});

it('pays for one feedback per attempt: asked again, the same feedback comes back', function () {
    $models = fakeAssistModels()->on('claude-haiku-5-5', [json_encode(['good' => 'Clear.', 'tip' => 'Add a result.', 'better_answer' => 'I sold to forty shops.', 'english_fix' => null]), ['usage' => [300, 0, 0, 30]]]);
    [$api, $id] = httpSession($this, 'free', ['practice' => true, 'mode' => 'fast']);
    assistLive($api, $id, practicePrep('gentle'));
    assistLive($api, $id, ['type' => 'practice_next']);
    assistLive($api, $id, prepTurn('m-1', 'I sold textiles.', 'me'));

    $first = assistLive($api, $id, ['type' => 'practice_answered'])[0];
    $again = assistLive($api, $id, ['type' => 'practice_answered'])[0];

    expect($again)->toEqual($first)->and($models->requests)->toHaveCount(1)
        ->and(AssistUsage::query()->where('assist_session_id', $id)->count())->toBe(1);
});

it('lets help now ask the model while suggestions are paused, instead of the prepared introduction', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'pro', ['mode' => 'fast']);
    $prep = interviewPrep();
    $prep['settings'] = ['assist' => 'paused'];
    assistLive($api, $id, $prep);

    $events = assistLive($api, $id, ['type' => 'help_now']);

    expect($events[0]['data']['kind'])->toBe('help_now')->and($models->requests)->toHaveCount(1);
});
