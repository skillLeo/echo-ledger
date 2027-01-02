<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\ErasedPeople;
use App\Services\Entitlements\PaymentProofs;
use Illuminate\Console\Command;
use Throwable;

/**
 * Erases the accounts whose 7-day deletion grace has ended (since v1.5, docs/API.md "Your account"). Hourly; an
 * account that fails is tried again on the next run. Then staff hear of open payments in the accounts still in their
 * grace, if they could not when the deletion was asked for.
 */
final class EraseAccounts extends Command
{
    protected $signature = 'echoledger:erase-accounts';

    protected $description = 'Erase accounts whose deletion date has passed, with everything only they own';

    public function handle(AccountEraser $eraser, PaymentProofs $proofs, ErasedPeople $people): int
    {
        $erased = 0;
        $failed = 0;
        foreach (User::query()->whereNotNull('deletes_at')->where('deletes_at', '<=', now())->orderBy('deletes_at')->limit(50)->pluck('id') as $id) {
            // The ones before may have taken long, and the person may have chosen "Keep my account" since: asked again, with
            // that choice held off until the account is gone.
            $erasing = AccountDeletion::erasing((int) $id);
            if (! $erasing->get()) {
                continue;
            }
            try {
                $user = User::query()->whereKey($id)->whereNotNull('deletes_at')->where('deletes_at', '<=', now())->lockForUpdate()->first();
                if (! $user instanceof User) {
                    continue;
                }
                $result = $eraser->erase($user);
                $erased++;
                $this->line("Erased account #{$user->id}: {$result['recordings']} recording(s), {$result['projects']} project(s), {$result['workspaces']} workspace(s).");
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error("Account #{$id} could not be erased now; it is tried again on the next run.");
            } finally {
                $erasing->release();
            }
        }
        $this->info("Erased {$erased} account(s).");
        // What others still have of accounts that are gone: what could not be changed with them, or came after them.
        $people->leftovers();
        User::query()->where('deletes_at', '>', now())->lazyById(100)->each(function (User $user) use ($proofs): void {
            $proofs->tellOfDeletion($user);
        });

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
