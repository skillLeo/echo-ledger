<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Deletions\RestoredAccounts;
use Illuminate\Console\Command;

/**
 * After a restored backup: opens an account that stayed closed because its email address or its two-step sign-in had been
 * changed since (RestoredAccounts), once whoever runs the server knows whose it is (docs/runbooks/BACKUP_RESTORE.md "After a
 * restore"). Without a number it says which accounts wait. It prints account numbers, never a name or an address.
 */
final class ConfirmRestoredAccount extends Command
{
    protected $signature = 'echoledger:confirm-account
        {number? : The account\'s number. Without it: which accounts wait, and why}
        {--email= : The email address its owner has now, when it was changed after the backup}
        {--force : Do not ask}';

    protected $description = 'Opens an account that stayed closed after a restored backup, once you know whose it is';

    public function handle(RestoredAccounts $accounts): int
    {
        $number = $this->argument('number');
        if ($number === null) {
            return $this->waiting($accounts);
        }
        $user = ctype_digit((string) $number) ? User::query()->find((int) $number) : null;
        if (! $user instanceof User) {
            return $this->stop("There is no account number {$number}.");
        }
        $email = is_string($this->option('email')) && $this->option('email') !== '' ? $this->option('email') : null;
        if (($wrong = $accounts->cannotConfirm($user, $email)) !== null) {
            return $this->stop($wrong);
        }
        $this->line("Account number {$user->id}: ".$accounts->why($user).'. Its password ends, and a link to choose a new one goes to '.($email === null ? 'its email address.' : 'the address you gave.'));
        if (! $this->option('force') && ! $this->confirm('Do you know that it belongs to whoever reads that address?')) {
            return $this->stop('Nothing was changed.');
        }
        $this->info($accounts->confirm($user, $email) ? 'The account is open, and the link is on its way.' : 'Confirmed. The account stays suspended, as staff had decided; they can restore it in the admin panel.');

        return self::SUCCESS;
    }

    private function waiting(RestoredAccounts $accounts): int
    {
        $closed = User::query()->whereKey(array_keys($accounts->all()))->orderBy('id')->get()->filter(static fn (User $user): bool => $accounts->isClosed($user));
        if ($closed->isEmpty()) {
            $this->info('No account waits to be confirmed.');

            return self::SUCCESS;
        }
        $this->warn('These accounts stay closed until you know whose they are:');
        foreach ($closed as $user) {
            $this->line("  number {$user->id}: ".$accounts->why($user));
        }
        $this->line('Then: `php artisan echoledger:confirm-account <number>`, with --email=<the address its owner has now> where that was changed.');

        return self::SUCCESS;
    }

    private function stop(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}
