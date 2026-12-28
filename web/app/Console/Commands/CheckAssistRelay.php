<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AssistRelayCheck;
use App\Services\Assist\AssistMonitor;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelayWatch;
use Illuminate\Console\Command;

/**
 * Every minute: asks the Live Assist relay for its health once. Three misses in a row are a problem that the owner gets a
 * mail about, three answers in a row end it (RelayWatch). For the admin's up/down and uptime (plan B4) an answer is kept
 * every 5 minutes, and when it changes (AssistMonitor::checkNow); checks older than 7 days are dropped. Nothing to ask when
 * no relay address is set.
 */
final class CheckAssistRelay extends Command
{
    protected $signature = 'assist:relay-check';

    protected $description = 'Check the Live Assist relay\'s health once, tell the owner when it is down, and keep the result for 7 days';

    public function handle(AssistMonitor $monitor, RelayWatch $watch): int
    {
        AssistMonitor::prune();
        $result = $monitor->checkNow(AssistRelayCheck::SCHEDULED);
        if ($result === null) {
            $watch->none();
            $this->line('No relay address is set.');
        } else {
            // An older answer (somebody else is asking this moment) says nothing new.
            if (now()->getTimestamp() - $result['at'] < RelayHealth::FRESH_SECONDS) {
                $watch->saw($result['ok'], $result['error']);
            }
            $this->line($result['ok'] ? "Relay ok ({$result['ms']} ms)" : 'Relay down: '.$result['error']);
        }

        return self::SUCCESS;
    }
}
