<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Exceptions\ApiError;
use App\Models\Client;
use App\Services\ClientAi\ClientWorkspace;

/** Whether old calls and papers of a file can be read now, and what is left of the credits it is paid from: for the person, before their yes. */
final readonly class ReadingCredits
{
    public function __construct(private ClientWorkspace $workspace) {}

    /**
     * Why nothing of [$file] can be read now, or null. The words are for the person.
     *
     * @param  string  $notesOff  what to say when the file has its AI notes off, a key of lang/ur.json
     */
    public function whyNot(Client $file, string $notesOff): ?ApiError
    {
        try {
            $this->workspace->assertCanWriteNotes((int) $file->workspace_id);
        } catch (ApiError $e) {
            return $e;
        }
        // Admin > AI in calls has a switch of its own for the reading: while it is off nothing would wait, and the button would do nothing.
        if (! app()->bound(FactModel::class) || ! app(Paying::class)->isOn()) {
            return new ApiError(409, 'ai_unavailable', ClientWorkspace::NOT_SET_UP);
        }

        return $file->ai_notes ? null : new ApiError(409, 'ai_notes_off', $notesOff);
    }

    /** What is left of the month's AI credits in USD, never more than there is: rounded down to the cent. */
    public function left(Client $file): float
    {
        ['spent_usd' => $spent, 'budget_usd' => $budget] = $this->workspace->budget((int) $file->workspace_id);

        return max(0.0, floor(round(($budget - $spent) * 100, 4)) / 100);
    }
}
