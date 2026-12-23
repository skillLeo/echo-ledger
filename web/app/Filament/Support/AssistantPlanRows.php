<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Plan;
use App\Services\Assist\AssistPlans;
use App\Services\InterfaceFlags;

/**
 * Call Assistant's rows on Change plan (the apps' Change plan sheet, behind ca_tiers): Get ready and Go deeper as the
 * plan in use counts them this month; Screen help, Best model and Project folder for the plan being looked at, under
 * its name when it is not the plan in use, so nobody reads another plan's as their own. Screen help and Project folder
 * only while their own flags are on for everyone, as Settings › Plan's comparison has them. Another plan's group starts
 * with its own Get ready and Go deeper a month (the apps put them under the plan in use's counts): with Screen help
 * and Project folder not shown yet, its Best model alone would read as no Call Assistant on that plan.
 */
final class AssistantPlanRows
{
    private const COUNTED = ['get_ready' => ['prep_builds', 'Get ready'], 'go_deeper' => ['deeper_units', 'Go deeper']];

    /**
     * The groups to show, none while ca_tiers is off for the person.
     *
     * @return list<array{id: string, title: string, rows: list<array{id: string, title: string, value: string, sub: string|null}>}>
     */
    public static function for(SettingsContext $context, ?Plan $chosen): array
    {
        $workspaceId = (int) $context->workspaceId();
        $userId = (int) $context->user->id;
        $flags = app(InterfaceFlags::class);
        if (! $flags->active(InterfaceFlags::CA_TIERS, $context->user, $workspaceId ?: null)) {
            return [];
        }
        $plans = app(AssistPlans::class);
        $theirs = $chosen !== null ? AssistPlans::config($chosen->key, $chosen) : null;

        $another = $chosen !== null && $chosen->key !== $context->plan()->key;
        $counted = [];
        $chosenCounted = [];
        foreach (self::COUNTED as $id => [$counter, $title]) {
            $meter = $plans->counterMeter($workspaceId, $userId, $counter);
            $sub = $chosen === null || $another ? null : ($theirs[$counter] > 0
                ? __('On :plan: :count a month', ['plan' => $chosen->name, 'count' => number_format($theirs[$counter])])
                : __('On :plan: not included', ['plan' => $chosen->name]));
            $counted[] = ['id' => $id, 'title' => __($title), 'value' => self::counted($meter['limit'], $meter['used']), 'sub' => $sub];
            if ($another) {
                $chosenCounted[] = ['id' => $id, 'title' => __($title), 'sub' => null,
                    'value' => $theirs[$counter] > 0 ? __(':amount a month', ['amount' => number_format($theirs[$counter])]) : __('Not included')];
            }
        }

        $tiers = $another ? $theirs['tiers'] : $plans->tiers($workspaceId, $userId);
        $features = $another ? $theirs['features'] : $plans->features($workspaceId, $userId);
        $included = [];
        foreach ([
            'screen_help' => [__('Screen help'), $flags->forEveryone(InterfaceFlags::CA_SCREEN_HELP), in_array('screen_help', $features, true)],
            'best' => [__('Best model'), true, in_array('best', $tiers, true)],
            'project_folder' => [__('Project folder'), $flags->forEveryone('ca_project_folder'), in_array('project_folder', $features, true)],
        ] as $id => [$title, $shown, $has]) {
            if ($shown) {
                $included[] = ['id' => $id, 'title' => $title, 'value' => $has ? __('Included') : __('Not included'), 'sub' => null];
            }
        }

        return $another
            ? [['id' => 'yours', 'title' => __('Call Assistant on your plan'), 'rows' => $counted],
                ['id' => 'chosen', 'title' => __('Call Assistant on :plan', ['plan' => $chosen->name]), 'rows' => [...$chosenCounted, ...$included]]]
            : [['id' => 'yours', 'title' => __('Call Assistant on your plan'), 'rows' => [...$counted, ...$included]]];
    }

    /** "3 of 30 used"; "No limit" (the super admin); "Not in your plan" for a count of 0 (Free's Go deeper). */
    private static function counted(int|float|null $limit, int|float $used): string
    {
        return match (true) {
            $limit === null => __('No limit'),
            $limit <= 0 => __('Not in your plan'),
            default => __(':used of :limit used', ['used' => self::number($used), 'limit' => self::number($limit)]),
        };
    }

    /** A whole count as one, a Go deeper count with a Best answer in it (2.5 each) to one decimal. */
    private static function number(int|float $n): string
    {
        return number_format($n, floor($n) == $n ? 0 : 1);
    }
}
