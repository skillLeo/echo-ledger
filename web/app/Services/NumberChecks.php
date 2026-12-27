<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Whether the server treats the numbers of a call with Madad's care (flag `gt_numbers`, one switch for the whole server,
 * off until the admin turns it on): no word with a number goes to a speech engine, summaries, Ask and reports carry
 * "(verify)" where nobody said it, and a translated line whose number differs is asked for once more. Off, all of this is
 * as it was before Madad: the same words are sent, shown and paid for.
 *
 * It is a switch for everyone: an engine's request, a job and a prompt have no person to ask for, so the admin's lists of
 * people and workspaces do not matter here. What a call of Madad itself needs never asks this (KeytermPolicy::forEngines).
 * Ask only where the two ways differ: the rule is read from the database once for each request or job.
 */
final class NumberChecks
{
    public static function on(): bool
    {
        return app(InterfaceFlags::class)->forEveryone(InterfaceFlags::GT_NUMBERS);
    }
}
