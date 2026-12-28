<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use App\Services\MailSettings;
use App\Support\Brand;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Every minute: sends the mails about problems that wait, ends the problems that are over (Alarms::sweep), and lists what is
 * open. By hand it is the list for whoever repairs it: the number that the mail names, with the technical words it leaves out.
 */
final class SendAlarms extends Command
{
    protected $signature = 'echoledger:alarms
        {--done= : the number of a problem that you repaired: it is closed, and the next time is told anew}
        {--test-mail : sends one test mail through the mail account of the .env, the one that is left when the database is away}
        {--own-account : says whether the mails to customers have an account of their own, so that the one of the .env can be the alarms\' alone}';

    protected $description = 'Sends the waiting mails about problems of the server, ends those that are over, and lists the open ones';

    public function handle(): int
    {
        if ($this->option('test-mail')) {
            return $this->testMail();
        }
        if ($this->option('own-account')) {
            return $this->ownAccount();
        }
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

    private function ownAccount(): int
    {
        $own = app(MailSettings::class)->customersHaveTheirOwn();
        if ($own === true) {
            $this->line('The mails to customers have an account of their own.');

            return self::SUCCESS;
        }
        $this->error($own === null ? 'The database does not answer, so nobody can see whether the mails to customers have an account of their own. Nothing was changed. Try again later.' : 'The mails to customers would come from the mailbox of the alarms. First fill in the mail server and the From address in Admin, Settings, Email. Nothing was changed.');

        return self::FAILURE;
    }

    private function testMail(): int
    {
        $to = trim((string) config('echoledger.alerts.email'));
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('The test mail was not sent: ERROR_ALERT_EMAIL in the .env names nobody.');

            return self::FAILURE;
        }
        try {
            $sent = app(MailSettings::class)->sendByEnv($to, '['.Brand::name().'] Test: the web server can send alarms',
                "What is broken: Nothing. This is a test.\nWhat the customer sees: Nothing.\nWhat we do: Nothing. The alarms of the web server can reach you.\n");
        } catch (Throwable $e) {
            // Not its words: they can repeat what the mail server was given.
            $this->error('The test mail was not sent: the mail server did not take it ('.class_basename($e).').');

            return self::FAILURE;
        }
        if (! $sent) {
            $this->error('The test mail was not sent: the .env has no mail account (MAIL_MAILER=smtp and the other MAIL_ lines).');

            return self::FAILURE;
        }
        $this->line('The test mail was sent.');

        return self::SUCCESS;
    }
}
