<?php

declare(strict_types=1);

namespace App\Services\ClientAi;

use App\Services\Usage\UnusableAnswer;

/** An Ask answer cut at its output limit: billed like any unusable answer, and the person is asked for a narrower question. */
final class AnswerCut extends UnusableAnswer
{
    public const MESSAGE = 'The answer was too long to finish. Ask a narrower question.';
}
