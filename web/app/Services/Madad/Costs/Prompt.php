<?php

declare(strict_types=1);

namespace App\Services\Madad\Costs;

use App\Services\Assist\Http\Pricing;

/**
 * One request to Claude in the order in which the company reads it: `tools`, then `system`, then `messages`
 * (https://platform.claude.com/docs/en/build-with-claude/prompt-caching). What stands before a cache mark is read again
 * for a twentieth of the price when the next request begins with the very same letters.
 *
 * A request holds what people said. Nothing here is printed but places ("system[1].text") and counts.
 *
 * @phpstan-type Part array{place: string, text: string, block: int, mark: string|null}
 */
final readonly class Prompt
{
    /** Claude keeps nothing shorter. */
    public const SHORTEST = 512;

    /** From a mark the company looks back at this many blocks, the marked one counted. */
    public const LOOKS_BACK = 20;

    /** With another one of these the company starts anew, wherever the mark stands. */
    private const SETTINGS = ['model', 'speed', 'thinking', 'output_config.effort', 'output_config.format', 'tool_choice'];

    /**
     * @param  list<Part>  $parts  in the order they are read; `mark` is how long what stands up to here is kept ("5m", "1h")
     * @param  array<string, string>  $settings
     */
    private function __construct(public array $parts, public array $settings) {}

    /**
     * Null when it is no request.
     *
     * @param  array<array-key, mixed>  $request  the body as it goes to /v1/messages
     */
    public static function of(array $request): ?self
    {
        if (! is_string($request['model'] ?? null) || ! is_array($request['messages'] ?? null) || $request['messages'] === []) {
            return null;
        }
        $parts = [];
        $block = 0;
        $put = static function (string $place, mixed $one) use (&$parts, &$block): void {
            array_push($parts, ...self::block($place, $one, ++$block));
        };
        foreach (array_values((array) ($request['tools'] ?? [])) as $i => $tool) {
            $put("tools[{$i}]", $tool);
        }
        $system = $request['system'] ?? [];
        foreach (is_array($system) ? array_values($system) : ['' => $system] as $i => $one) {
            $put(is_int($i) ? "system[{$i}]" : 'system', $one);
        }
        foreach (array_values($request['messages']) as $i => $message) {
            $parts[] = ['place' => "messages[{$i}].role", 'text' => self::text($message['role'] ?? null), 'block' => $block + 1, 'mark' => null];
            $content = is_array($message) ? $message['content'] ?? null : $message;
            foreach (is_array($content) ? array_values($content) : ['' => $content] as $j => $one) {
                $put("messages[{$i}].content".(is_int($j) ? "[{$j}]" : ''), $one);
            }
        }
        if (isset($request['cache_control'])) {
            // A mark on the whole request stands behind its last block.
            $parts[count($parts) - 1]['mark'] = self::kept($request['cache_control']);
        }
        $settings = [];
        foreach (self::SETTINGS as $name) {
            $settings[$name] = self::text(data_get($request, $name));
        }

        return new self($parts, $settings);
    }

    /**
     * What must be the same besides the letters, so that what stands up to part number [$mark] is read again.
     *
     * @return array<string, string>
     */
    public function settingsFor(int $mark): array
    {
        // Which tool it may use changes only how the messages are read.
        return str_starts_with($this->parts[$mark]['place'], 'messages') ? $this->settings : array_diff_key($this->settings, ['tool_choice' => 0]);
    }

    /** About how many tokens the first [$parts] parts have, and [$letters] letters of the next one. */
    public function tokens(int $parts, int $letters = 0): int
    {
        $text = implode('', array_column(array_slice($this->parts, 0, $parts), 'text')).mb_substr($this->parts[$parts]['text'] ?? '', 0, $letters);

        return Pricing::estimateTokens($text);
    }

    /** @return list<int> the numbers of the parts with a mark behind them */
    public function marks(): array
    {
        return array_keys(array_filter($this->parts, static fn (array $part): bool => $part['mark'] !== null));
    }

    /** @return list<Part> */
    private static function block(string $place, mixed $block, int $number): array
    {
        if (! is_array($block)) {
            return [['place' => $place, 'text' => self::text($block), 'block' => $number, 'mark' => null]];
        }
        $mark = isset($block['cache_control']) ? self::kept($block['cache_control']) : null;
        unset($block['cache_control']);
        $isText = ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null);
        $parts = [];
        if ($isText) {
            $parts[] = ['place' => "{$place}.text", 'text' => $block['text'], 'block' => $number, 'mark' => null];
            unset($block['type'], $block['text']);
        }
        if (! $isText || $block !== []) {
            $parts[] = ['place' => $place, 'text' => self::text($block), 'block' => $number, 'mark' => null];
        }
        $parts[count($parts) - 1]['mark'] = $mark;

        return $parts;
    }

    private static function kept(mixed $mark): string
    {
        return is_array($mark) && ($mark['ttl'] ?? null) === '1h' ? '1h' : '5m';
    }

    /** As it stands there: the order of the fields counts too. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : ($value === null ? '' : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }
}
