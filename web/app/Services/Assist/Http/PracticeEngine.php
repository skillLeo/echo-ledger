<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Services\Assist\Http\Ai\ModelFailure;
use App\Services\Assist\Http\Prompt\Transcript;
use App\Services\Usage\AiPause;
use App\Services\Usage\AiRest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Practice over HTTP mode (docs/API_ASSIST.md "Practice, facts and summary"; services/assist-relay/src/session.rs
 * `on_practice_next`, `on_practice_answered`, `on_practice_retry`): `practice_next` makes the AI play Them, one question
 * per message, and answers `practice_question` (then, in the same stream, the hint for a question the model wrote,
 * unless suggestions are paused), or `practice_done` after the last question. The question is Them's turn `q-N` and is
 * stored with the call's turns, so the report pairs it with what Me said after it and the hint shown.
 *
 * With a preparation (pack 2.1) the questions are Me's prepared ones, in order and with no model call, by level
 * (`settings.practice_level`: gentle, real, tough); a prepared question gets no hint (Me answers first; Me's prepared
 * answer comes with the feedback). `practice_answered` gives `practice_feedback` with the numbers counted here, never a
 * score; `practice_retry` asks the same question again; `practice_in_english` gives `practice_english`.
 */
class PracticeEngine
{
    /** Tries at one question before practice stops. */
    public const ATTEMPTS = 3;

    public const LEVELS = ['gentle', 'real', 'tough'];

    public function __construct(
        private readonly LiveContext $context,
        private readonly ModeChoice $modes,
        private readonly BackgroundCalls $calls,
        private readonly SuggestionEngine $suggestions,
        private readonly CallTranscript $transcripts,
    ) {}

    public function next(AssistSession $session, EventStream $stream): void
    {
        if (! $session->practice) {
            $stream->error('not_practice', 'This is not a practice session.');

            return;
        }
        // One question at a time: a second `practice_next` while one is being written is told to wait. The lock is a
        // single-flight flag, not a queue: it is never waited for (get(), not block()), and it expires after 60 s if
        // the request that holds it dies.
        $lock = Cache::lock('assist.live.practice.lock.'.$session->id, 60);
        if (! $lock->get()) {
            $stream->error('practice_busy', 'The next question is on its way.', true);

            return;
        }
        try {
            $this->ask($session, $stream);
        } finally {
            $lock->release();
        }
    }

    /** "Try again": the same question once more, with no model call; the next feedback sees both attempts. */
    public function retry(AssistSession $session, EventStream $stream): void
    {
        $state = $this->state($session);
        $current = $state['current'];
        if (! $session->practice || $current === null) {
            $stream->error('nothing_to_retry', 'There is no practice question to try again yet.');

            return;
        }
        $text = $this->questionText($session, $current);
        // The earlier attempt the next feedback compares with: this one, when Me answered it.
        $earlier = $this->answerSoFar($session, $current, $current['attempt']) !== '' ? $current['attempt'] : $state['earlier_attempt'];
        $current['attempt']++;
        $this->state($session, ['current' => $current, 'earlier_attempt' => $earlier]);
        $this->store($session, $current['question_id'].'-'.$current['attempt'], $text, false);
        $stream->send('practice_question', $this->questionMessage($current, $text));
    }

    /**
     * `practice_answered` (feedback) or `practice_in_english` ([$english]) on Me's answer to the current question (or
     * [$questionId]): one model call, billed to Practice; the numbers are counted here.
     */
    public function answered(AssistSession $session, ?string $questionId, bool $english, EventStream $stream): void
    {
        $state = $this->state($session);
        $current = $state['current'];
        if (! $session->practice || $current === null || ($questionId !== null && $questionId !== $current['question_id'])) {
            $stream->error('not_practice', 'There is no practice question with that id.');

            return;
        }
        $turns = $this->answerTurns($session, $current, $current['attempt']);
        $answer = trim(implode(' ', array_map(fn (AssistTurn $t): string => $t->text, $turns)));
        if ($answer === '') {
            $stream->error('no_answer', 'Answer the question out loud first.');

            return;
        }
        // One paid answer per attempt: asked again, the one already given (kept encrypted) comes back.
        $kept = 'assist.live.practice.reply.'.$session->id.'.'.$current['question_id'].'.'.$current['attempt'].'.'.($english ? 'english' : 'feedback');
        $stored = Cache::get($kept);
        if (is_string($stored)) {
            $reply = json_decode(Crypt::decryptString($stored), true);
            if (is_array($reply)) {
                $stream->send($english ? 'practice_english' : 'practice_feedback', $reply);

                return;
            }
        }
        $question = $this->questionText($session, $current);
        $earlier = $state['earlier_attempt'] !== null ? $this->answerSoFar($session, $current, (int) $state['earlier_attempt']) : '';
        $lock = Cache::lock('assist.live.practice.side.'.$session->id, 60);
        if (! $lock->get()) {
            $stream->error('practice_busy', 'The feedback is on its way.', true);

            return;
        }
        try {
            $call = $this->context->get($session);
            $id = 'pf-'.Str::lower((string) Str::ulid());
            $max = (int) config('assist.practice.feedback_max_output_tokens', 400);
            $prompt = $english ? Background::english($call, $question, $answer)
                : Background::feedback($call, ($call['settings']['ui_language'] ?? 'en') === 'ur' ? 'ur' : 'en', $question, $earlier !== '' ? $earlier : null, $answer);
            try {
                $result = $this->calls->run($session, $english ? 'practice_english' : 'practice_feedback', $id, $prompt, $max, $stream);
            } catch (ModelFailure $e) {
                $stream->error($e->code(), $e->reason === ModelFailure::RESTING ? AiRest::PRACTICE : $e->plain(), $e->retryable());

                return;
            }
            if ($result === null) {
                $stream->error('budget_exhausted', 'Practice is off: this session\'s allowance is used up.');

                return;
            }
            if ($english) {
                $text = Background::cleanEnglish($result['text']);
                if ($text === null) {
                    $stream->error('provider_unavailable', 'The model is not available right now. Try again in a moment.', true);

                    return;
                }
                $reply = ['question_id' => $current['question_id'], 'text' => Text::unmarked($text)];
                Cache::put($kept, Crypt::encryptString((string) json_encode($reply, JSON_UNESCAPED_UNICODE)), LiveState::TTL_SECONDS);
                $stream->send('practice_english', $reply);

                return;
            }
            $feedback = Background::parseFeedback($result['text']);
            if ($feedback === null) {
                $stream->error('provider_unavailable', 'The model is not available right now. Try again in a moment.', true);

                return;
            }
            $words = count(Text::words(Text::normalize($answer)));
            $start = $turns[0]->start_ms;
            $end = (int) max(array_map(fn (AssistTurn $t): int => (int) ($t->end_ms ?? $t->start_ms), $turns));
            $reply = [
                'question_id' => $current['question_id'], 'attempt' => $current['attempt'], 'good' => $feedback['good'], 'tip' => $feedback['tip'],
                'better_answer' => Text::unmarked($feedback['better_answer']), 'english_fix' => $feedback['english_fix'], 'words' => $words,
                'wpm' => $end >= $start + 1000 ? intdiv($words * 60000, $end - $start) : null, 'fillers' => Prepared::fillers($answer),
                'prepared_answer' => $current['prepared'] ? $this->preparedAnswer($call, $question) : null,
            ];
            Cache::put($kept, Crypt::encryptString((string) json_encode($reply, JSON_UNESCAPED_UNICODE)), LiveState::TTL_SECONDS);
            $stream->send('practice_feedback', $reply);
        } finally {
            $lock->release();
        }
    }

    private function ask(AssistSession $session, EventStream $stream): void
    {
        $call = $this->context->get($session);
        $state = $this->state($session);
        $order = $this->order($call);
        $total = max((int) config('assist.practice.questions', 8), count($order));
        /** @var list<string> $asked */
        $asked = AssistTurn::query()->where('assist_session_id', $session->id)->where('channel', 'other')->where('is_question', true)->orderBy('id')->get()
            ->map(fn (AssistTurn $t): string => $t->text)->all();
        if (count($asked) >= $total || $state['stopped']) {
            $stream->send('practice_done', ['asked' => count($asked)]);

            return;
        }
        // Since launch (2.3): no new question while the month's AI spend is at its stop (AiPause).
        if (AiPause::on()) {
            $stream->error('budget_exhausted', AiPause::PRACTICE);

            return;
        }
        if ($this->modes->evaluate($session, $stream, 'request') === 'captions_only') {
            $stream->error('budget_exhausted', 'Practice is off: this session\'s allowance is used up.');

            return;
        }
        $index = count($asked) + 1;
        $questionId = 'pq-'.Str::lower((string) Str::ulid());
        $level = in_array($call['settings']['practice_level'] ?? null, self::LEVELS, true) ? $call['settings']['practice_level'] : 'gentle';
        // Real follows up after every second prepared question, Tough after each, on an answer Me gave; Tough asks one
        // question outside the role (when the preparation has none) from the third on. Gentle never.
        $answered = $state['current'] !== null && $this->answerSoFar($session, $state['current'], $state['current']['attempt']) !== '';
        $followUp = $answered && ! $state['current']['follow_up'] && match ($level) {
            'real' => $state['since_follow'] >= 2,
            'tough' => $state['since_follow'] >= 1,
            default => false,
        };
        $hasOutside = array_filter((array) ($call['prep']['questions'] ?? []), fn (mixed $q): bool => is_array($q) && ($q['type'] ?? '') === 'out_of_scope') !== [];
        $outside = ! $followUp && $level === 'tough' && ! $hasOutside && ! $state['out_of_scope'] && count($asked) >= 2;
        if (! $followUp && ! $outside && isset($order[$state['prepared_next']])) {
            // A prepared question: asked at once, with no model call, and no hint (Me answers first).
            $text = trim((string) $call['prep']['questions'][$order[$state['prepared_next']]]['q']);
            $current = ['question_id' => $questionId, 'index' => $index, 'total' => $total, 'attempt' => 1, 'prepared' => true, 'follow_up' => false];
            $this->state($session, ['prepared_next' => $state['prepared_next'] + 1, 'since_follow' => $state['since_follow'] + 1, 'current' => $current, 'earlier_attempt' => null]);
            $this->store($session, $questionId, $text, true);
            $stream->send('practice_question', $this->questionMessage($current, $text));

            return;
        }
        $lines = array_map(Transcript::line(...), $this->transcripts->of($session)->latest());
        $ask = $followUp ? 'follow_up' : ($outside ? 'out_of_scope' : 'next');
        try {
            $result = $this->calls->run($session, 'practice_question', $questionId, Background::practice($call, $asked, $lines, $index, $total, $ask), (int) config('assist.practice.max_output_tokens', 120), $stream);
        } catch (ModelFailure $e) {
            if ($e->reason === ModelFailure::RESTING) {
                // No try of this question: practice goes on where it stood once the AI answers again.
                $stream->error($e->code(), AiRest::PRACTICE);

                return;
            }
            $this->failed($session, $stream, $e->code(), $e->plain(), $e->retryable());

            return;
        }
        if ($result === null) {
            $stream->error('budget_exhausted', 'Practice is off: this session\'s allowance is used up.');

            return;
        }
        $question = Background::cleanQuestion($result['text']);
        if ($question === null) {
            $this->failed($session, $stream, 'provider_unavailable', 'The model is not available right now. Try again in a moment.', true);

            return;
        }
        $current = ['question_id' => $questionId, 'index' => $index, 'total' => $total, 'attempt' => 1, 'prepared' => false, 'follow_up' => $followUp];
        $this->state($session, ['failures' => 0, 'current' => $current, 'earlier_attempt' => null, 'since_follow' => $followUp ? 0 : $state['since_follow'],
            'out_of_scope' => $state['out_of_scope'] || $outside]);
        $this->store($session, $questionId, $question, true);
        $stream->send('practice_question', $this->questionMessage($current, $question));
        // A hint for the question, as for any question, unless Me paused suggestions.
        if (($call['settings']['assist'] ?? 'on') !== 'paused') {
            $this->suggestions->hint($session, 'q-'.$index, $question, $stream);
        }
    }

    /**
     * Me's prepared questions in the order practice asks them (session.rs `practice_order`): Gentle the introduction
     * first and nothing outside the role, Real in order and nothing outside the role, Tough all of them in order.
     *
     * @param  array<string, mixed>  $call
     * @return list<int>
     */
    private function order(array $call): array
    {
        $questions = array_values((array) ($call['prep']['questions'] ?? []));
        $level = in_array($call['settings']['practice_level'] ?? null, self::LEVELS, true) ? $call['settings']['practice_level'] : 'gentle';
        $order = [];
        foreach ($questions as $i => $q) {
            if (is_array($q) && trim((string) ($q['q'] ?? '')) !== '' && ($level === 'tough' || ($q['type'] ?? '') !== 'out_of_scope')) {
                $order[] = $i;
            }
        }
        if ($level === 'gentle') {
            foreach ($order as $position => $i) {
                if (($questions[$i]['type'] ?? '') === 'intro' || Prepared::score('Tell me about yourself', (string) $questions[$i]['q']) >= 0.6) {
                    array_splice($order, $position, 1);
                    array_unshift($order, $i);
                    break;
                }
            }
        }

        return $order;
    }

    /**
     * @param  array{question_id: string, index: int, total: int, attempt: int, prepared: bool, follow_up: bool}  $current
     * @return array<string, mixed>
     */
    private function questionMessage(array $current, string $text): array
    {
        $turnId = $current['attempt'] > 1 ? 'q-'.$current['index'].'-'.$current['attempt'] : 'q-'.$current['index'];

        return ['question_id' => $current['question_id'], 'turn_id' => $turnId, 'index' => $current['index'], 'total' => $current['total'], 'text' => $text,
            'prepared' => $current['prepared'], 'follow_up' => $current['follow_up'], 'attempt' => $current['attempt']];
    }

    /** Stores a question as Them's turn (a retry is not a new question). */
    private function store(AssistSession $session, string $ref, string $text, bool $question): void
    {
        $ms = max(0, (int) round($session->started_at->diffInMilliseconds(now(), true)));
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => mb_substr($ref, 0, 64), 'channel' => 'other', 'start_ms' => $ms, 'end_ms' => $ms,
            'text' => $text, 'language' => 'en', 'is_question' => $question]);
    }

    /**
     * The client_ref of [$current]'s question turn at [$attempt] (a retry is stored as its own turn).
     *
     * @param  array{question_id: string, index: int, total: int, attempt: int, prepared: bool, follow_up: bool}  $current
     */
    private static function ref(array $current, int $attempt): string
    {
        return $attempt > 1 ? $current['question_id'].'-'.$attempt : $current['question_id'];
    }

    /**
     * The current question's words, read back from its encrypted turn (the cache keeps only refs and numbers).
     *
     * @param  array{question_id: string, index: int, total: int, attempt: int, prepared: bool, follow_up: bool}  $current
     */
    private function questionText(AssistSession $session, array $current): string
    {
        $turn = AssistTurn::query()->where('assist_session_id', $session->id)->where('client_ref', $current['question_id'])->first();

        return $turn instanceof AssistTurn ? (string) $turn->text : '';
    }

    /**
     * Me's final turns after [$attempt]'s question turn and before the next attempt's.
     *
     * @param  array{question_id: string, index: int, total: int, attempt: int, prepared: bool, follow_up: bool}  $current
     * @return list<AssistTurn>
     */
    private function answerTurns(AssistSession $session, array $current, int $attempt): array
    {
        $turns = AssistTurn::query()->where('assist_session_id', $session->id);
        $asked = (clone $turns)->where('client_ref', self::ref($current, $attempt))->value('id');
        if ($asked === null) {
            return [];
        }
        $next = (clone $turns)->where('client_ref', self::ref($current, $attempt + 1))->value('id');

        return (clone $turns)->where('channel', 'me')->where('id', '>', $asked)->when($next !== null, fn ($q) => $q->where('id', '<', $next))
            ->orderBy('id')->limit(200)->get()->all();
    }

    /** @param  array{question_id: string, index: int, total: int, attempt: int, prepared: bool, follow_up: bool}  $current */
    private function answerSoFar(AssistSession $session, array $current, int $attempt): string
    {
        return trim(implode(' ', array_map(fn (AssistTurn $t): string => $t->text, $this->answerTurns($session, $current, $attempt))));
    }

    /** @param  array<string, mixed>  $call */
    private function preparedAnswer(array $call, string $question): ?string
    {
        foreach ((array) ($call['prep']['questions'] ?? []) as $q) {
            if (is_array($q) && trim((string) ($q['q'] ?? '')) === trim($question)) {
                $answer = trim((string) ($q['answer'] ?? ''));

                return $answer === '' ? null : Text::unmarked($answer);
            }
        }

        return null;
    }

    /**
     * A question could not be written. Up to [self::ATTEMPTS] tries per question the app may ask again; then practice
     * stops: this error says so (`retry: false`) and the next `practice_next` gets `practice_done`.
     */
    private function failed(AssistSession $session, EventStream $stream, string $code, string $message, bool $retry): void
    {
        $failures = $this->state($session)['failures'] + 1;
        $stopped = $failures >= self::ATTEMPTS;
        $this->state($session, ['failures' => $failures, 'stopped' => $stopped]);
        $stream->error($code, $message, $stopped ? false : $retry);
    }

    /**
     * Practice's state: failures at the current question and whether it stopped, the next prepared question, prepared
     * questions since the last follow-up, whether Tough's question outside the role was asked, the current question (its
     * ref and numbers: never its words) and which earlier attempt the next feedback compares with. With [$change], those
     * values are written first. No words of the call are kept here: they are read back from the encrypted turns.
     *
     * @param  array<string, mixed>|null  $change
     * @return array{failures: int, stopped: bool, prepared_next: int, since_follow: int, out_of_scope: bool, current: array{question_id: string, index: int, total: int, attempt: int, prepared: bool, follow_up: bool}|null, earlier_attempt: int|null}
     */
    private function state(AssistSession $session, ?array $change = null): array
    {
        $key = 'assist.live.practice.'.$session->id;
        $stored = Cache::get($key);
        $state = [
            'failures' => 0, 'stopped' => false, 'prepared_next' => 0, 'since_follow' => 0, 'out_of_scope' => false, 'current' => null, 'earlier_attempt' => null,
            ...(is_array($stored) ? $stored : []),
        ];
        if ($change !== null) {
            $state = [...$state, ...$change];
            Cache::put($key, $state, LiveState::TTL_SECONDS);
        }

        return $state;
    }
}
