<?php

declare(strict_types=1);

use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\Reading\Paying;

require_once __DIR__.'/open_engines.php';

/** Admin › AI in calls as it stands when finished calls and papers are read: its switch, every language, the row of the reading, and the engine behind it. */
function readingOn(int $asks = 40, int $cents = 400, int $ms = 290_000): void
{
    openEngines();
    app(CallSwitch::class)->set(true, 0);
    openLanguages();
    app(AiSteps::class)->set(Paying::STEP, true, $ms, $asks, $cents, 0);
}
