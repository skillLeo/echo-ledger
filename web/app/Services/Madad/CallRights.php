<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\User;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\InterfaceFlags;

/**
 * What a person may use in a captioned call. Each right needs its own flag on for them, its feature in their plan, and
 * one engine that may get customers' sound or words (config madad.MA-04d). What is not named is a no, on both sides.
 */
final class CallRights
{
    /** The rights by the names the relay reads (services/assist-relay), in the order a ticket lists them. */
    public const ALL = ['ear2', 'again', 'checks', 'sentences', 'web', 'agreed'];

    public function __construct(private readonly InterfaceFlags $flags, private readonly Entitlements $entitlements) {}

    /** @return list<string> the rights whose flag is on for [$user] */
    public function switchedOn(User $user, int $workspaceId): array
    {
        $on = []; // several rights share a flag

        return self::keep(self::ALL, function (array $needs) use ($user, $workspaceId, &$on): bool {
            $flag = $needs['flag'] ?? null;

            return is_string($flag) && ($on[$flag] ??= $this->flags->active($flag, $user, $workspaceId));
        });
    }

    /**
     * @param  list<string>  $rights
     * @return list<string> those of [$rights] the plan gives
     */
    public function inPlan(array $rights, User $user, int $workspaceId): array
    {
        return self::keep($rights, fn (array $needs): bool => isset(Features::ALL[$needs['feature'] ?? '']) // a plan gives what it does not know
            && $this->entitlements->allows($workspaceId, $user->id, $needs['feature']));
    }

    /**
     * @param  list<string>  $rights
     * @return list<string> those of [$rights] with an engine that may be used
     */
    public function withEngine(array $rights): array
    {
        $closed = (array) config('madad.MA-04d.engines_not_allowed');

        return self::keep($rights, static fn (array $needs): bool => array_diff((array) ($needs['engines'] ?? []), $closed) !== []);
    }

    /**
     * @param  list<string>  $rights
     * @param  callable(array<string, mixed>): bool  $has
     * @return list<string>
     */
    private static function keep(array $rights, callable $has): array
    {
        return array_values(array_filter($rights, static fn (string $right): bool => $has((array) config("madad.MA-04d.rights.{$right}"))));
    }
}
