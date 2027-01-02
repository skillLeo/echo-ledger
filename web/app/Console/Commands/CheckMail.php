<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Health\MailWatch;
use Illuminate\Console\Command;

/**
 * Signs in at the mail server of the site and hangs up, without sending a mail (MailWatch). The schedule asks each minute
 * whether it is time; by hand it looks at once.
 */
final class CheckMail extends Command
{
    protected $signature = 'echoledger:mail-check';

    protected $description = 'Looks whether the mail server lets the site in, without sending a mail';

    public function handle(MailWatch $watch): int
    {
        $in = $watch->look();
        if ($in === true) {
            $this->info('The mail server lets the site in.');
        } elseif ($watch->since() === null) {
            $this->line('Nothing to look at: no mail server is set up, or nobody could look right now.');
        }
        if ($watch->since() === null) {
            return self::SUCCESS;
        }
        $this->error('The site cannot send mail. The log says which kind of error it was.');

        return self::FAILURE;
    }
}
