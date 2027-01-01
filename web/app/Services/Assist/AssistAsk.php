<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Services\ClientAi\AnswerCut;
use App\Services\NumberChecks;
use App\Services\Usage\AiPause;
use App\Services\Usage\AiRest;
use App\Services\Usage\AiResting;
use App\Services\Views\SaidNumbers;
use App\Support\NotRead;
use Illuminate\Support\Str;

/**
 * "Ask over the session" (v1.9 L7, docs/PLAN_V1_9.md): a question about one Live Assist session or Practice, answered
 * from its own lines, its summary and its facts, with the moments the answer rests on (from the session's own lines,
 * never the model's words). One call, its worst case reserved first from what is left of the session's allowance
 * (Practice's for Practice, AssistBudget) and settled to its cost, as usage kind "ask". Nothing is kept: the answer is
 * shown, not stored. The call is read whole; what was left out of a longer one stands in `not_read`.
 */
final class AssistAsk
{
    public function __construct(private readonly AssistAskAi $ai, private readonly AssistBudget $budget) {}

    /**
     * @return array{answer: string, citations: list<array{at_ms: int, channel: string, text: string}>, not_read?: array<string, mixed>}
     *                                                                                                                                   `not_read` only when a part of the call was left out (NotRead)
     *
     * @throws ApiError 422 nothing to ask about, 402 budget_exhausted, 503 provider_not_configured, 502 provider_error
     */
    public function ask(AssistSession $session, string $question): array
    {
        $question = trim($question);
        // Its own call alone: never the words of the next one that an older computer app sent into it.
        $own = OwnCall::of($session);
        /** @var list<AssistTurn> $turns */
        $turns = $own->turns->all();
        if ($turns === []) {
            throw new ApiError(422, 'validation_failed', 'Nothing was said in this session yet.', ['errors' => ['question' => ['Nothing was said in this session yet.']]]);
        }
        $summary = $own->before($session->report)['summary'] ?? $own->summary();
        $model = (string) config('assist.ask.model', 'claude-haiku-5-5');
        // Since launch (2.3): no new Ask while the month's AI spend is at its stop (AiPause).
        if (AiPause::on()) {
            throw new ApiError(402, 'budget_exhausted', __($session->practice ? AiPause::PRACTICE : AiPause::LIVE_ASSIST), ['fallback' => 'none', 'reason' => AiPause::REASON]);
        }
        AiRest::refuse(AiRest::AI);
        $output = (int) config('assist.ask.max_output_tokens', 4800);
        $id = 'ask-'.$session->id.'-'.Str::ulid();
        $input = $left = $worst = $reservation = null;
        // All lines. When what is left of the allowance has no room for them, the start and the end, as an Ask always read:
        // the answer says which minutes are missing.
        foreach (['transcript_chars', 'short_transcript_chars'] as $chars) {
            [$lines, $nextLeft] = self::lines($turns, (int) config('assist.ask.'.$chars, 40000));
            if ($input !== null && count($lines) >= count($input['lines'])) {
                break;
            }
            $left = $nextLeft;
            $input = [
                'question' => $question, 'practice' => $session->practice, 'lines' => $lines, 'summary' => $summary, 'facts' => $own->facts(),
                ...($left !== null ? ['not_read' => NotRead::sentence($left, 'en')] : []),
            ];
            $prompt = $this->ai->promptText($input);
            $worst = ['input' => 0, 'cached' => 0, 'written' => AssistReport::worstCaseTokens($prompt), 'output' => $output];
            // The worst case is reserved first, with the person's row locked: asks from several devices at once cannot
            // together spend more than is left.
            $reservation = $this->budget->reserve($session, 'ask', $model, AssistReport::worstCaseCentsOf($model, $output, $prompt), $id);
            if ($reservation !== null) {
                break;
            }
        }
        if ($reservation === null) {
            throw new ApiError(402, 'budget_exhausted', $session->practice
                ? 'This month\'s Practice allowance is used up. It starts again next month.'
                : 'This month\'s Live Assist allowance is used up.', ['fallback' => 'none']);
        }
        try {
            $answer = $this->ai->ask($input);
        } catch (AiResting) {
            $this->budget->release($reservation);

            throw AiRest::refusal(AiRest::AI);
        } catch (AssistReportFailed $e) {
            match (true) {
                $e->usage !== null => $this->budget->settle($reservation, $model, $e->usage['model'], $e->usage['tokens']),
                // Sent, and no answer: it stays at its worst case, estimated.
                $e->unknownCost => $this->budget->settle($reservation, $model, $model, $worst, lost: true),
                default => $this->budget->release($reservation),
            };
            if ($e->getMessage() === ClaudeAssistReportAi::NOT_SET_UP) {
                throw new ApiError(503, 'provider_not_configured', 'The AI is not set up on the server yet.');
            }

            throw new ApiError(502, 'provider_error', $e->isCut ? AnswerCut::MESSAGE : 'The AI could not answer right now. Try again in a minute.');
        } catch (\Throwable $e) {
            // Anything else: whether it was sent is unknown, so it stays at its worst case.
            $this->budget->settle($reservation, $model, $model, $worst, lost: true);

            throw $e;
        }
        $this->budget->settle($reservation, $model, $answer['model'], $answer['tokens']);

        $text = is_string($answer['data']['answer'] ?? null) ? trim(mb_substr($answer['data']['answer'], 0, 2000)) : '';
        $citations = [];
        // Only lines the model was given.
        $given = array_flip(array_column($input['lines'], 'n'));
        foreach (array_slice(is_array($answer['data']['lines'] ?? null) ? $answer['data']['lines'] : [], 0, 5) as $index) {
            $turn = is_int($index) && isset($given[$index]) ? ($turns[$index - 1] ?? null) : null;
            if ($turn instanceof AssistTurn && ! isset($citations[$index])) {
                $citations[$index] = ['at_ms' => $turn->start_ms, 'channel' => $turn->channel, 'text' => mb_substr($turn->text, 0, 300)];
            }
        }
        ksort($citations);
        if ($text !== '' && NumberChecks::on()) {
            // Against the lines it names, or the whole session; the summary and the facts were written by a model too.
            $text = SaidNumbers::of(array_column($turns, 'text'), AssistReport::spoken($turns), $text, names: ['Me', 'Them'], asked: $question)
                ->signed($text, [['start' => 0, 'end' => mb_strlen($text), 'lines' => array_map(fn (int $n): int => $n - 1, array_keys($citations))]]);
        }

        return ['answer' => $text !== '' ? $text : 'The AI could not answer that from this session.', 'citations' => array_values($citations),
            ...($left !== null ? ['not_read' => $left] : [])];
    }

    /**
     * The lines the model reads, numbered from 1 (the citations' numbers): all of them up to [$chars] letters, else the
     * start and the end of the call, and then what was left out between them (NotRead).
     *
     * @param  list<AssistTurn>  $turns
     * @return array{0: list<array{n: int, at: string, who: string, text: string}>, 1: array<string, mixed>|null}
     */
    private static function lines(array $turns, int $chars): array
    {
        $read = FittingLines::read(array_map(fn (AssistTurn $t): array => [mb_strlen($t->text) + 20], $turns), [$chars]);
        $lines = [];
        foreach ($turns as $i => $turn) {
            if ($read[$i]) {
                $s = intdiv($turn->start_ms, 1000);
                $lines[] = ['n' => $i + 1, 'at' => sprintf('%02d:%02d', intdiv($s, 60), $s % 60), 'who' => $turn->channel === 'me' ? 'Me' : 'Them', 'text' => $turn->text];
            }
        }

        return [$lines, NotRead::ofLines(array_map(fn (AssistTurn $t): array => [$t->start_ms, $t->end_ms], $turns), $read)];
    }
}
