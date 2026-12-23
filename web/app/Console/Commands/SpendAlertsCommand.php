<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Usage\SpendAlerts;
use Illuminate\Console\Command;

final class SpendAlertsCommand extends Command
{
    protected $signature = 'usage:spend-alerts';

    protected $description = 'Tells the super admins, at most once in 24 hours each, of a customer spending far above their usual day or of the server past its daily budget';

    public function handle(SpendAlerts $alerts): int
    {
        if (! $alerts->check()) {
            $this->error('An alert could not be sent: it is tried again next hour.');

            return self::FAILURE;
        }
        $this->line('Spend checked.');

        return self::SUCCESS;
    }
}
