<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Services\NumberChecks;
use App\Services\Usage\AiPause;
use App\Services\Usage\AiRest;
use App\Services\Usage\AiResting;
use App\Services\Views\SaidNumbers;
use App\Support\UnsureMarkers;
use Illuminate\Support\Str;

/**
 * "Ask over the session" (v1.9 L7, docs/PLAN_V1_9.md): a question about one Live Assist session or Practice, answered
 * from its own lines, its summary and its facts, with the moments the answer rests on (from the session's own lines,
 * never the model's words). One call, its worst case reserved first from what is left of the session's allowance
 * (Practice's for Practice, AssistBudget) and settled to its cost, as usage kind "ask". Nothing is kept: the answer is
 * shown, not stored.
 */
final class AssistAsk
{
    public function __construct(private readonly AssistAskAi $ai, private readonly AssistBudget $budget) {}

    /**
     * @return array{answer: string, citations: list<array{at_ms: int, channel: string, text: string}>}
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
        $input = [
            'question' => $question,
            'practice' => $session->practice,
            'lines' => self::lines($turns),
            'summary' => $own->before($session->report)['summary'] ?? $own->summary(),
            'facts' => $own->facts(),
        ];
        $model = (string) config('assist.ask.model', 'claude-haiku-5-5');
        $prompt = $this->ai->promptText($input);
        $worst = ['input' => 0, 'cached' => 0, 'written' => AssistReport::worstCaseTokens($prompt), 'output' => (int) config('assist.ask.max_output_tokens', 800)];
        // Since launch (2.3): no new Ask while the month's AI spend is at its stop (AiPause).
        if (AiPause::on()) {
            throw new ApiError(402, 'budget_exhausted', __($session->practice ? AiPause::PRACTICE : AiPause::LIVE_ASSIST), ['fallback' => 'none', 'reason' => AiPause::REASON]);
        }
        AiRest::refuse(AiRest::AI);
        // The worst case is reserved first, with the person's row locked: asks from several devices at once cannot
        // together spend more than is left.
        $reservation = $this->budget->reserve($session, 'ask', $model, AssistReport::worstCaseCentsOf($model, $worst['output'], $prompt), 'ask-'.$session->id.'-'.Str::ulid());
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

            throw new ApiError(502, 'provider_error', 'The AI could not answer right now. Try again in a minute.');
        } catch (\Throwable $e) {
            // Anything else: whether it was sent is unknown, so it stays at its worst case.
            $this->budget->settle($reservation, $model, $model, $worst, lost: true);

            throw $e;
        }
        $this->budget->settle($reservation, $model, $answer['model'], $answer['tokens']);

        $text = is_string($answer['data']['answer'] ?? null) ? trim(mb_substr($answer['data']['answer'], 0, 2000)) : '';
        $citations = [];
        // Only lines the model was given (a long session's middle is left out of them).
        $given = array_flip(array_column($input['lines'], 'n'));
        foreach (array_slice(is_array($answer['data']['lines'] ?? null) ? $answer['data']['lines'] : [], 0, 5) as $index) {
            $turn = is_int($index) && isset($given[$index]) ? ($turns[$index - 1] ?? null) : null;
            if ($turn instanceof AssistTurn && ! isset($citations[$index])) {
                $citations[$index] = ['at_ms' => $turn->start_ms, 'channel' => $turn->channel, 'text' => self::quoted($turn->text)];
            }
        }
        ksort($citations);
        if ($text !== '' && NumberChecks::on()) {
            // Against the lines it names, or the whole session; the summary and the facts were written by a model too.
            $text = SaidNumbers::of(array_column($turns, 'text'), AssistReport::spoken($turns), $text, names: ['Me', 'Them'], asked: $question)
                ->signed($text, [['start' => 0, 'end' => mb_strlen($text), 'lines' => array_map(fn (int $n): int => $n - 1, array_keys($citations))]]);
        }

        return ['answer' => $text !== '' ? $text : 'The AI could not answer that from this session.', 'citations' => array_values($citations)];
    }

    /** The start of a line, at most 300 characters; a mark "[?word]" that the end goes through is closed. */
    private static function quoted(string $text): string
    {
        $start = mb_substr($text, 0, 300);

        return UnsureMarkers::closed($start) === $start ? $start : UnsureMarkers::closed(mb_substr($text, 0, 299));
    }

    /**
     * The lines the model reads, numbered from 1 (the citations' numbers): the start and the end of a long session.
     *
     * @param  list<AssistTurn>  $turns
     * @return list<array{n: int, at: string, who: string, text: string}>
     */
    private static function lines(array $turns): array
    {
        $all = [];
        foreach ($turns as $i => $turn) {
            $s = intdiv($turn->start_ms, 1000);
            $all[] = ['n' => $i + 1, 'at' => sprintf('%02d:%02d', intdiv($s, 60), $s % 60), 'who' => $turn->channel === 'me' ? 'Me' : 'Them', 'text' => $turn->text];
        }
        $budget = (int) config('assist.ask.transcript_chars', 40000);
        $size = fn (array $line): int => mb_strlen($line['text']) + 20;
        if (array_sum(array_map($size, $all)) <= $budget) {
            return $all;
        }
        [$head, $tail, $used] = [[], [], 0];
        foreach ($all as $line) {
            if (($used += $size($line)) > $budget / 2) {
                break;
            }
            $head[] = $line;
        }
        $used = 0;
        foreach (array_reverse($all) as $line) {
            if (($used += $size($line)) > $budget / 2) {
                break;
            }
            array_unshift($tail, $line);
        }

        return [...$head, ...$tail];
    }
}
