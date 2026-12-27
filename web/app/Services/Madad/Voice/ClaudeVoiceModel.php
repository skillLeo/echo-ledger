<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use App\Services\Assist\Http\Ai\Deadline;
use App\Services\Assist\Http\Ai\TimedTransport;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CompanyRoom;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Usage\PaidCall;
use App\Services\Usage\UnusableAnswer;
use Closure;
use GuzzleHttp\Client as Http;
use Throwable;

/**
 * Asks Claude where in a spoken message somebody asks for a change. Somebody waits for it in their browser, so it has seconds.
 * Only an answer that ended by itself counts; everything else ends as one fixed word (NotRead), after what it cost is booked. An
 * error can hold what they said, so its text goes nowhere.
 *
 * @phpstan-import-type Worst from FactModel
 */
final class ClaudeVoiceModel implements VoiceModel
{
    public const string MODEL = 'claude-sonnet-5-6';

    /** The most tokens of an answer, with what the model thinks before it. */
    private const int ROOM = 5_000;

    private const float SECONDS = 25.0;

    private const float SILENCE = 15.0;

    /** @param  Http|null  $http  replaces the real connection (tests send no request) */
    public function __construct(private readonly CredentialVault $vault, private readonly AiSteps $steps, private readonly ?Http $http = null) {}

    public function isOpen(): bool
    {
        return $this->steps->openModels([self::MODEL]) !== [];
    }

    public function point(Page $page, string $reader, string $words, string $lang, Closure $pay): array
    {
        if (! $this->isOpen()) {
            throw new NotRead('key', later: true, asked: false);
        }
        $data = VoicePrompt::data($page, $reader, $words, $lang);
        $worst = ['input_tokens' => PaidCall::tokensOf(VoicePrompt::INSTRUCTION, $data, (string) json_encode(VoicePrompt::schema())), 'output_tokens' => self::ROOM, 'model' => self::MODEL];
        try {
            $answer = $pay($worst, fn (int $ms): array => $this->ask($data, $worst, min(self::SECONDS, $ms / 1000)))['answer'] ?? null;
        } catch (UnusableAnswer $e) {
            throw new NotRead($e->getMessage(), later: in_array($e->getMessage(), ['busy', 'time'], true));
        } catch (AnthropicException) {
            throw new NotRead('busy', later: true);
        }
        if (! is_array($answer) || ! is_array($answer['changes'] ?? null)) {
            throw new NotRead('shape');
        }

        return ['points' => $answer['changes'], 'question' => is_string($answer['question'] ?? null) ? $answer['question'] : ''];
    }

    /**
     * @param  Worst  $worst
     * @return array{answer: array<array-key, mixed>, input_tokens: int, output_tokens: int, model: string}
     *
     * @throws UnusableAnswer whose message is the fixed word
     */
    private function ask(string $data, array $worst, float $seconds): array
    {
        $key = $this->vault->get('anthropic', 'api_key');
        if ($key === null || $key === '') {
            throw new NotRead('key', later: true, asked: false);
        }
        $end = microtime(true) + $seconds;
        $deadline = new Deadline(self::SILENCE, self::SILENCE);
        $stream = PaidCall::send(function () use ($key, $data, $worst, $end, &$deadline) {
            $deadline = new Deadline(self::SILENCE, self::SILENCE, $end - microtime(true));

            return $this->client($key, $deadline)->beta->messages->createStream(
                maxTokens: $worst['output_tokens'],
                messages: [['role' => 'user', 'content' => $data]],
                model: $worst['model'],
                outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => VoicePrompt::schema()]],
                system: [['type' => 'text', 'text' => VoicePrompt::INSTRUCTION]],
            );
        }, Paying::STEP, 'claude', $worst['model'], ClaudeClientAi::price($worst['model'], $worst['input_tokens']), $worst['input_tokens'], $worst['output_tokens']);
        $whole = MessageAccumulator::forBetaMessages();
        try {
            foreach ($stream as $event) {
                $deadline->working();
                $whole->accumulate($event);
            }
        } catch (Throwable) {
            // What is not whole counts for nothing.
        } finally {
            $stream->close();
        }
        if (! $whole->isComplete()) {
            throw new UnusableAnswer(microtime(true) >= $end ? 'time' : 'busy', $worst);
        }
        $message = $whole->message();
        $usage = ['model' => $worst['model']] + UnusableAnswer::usageOf($message);
        $answer = json_decode(implode('', array_map(static fn ($block): string => ($block->type ?? null) === 'text' ? $block->text : '', $message->content)), true);
        $why = match (true) {
            $message->stopReason === 'refusal' => 'refused',
            $message->stopReason !== 'end_turn' => 'cut',
            ! is_array($answer) => 'shape',
            default => null,
        };
        if ($why !== null) {
            throw new UnusableAnswer($why, $usage);
        }

        return ['answer' => $answer, ...$usage];
    }

    private function client(string $key, Deadline $deadline): Client
    {
        $transport = new TimedTransport($deadline, $this->http);

        return new Client(apiKey: $key, requestOptions: ['transporter' => $transport, 'streamingTransporter' => $transport, 'maxRetries' => 0, 'middleware' => [CompanyRoom::listener()]]);
    }
}
