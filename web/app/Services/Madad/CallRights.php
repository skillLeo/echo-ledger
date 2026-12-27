<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\User;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\InterfaceFlags;
use App\Support\FlagScope;

/**
 * What a person may use in a captioned call. Each right needs its own flag on for them, its feature in their plan, and
 * one engine that may get customers' sound or words (Engines). What is not named is a no, on both sides.
 */
final class CallRights
{
    /** The rights by the names the relay reads (services/assist-relay), in the order a ticket lists them. */
    public const ALL = ['ear2', 'again', 'checks', 'sentences', 'web', 'agreed', 'translate', 'ear2_me'];

    public function __construct(private readonly InterfaceFlags $flags, private readonly Entitlements $entitlements, private readonly Engines $engines) {}

    /**
     * Reads the plans of many people at once, before a question about each of them (Entitlements::prime()).
     *
     * @param  list<int>  $workspaceIds
     * @param  list<int>  $userIds
     */
    public function prime(array $workspaceIds, array $userIds): void
    {
        $this->entitlements->prime($workspaceIds, $userIds);
    }

    /** @return list<string> the rights whose flag is on for [$user] */
    public function switchedOn(User $user, int $workspaceId): array
    {
        $on = []; // several rights share a flag
        // The rule itself and not active(): that one keeps every answer in one list and searches it each time, which for
        // the 1,000 calls of a relay's question took minutes. None of these flags is one of the design's.
        $person = new FlagScope((int) $user->id, $workspaceId, false, null);

        return self::keep(self::ALL, function (array $needs) use ($person, &$on): bool {
            $flag = $needs['flag'] ?? null;

            return is_string($flag) && ($on[$flag] ??= in_array($flag, InterfaceFlags::all(), true) && $this->flags->decide($flag, $person));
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
     * @return list<string> those of [$rights] with an engine, a judge or a model that is open
     */
    public function withEngine(array $rights): array
    {
        return self::keep($rights, fn (array $needs): bool => $this->engines->anyOpen((array) ($needs['engines'] ?? []), (array) ($needs['kinds'] ?? [])));
    }

    /**
     * @param  list<string>  $rights
     * @param  callable(array<string, mixed>): bool  $has
     * @return list<string>
     */
    private static function keep(array $rights, callable $has): array
    {
        $needs = (array) config('madad.MA-04d.rights');

        $kept = array_values(array_filter($rights, static fn (string $right): bool => $has((array) ($needs[$right] ?? []))));

        // More lines for the second ear are nothing without it.
        return in_array('ear2', $kept, true) ? $kept : array_values(array_diff($kept, ['ear2_me']));
    }
}
