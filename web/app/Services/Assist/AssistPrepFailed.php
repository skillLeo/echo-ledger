<?php

declare(strict_types=1);

namespace App\Services\Assist;

use RuntimeException;
use Throwable;

/**
 * A Get ready call that failed, with its code for the apps (`prep_not_set_up`, `prep_unavailable`) and what it cost
 * when the provider billed it.
 */
final class AssistPrepFailed extends RuntimeException
{
    /**
     * @param  array{model: string, tokens: array{input: int, cached: int, written: int, output: int}}|null  $usage
     */
    public function __construct(public readonly string $reason, public readonly ?array $usage = null, ?Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    /** The code the prep shows: `prep_not_set_up` or `prep_unavailable`. */
    public function code(): string
    {
        return $this->reason === 'not_set_up' ? 'prep_not_set_up' : 'prep_unavailable';
    }
}
