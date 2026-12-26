<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use Anthropic\Client;
use App\Services\CredentialVault;
use App\Services\Documents\DocumentText;
use App\Services\Documents\PopplerTool;
use App\Services\Madad\CompanyRoom;
use App\Services\Usage\PaidCall;
use App\Services\Usage\UnusableAnswer;
use App\Services\Views\TranscriptViews;
use GuzzleHttp\Client as Http;
use RuntimeException;

/**
 * A question to the model about pages of a PDF, or about a photo of a paper. It gets their pictures, never the file or its text: then it sees what a
 * person sees. Each kind of question says what it wants to know of a page (SYSTEM, answer()) and how much that may take.
 */
abstract class PageQuestion
{
    public const MODEL = 'claude-haiku-5-5';

    /** How long an answer may take. */
    protected const SECONDS = 120.0;

    /** Pictures in one question. */
    public const PAGES = 5;

    /** USD per million tokens [input, output], for a try that was lost on its way. */
    private const PRICE = [0.10, 0.50];

    /** The most one picture costs: 1568 pixels each way (PopplerTool::picture()), a token for every 28 by 28 of them. */
    private const PICTURE_TOKENS = 3136;

    /** The largest picture that is sent; as base64 it stays under the provider's 10 MB. */
    private const PICTURE_BYTES = 7_000_000;

    /** How long the answer of this question may take. The company's library knows a `timeout` too, and does not keep to it: only the transport does. */
    private float $seconds = self::SECONDS;

    /** What is asked, and the most output tokens the answer about one page may take. */
    protected const SYSTEM = '';

    protected const PAGE_OUTPUT = 0;

    public function __construct(private readonly PopplerTool $poppler, private readonly CredentialVault $vault) {}

    /** @return array<string, mixed> what the answer says of one page beside its number: a JSON schema for each */
    abstract protected static function answer(): array;

    /**
     * The most it takes to look at so many pages; known before anything is asked.
     *
     * @return array{input_tokens: int, output_tokens: int, model: string}
     */
    public static function worst(int $pages): array
    {
        return [
            'input_tokens' => $pages * self::PICTURE_TOKENS + (int) ceil($pages / self::PAGES) * PaidCall::tokensOf(static::SYSTEM),
            'output_tokens' => $pages * static::PAGE_OUTPUT,
            'model' => self::MODEL,
        ];
    }

    /**
     * @param  list<int>  $pages
     * @param  int  $edge  the longer side of each in pixels
     * @return array<int, string> PNG by page, without those that have none
     */
    protected function pictures(string $pdf, array $pages, int $edge = DocumentText::PHOTO_EDGE_PX): array
    {
        return array_filter(array_combine($pages, array_map(fn (int $page): ?string => $this->poppler->picture($pdf, $page, $edge), $pages)),
            static fn (?string $picture): bool => $picture !== null && strlen($picture) <= self::PICTURE_BYTES);
    }

    /**
     * One question about these pictures (page => PNG, or JPEG for a photo). A page the answer speaks of twice, or that was not asked for, is
     * not in what comes back.
     *
     * @param  non-empty-array<int, string>  $pictures
     * @param  float  $seconds  how long the answer may take
     * @return array{pages: array<int, array<array-key, mixed>>, input_tokens: int, output_tokens: int, model: string}
     */
    protected function ask(array $pictures, float $seconds = self::SECONDS): array
    {
        $key = $this->vault->get('anthropic', 'api_key');
        if ($key === null || $key === '') {
            throw new RuntimeException(TranscriptViews::missingKeyMessage());
        }
        $content = [];
        foreach ($pictures as $page => $picture) {
            $content[] = ['type' => 'text', 'text' => "Page {$page}:"];
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => str_starts_with($picture, "\xFF\xD8") ? 'image/jpeg' : 'image/png', 'data' => base64_encode($picture)]];
        }
        $this->seconds = $seconds;
        $worst = static::worst(count($pictures));
        $message = PaidCall::send(fn () => $this->client($key)->beta->messages->create(
            model: self::MODEL,
            maxTokens: $worst['output_tokens'],
            system: [['type' => 'text', 'text' => static::SYSTEM]],
            messages: [['role' => 'user', 'content' => $content]],
            outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => self::schema()]],
            requestOptions: ['maxRetries' => 0],
        ), 'client_page', 'claude', self::MODEL, self::PRICE, $worst['input_tokens'], $worst['output_tokens']);
        $usage = UnusableAnswer::usageOf($message);
        if ($message->stopReason !== 'end_turn') {
            throw new UnusableAnswer('The AI did not finish looking at these pages.', $usage);
        }
        $json = '';
        foreach ($message->content as $block) {
            $json .= ($block->type ?? null) === 'text' ? $block->text : '';
        }

        return ['pages' => self::once(json_decode($json, true), array_keys($pictures)), ...$usage];
    }

    protected function client(string $key): Client
    {
        return new Client(apiKey: $key, requestOptions: ['transporter' => new Http(['timeout' => $this->seconds, 'connect_timeout' => 10]), 'middleware' => [CompanyRoom::listener()]]);
    }

    /**
     * @param  list<int>  $asked
     * @return array<int, array<array-key, mixed>>
     */
    private static function once(mixed $answer, array $asked): array
    {
        $rows = is_array($answer) && is_array($answer['pages'] ?? null) ? array_filter($answer['pages'], is_array(...)) : [];
        $times = array_count_values(array_filter(array_column($rows, 'page'), is_int(...)));
        $pages = [];
        foreach ($rows as $row) {
            $page = $row['page'] ?? null;
            if (is_int($page) && in_array($page, $asked, true) && $times[$page] === 1) {
                $pages[$page] = $row;
            }
        }

        return $pages;
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        $object = static fn (array $properties): array => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];

        return $object(['pages' => ['type' => 'array', 'items' => $object(['page' => ['type' => 'integer'], ...static::answer()])]]);
    }
}
