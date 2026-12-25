<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Services\SettingsRepository;
use App\Services\Usage\AiOff;
use Illuminate\Support\Carbon;

/**
 * The one switch for all of Madad (Admin › AI in calls, first row). Off: no call gets streams with a translation (FirstEar) or
 * a ticket for the relay (CallTicket), the relay hears that every running call must stop (CallsThatMustStop), and no model is
 * asked anything (AiSteps). The recording, its upload and today's captions never ask it.
 *
 * On until somebody switches it off: each part has a flag of its own, and those are off at the start. It has nothing to do with
 * the pause of AI (AiPause), which stops no running call.
 */
final class MadadSwitch
{
    /** `feature` of the `403 turned_off`: not one part for one person, but everything for everybody. */
    public const FEATURE = 'madad';

    /** What people see then; its Urdu is in lang/ur.json. */
    public const OFF = 'The translation and the checks are turned off for now, but your recording and captions go on.';

    private const SAVED = 'madad.all';

    public function __construct(private readonly SettingsRepository $settings) {}

    public function on(): bool
    {
        return $this->row()['on'];
    }

    /** @return array{on: bool, by: int|null, at: string|null} something saved that cannot be read is off */
    public function row(): array
    {
        $saved = $this->settings->get(self::SAVED);
        $row = is_array($saved) ? $saved : [];

        return [
            'on' => $saved === null || ($row['on'] ?? null) === true,
            'by' => is_int($row['by'] ?? null) ? $row['by'] : null,
            'at' => is_string($row['at'] ?? null) && strtotime($row['at']) !== false ? Carbon::parse($row['at'])->toIso8601String() : null,
        ];
    }

    public function set(bool $on, int $by): void
    {
        $this->settings->set(self::SAVED, ['on' => $on, 'by' => $by, 'at' => now()->toIso8601String()]);
    }

    /** Refuses a new ticket while it is off. */
    public function check(): void
    {
        if (! $this->on()) {
            throw self::refusal();
        }
    }

    public static function refusal(): ApiError
    {
        return new ApiError(403, AiOff::CODE, self::OFF, ['feature' => self::FEATURE]);
    }
}
