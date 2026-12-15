<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Entitlements\UpgradeRequests;
use Illuminate\Console\Command;

/**
 * Plans with an end date (since v1.6): a workspace whose plan has ended goes back to the default plan. The entitlements
 * already apply the default plan from the moment it ends; this keeps every other page (usage, retention, the Plans
 * list) right too. Runs hourly. Since 2.0.0-ap a lower plan approved to start then goes on instead, until its own end.
 */
final class EndPlans extends Command
{
    protected $signature = 'echoledger:end-plans';

    protected $description = 'Moves workspaces whose plan has ended to the default plan';

    public function handle(UpgradeRequests $requests): int
    {
        $default = Plan::defaultPlan();
        $moved = 0;
        $started = 0;
        Workspace::query()->whereNotNull('plan_expires_at')->where('plan_expires_at', '<=', now())->orderBy('id')
            ->each(function (Workspace $workspace) use ($default, $requests, &$moved, &$started): void {
                // Under the workspace's row lock, read again (UpgradeRequests::endPlan()).
                match ($requests->endPlan($workspace, $default)) {
                    'started' => $started++,
                    'default' => $moved++,
                    default => null,
                };
            });
        $this->info("{$moved} workspace(s) back on {$default->name}, {$started} on the plan they asked for.");

        return self::SUCCESS;
    }
}
