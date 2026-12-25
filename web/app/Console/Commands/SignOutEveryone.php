<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Accounts\EverySignIn;
use App\Services\WebSessions;
use Illuminate\Console\Command;

/**
 * For an incident (docs/runbooks/INCIDENT.md "Changing keys"): signs every account out everywhere at once
 * (EverySignIn). Without --apply it only counts; with it, it asks first and writes one audit line. Recordings, settings
 * and accounts are not touched; people sign in again.
 */
final class SignOutEveryone extends Command
{
    protected $signature = 'echoledger:sign-out-everyone {--apply : Sign everyone out (asks first); without it nothing changes}';

    protected $description = 'Signs every account out of every browser, device and connected app (a dry run without --apply)';

    public function handle(EverySignIn $signIns): int
    {
        $counts = $signIns->counts();
        if (! WebSessions::available()) {
            $this->warn('Browser sessions are not kept in the database (SESSION_DRIVER is not "database"): they are not counted or ended here.');
        }
        foreach ($counts as $label => $count) {
            $this->line(sprintf('%s: %d', $label, $count));
        }
        if (! $this->option('apply')) {
            $this->info('Nothing changed. Run again with --apply to sign everyone out.');

            return self::SUCCESS;
        }
        if (! $this->confirm('Sign every account out of every browser, device and connected app now?')) {
            $this->info('Nothing changed.');

            return self::FAILURE;
        }
        $this->info($signIns->end().'. People sign in again; nothing else changed.');

        return self::SUCCESS;
    }
}
