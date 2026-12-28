<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Deletions\DeletionCopies;
use App\Services\Health\AlarmKind;
use App\Services\Health\ErrorAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends the list of deletions off the server (DeletionCopies). The scheduler starts it within a minute of a delete and,
 * while it fails, every minute again; from the tenth minute on the error alerts say so (ErrorAlerts).
 */
final class SendDeletions extends Command
{
    /** Minutes a failure is only tried again: a bucket that does not answer for a moment is no alert. */
    private const ALERT_AFTER = 10;

    protected $signature = 'echoledger:send-deletions';

    protected $description = 'Sends the list of what was deleted to the off-site backup, so a restored backup can be brought up to date';

    public function handle(DeletionCopies $copies): int
    {
        try {
            $sent = $copies->send();
        } catch (Throwable $e) {
            $why = ErrorAlerts::clean($e->getMessage());
            $minutes = $copies->failingMinutes();
            Log::warning('The list of deletions could not be sent off the server: '.$why);
            if ($minutes >= self::ALERT_AFTER) {
                ErrorAlerts::problem('deletions-send', 'The list of deletions does not reach the off-site backup', [
                    $why,
                    'It is on the server and is tried again every minute. If the server were lost now, what was deleted since would come back with the backup.',
                ], AlarmKind::Deletions);
            }
            $this->error('The list of deletions could not be sent: '.$why);

            return self::FAILURE;
        }
        ErrorAlerts::over('deletions-send');
        $this->info($sent === 0 ? 'Nothing new to send.' : 'Sent: '.$sent.($sent === 1 ? ' day.' : ' days.'));

        return self::SUCCESS;
    }
}
