<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;

/**
 * The one switch for all of Madad in calls (Admin › AI in calls, the first row). Off: the relay gets no ticket for a call
 * (CallTicket), a call gets no translated streams (FirstEar), and the relay hears of each running call that it must stop
 * (CallsThatMustStop). Today's captions and the recording never ask it, and the pause of the AI features is another switch.
 *
 * It is off until somebody switches it on, and also when what is saved is missing, broken or cannot be read.
 */
final class CallSwitch
{
    private const SAVED = 'madad.in_calls';

    public function __construct(private readonly SettingsRepository $settings) {}

    public function on(): bool
    {
        return $this->row()['on'];
    }

    /** @return array{on: bool, by: int|null, at: string|null} the switch, who changed it last and when */
    public function row(): array
    {
        $saved = $this->settings->get(self::SAVED);
        $saved = is_array($saved) ? $saved : [];

        return [
            'on' => ($saved['on'] ?? false) === true,
            'by' => is_int($saved['by'] ?? null) ? $saved['by'] : null,
            'at' => is_string($saved['at'] ?? null) && strtotime($saved['at']) !== false ? Carbon::parse($saved['at'])->toIso8601String() : null,
        ];
    }

    public function set(bool $on, int $by): void
    {
        $this->settings->set(self::SAVED, ['on' => $on, 'by' => $by, 'at' => now()->toIso8601String()]);
    }
}
