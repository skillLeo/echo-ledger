<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Madad\CallAlarms;
use Illuminate\Console\Command;

final class CallAlarmsCommand extends Command
{
    protected $signature = 'calls:alarm';

    protected $description = 'Emails the super admins when calls lose translations, or a fact was wrong and had no mark';

    public function handle(CallAlarms $alarms): int
    {
        if (! $alarms->check()) {
            $this->error('The email could not be sent: it is tried again next hour.');

            return self::FAILURE;
        }
        $this->line('Calls checked.');

        return self::SUCCESS;
    }
}
