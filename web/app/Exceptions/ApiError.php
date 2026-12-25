<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A business error of the device API (docs/API.md "Error codes"). Rendered as {"message", "code", ...extra}. The API
 * answers it in English (getMessage()); the console shows it in the reader's language (said()).
 */
final class ApiError extends HttpException
{
    /**
     * @param  string  $sentence  in English, and the key of its Urdu in lang/ur.json. A name or an amount in it is written
     *                            as `:name` and given in [$values], never put in the sentence: its Urdu is found by the
     *                            sentence without them.
     * @param  array<string, mixed>  $extra  additional top-level keys of the answer (for example `errors`, `missing_chunks`)
     * @param  array<string, string>  $headers
     * @param  array<string, string|int>  $values
     */
    public function __construct(
        int $status,
        private readonly string $apiCode,
        private readonly string $sentence,
        private readonly array $extra = [],
        array $headers = [],
        private readonly array $values = [],
    ) {
        parent::__construct($status, self::fill($sentence, $values), null, $headers);
    }

    /** What the console says: the sentence in the page's language, or in English while it has no Urdu. */
    public function said(): string
    {
        return __($this->sentence, $this->values);
    }

    /**
     * [$sentence] in English with its [$values] in place, as getMessage() has it.
     *
     * @param  array<string, string|int>  $values
     */
    public static function fill(string $sentence, array $values): string
    {
        $places = [];
        foreach ($values as $name => $value) {
            $places[':'.$name] = (string) $value;
        }

        return strtr($sentence, $places);
    }

    public function apiCode(): string
    {
        return $this->apiCode;
    }

    /** @return array<string, mixed> */
    public function extra(): array
    {
        return $this->extra;
    }
}
