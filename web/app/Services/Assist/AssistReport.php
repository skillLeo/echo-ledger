<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Services\Assist\Http\Pricing;
use App\Services\NumberChecks;
use App\Services\Usage\AiPause;
use App\Services\Usage\AiRest;
use App\Services\Usage\AiResting;
use App\Services\Views\SaidNumbers;
use App\Stt\LanguageChoice;
use App\Support\LikelyTokens;
use App\Support\NotRead;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The post-call report of a Live Assist session (v1.9 L7, docs/PLAN_V1_9.md L7), made by MakeAssistReportJob:
 *
 * - the Q&A table: each question (an `other` turn the app marked as one, or one a hint answered) with what the person
 *   said after it (the `me` turns until the next question) and the hint shown for it (the suggestion whose `turn_id`
 *   is the question's: the relay's turn id, which the apps send as the turn's client_ref (1.9.0-j); in Practice the
 *   question's `q-N`, N its place among the questions), then a verdict and a better answer;
 * - coaching from the turns alone: words per minute, filler words, talk ratio and long pauses before an answer; and
 *   three grammar fixes;
 * - from the model (config `assist.report.model`, one call billed to the session's allowance, Practice's for
 *   Practice): the summary (and in the prep's language when it asked for language help), mistakes against the facts
 *   ledger, promises, action items (proposals: they stay in the report, never in a project's memory) and a follow-up
 *   email;
 * - after the call (V23-30, plan CA-B7): a client or boss call's follow-up message (FollowUpDraft: only what the call
 *   said), an interview's or Practice's three hardest questions to practice again, and how many of the prepared
 *   questions came up (PrepCoverage) with the prep's id for "Use again for the next round".
 *
 * The model reads the whole call (input()). What it could not be given of a very long one stands in `not_read`, with its
 * minutes; the page and the download say it.
 *
 * Without the model (not set up, the allowance spent, or it failed) the report still has the table, the coaching
 * numbers, the relay's running summary and the facts ledger. A report made again (a late post from the relay) asks the
 * model at most `assist.report.max_runs` times in all, then keeps the last answer.
 *
 * Two reasons pass by themselves (WAITS): the AI answers nothing for now, and another call of the person is running, which
 * holds the rest of the month's money. Then the AI's part comes later, asked for by MakeAssistReportJob.
 */
final class AssistReport
{
    public const VERSION = 1;

    /** About what the instructions, the form of the answer and the words about what is missing take (ClaudeAssistReportAi). */
    private const INSTRUCTION_TOKENS = 2600;

    /** About what an answer takes with its thinking, beside the questions, and for each question: a guess on the safe side. */
    private const ANSWER_TOKENS = 3500;

    private const QUESTION_TOKENS = 55;

    /** `ai.reason` of a report whose AI part comes by itself, */
    public const WAITS = [AiRest::REASON, AssistBudget::HELD];

    /** as long as the call is not older than this. Then the reason is that the AI could not, and only a person asks again. */
    public const WAIT_DAYS = 14;

    public function __construct(private readonly AssistReportAi $ai, private readonly AssistBudget $budget) {}

    /**
     * @param  array<string, mixed>|null  $previous  the report made before, if any
     * @return array<string, mixed>
     */
    public function make(AssistSession $session, ?array $previous): array
    {
        // Its own call alone: never the words of the next one that an older computer app sent into it.
        $own = OwnCall::of($session);
        $turns = $own->turns;
        $suggestions = $own->suggestions();
        $summary = $own->summary();
        $previous = $own->before($previous);
        $prep = $session->prep;
        $qa = $this->pairs($session, $turns, $suggestions);
        $coaching = self::coaching($turns);

        [$ai, $words] = $this->words($session, $prep instanceof AssistPrep ? $prep : null, $own, $qa, $previous);
        foreach ($qa as $i => $item) {
            $verdict = $words['qa'][$item['index']] ?? null;
            // An unanswered question is missed whatever the model says.
            $qa[$i]['verdict'] = $item['answer'] === null ? 'missed' : ($verdict['verdict'] ?? null);
            $qa[$i]['better_answer'] = $item['answer'] === null || ($verdict['verdict'] ?? null) !== 'good'
                ? (($verdict['better_answer'] ?? '') !== '' ? $verdict['better_answer'] : null) : null;
        }
        $coaching['grammar'] = $words['grammar'];
        $ownPrep = $prep instanceof AssistPrep && ! $prep->trashed() ? $prep : null;
        $sign = NumberChecks::on() ? self::signer($turns) : static fn (string $text): string => $text;

        return [
            'version' => self::VERSION,
            'mode' => $session->mode,
            'practice' => $session->practice,
            'meeting_type' => $prep instanceof AssistPrep ? $prep->meeting_type : 'general',
            'title' => $prep instanceof AssistPrep ? $prep->title : null,
            'started_at' => $session->started_at->toAtomString(),
            'ended_at' => $session->ended_at?->toAtomString(),
            'seconds' => $session->seconds(),
            'turns' => $turns->count(),
            'ai' => $ai,
            // The summary written during the call stands in for one that is missing: it is checked like it.
            'summary' => $words['summary'] !== '' ? $words['summary'] : ($summary === null ? null : $sign($summary)),
            'summary_translation' => $words['summary_translation'],
            // Only when a part of the call was left out: which minutes the model wrote its part without (NotRead).
            ...array_filter(['not_read' => $words['not_read'] ?? null]),
            'qa' => $qa,
            'mistakes' => $words['mistakes'],
            'promises' => $words['promises'],
            'coaching' => $coaching,
            'action_items' => $words['action_items'],
            // The apps know this field. What the model proposes is no decision, so a report adds nothing to a project's memory.
            'memory_added' => 0,
            'follow_up_email' => $words['follow_up_email'],
            // Only when nothing of the email was left: what it said.
            ...array_filter(['email_left_out' => $words['email_left_out'] ?? []]),
            // Since V23-30: the follow-up message, the questions to practice again and what came up from the prep.
            'follow_up' => FollowUpDraft::wanted($prep instanceof AssistPrep ? $prep : null, $session->practice) ? $words['follow_up'] : null,
            'practice_again' => self::practiceAgain($qa, $session->practice || ($prep instanceof AssistPrep && $prep->meeting_type === 'interview')),
            'prep_id' => $ownPrep?->id,
            'prep_coverage' => $ownPrep !== null && ! $session->practice && is_array($ownPrep->prep_result)
                ? PrepCoverage::of(array_values((array) ($ownPrep->prep_result['questions'] ?? [])), array_map(fn (array $row): string => (string) $row['question'], $qa),
                    $suggestions->where('kind', 'prepared')->pluck('text')->filter()->map(fn ($t): string => (string) $t)->values()->all())
                : null,
            'facts' => array_map(fn (mixed $fact): mixed => is_string($fact) ? $sign($fact) : $fact, $own->facts()),
            'running_summary' => $summary === null ? null : $sign($summary),
            // Since L1: every suggestion shown and what was done with it.
            'suggestions' => $suggestions->filter(fn (AssistSuggestion $s): bool => $s->text !== null)
                ->map(fn (AssistSuggestion $s): array => [
                    'id' => $s->suggestion_id, 'turn_id' => $s->turn_id, 'kind' => $s->kind, 'mode' => $s->mode,
                    'text' => $s->text, 'action' => $s->action,
                ])->values()->all(),
            'used' => $suggestions->where('action', 'used')->count(),
        ];
    }

    /**
     * The Q&A table without the model's verdicts.
     *
     * @param  Collection<int, AssistTurn>  $turns
     * @param  Collection<int, AssistSuggestion>  $suggestions
     * @return list<array<string, mixed>>
     */
    private function pairs(AssistSession $session, Collection $turns, Collection $suggestions): array
    {
        $hinted = $suggestions->pluck('turn_id')->filter()->flip();
        $questions = $turns->filter(fn (AssistTurn $t): bool => $t->channel === 'other' && ($t->is_question || $hinted->has($t->client_ref)))->values();
        $rows = [];
        foreach ($questions as $i => $question) {
            $next = $questions->get($i + 1);
            $answers = $turns->filter(fn (AssistTurn $t): bool => $t->channel === 'me' && $t->start_ms >= $question->start_ms
                && ($next === null || $t->start_ms < $next->start_ms));
            // The relay's turn id: in Practice the question's q-N (the app's client_ref is the question_id).
            $keys = [$question->client_ref];
            if ($session->practice) {
                $keys[] = 'q-'.($i + 1);
            }
            $answer = trim($answers->pluck('text')->implode(' '));
            $rows[] = [
                'index' => $i + 1,
                'turn_id' => $session->practice ? 'q-'.($i + 1) : $question->client_ref,
                'question_id' => $question->client_ref,
                'at_ms' => $question->start_ms,
                'question' => $question->text,
                'answer' => $answer === '' ? null : $answer,
                'answer_ms' => $answers->sum(fn (AssistTurn $t): int => max(0, $t->end_ms - $t->start_ms)),
                'hint' => self::hint($suggestions->filter(fn (AssistSuggestion $s): bool => in_array($s->turn_id, $keys, true))),
            ];
        }

        return $rows;
    }

    /**
     * The hint shown for a question: the last of its suggestions that no other one replaced, with what was done.
     *
     * @param  Collection<int, AssistSuggestion>  $mine
     * @return array{suggestion_id: string, text: string, action: string|null}|null
     */
    private static function hint(Collection $mine): ?array
    {
        $replaced = $mine->pluck('replaces')->filter()->flip();
        $shown = $mine->filter(fn (AssistSuggestion $s): bool => $s->text !== null && ! $replaced->has($s->suggestion_id))
            ->sortBy(fn (AssistSuggestion $s): string => ($s->shown_at?->format('U.u') ?? '0').'|'.str_pad((string) $s->id, 12, '0', STR_PAD_LEFT));
        $last = $shown->last();
        if (! $last instanceof AssistSuggestion) {
            return null;
        }

        return [
            'suggestion_id' => $last->suggestion_id,
            'text' => (string) $last->text,
            'action' => $mine->contains(fn (AssistSuggestion $s): bool => $s->action === 'used') ? 'used' : $last->action,
        ];
    }

    /**
     * "Practice the 3 hardest questions again": the questions missed, then the weak ones, then those with no verdict
     * (the model's part missing), in the order asked within each; a good answer is never in it. Only for an interview
     * or Practice ([$wanted]).
     *
     * @param  list<array<string, mixed>>  $qa
     * @return list<array{index: int, question: string}>
     */
    private static function practiceAgain(array $qa, bool $wanted): array
    {
        if (! $wanted) {
            return [];
        }
        $rank = ['missed' => 0, 'weak' => 1];
        $hard = array_values(array_filter($qa, fn (array $row): bool => ($row['verdict'] ?? null) !== 'good'));
        usort($hard, fn (array $a, array $b): int => [$rank[$a['verdict'] ?? ''] ?? 2, $a['index']] <=> [$rank[$b['verdict'] ?? ''] ?? 2, $b['index']]);

        return array_map(fn (array $row): array => ['index' => (int) $row['index'], 'question' => (string) $row['question']], array_slice($hard, 0, 3));
    }

    /**
     * The coaching numbers, from the turns alone (L7: words per minute, filler words, talk ratio, long pauses).
     *
     * @param  Collection<int, AssistTurn>  $turns
     * @return array<string, mixed>
     */
    public static function coaching(Collection $turns): array
    {
        $mine = $turns->where('channel', 'me');
        $talk = fn (Collection $of): int => (int) $of->sum(fn (AssistTurn $t): int => max(0, $t->end_ms - $t->start_ms));
        $meMs = $talk($mine);
        $otherMs = $talk($turns->where('channel', 'other'));
        $text = mb_strtolower($mine->pluck('text')->implode("\n"));
        $words = $text === '' ? 0 : count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        $fillers = [];
        foreach ((array) config('assist.report.filler_words', []) as $filler) {
            $count = preg_match_all('/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower((string) $filler), '/').'(?![\p{L}\p{N}])/u', $text);
            if ($count > 0) {
                $fillers[] = ['word' => (string) $filler, 'count' => $count];
            }
        }
        usort($fillers, fn (array $a, array $b): int => [$b['count'], $a['word']] <=> [$a['count'], $b['word']]);
        $fillerCount = array_sum(array_column($fillers, 'count'));

        // A long pause: the other side finished and the person took this long to start answering.
        $pauses = [];
        $threshold = (int) config('assist.report.long_pause_ms', 3000);
        $previous = null;
        foreach ($turns as $turn) {
            if ($turn->channel === 'me' && $previous instanceof AssistTurn && $previous->channel === 'other' && $turn->start_ms - $previous->end_ms >= $threshold) {
                $pauses[] = ['at_ms' => $previous->end_ms, 'ms' => $turn->start_ms - $previous->end_ms];
            }
            if (! $previous instanceof AssistTurn || $turn->end_ms >= $previous->end_ms) {
                $previous = $turn;
            }
        }

        return [
            'words' => $words,
            'speaking_ms' => $meMs,
            // Only from 10 seconds of speech: fewer is no pace.
            'words_per_minute' => $meMs >= 10000 ? (int) round($words / ($meMs / 60000)) : null,
            'filler_words' => ['count' => $fillerCount, 'per_100_words' => $words > 0 ? round($fillerCount * 100 / $words, 1) : 0.0, 'top' => array_slice($fillers, 0, 5)],
            'talk_ratio' => $meMs + $otherMs > 0 ? ['me' => (int) round($meMs * 100 / ($meMs + $otherMs)), 'them' => 100 - (int) round($meMs * 100 / ($meMs + $otherMs))] : null,
            'long_pauses' => ['count' => count($pauses), 'longest_ms' => $pauses === [] ? 0 : max(array_column($pauses, 'ms')), 'threshold_ms' => $threshold, 'at' => array_slice($pauses, 0, 10)],
            'grammar' => [],
        ];
    }

    /**
     * The model's part: asked, taken from the report before, or left out with the reason. A report is made again when the
     * relay posts something late: what the model wrote before stays when it cannot be asked then, or has no answer.
     *
     * @param  list<array<string, mixed>>  $qa
     * @param  array<string, mixed>|null  $previous
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function words(AssistSession $session, ?AssistPrep $prep, OwnCall $own, array $qa, ?array $previous): array
    {
        $turns = $own->turns;
        Cache::forget(self::needs($session->id));
        // Every run reserved, settled or left behind by a job that died: counted from the usage rows, never the report.
        $runs = self::runs($session);
        if (! $turns->contains('channel', 'me')) {
            return self::without('skipped', 'nothing_said', $runs, null);
        }
        // Every billed attempt counts, a failed one too; after max_runs the last answer stays (or none).
        if ($runs >= (int) config('assist.report.max_runs', 3)) {
            return self::without('failed', 'unavailable', $runs, $previous);
        }
        // Since launch (2.3): no new report while the month's AI spend is at its stop (AiPause), as when the budget is
        // spent.
        if (AiPause::on()) {
            return self::without('skipped', 'budget', $runs, $previous);
        }
        // The AI answers nothing for now: MakeAssistReportJob asks again later.
        if (AiRest::on()) {
            return self::notNow($session, AiRest::REASON, $runs, $previous);
        }
        $model = (string) config('assist.report.model', 'claude-sonnet-5-5');
        $input = $left = $reservation = null;
        // The whole call, with room for a longer answer; with little left of the month's allowance without that room; and with
        // still less the start and the end, as much as a report always read: it says which minutes are missing, which is
        // better than no report.
        foreach ([['transcript_chars', true], ['transcript_chars', false], ['short_transcript_chars', false]] as [$chars, $isRoomy]) {
            [$next, $nextLeft] = $this->input($session, $prep, $own, $qa, (int) config('assist.report.'.$chars, 60000));
            $next = [...$next, ...self::room($next, $own, $model, $isRoomy)];
            if ($next === $input) {
                continue;
            }
            [$input, $left] = [$next, $nextLeft];
            $output = (int) ($input['answer_room'] ?? config('assist.report.max_output_tokens', 6000));
            // Its worst case is reserved first from what is left of the allowance (Practice's for Practice), with the
            // person's row locked (AssistBudget), so an Ask at the same moment cannot spend it too.
            $prompt = $this->ai->promptText($input);
            $worst = ['input' => 0, 'cached' => 0, 'written' => self::heldTokens($prompt), 'output' => $output];
            $cents = self::worstCaseCentsOf($model, $output, $prompt);
            try {
                $reservation = $this->budget->reserve($session, 'report', $model, $cents, 'report-'.$session->id.'-'.($runs + 1));
            } catch (UniqueConstraintViolationException) {
                // This run is being made already (the same job twice): keep what there is.
                return self::without('failed', 'unavailable', $runs, $previous);
            }
            if ($reservation !== null) {
                break;
            }
            // Held for the call that runs now is not used up, so no part of this one is left out for it: MakeAssistReportJob
            // asks again when that one is over. The call after it leaves room for what this one needs.
            if ($this->budget->heldBack($session, $cents, withPending: false)) {
                Cache::put(self::needs($session->id), $cents, now()->addDays(self::WAIT_DAYS + 1));

                return self::notNow($session, AssistBudget::HELD, $runs, $previous);
            }
        }
        if ($reservation === null) {
            return self::without('skipped', 'budget', $runs, $previous);
        }
        try {
            $answer = $this->ai->write($input);
        } catch (AiResting) {
            $this->budget->release($reservation);

            return self::notNow($session, AiRest::REASON, $runs, $previous);
        } catch (AssistReportFailed $e) {
            if ($e->usage !== null || $e->unknownCost) {
                // Billed (a refusal, an answer that is not the report), or sent with no answer back (its worst case,
                // estimated): a run.
                $runs++;
                $e->usage !== null
                    ? $this->budget->settle($reservation, $model, $e->usage['model'], $e->usage['tokens'])
                    : $this->budget->settle($reservation, $model, $model, $worst, lost: true);
            } else {
                $this->budget->release($reservation);
            }

            return self::without('failed', $e->getMessage() === ClaudeAssistReportAi::NOT_SET_UP ? 'not_set_up' : 'unavailable', $runs, $previous, $e->isCut);
        } catch (\Throwable $e) {
            // Anything else: whether it was sent is unknown, so it stays at its worst case.
            $this->budget->settle($reservation, $model, $model, $worst, lost: true);

            throw $e;
        }
        $runs++;
        $this->budget->settle($reservation, $model, $answer['model'], $answer['tokens']);

        $words = [...self::clean($answer['data'], $qa, $prep, $session->practice, $input), 'not_read' => $left];

        return [['status' => 'ready', 'reason' => null, 'model' => $answer['model'], 'runs' => $runs], NumberChecks::on() ? self::withDoubts($words, $turns, $input) : $words];
    }

    /**
     * The model's part with "(verify)" behind each sentence that has a number, price, date or time nobody said in the
     * call. The email goes to somebody else: there such a sentence is left out, and `left_out` says which.
     *
     * @param  array<string, mixed>  $words
     * @param  Collection<int, AssistTurn>  $turns
     * @param  array<string, mixed>  $input  what the model read
     * @return array<string, mixed>
     */
    private static function withDoubts(array $words, Collection $turns, array $input): array
    {
        $said = array_values($turns->map(fn (AssistTurn $t): string => $t->text)->all());
        $spoken = self::spoken($turns->all());
        $meeting = array_filter((array) ($input['meeting'] ?? []), 'is_string');
        $hints = array_filter(array_column((array) ($input['questions'] ?? []), 'hint'), 'is_string');
        $known = [...$said, ...array_values(array_map('strval', (array) ($input['facts'] ?? []))), ...array_values($meeting), ...array_values($hints)];
        // One reader for all texts of a language: each line of the call is read once.
        $readers = [];
        $of = function (string $text, bool $prepared = false, bool $advice = false) use (&$readers, $said, $known, $spoken): SaidNumbers {
            $reader = SaidNumbers::of([], $spoken, $text);

            return $readers[$reader->written.($prepared ? '+' : '').($advice ? '?' : '')]
                ??= SaidNumbers::of($prepared ? $known : $said, $spoken, $text, names: ['Me', 'Them'], advice: $advice);
        };
        $sign = fn (string $text, bool $prepared = false, bool $advice = false): string => $text === '' ? '' : $of($text, $prepared, $advice)->signed($text);

        $words['summary'] = $sign($words['summary']);
        if ($words['summary_translation'] !== null) {
            $words['summary_translation']['text'] = $sign($words['summary_translation']['text']);
        }
        $words['promises'] = array_map($sign, $words['promises']);
        $words['action_items'] = array_map($sign, $words['action_items']);
        // What is right, and a better answer, may come from what the person prepared.
        $words['mistakes'] = array_map(fn (array $m): array => ['said' => $sign($m['said']), 'fact' => $sign($m['fact'], true)], $words['mistakes']);
        $words['qa'] = array_map(fn (array $v): array => [...$v, 'better_answer' => $sign($v['better_answer'], prepared: true, advice: true)], $words['qa']);
        if ($words['follow_up_email'] !== null) {
            $reader = $of($words['follow_up_email']['body']);
            [$subject, $body] = [$reader->without($words['follow_up_email']['subject']), $reader->without($words['follow_up_email']['body'])];
            $left = [...$subject['left_out'], ...$body['left_out']];
            if (preg_match('/\p{L}/u', $body['text']) === 1) {
                $words['follow_up_email'] = [
                    'subject' => $subject['text'] !== '' || $subject['left_out'] === [] ? $subject['text'] : 'Following up on our call',
                    'body' => $body['text'],
                    ...array_filter(['left_out' => $left]),
                ];
            } else {
                [$words['follow_up_email'], $words['email_left_out']] = [null, $left];
            }
        }

        return $words;
    }

    /**
     * Puts the sign into a text about the call. One reader for each language: each line of the call is read once.
     *
     * @param  Collection<int, AssistTurn>  $turns
     * @return Closure(string): string
     */
    private static function signer(Collection $turns): Closure
    {
        $said = array_values($turns->map(fn (AssistTurn $t): string => $t->text)->all());
        $spoken = self::spoken($turns->all());
        $readers = [];

        return function (string $text) use ($said, $spoken, &$readers): string {
            return ($readers[SaidNumbers::of([], $spoken, $text)->written] ??= SaidNumbers::of($said, $spoken, $text, names: ['Me', 'Them']))->signed($text);
        };
    }

    /**
     * The language of the call, when all of it is in one.
     *
     * @param  array<int, AssistTurn>  $turns
     */
    public static function spoken(array $turns): ?string
    {
        $all = array_values(array_unique(array_filter(array_map(fn (AssistTurn $t): ?string => LanguageChoice::normalize($t->language), $turns))));

        return count($all) === 1 ? $all[0] : null;
    }

    /**
     * What is in the way of the AI's part when a person asks for the report again: the same as for a question about the
     * call (AssistAsk), so nobody waits for a report that cannot come.
     *
     * @throws ApiError
     */
    public function assertCanBeWritten(AssistSession $session): void
    {
        if (AiPause::on()) {
            throw new ApiError(402, 'budget_exhausted', __($session->practice ? AiPause::PRACTICE : AiPause::LIVE_ASSIST), ['fallback' => 'none', 'reason' => AiPause::REASON]);
        }
        AiRest::refuse(AiRest::AI);
        $own = OwnCall::of($session);
        $prep = $session->prep;
        $model = (string) config('assist.report.model', 'claude-sonnet-5-5');
        // The least there is: the start and the end of a long call (words()).
        [$input] = $this->input($session, $prep instanceof AssistPrep ? $prep : null, $own, $this->pairs($session, $own->turns, $own->suggestions()), (int) config('assist.report.short_transcript_chars', 60000));
        $input = [...$input, ...self::room($input, $own, $model, false)];
        $output = (int) ($input['answer_room'] ?? config('assist.report.max_output_tokens', 6000));
        $this->budget->assertFits($session, self::worstCaseCentsOf($model, $output, $this->ai->promptText($input)));
    }

    /** Where it is noted what the AI's part of a report that is HELD may cost, in US cents. */
    public static function needs(string $sessionId): string
    {
        return 'assist.report.needs.'.$sessionId;
    }

    /** Whether [$session]'s report is there without the AI's part. */
    public static function lacksAi(AssistSession $session): bool
    {
        return in_array($session->report['ai']['status'] ?? null, ['skipped', 'failed'], true);
    }

    /** Whether the call is too old for its report to come by itself (WAIT_DAYS). */
    public static function tooOld(AssistSession $session): bool
    {
        return (bool) $session->ended_at?->lt(now()->subDays(self::WAIT_DAYS));
    }

    /**
     * No answer of the model for now, for a [$reason] that passes (WAITS), unless nobody waits for it any more.
     *
     * @param  array<string, mixed>|null  $previous
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function notNow(AssistSession $session, string $reason, int $runs, ?array $previous): array
    {
        return self::tooOld($session) ? self::without('failed', 'unavailable', $runs, $previous) : self::without('skipped', $reason, $runs, $previous);
    }

    /**
     * No new answer of the model: what it wrote for the report before, or nothing and [$reason]; [$isCut]: it began, and
     * its answer did not come to its end (the additional field `ai.cut`, only then).
     *
     * @param  array<string, mixed>|null  $previous
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function without(string $status, string $reason, int $runs, ?array $previous, bool $isCut = false): array
    {
        if ($previous !== null && ($previous['ai']['status'] ?? null) === 'ready') {
            return [['status' => 'ready', 'reason' => null, 'model' => $previous['ai']['model'] ?? null, 'runs' => $runs], self::fromReport($previous)];
        }

        return [['status' => $status, 'reason' => $reason, 'model' => null, 'runs' => $runs, ...array_filter(['cut' => $isCut])], self::empty()];
    }

    /** The report runs of [$session] so far: its report-<id>-N usage rows (pending, settled or lost). */
    public static function runs(AssistSession $session): int
    {
        return AssistUsage::query()->where('assist_session_id', $session->id)->where('suggestion_id', 'like', 'report-'.$session->id.'-%')->count();
    }

    /**
     * The most the input of [$prompt] can be in tokens: a character that is not ASCII (Urdu, Arabic, emoji) at one token
     * each, ASCII at one per four, and 10% over.
     */
    public static function worstCaseTokens(string $prompt): int
    {
        $ascii = (int) preg_match_all('/[\x00-\x7F]/', $prompt);
        $other = mb_strlen($prompt) - $ascii;

        // (other + ascii / 4) × 1.1, in whole numbers: no rounding drift.
        return intdiv(($other * 4 + $ascii) * 11 + 39, 40);
    }

    /**
     * The tokens set aside for [$prompt]: the most it can be by worstCaseTokens(), and never less than it is likely to have
     * with 10% over (LikelyTokens: English has more than one token for four letters). Above a model's price step that is the
     * difference between two cents and eight.
     */
    public static function heldTokens(string $prompt): int
    {
        return max(self::worstCaseTokens($prompt), (int) ceil(LikelyTokens::of($prompt) * 1.1));
    }

    /**
     * The most a run can cost, in US cents: its input (heldTokens, written to the cache at worst) and the longest
     * answer allowed, at the report model's price.
     */
    public static function worstCaseCents(string $prompt): int
    {
        return self::worstCaseCentsOf((string) config('assist.report.model', 'claude-sonnet-5-5'), (int) config('assist.report.max_output_tokens', 6000), $prompt);
    }

    /**
     * The most one call of [$model] with [$prompt] and at most [$maxOutput] tokens out can cost, in US cents. For a model
     * the list doesn't know that is more than any budget holds (Pricing::bound), so it isn't asked.
     */
    public static function worstCaseCentsOf(string $model, int $maxOutput, string $prompt): int
    {
        $tokens = self::heldTokens($prompt);

        return (int) ceil(Pricing::bound($model, $tokens, $tokens, $maxOutput) / 10_000);
    }

    /**
     * What [$tokens] of [$model] cost in US$, at the catalog's prices.
     *
     * @param  array{input: int, cached: int, written: int, output: int}  $tokens
     */
    public static function costUsd(string $model, array $tokens): float
    {
        if (AssistModels::spec($model) === null) {
            return Pricing::dearest($tokens) / 1_000_000;
        }
        $price = Pricing::price($model, $tokens['input'] + $tokens['cached'] + $tokens['written']);

        return ($tokens['input'] * $price['input'] + $tokens['cached'] * $price['cache_read']
            + $tokens['written'] * $price['cache_write'] + $tokens['output'] * $price['output']) / 1_000_000;
    }

    /**
     * The room for the answer about a call of more than an hour (`answer_room`, in tokens): the model judges every question
     * in it, and what it writes must come to its end. As much as `assist.report.most_cents` leaves beside the reading, up to
     * `most_output_tokens`, never less than a report always had. `short_form`: that is little for so many questions, so a
     * shorter answer is asked for. Nothing for a call of up to an hour.
     *
     * @param  array<string, mixed>  $input
     * @param  bool  $isRoomy  false: no more than a report always had
     * @return array{answer_room?: int, short_form?: true}
     */
    private static function room(array $input, OwnCall $own, string $model, bool $isRoomy): array
    {
        $turns = array_values($own->turns->all());
        if ($turns === [] || max(array_map(static fn (AssistTurn $t): int => $t->end_ms, $turns)) <= 3_600_000) {
            return [];
        }
        $read = (int) ceil(LikelyTokens::of((string) json_encode($input, JSON_UNESCAPED_UNICODE), self::spoken($turns))) + self::INSTRUCTION_TOKENS;
        $price = Pricing::price($model, $read);
        $leaves = $price['output'] > 0 ? ((int) config('assist.report.most_cents', 30) * 10_000 - $read * $price['input']) / $price['output'] : 0;
        $room = max((int) config('assist.report.max_output_tokens', 6000), $isRoomy ? (int) min((int) config('assist.report.most_output_tokens', 12000), $leaves) : 0);

        return ['answer_room' => $room, ...(self::ANSWER_TOKENS + count($input['questions']) * self::QUESTION_TOKENS > $room ? ['short_form' => true] : [])];
    }

    /**
     * What the model reads, and what of the call is not in it (NotRead; null: nothing). The transcript is whole up to
     * [$chars] letters and as long as all that is read costs what a report may (config `assist.report.most_input_tokens`),
     * and never less than `short_transcript_chars` of it.
     *
     * @param  list<array<string, mixed>>  $qa
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    private function input(AssistSession $session, ?AssistPrep $prep, OwnCall $own, array $qa, int $chars): array
    {
        $turns = array_values($own->turns->all());
        $spoken = self::spoken($turns);
        $lines = array_map(fn (AssistTurn $t): string => sprintf('[%s] %s: %s', self::clock($t->start_ms), $t->channel === 'me' ? 'Me' : 'Them', $t->text), $turns);
        $input = $this->around($session, $prep, $own, $qa);
        $room = (int) config('assist.report.most_input_tokens', 130000) - self::INSTRUCTION_TOKENS - LikelyTokens::of((string) json_encode($input, JSON_UNESCAPED_UNICODE), $spoken);
        $letters = array_map(fn (string $line): int => mb_strlen($line) + 1, $lines);
        $read = FittingLines::read(array_map(fn (string $line, int $n): array => [$n, LikelyTokens::of('"'.$line.'",', $spoken)], $lines, $letters), [$chars, max(0, $room)]);
        // In a call of many hours the questions with their answers alone can fill that room: of the lines never fewer than a
        // report always read.
        $least = FittingLines::read(array_map(fn (int $n): array => [$n], $letters), [min($chars, (int) config('assist.report.short_transcript_chars', 60000))]);
        if (count(array_filter($read)) < count(array_filter($least))) {
            $read = $least;
        }
        $left = NotRead::ofLines(array_map(fn (AssistTurn $t): array => [$t->start_ms, $t->end_ms], $turns), $read);
        if ($left === null) {
            return [[...$input, 'transcript' => $lines], null];
        }
        $kept = [];
        foreach ($lines as $i => $line) {
            if ($read[$i]) {
                $kept[] = $line;
            } elseif ($i === 0 || $read[$i - 1]) {
                $kept[] = '[… the middle of the call is left out …]';
            }
        }

        return [[...$input, 'transcript' => $kept, 'not_read' => NotRead::sentence($left, 'en')], $left];
    }

    /**
     * What the model reads beside the lines of the call.
     *
     * @param  list<array<string, mixed>>  $qa
     * @return array<string, mixed>
     */
    private function around(AssistSession $session, ?AssistPrep $prep, OwnCall $own, array $qa): array
    {
        return [
            'meeting' => [
                'type' => $prep instanceof AssistPrep ? $prep->meeting_type : 'general',
                'title' => $prep?->title, 'other_person' => $prep?->counterpart, 'company' => $prep?->company,
                'goals' => $prep?->goals, 'to_discuss' => $prep?->to_discuss,
                // The person, by the name they introduce themself with (the follow-up message is from them).
                'me' => $prep?->my_name,
            ],
            'practice' => $session->practice,
            'questions' => array_map(fn (array $row): array => [
                'index' => $row['index'], 'question' => $row['question'], 'answer' => $row['answer'], 'hint' => $row['hint']['text'] ?? null,
            ], $qa),
            'facts' => $own->facts(),
            'running_summary' => $own->summary(),
            'transcript' => [],
            'translate_to' => $prep instanceof AssistPrep && $prep->language_help !== 'off' ? $prep->language_help : null,
            'follow_up_wanted' => FollowUpDraft::wanted($prep, $session->practice),
        ];
    }

    /**
     * The model's answer, trimmed to the sizes the report shows.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $qa
     * @param  array<string, mixed>  $input  what the model read: the follow-up message may use only its numbers and names
     * @return array<string, mixed>
     */
    private static function clean(array $data, array $qa, ?AssistPrep $prep, bool $practice, array $input): array
    {
        $text = fn (mixed $v, int $max): string => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        $list = fn (mixed $v, int $count, int $max): array => array_values(array_filter(array_map(fn (mixed $s): string => $text($s, $max), array_slice(is_array($v) ? $v : [], 0, $count)), fn (string $s): bool => $s !== ''));
        $indexes = array_column($qa, 'index');
        $verdicts = [];
        foreach (is_array($data['qa'] ?? null) ? $data['qa'] : [] as $item) {
            $index = is_array($item) ? ($item['index'] ?? null) : null;
            if (is_int($index) && in_array($index, $indexes, true) && in_array($item['verdict'] ?? null, ['good', 'weak', 'missed'], true)) {
                $verdicts[$index] = ['verdict' => $item['verdict'], 'better_answer' => $text($item['better_answer'] ?? '', 1200)];
            }
        }
        $pairs = function (mixed $v, array $keys, int $count): array {
            $out = [];
            foreach (array_slice(is_array($v) ? $v : [], 0, $count) as $item) {
                $row = [];
                foreach ($keys as $key) {
                    $row[$key] = is_array($item) && is_string($item[$key] ?? null) ? mb_substr(trim($item[$key]), 0, 600) : '';
                }
                if ($row[$keys[0]] !== '') {
                    $out[] = $row;
                }
            }

            return $out;
        };
        $translation = $text($data['summary_translation'] ?? '', 4000);
        $email = is_array($data['follow_up_email'] ?? null) ? $data['follow_up_email'] : [];

        return [
            'summary' => $text($data['summary'] ?? '', 4000),
            'summary_translation' => $translation !== '' && $prep instanceof AssistPrep && $prep->language_help !== 'off'
                ? ['language' => $prep->language_help, 'text' => $translation] : null,
            'qa' => $verdicts,
            'mistakes' => $pairs($data['mistakes'] ?? [], ['said', 'fact'], 10),
            'promises' => $list($data['promises'] ?? [], 10, 300),
            'grammar' => $pairs($data['grammar'] ?? [], ['said', 'better', 'why'], 3),
            'action_items' => $list($data['action_items'] ?? [], 8, 300),
            // Practice has no one to write to, whatever the model wrote.
            'follow_up_email' => ! $practice && $text($email['body'] ?? '', 4000) !== '' ? ['subject' => $text($email['subject'] ?? '', 200), 'body' => $text($email['body'], 4000)] : null,
            'follow_up' => ($input['follow_up_wanted'] ?? false) ? FollowUpDraft::clean($data['follow_up'] ?? null, self::callWords($input), self::saidWords($input)) : null,
        ];
    }

    /**
     * Every word of the call the model read: the transcript, the facts, the running summary and the meeting's own
     * fields (who it is with, the company, the person's name).
     *
     * @param  array<string, mixed>  $input
     */
    private static function callWords(array $input): string
    {
        $meeting = array_filter((array) ($input['meeting'] ?? []), 'is_string');

        return implode("\n", [self::saidWords($input), ...array_map('strval', (array) ($input['facts'] ?? [])),
            (string) ($input['running_summary'] ?? ''), ...array_values($meeting)]);
    }

    /**
     * What was said in the call: the transcript's lines without their clocks ("[12:30] Them: …" is not something
     * said, so its numbers never ground a draft).
     *
     * @param  array<string, mixed>  $input
     */
    private static function saidWords(array $input): string
    {
        return implode("\n", array_map(fn (mixed $line): string => (string) preg_replace('/^\[\d+:\d\d\] (?:Me|Them): /', '', (string) $line), (array) ($input['transcript'] ?? [])));
    }

    /** @return array<string, mixed> the model's part when there is none */
    private static function empty(): array
    {
        return ['summary' => '', 'summary_translation' => null, 'qa' => [], 'mistakes' => [], 'promises' => [], 'grammar' => [], 'action_items' => [], 'follow_up_email' => null, 'follow_up' => null];
    }

    /**
     * The model's part as the report before has it.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private static function fromReport(array $report): array
    {
        $qa = [];
        foreach ((array) ($report['qa'] ?? []) as $row) {
            if (is_array($row) && isset($row['index'], $row['verdict'])) {
                $qa[(int) $row['index']] = ['verdict' => $row['verdict'], 'better_answer' => (string) ($row['better_answer'] ?? '')];
            }
        }

        return [
            'summary' => (string) ($report['summary'] ?? ''), 'summary_translation' => $report['summary_translation'] ?? null, 'qa' => $qa,
            'mistakes' => (array) ($report['mistakes'] ?? []), 'promises' => (array) ($report['promises'] ?? []),
            'grammar' => (array) ($report['coaching']['grammar'] ?? []), 'action_items' => (array) ($report['action_items'] ?? []),
            'follow_up_email' => $report['follow_up_email'] ?? null, 'email_left_out' => (array) ($report['email_left_out'] ?? []),
            'follow_up' => $report['follow_up'] ?? null, 'not_read' => is_array($report['not_read'] ?? null) ? $report['not_read'] : null,
        ];
    }

    private static function clock(int $ms): string
    {
        $s = intdiv($ms, 1000);

        return sprintf('%02d:%02d', intdiv($s, 60), $s % 60);
    }
}
