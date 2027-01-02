<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Services\Usage\AiOff;
use App\Services\Usage\AiRest;
use RuntimeException;
use Throwable;

/**
 * A Get ready call that failed, with its code for the apps (`prep_not_set_up`, `turned_off` while the AI answers nothing
 * (AiRest), `prep_unavailable`) and what it cost when the provider billed it; `estimated`: no answer came, so it is the
 * most it can have cost.
 */
final class AssistPrepFailed extends RuntimeException
{
    /**
     * @param  array{model: string, tokens: array{input: int, cached: int, written: int, output: int}, estimated?: bool}|null  $usage
     */
    public function __construct(public readonly string $reason, public readonly ?array $usage = null, ?Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    /** The code the prep shows: `prep_not_set_up`, `turned_off` or `prep_unavailable`. */
    public function code(): string
    {
        return match ($this->reason) {
            'not_set_up' => 'prep_not_set_up',
            AiRest::REASON => AiOff::CODE,
            default => 'prep_unavailable',
        };
    }
}
