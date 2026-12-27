<?php

declare(strict_types=1);

namespace App\Services\Madad;

/**
 * Who translates each finished line of a call: the engine that hears it, or a model that is named here, for every line and not
 * only for a doubtful one. One setting says it (MADAD_TRANSLATES, config madad.MX-59), and nothing of it is there without it:
 * no row on Engines for calls, no right in a ticket, no question the relay may ask.
 *
 * A named model is asked only while its row in Engines is open like any other: our page names the company, its key is there, an
 * admin switched it on. When it is late or down, the translation of the engine that hears stays.
 */
final class EveryLine
{
    /** The right in a ticket, and the row in what the relay may ask. */
    public const ID = 'every_line';

    /** Nobody is asked: the engine that hears translates while it writes. */
    public const EAR = 'soniox';

    /** The model that the setting names, or null. */
    public static function model(): ?string
    {
        $named = config('madad.MX-59.translates');
        $named = is_string($named) ? trim($named) : '';

        return in_array($named, ['', self::EAR], true) ? null : $named;
    }

    /**
     * What Engines has to know about the named model when it asks nothing else in a call.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function facts(): array
    {
        $model = self::model();
        $facts = $model === null ? null : ((array) config('madad.MX-59.models'))[$model] ?? null;

        return is_array($facts) ? [$model => $facts] : [];
    }

    /** @return array{timeout_ms: mixed, most_asks: mixed, most_cents: mixed} the wait for a line, and the most of one call */
    public static function limits(): array
    {
        $all = (array) config('madad.MX-59');

        return ['timeout_ms' => $all['timeout_ms'] ?? null, 'most_asks' => $all['most_asks'] ?? null, 'most_cents' => $all['most_cents'] ?? null];
    }
}
