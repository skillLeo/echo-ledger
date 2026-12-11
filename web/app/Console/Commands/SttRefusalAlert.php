<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mail\SttRefusalMail;
use App\Models\User;
use App\Stt\SttRefusals;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * ADM-01: emails the super admins when AssemblyAI refused live sessions for no credit or a bad key, at most once a day
 * and only when a refusal came after the last email (SttRefusals::mailDue). The scheduler runs it every 15 minutes, so
 * the first refusal is known within a quarter of an hour. Never to a fixed address: the super admins' own.
 */
final class SttRefusalAlert extends Command
{
    protected $signature = 'stt:refusal-alert';

    protected $description = 'Emails the super admins, at most once a day, while AssemblyAI refuses live sessions for no credit or a bad key';

    public function handle(SttRefusals $refusals): int
    {
        $alert = $refusals->mailDue();
        if ($alert === null) {
            $this->line('No new refusal to tell.');

            return self::SUCCESS;
        }
        $format = 'Y-m-d H:i T';
        $sent = false;
        User::query()->where('is_super_admin', true)->whereNull('suspended_at')->get()->each(function (User $admin) use ($alert, $format, &$sent): void {
            try {
                Mail::to($admin->email)->send(new SttRefusalMail($alert['kinds'], $alert['since']->format($format), $alert['last_at']->format($format),
                    SttRefusals::BILLING_URL, url('/admin'), $alert['server']));
                $sent = true;
            } catch (Throwable $e) {
                report($e);
            }
        });
        // Only a sent email starts the day's wait: a mailer that failed is tried again on the next run.
        if ($sent) {
            $refusals->markMailed();
        }
        $this->line($sent ? 'Emailed the super admins.' : 'No email could be sent.');

        return self::SUCCESS;
    }
}
