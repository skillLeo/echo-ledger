<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Every minute: sends the mails about problems that wait, ends the problems that are over (Alarms::sweep), and lists what is
 * open. By hand it is the list for whoever repairs it: the number that the mail names, with the technical words it leaves out.
 */
final class SendAlarms extends Command
{
    protected $signature = 'echoledger:alarms {--done= : the number of a problem that you repaired: it is closed, and the next time is told anew}';

    protected $description = 'Sends the waiting mails about problems of the server, ends those that are over, and lists the open ones';

    public function handle(): int
    {
        $done = trim((string) $this->option('done'));
        if ($done !== '') {
            if (ErrorAlerts::safely(static fn (Alarms $alarms): bool => $alarms->repaired($done)) !== true) {
                $this->error("There is no open problem {$done} that is closed by hand.");

                return self::FAILURE;
            }
            $this->info(strtoupper($done).' is closed as repaired.');

            return self::SUCCESS;
        }
        $open = ErrorAlerts::safely(static fn (Alarms $alarms): ?array => $alarms->sweep() ? $alarms->open() : null);
        if ($open === null) {
            $this->error('The open problems could not be kept or read: look at storage/framework/alerts and at the room on the disk.');

            return self::FAILURE;
        }
        if ($open === []) {
            $this->line('No open problem.');
        }
        foreach ($open as $problem) {
            $this->line(sprintf('%s  since %s UTC, last met %s UTC, %s', $problem['number'], Carbon::createFromTimestampUTC($problem['since'])->format('M j H:i'),
                Carbon::createFromTimestampUTC($problem['seen'])->format('M j H:i'), $problem['told'] !== null ? 'mail sent' : 'mail waits'));
            $this->line('      '.($problem['title'] !== '' ? $problem['title'] : (AlarmKind::tryFrom($problem['kind']) ?? AlarmKind::Unknown)->words($problem['with'])['broken']));
            foreach ($problem['lines'] as $line) {
                $this->line('      '.$line);
            }
        }

        return self::SUCCESS;
    }
}
