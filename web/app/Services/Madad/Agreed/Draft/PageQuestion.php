<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Reading\NotRead;
use App\Services\Usage\AiClient;
use App\Services\Usage\AiResting;
use App\Services\Usage\PaidCall;
use App\Services\Usage\UnusableAnswer;
use Closure;

/**
 * One question to Claude for a page after a call: sent once, paid for before (Paying), and answered in one form or not at all.
 * Whatever goes wrong ends as a fixed word (NotRead): an error can hold a line of the call, so its text goes nowhere.
 */
class PageQuestion
{
    /** How long the answer may take: each question brings its own limit. */
    private float $seconds = 60.0;

    public function __construct(private readonly CredentialVault $vault, private readonly AiSteps $steps) {}

    /**
     * @param  array<string, mixed>  $schema
     * @param  int  $room  the most tokens of an answer, with what the model thinks before it
     * @param  float  $seconds  the longest it may take, whatever Admin says
     * @param  Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(int): array<string, mixed>): array<string, mixed>  $pay
     * @return array<array-key, mixed>
     *
     * @throws NotRead
     */
    public function ask(string $useCase, string $model, string $effort, string $instruction, string $data, array $schema, int $room, float $seconds, Closure $pay): array
    {
        // The switch and the key are looked at once more by Paying; here only whether this model may get words of a call.
        if ($this->steps->openModels([$model]) === []) {
            throw new NotRead('key', later: true, asked: false);
        }
        $worst = ['input_tokens' => PaidCall::tokensOf($instruction, $data, (string) json_encode($schema)), 'output_tokens' => $room, 'model' => $model];
        try {
            return $pay($worst, fn (int $ms): array => $this->send($useCase, $worst, $effort, $instruction, $data, $schema, min($seconds, $ms / 1000)))['answer'];
        } catch (UnusableAnswer $e) {
            throw new NotRead($e->getMessage(), later: $e->getMessage() !== 'refused');
        } catch (AnthropicException $e) {
            throw match (true) {
                $e instanceof APITimeoutException => new NotRead('time', later: true),
                $e instanceof AiResting, $e instanceof APIStatusException && in_array($e->status, [401, 402, 403], true) => new NotRead('key', later: true, asked: false),
                PaidCall::unworked($e) => new NotRead('busy', later: true, asked: false),
                $e instanceof APIStatusException && $e->status < 500 => new NotRead('refused'),
                default => new NotRead('busy', later: true),
            };
        }
    }

    /**
     * @param  array{input_tokens: int, output_tokens: int, model: string}  $worst
     * @param  array<string, mixed>  $schema
     * @return array{answer: array<array-key, mixed>, input_tokens: int, output_tokens: int, model: string}
     *
     * @throws UnusableAnswer whose message is the fixed word
     */
    private function send(string $useCase, array $worst, string $effort, string $instruction, string $data, array $schema, float $seconds): array
    {
        $key = $this->vault->get('anthropic', 'api_key');
        if ($key === null || $key === '') {
            throw new NotRead('key', later: true, asked: false);
        }
        $this->seconds = $seconds;
        $message = PaidCall::send(fn () => $this->client($key)->beta->messages->create(
            model: $worst['model'],
            maxTokens: $worst['output_tokens'],
            system: [['type' => 'text', 'text' => $instruction]],
            messages: [['role' => 'user', 'content' => $data]],
            outputConfig: ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            requestOptions: ['maxRetries' => 0],
        ), $useCase, 'claude', $worst['model'], ClaudeClientAi::price($worst['model'], $worst['input_tokens']), $worst['input_tokens'], $worst['output_tokens']);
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

    protected function client(string $key): Client
    {
        return AiClient::within($this->seconds, $key);
    }
}
