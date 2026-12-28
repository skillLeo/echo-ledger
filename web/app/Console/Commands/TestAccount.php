<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Says that an account is our own test account: the workspaces it owns are then counted in no number about customers
 * (App\Services\Workspaces\TestWorkspaces, docs/ADMIN_GUIDE.md). It keeps working as before. Without --apply it only says what
 * it would change; --off makes it a customer again.
 */
final class TestAccount extends Command
{
    protected $signature = 'echoledger:test-account {email : The test account} {--off : It is a customer again} {--apply : Change it; without it nothing changes}';

    protected $description = 'Leaves our own test account out of every number about customers';

    public function handle(AuditLog $audit): int
    {
        $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if (! $user instanceof User) {
            $this->error('No account has this email.');

            return self::FAILURE;
        }
        $test = ! $this->option('off');
        $ids = $user->workspaces()->wherePivot('role', WorkspaceRole::Owner->value)->pluck('workspaces.id')->all();
        $change = Workspace::query()->whereIn('id', $ids)->where('is_test', ! $test)->orderBy('id')->get();
        foreach ($change as $workspace) {
            $this->line("Workspace {$workspace->id}, {$workspace->members()->count()} ".Str::plural('person', $workspace->members()->count()).": {$workspace->name}");
        }
        if ($change->isEmpty()) {
            $this->info($test ? 'It is a test account already. Nothing changed.' : 'It is no test account. Nothing changed.');

            return self::SUCCESS;
        }
        if (! $this->option('apply')) {
            $this->info(($test ? 'These would be in no customer number.' : 'These would count as customers again.').' Nothing changed. Add --apply to do it.');

            return self::SUCCESS;
        }
        Workspace::query()->whereIn('id', $change->modelKeys())->update(['is_test' => $test]);
        $audit->record('test_account_changed', $user->id, $user, $test ? 'Test account: in no customer number' : 'No test account any more');
        $this->info($test ? 'Done. It is in no customer number now.' : 'Done. It counts as a customer again.');

        return self::SUCCESS;
    }
}
